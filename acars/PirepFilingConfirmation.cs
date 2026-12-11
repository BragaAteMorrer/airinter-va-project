using System.Text.Json;

namespace Promethee;

/// <summary>Reconcile a lost FILE response with the owner-scoped Prométhée state.</summary>
public static class PirepFilingConfirmation
{
    public static async Task<bool> IsFiledAsync(PhpVmsClient client, string server, string pirepId)
    {
        if (string.IsNullOrWhiteSpace(pirepId))
            throw new InvalidOperationException("Identifiant PIREP manquant.");
        var state = await client.SendForServer(server, $"v1/pireps/{Uri.EscapeDataString(pirepId)}/recovery");
        if (state.ValueKind != JsonValueKind.Object
            || !state.TryGetProperty("pirep_id", out var id)
            || id.ValueKind != JsonValueKind.String
            || !string.Equals(id.GetString(), pirepId, StringComparison.Ordinal)
            || !state.TryGetProperty("filed", out var filed)
            || filed.ValueKind is not (JsonValueKind.True or JsonValueKind.False))
            throw new InvalidOperationException("Prométhée n’a pas confirmé le statut de ce PIREP. Le vol local est conservé.");
        return filed.GetBoolean();
    }

    public static async Task SubmitAsync(PhpVmsClient client, string server, string pirepId, object report)
    {
        try {
            await client.SendForServer(server, $"pireps/{Uri.EscapeDataString(pirepId)}/file", report);
        } catch (Exception) {
            // An error may arrive after the server committed FILE. Verify the
            // exact report rather than automatically retrying a mutation.
            var confirmed = false;
            try { confirmed = await IsFiledAsync(client, server, pirepId); }
            catch (Exception) { /* Keep original failure; never infer success. */ }
            if (!confirmed) throw;
        }
    }
}
