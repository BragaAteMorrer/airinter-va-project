using System.Net.Http.Json;
using System.Net.Http;
using System.Text.Json;

namespace Promethee;

public sealed record ArgosAccess(string AccessToken, DateTimeOffset ExpiresAt);

public sealed class ArgosReauthenticationRequiredException() : InvalidOperationException("Votre session a expiré. Connectez-vous à nouveau.") { }

public sealed class PhpVmsClient
{
    private readonly HttpClient http;
    private readonly TimeProvider clock;
    private readonly SemaphoreSlim sessionGate = new(1, 1);
    private string credential = "";
    private Func<bool, Task<ArgosAccess>>? acquireArgos;
    private ArgosAccess? pendingArgos;
    private string? argosPilotId;
    private DateTimeOffset renewAt = DateTimeOffset.MaxValue;
    private DateTimeOffset retryAfter = DateTimeOffset.MinValue;
    private long sessionGeneration;
    private volatile string authState = "DISCONNECTED";
    public string AuthState => authState;

    private sealed record Session(string Server, string Token, long Generation);
    private sealed class SessionExpiredException() : InvalidOperationException("Votre session a expiré. Connectez-vous à nouveau.") { }

    public string Server { get; private set; } = "";
    public bool Connected => credential.Length > 0;
    public string LoginEndpoint => string.IsNullOrWhiteSpace(Server) ? "" : Server + "/api/acars/session";

    public PhpVmsClient() : this(new HttpClient(new HttpClientHandler { AllowAutoRedirect = false }) { Timeout = TimeSpan.FromSeconds(20) }, TimeProvider.System) { }

    public PhpVmsClient(HttpClient http, TimeProvider clock)
    {
        this.http = http;
        this.clock = clock;
        http.DefaultRequestHeaders.UserAgent.ParseAdd("Promethee-ACARS/2.1");
    }


    public Task<JsonElement> SignInWithArgos(string server, string argosAccessToken) =>
        SignInArgosCore(server, _ => Task.FromResult(new ArgosAccess(argosAccessToken, DateTimeOffset.MaxValue)), false);

    public Task<JsonElement> SignInWithArgosRenewal(string server, Func<bool, Task<ArgosAccess>> acquire) =>
        SignInArgosCore(server, acquire, true);

    private async Task<JsonElement> SignInArgosCore(string server, Func<bool, Task<ArgosAccess>> acquire, bool renewable)
    {
        var validated = ValidateServer(server);
        await sessionGate.WaitAsync();
        try {
            if (Connected && !FlightRecorder.SameServer(Server, validated))
                throw new InvalidOperationException("Déconnectez-vous avant de changer de serveur.");
            var access = await acquire(true);
            var (token, user, pilotId) = await ExchangeArgosSession(validated, access.AccessToken);
            if (argosPilotId is not null && pilotId != argosPilotId)
                throw new InvalidOperationException("Le compte Argos ne correspond pas au pilote connecté. Déconnectez-vous avant de changer de compte.");
            Server = validated;
            credential = token;
            argosPilotId = pilotId;
            acquireArgos = renewable ? acquire : null;
            pendingArgos = null;
            renewAt = renewable ? RenewalTime(access.ExpiresAt) : DateTimeOffset.MaxValue;
            retryAfter = DateTimeOffset.MinValue;
            sessionGeneration++;
            authState = "AUTHENTICATED";
            return user;
        } finally {
            sessionGate.Release();
        }
    }

    private DateTimeOffset RenewalTime(DateTimeOffset expiry)
    {
        var now = clock.GetUtcNow();
        var remaining = expiry - now;
        return now + TimeSpan.FromTicks(Math.Max(0, remaining.Ticks - Math.Min(TimeSpan.FromMinutes(5).Ticks, remaining.Ticks / 4)));
    }

    private async Task<(string Token, JsonElement User, string PilotId)> ExchangeArgosSession(string server, string accessToken)
    {
        if (string.IsNullOrWhiteSpace(accessToken))
            throw new InvalidOperationException("La session Argos est vide.");
        using var request = new HttpRequestMessage(HttpMethod.Post, server + "/api/acars/argos") {
            Content = JsonContent.Create(new { access_token = accessToken })
        };
        request.Headers.Add("Accept", "application/json");
        using var response = await http.SendAsync(request);
        if (response.StatusCode is System.Net.HttpStatusCode.Unauthorized or System.Net.HttpStatusCode.Forbidden)
            throw new ArgosReauthenticationRequiredException();
        if (!response.IsSuccessStatusCode)
            throw new InvalidOperationException($"Prométhée a refusé la session Argos (HTTP {(int)response.StatusCode}).");
        var data = UnwrapData(await response.Content.ReadFromJsonAsync<JsonElement>());
        if (!data.TryGetProperty("access_token", out var value) || value.ValueKind != JsonValueKind.String || string.IsNullOrWhiteSpace(value.GetString()))
            throw new InvalidOperationException("Prométhée n’a pas créé la session Hermès après la connexion Argos.");
        var token = value.GetString()!;
        // Validate the candidate before replacing the active credential.
        var user = await SendRequestCore(HttpMethod.Get, "v1/me", null, new Session(server, token, sessionGeneration));
        if (user.ValueKind != JsonValueKind.Object || !user.TryGetProperty("id", out var id)
            || id.ValueKind is not (JsonValueKind.String or JsonValueKind.Number) || string.IsNullOrWhiteSpace(id.ToString()))
            throw new InvalidOperationException("Prométhée n’a pas identifié le pilote.");
        return (token, user, id.ToString());
    }

    private async Task RenewArgosLocked()
    {
        if (acquireArgos is null || authState == "EXPIRED")
            throw new ArgosReauthenticationRequiredException();
        var now = clock.GetUtcNow();
        if (now < retryAfter)
            throw new InvalidOperationException("Renouvellement Argos temporairement indisponible. Nouvelle tentative automatique.");
        authState = "RENEWING";
        try {
            // A bridge outage must not repeatedly rotate the refresh token.
            if (pendingArgos is null || pendingArgos.ExpiresAt <= now.AddSeconds(30))
                pendingArgos = await acquireArgos(false);
            var (token, _, pilotId) = await ExchangeArgosSession(Server, pendingArgos.AccessToken);
            if (pilotId != argosPilotId)
                throw new ArgosReauthenticationRequiredException();
            credential = token;
            renewAt = RenewalTime(pendingArgos.ExpiresAt);
            pendingArgos = null;
            retryAfter = DateTimeOffset.MinValue;
            authState = "AUTHENTICATED";
        } catch (Exception exception) when (exception is ArgosReauthenticationRequiredException or SessionExpiredException) {
            pendingArgos = null;
            authState = "EXPIRED";
            throw new ArgosReauthenticationRequiredException();
        } catch (Exception) {
            retryAfter = clock.GetUtcNow().AddSeconds(10);
            authState = "RETRYING";
            throw new InvalidOperationException("Renouvellement Argos temporairement indisponible. Nouvelle tentative automatique.");
        }
    }

    private async Task<Session> PrepareSession(string? expectedServer, Session? rejected = null)
    {
        await sessionGate.WaitAsync();
        try {
            if (!Connected) throw new InvalidOperationException("Connectez-vous à votre compte pilote.");
            if (expectedServer is not null && !FlightRecorder.SameServer(expectedServer, Server))
                throw new InvalidOperationException("Synchronisation refusée : ce vol appartient à un autre serveur Prométhée.");
            if (rejected is not null && rejected.Generation != sessionGeneration)
                throw new ArgosReauthenticationRequiredException();
            if (authState == "EXPIRED") throw new ArgosReauthenticationRequiredException();
            if ((rejected is not null && rejected.Token == credential) ||
                (acquireArgos is not null && clock.GetUtcNow() >= renewAt)) {
                if (acquireArgos is null) {
                    authState = "EXPIRED";
                    throw new ArgosReauthenticationRequiredException();
                }
                await RenewArgosLocked();
            }
            return new Session(Server, credential, sessionGeneration);
        } finally {
            sessionGate.Release();
        }
    }

    public async Task<JsonElement> SignIn(string server, string login, string password)
    {
        await sessionGate.WaitAsync();
        try { return await SignInLegacyLocked(server, login, password); }
        finally { sessionGate.Release(); }
    }

    private async Task<JsonElement> SignInLegacyLocked(string server, string login, string password)
    {
        var validatedServer = ValidateServer(server);
        if (Connected && argosPilotId is not null)
            throw new InvalidOperationException("Déconnectez-vous avant de changer de compte.");
        if (string.IsNullOrWhiteSpace(login) || string.IsNullOrWhiteSpace(password))
            throw new InvalidOperationException("Saisissez votre identifiant et votre mot de passe.");
        try {
            using var request = new HttpRequestMessage(HttpMethod.Post, validatedServer + "/api/acars/session") { Content = JsonContent.Create(new { login, password }) };
            request.Headers.Add("Accept", "application/json");
            using var response = await http.SendAsync(request);
            if (!response.IsSuccessStatusCode) {
                var responseBody = await response.Content.ReadAsStringAsync();
                var serverMessage = SafeServerMessage(responseBody);
                var redirect = response.Headers.Location?.ToString();
                System.Diagnostics.Trace.WriteLine($"ACARS login {validatedServer}/api/acars/session returned {(int)response.StatusCode}: {responseBody}");
                throw new InvalidOperationException(LoginMessage(response.StatusCode, serverMessage, redirect));
            }
            var json = await response.Content.ReadFromJsonAsync<JsonElement>();
            var data = json.TryGetProperty("data", out var wrapped) ? wrapped : json;
            if (!data.TryGetProperty("access_token", out var token) || string.IsNullOrWhiteSpace(token.GetString()))
                throw new InvalidOperationException("Impossible de se connecter au serveur Prométhée.");
            var candidate = token.GetString()!;
            var user = await SendRequestCore(HttpMethod.Get, "user", null, new Session(validatedServer, candidate, sessionGeneration));
            Server = validatedServer;
            credential = candidate;
            acquireArgos = null;
            pendingArgos = null;
            argosPilotId = null;
            renewAt = DateTimeOffset.MaxValue;
            retryAfter = DateTimeOffset.MinValue;
            sessionGeneration++;
            authState = "AUTHENTICATED";
            return user;
        } catch (HttpRequestException ex) {
            System.Diagnostics.Trace.WriteLine($"ACARS login transport failure: {ex}");
            throw new InvalidOperationException($"Connexion réseau impossible vers {validatedServer} ({ex.GetType().Name}: {ex.Message}).");
        } catch (TaskCanceledException) {
            System.Diagnostics.Trace.WriteLine($"ACARS login timeout vers {validatedServer}");
            throw new InvalidOperationException($"Délai dépassé en contactant {validatedServer}/api/acars/session.");
        } catch (JsonException ex) {
            System.Diagnostics.Trace.WriteLine($"ACARS login invalid JSON from {validatedServer}: {ex}");
            throw new InvalidOperationException($"Le serveur {validatedServer} a répondu, mais pas avec le JSON attendu par Hermès.");
        }
    }

    public Task<JsonElement> Send(string path, object? body = null) =>
        SendRequest(body is null ? HttpMethod.Get : HttpMethod.Post, path, body);

    // Bind each queued request to the server that owns the recorded flight.
    public Task<JsonElement> SendForServer(string expectedServer, string path, object? body = null)
    {
        if (!FlightRecorder.SameServer(expectedServer, Server))
            throw new InvalidOperationException("Synchronisation refusée : ce vol appartient à un autre serveur Prométhée.");
        return SendRequest(body is null ? HttpMethod.Get : HttpMethod.Post, path, body, expectedServer);
    }

    public Task<JsonElement> Delete(string path) =>
        SendRequest(HttpMethod.Delete, path);

    // Only an explicit missing PIREP response is safe to treat as already deleted.
    public async Task<bool> DeleteRecoveryPirep(string pirepId)
    {
        try {
            await Delete("v1/pireps/" + Uri.EscapeDataString(pirepId));
            return true;
        } catch (PirepNotFoundException) {
            return false;
        }
    }

    private sealed class PirepNotFoundException(string message) : InvalidOperationException(message) { }

    public async Task SignOut()
    {
        await sessionGate.WaitAsync();
        try { await SignOutLocked(); }
        finally { sessionGate.Release(); }
    }

    private async Task SignOutLocked()
    {
        var token = credential;
        credential = "";
        acquireArgos = null;
        pendingArgos = null;
        argosPilotId = null;
        renewAt = DateTimeOffset.MaxValue;
        retryAfter = DateTimeOffset.MinValue;
        sessionGeneration++;
        authState = "DISCONNECTED";

        if (string.IsNullOrWhiteSpace(token) || string.IsNullOrWhiteSpace(Server))
            return;

        try {
            using var request = new HttpRequestMessage(HttpMethod.Delete, Server + "/api/acars/session");
            request.Headers.Authorization = new("Bearer", token);
            request.Headers.Add("Accept", "application/json");
            using var response = await http.SendAsync(request);
            if (!response.IsSuccessStatusCode) {
                System.Diagnostics.Trace.WriteLine($"ACARS logout {Server}/api/acars/session returned {(int)response.StatusCode}.");
            }
        } catch (Exception exception) {
            // Local logout must always win. The token is short-lived server-side
            // and will expire even when the explicit revocation cannot be sent.
            System.Diagnostics.Trace.WriteLine($"ACARS logout transport failure: {exception}");
        }
    }

    private async Task<JsonElement> SendRequest(HttpMethod method, string path, object? body = null, string? expectedServer = null)
    {
        var session = await PrepareSession(expectedServer);
        try {
            return await SendRequestCore(method, path, body, session);
        } catch (SessionExpiredException) {
            // Retry only an explicit authentication rejection, never a timeout or 5xx
            // on a potentially committed write. Concurrent 401s share one renewal.
            var renewed = await PrepareSession(expectedServer, session);
            try {
                return await SendRequestCore(method, path, body, renewed);
            } catch (SessionExpiredException) {
                await sessionGate.WaitAsync();
                try {
                    if (renewed.Generation == sessionGeneration && renewed.Token == credential)
                        authState = "EXPIRED";
                } finally { sessionGate.Release(); }
                throw;
            }
        }
    }

    private async Task<JsonElement> SendRequestCore(HttpMethod method, string path, object? body, Session session)
    {
        try {
            using var request = new HttpRequestMessage(method, session.Server + "/api/" + path);
            request.Headers.Authorization = new("Bearer", session.Token);
            request.Headers.Add("Accept", "application/json");
            if (body is not null) request.Content = JsonContent.Create(body);
            using var response = await http.SendAsync(request);
            if (!response.IsSuccessStatusCode) {
                var responseBody = await response.Content.ReadAsStringAsync();
                System.Diagnostics.Trace.WriteLine($"ACARS API {method} {path} returned {(int)response.StatusCode}: {responseBody}");
                var serverMessage = SafeServerMessage(responseBody);
                if (response.StatusCode == System.Net.HttpStatusCode.Unauthorized)
                    throw new SessionExpiredException();
                if (method == HttpMethod.Delete && path.StartsWith("v1/pireps/", StringComparison.Ordinal)
                    && response.StatusCode == System.Net.HttpStatusCode.NotFound
                    && serverMessage?.Contains("No query results for model [App\\Models\\Pirep]", StringComparison.Ordinal) == true)
                    throw new PirepNotFoundException("Ce PIREP n’existe plus sur Prométhée.");
                throw new InvalidOperationException(response.StatusCode switch {
                    System.Net.HttpStatusCode.BadRequest => serverMessage ?? "Prométhée a rejeté la requête car son contenu est invalide (HTTP 400).",
                    System.Net.HttpStatusCode.Unauthorized => "Votre session a expiré. Connectez-vous à nouveau.",
                    System.Net.HttpStatusCode.Forbidden => serverMessage ?? "Votre compte ne permet pas cette opération.",
                    System.Net.HttpStatusCode.NotFound => serverMessage ?? "La réservation ou le vol demandé n’existe plus.",
                    System.Net.HttpStatusCode.Conflict => serverMessage ?? "Cette réservation ne peut plus être annulée.",
                    System.Net.HttpStatusCode.BadGateway => serverMessage ?? "Le service externe demandé ne répond pas correctement.",
                    System.Net.HttpStatusCode.UnprocessableEntity => serverMessage ?? "Les informations de la requête sont incomplètes ou non valides.",
                    System.Net.HttpStatusCode.ServiceUnavailable => serverMessage ?? "Le service demandé est temporairement indisponible.",
                    _ => $"Prométhée a refusé la demande (HTTP {(int)response.StatusCode})."
                });
            }
            var json = await response.Content.ReadFromJsonAsync<JsonElement>();
            return UnwrapData(json);
        } catch (HttpRequestException ex) {
            System.Diagnostics.Trace.WriteLine($"ACARS API transport failure: {ex}");
            throw new InvalidOperationException("Impossible de se connecter au serveur Prométhée.");
        } catch (TaskCanceledException ex) {
            System.Diagnostics.Trace.WriteLine($"ACARS API timeout: {ex}");
            throw new InvalidOperationException("Impossible de se connecter au serveur Prométhée.");
        }
    }

    private static JsonElement UnwrapData(JsonElement json)
    {
        // phpVMS endpoints do not all return the same envelope: collection
        // endpoints may legitimately return a top-level JSON array. Calling
        // TryGetProperty on an Array throws InvalidOperationException.
        return json.ValueKind == JsonValueKind.Object && json.TryGetProperty("data", out var data)
            ? data
            : json;
    }

    private static string? SafeServerMessage(string responseBody)
    {
        try {
            using var document = JsonDocument.Parse(responseBody);
            var root = document.RootElement;
            string? message = root.TryGetProperty("message", out var direct) && direct.ValueKind == JsonValueKind.String
                ? direct.GetString()
                : null;

            if (message is null && root.TryGetProperty("detail", out var detail) && detail.ValueKind == JsonValueKind.String)
                message = detail.GetString();

            if (message is null && root.TryGetProperty("title", out var title) && title.ValueKind == JsonValueKind.String)
                message = title.GetString();

            if (message is null && root.TryGetProperty("error", out var error)) {
                if (error.ValueKind == JsonValueKind.String) message = error.GetString();
                else if (error.ValueKind == JsonValueKind.Object
                    && error.TryGetProperty("message", out var nested)
                    && nested.ValueKind == JsonValueKind.String) message = nested.GetString();
            }

            // Laravel validation errors are usually returned as
            // {"message":"...","errors":{"field":["detail"]}}. Some deployments
            // omit the top-level message, so surface the first safe detail.
            if (message is null && root.TryGetProperty("errors", out var errors)
                && errors.ValueKind == JsonValueKind.Object) {
                foreach (var property in errors.EnumerateObject()) {
                    if (property.Value.ValueKind == JsonValueKind.Array) {
                        foreach (var item in property.Value.EnumerateArray()) {
                            if (item.ValueKind == JsonValueKind.String) {
                                message = item.GetString();
                                break;
                            }
                        }
                    } else if (property.Value.ValueKind == JsonValueKind.String) {
                        message = property.Value.GetString();
                    }
                    if (!string.IsNullOrWhiteSpace(message)) break;
                }
            }

            message = message?.Trim();
            return string.IsNullOrWhiteSpace(message) || message.Length > 300 ? null : message;
        } catch (JsonException) {
            var plain = responseBody.Trim();
            if (plain.Length is > 0 and <= 300
                && !plain.StartsWith("<", StringComparison.Ordinal)
                && !plain.Contains("<html", StringComparison.OrdinalIgnoreCase))
                return plain;
            return null;
        }
    }

    private static string LoginMessage(System.Net.HttpStatusCode status, string? serverMessage, string? redirect) => status switch {
        System.Net.HttpStatusCode.BadRequest => serverMessage ?? "Prométhée a refusé la requête de connexion (HTTP 400).",
        System.Net.HttpStatusCode.Unauthorized => serverMessage ?? "Identifiant ou mot de passe incorrect.",
        System.Net.HttpStatusCode.Forbidden => serverMessage ?? "Compte pilote non autorisé à utiliser Hermès.",
        System.Net.HttpStatusCode.NotFound => "Endpoint Hermès introuvable sur Prométhée (HTTP 404 : /api/acars/session). Le serveur n’est probablement pas à jour.",
        System.Net.HttpStatusCode.MethodNotAllowed => "La route /api/acars/session existe mais refuse POST (HTTP 405). Vérifiez les routes API déployées.",
        System.Net.HttpStatusCode.TooManyRequests => "Trop de tentatives. Attendez une minute avant de réessayer.",
        >= System.Net.HttpStatusCode.InternalServerError => serverMessage ?? $"Erreur serveur Prométhée (HTTP {(int)status}). Consultez les logs Laravel.",
        _ when (int)status is >= 300 and < 400 => $"Prométhée a redirigé la connexion (HTTP {(int)status}) vers {redirect ?? "une autre URL"}. Hermès refuse les redirections d’authentification.",
        _ => serverMessage ?? $"Échec de connexion Prométhée (HTTP {(int)status})."
    };

    private static string ValidateServer(string server)
    {
        if (!Uri.TryCreate(server, UriKind.Absolute, out var uri)
            || uri.Scheme != Uri.UriSchemeHttps || !string.IsNullOrEmpty(uri.UserInfo)
            || !string.IsNullOrEmpty(uri.Query) || !string.IsNullOrEmpty(uri.Fragment))
            throw new InvalidOperationException("Utilisez une URL HTTPS valide.");
        return uri.AbsoluteUri.TrimEnd('/');
    }

}
