using System.Net;
using System.Net.Http;
using System.Text;
using System.Text.Json;
using Promethee;
using Xunit;

namespace Promethee.Acars.Tests;

public sealed class PirepFilingConfirmationTests
{
    private const string Server = "https://promethee.test";
    private const string Pirep = "pirep-42";

    [Fact]
    public async Task LostResponseAfterCommitIsReconciledWithoutSecondWrite()
    {
        var api = new FakeApi { CommitBeforeError = true };
        var client = await Connect(api);
        Assert.False(await PirepFilingConfirmation.IsFiledAsync(client, Server, Pirep));
        await PirepFilingConfirmation.SubmitAsync(client, Server, Pirep, new { block_time = 90 });
        Assert.True(await PirepFilingConfirmation.IsFiledAsync(client, Server, Pirep));
        Assert.Equal(1, api.Writes);
    }

    [Fact]
    public async Task UncommittedWriteKeepsOriginalFailureAndDoesNotRetry()
    {
        var api = new FakeApi();
        var client = await Connect(api);
        await Assert.ThrowsAsync<InvalidOperationException>(() =>
            PirepFilingConfirmation.SubmitAsync(client, Server, Pirep, new { block_time = 90 }));
        Assert.False(await PirepFilingConfirmation.IsFiledAsync(client, Server, Pirep));
        Assert.Equal(1, api.Writes);
    }

    [Fact]
    public async Task MismatchedPirepCannotConfirmFiling()
    {
        var api = new FakeApi { CommitBeforeError = true, WrongId = true };
        var client = await Connect(api);
        await Assert.ThrowsAsync<InvalidOperationException>(() =>
            PirepFilingConfirmation.SubmitAsync(client, Server, Pirep, new { block_time = 90 }));
        Assert.Equal(1, api.Writes);
    }

    [Fact]
    public async Task DifferentServerIsRejectedBeforeNetworkWrite()
    {
        var api = new FakeApi();
        var client = await Connect(api);
        await Assert.ThrowsAsync<InvalidOperationException>(() =>
            PirepFilingConfirmation.SubmitAsync(client, "https://other.test", Pirep, new { block_time = 90 }));
        Assert.Equal(0, api.Writes);
    }

    private static async Task<PhpVmsClient> Connect(FakeApi api)
    {
        var client = new PhpVmsClient(new HttpClient(api), TimeProvider.System);
        await client.SignInWithArgos(Server, "test-access");
        return client;
    }

    private sealed class FakeApi : HttpMessageHandler
    {
        public bool CommitBeforeError { get; set; }
        public bool WrongId { get; set; }
        public int Writes { get; private set; }
        private bool filed;

        protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
        {
            var path = request.RequestUri!.AbsolutePath;
            if (path == "/api/acars/argos") return Reply(new { data = new { access_token = "test-session" } });
            if (path == "/api/v1/me") return Reply(new { data = new { id = 42 } });
            if (path == "/api/v1/pireps/" + Pirep + "/recovery")
                return Reply(new { data = new { pirep_id = WrongId ? "other-pirep" : Pirep, filed } });
            if (path == "/api/pireps/" + Pirep + "/file") {
                Writes++;
                filed = CommitBeforeError;
                throw new HttpRequestException("Simulated lost response");
            }
            throw new InvalidOperationException("Unexpected API request");
        }

        private static Task<HttpResponseMessage> Reply(object payload) => Task.FromResult(new HttpResponseMessage(HttpStatusCode.OK) {
            Content = new StringContent(JsonSerializer.Serialize(payload), Encoding.UTF8, "application/json")
        });
    }
}
