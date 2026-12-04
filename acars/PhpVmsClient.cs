using System.Net.Http.Json;
using System.Net.Http;
using System.Text.Json;

namespace Promethee;

public sealed class PhpVmsClient
{
    private readonly HttpClient http = new(new HttpClientHandler { AllowAutoRedirect = false }) { Timeout = TimeSpan.FromSeconds(20) };
    private string credential = "";

    public string Server { get; private set; } = "";
    public bool Connected => credential.Length > 0;
    public string LoginEndpoint => string.IsNullOrWhiteSpace(Server) ? "" : Server + "/api/acars/session";

    public PhpVmsClient() => http.DefaultRequestHeaders.UserAgent.ParseAdd("Promethee-ACARS/2.1");


    public async Task<JsonElement> SignInWithArgos(string server, string argosAccessToken)
    {
        var validatedServer = ValidateServer(server);
        Server = validatedServer;

        if (string.IsNullOrWhiteSpace(argosAccessToken))
            throw new InvalidOperationException("La session Argos est vide.");

        try {
            using var request = new HttpRequestMessage(HttpMethod.Post, validatedServer + "/api/acars/argos") {
                Content = JsonContent.Create(new { access_token = argosAccessToken })
            };
            request.Headers.Add("Accept", "application/json");

            using var response = await http.SendAsync(request);
            var responseBody = await response.Content.ReadAsStringAsync();
            if (!response.IsSuccessStatusCode) {
                var serverMessage = SafeServerMessage(responseBody);
                System.Diagnostics.Trace.WriteLine($"ACARS Argos bridge {validatedServer}/api/acars/argos returned {(int)response.StatusCode}: {responseBody}");
                throw new InvalidOperationException(response.StatusCode switch {
                    System.Net.HttpStatusCode.Unauthorized => serverMessage ?? "La session Argos est invalide ou expirée.",
                    System.Net.HttpStatusCode.Forbidden => serverMessage ?? "Votre compte Argos ne permet pas d’utiliser Hermès.",
                    System.Net.HttpStatusCode.BadGateway => serverMessage ?? "Prométhée ne parvient pas à joindre Argos.",
                    _ => serverMessage ?? $"Prométhée a refusé la session Argos (HTTP {(int)response.StatusCode})."
                });
            }

            using var document = JsonDocument.Parse(responseBody);
            var root = document.RootElement;
            var data = root.ValueKind == JsonValueKind.Object && root.TryGetProperty("data", out var wrapped) ? wrapped : root;
            if (!data.TryGetProperty("access_token", out var token) || string.IsNullOrWhiteSpace(token.GetString()))
                throw new InvalidOperationException("Prométhée n’a pas créé la session Hermès après la connexion Argos.");

            credential = token.GetString()!;
            return await Send("v1/me");
        } catch (HttpRequestException ex) {
            System.Diagnostics.Trace.WriteLine($"ACARS Argos bridge transport failure: {ex}");
            throw new InvalidOperationException($"Connexion réseau impossible vers {validatedServer} lors de l’échange Argos.");
        } catch (TaskCanceledException) {
            throw new InvalidOperationException("Délai dépassé lors de l’échange de la session Argos avec Prométhée.");
        }
    }

    public async Task<JsonElement> SignIn(string server, string login, string password)
    {
        var validatedServer = ValidateServer(server);
        Server = validatedServer;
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
            Server = validatedServer;
            credential = token.GetString()!;
            return await Send("user");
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
        return SendRequest(body is null ? HttpMethod.Get : HttpMethod.Post, path, body);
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
        var token = credential;
        credential = "";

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

    private async Task<JsonElement> SendRequest(HttpMethod method, string path, object? body = null)
    {
        if (!Connected) throw new InvalidOperationException("Connectez-vous à votre compte pilote.");
        try {
            using var request = new HttpRequestMessage(method, Server + "/api/" + path);
            request.Headers.Authorization = new("Bearer", credential);
            request.Headers.Add("Accept", "application/json");
            if (body is not null) request.Content = JsonContent.Create(body);
            using var response = await http.SendAsync(request);
            if (!response.IsSuccessStatusCode) {
                var responseBody = await response.Content.ReadAsStringAsync();
                System.Diagnostics.Trace.WriteLine($"ACARS API {method} {path} returned {(int)response.StatusCode}: {responseBody}");
                var serverMessage = SafeServerMessage(responseBody);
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
