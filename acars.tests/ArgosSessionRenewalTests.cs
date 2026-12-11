using System.Net;
using System.Net.Http;
using System.Text;
using System.Text.Json;
using Promethee;
using Xunit;

namespace Promethee.Acars.Tests;

public sealed class ArgosSessionRenewalTests
{
    [Fact]
    public async Task LongFlightRenewsBeforeExpiryAndConcurrentCallsShareOneRotation()
    {
        var clock = new TestClock();
        var handler = new FakeApi();
        var client = new PhpVmsClient(new HttpClient(handler), clock);
        var exchanges = 0;
        await client.SignInWithArgosRenewal("https://promethee.test", async interactive => {
            if (!interactive) await Task.Yield();
            return new ArgosAccess("argos-" + Interlocked.Increment(ref exchanges), clock.GetUtcNow().AddHours(1));
        });

        for (var hour = 0; hour < 15; hour++) {
            clock.Advance(TimeSpan.FromMinutes(56));
            await Task.WhenAll(Enumerable.Range(0, 5).Select(_ => client.Send("v1/operations/op_1/telemetry", new { samples = new[] { 1 } })));
            Assert.Equal(hour + 2, exchanges);
            Assert.Equal("AUTHENTICATED", client.AuthState);
        }
        Assert.Equal(75, handler.Writes);
    }

    [Fact]
    public async Task UnauthorizedRenewsOnceAndRetriesWithNewCredential()
    {
        var clock = new TestClock();
        var handler = new FakeApi();
        var client = new PhpVmsClient(new HttpClient(handler), clock);
        var exchanges = 0;
        await client.SignInWithArgosRenewal("https://promethee.test", _ => Task.FromResult(new ArgosAccess("argos-" + ++exchanges, clock.GetUtcNow().AddHours(1))));
        handler.RejectToken = "session-1";
        await client.Send("v1/operations/op_1/telemetry", new { samples = new[] { 1 } });
        Assert.Equal(2, exchanges);
        Assert.Equal(1, handler.Writes);
    }

    [Fact]
    public async Task TemporaryBridgeFailureReusesNewAccessInsteadOfRotatingAgain()
    {
        var clock = new TestClock();
        var handler = new FakeApi();
        var client = new PhpVmsClient(new HttpClient(handler), clock);
        var exchanges = 0;
        await client.SignInWithArgosRenewal("https://promethee.test", _ => Task.FromResult(new ArgosAccess("argos-" + ++exchanges, clock.GetUtcNow().AddHours(1))));
        clock.Advance(TimeSpan.FromMinutes(56));
        handler.BridgeUnavailable = true;
        await Assert.ThrowsAsync<InvalidOperationException>(() => client.Send("v1/operations/op_1/telemetry", new { samples = new[] { 1 } }));
        Assert.Equal("RETRYING", client.AuthState);
        Assert.Equal(0, handler.Writes);
        clock.Advance(TimeSpan.FromSeconds(11));
        handler.BridgeUnavailable = false;
        await client.Send("v1/operations/op_1/telemetry", new { samples = new[] { 1 } });
        Assert.Equal(2, exchanges);
        Assert.Equal(1, handler.Writes);
    }

    [Fact]
    public async Task RevocationDoesNotOpenBrowserOrRetryWrites()
    {
        var clock = new TestClock();
        var handler = new FakeApi();
        var client = new PhpVmsClient(new HttpClient(handler), clock);
        await client.SignInWithArgosRenewal("https://promethee.test", interactive => interactive
            ? Task.FromResult(new ArgosAccess("argos-1", clock.GetUtcNow().AddHours(1)))
            : Task.FromException<ArgosAccess>(new ArgosReauthenticationRequiredException()));
        clock.Advance(TimeSpan.FromMinutes(56));
        await Assert.ThrowsAsync<ArgosReauthenticationRequiredException>(() => client.Send("v1/operations/op_1/telemetry", new { samples = new[] { 1 } }));
        Assert.Equal("EXPIRED", client.AuthState);
        Assert.Equal(0, handler.Writes);
        Assert.True(client.Connected); // Local queue remains eligible for later recovery.
    }

    [Fact]
    public async Task RenewalCannotChangePilot()
    {
        var clock = new TestClock();
        var handler = new FakeApi();
        var client = new PhpVmsClient(new HttpClient(handler), clock);
        var exchanges = 0;
        await client.SignInWithArgosRenewal("https://promethee.test", _ => Task.FromResult(new ArgosAccess("argos-" + ++exchanges, clock.GetUtcNow().AddHours(1))));
        handler.Pilot = 99;
        clock.Advance(TimeSpan.FromMinutes(56));
        await Assert.ThrowsAsync<ArgosReauthenticationRequiredException>(() => client.Send("pireps/123/file", new { flight_time = 90 }));
        Assert.Equal(0, handler.Writes);
    }

    private sealed class TestClock : TimeProvider
    {
        private DateTimeOffset now = new(2026, 12, 11, 12, 0, 0, TimeSpan.Zero);
        public override DateTimeOffset GetUtcNow() => now;
        public void Advance(TimeSpan by) => now += by;
    }

    private sealed class FakeApi : HttpMessageHandler
    {
        private int bridges;
        private int writes;
        public int Writes => writes;
        public int Pilot { get; set; } = 42;
        public string? RejectToken { get; set; }
        public bool BridgeUnavailable { get; set; }

        protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
        {
            var path = request.RequestUri!.AbsolutePath;
            if (path == "/api/acars/argos") {
                if (BridgeUnavailable) return Reply(HttpStatusCode.ServiceUnavailable, new { error = "offline" });
                return Reply(HttpStatusCode.OK, new { data = new { access_token = "session-" + Interlocked.Increment(ref bridges) } });
            }
            if (request.Headers.Authorization?.Parameter == RejectToken && RejectToken is not null)
                return Reply(HttpStatusCode.Unauthorized, new { error = "expired" });
            if (path == "/api/v1/me") return Reply(HttpStatusCode.OK, new { data = new { id = Pilot } });
            if (request.Method == HttpMethod.Post) Interlocked.Increment(ref writes);
            return Reply(HttpStatusCode.OK, new { data = new { ok = true } });
        }

        private static Task<HttpResponseMessage> Reply(HttpStatusCode status, object payload) => Task.FromResult(new HttpResponseMessage(status) {
            Content = new StringContent(JsonSerializer.Serialize(payload), Encoding.UTF8, "application/json")
        });
    }
}
