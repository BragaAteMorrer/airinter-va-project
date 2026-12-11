using System.Net.Http;
using System.Reflection;
using System.Text.Json;
using System.IO;
using System.Diagnostics;
using System.Windows;
using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.Wpf;
using System.Windows.Media.Imaging;
using Promethee;
using Promethee.Acars;

namespace PrometheeDesktop;

public static class WebDesktop
{
    [STAThread] public static void Main(string[] args) => new Application().Run(new PrometheeWindow());
}

public sealed class PrometheeWindow : Window
{
    private readonly PhpVmsClient client = new();
    private readonly SimConnectReader msfs = new();
    private readonly SimulatorConnectorHub sim;
    private readonly FlightRecorder recorder = new();
    private readonly TelemetryService telemetry;
    private readonly HermesDatalink datalink;
    private readonly HermesPresence presence;
    private readonly HermesEfbBridge efb;
    private readonly ArgosDesktopAuth argos = new();
    private readonly WebView2 web = new();
    private readonly System.Threading.SemaphoreSlim flightLifecycleGate = new(1, 1);
    private bool ticking; private DateTimeOffset nextDatalinkPollAt = DateTimeOffset.MinValue;
    public PrometheeWindow()
    {
        sim = new(
            msfs,
            new FsuipcConnector(SimulatorKind.MicrosoftFlightSimulator, "Microsoft Flight Simulator 2020/2024 (FSUIPC7)"),
            new XPlaneUdpConnector(),
            new FsuipcConnector(SimulatorKind.FlightSimulator2004, "Microsoft Flight Simulator 2004"),
            new FsuipcConnector(SimulatorKind.FlightSimulatorX, "Microsoft Flight Simulator X"),
            new FsuipcConnector(SimulatorKind.Prepar3D, "Prepar3D"));
        telemetry = new(sim, recorder, client);
        datalink = new(client);
        presence = new(client);
        efb = new(msfs, BuildEfbState);
        Title = "Hermès ACARS — Air Inter";
        Icon = BitmapFrame.Create(new Uri("pack://application:,,,/assets/hermes.ico", UriKind.Absolute));
        Width=1280; Height=840; MinWidth=900; MinHeight=620; WindowStartupLocation=WindowStartupLocation.CenterScreen; WindowState=WindowState.Maximized; Content=web;
        Loaded += async (_, _) => { await StartAsync(); await CheckForUpdatesAsync(); };
        Closing += (_, e) => {
            var flight = recorder.Flight;
            if (flight is null) return;
            var message = flight.Phase == "IN"
                ? "Le PIREP " + flight.PirepId + " n'a pas été déposé. Il restera sauvegardé localement pour reprise au prochain lancement.\\n\\nFermer quand même Hermès ?"
                : "Le vol " + flight.PirepId + " est toujours en cours. Son état sera sauvegardé localement pour récupération.\\n\\nFermer quand même Hermès ?";
            if (MessageBox.Show(this, message, "Hermès — PIREP non déposé", MessageBoxButton.YesNo, MessageBoxImage.Warning, MessageBoxResult.No) != MessageBoxResult.Yes)
                e.Cancel = true;
        };
        Closed += (_, _) => { efb.Dispose(); sim.Dispose(); };
        var timer = new System.Windows.Threading.DispatcherTimer { Interval = TimeSpan.FromSeconds(1) }; timer.Tick += async (_, _) => await Tick(); timer.Start();
    }
    private async Task StartAsync()
    {
        await web.EnsureCoreWebView2Async(); var core=web.CoreWebView2;

        // wwwroot is packaged with Hermès but WebView2 keeps a persistent HTTP
        // cache for the virtual host. Clear only the disk cache (not cookies or
        // DOM storage) so an updated app.js can never keep running an obsolete
        // PIREP lifecycle after an application update.
        await core.Profile.ClearBrowsingDataAsync(CoreWebView2BrowsingDataKinds.DiskCache);

        core.Settings.AreDevToolsEnabled=false; core.Settings.AreDefaultContextMenusEnabled=false;
        // The local virtual host is the only trusted sender of native commands.
        // WebView2's WebMessageReceived does not enforce an origin policy for us.
        core.NavigationStarting += (_, e) => {
            if (!IsTrustedWebViewOrigin(e.Uri)) e.Cancel = true;
        };
        core.NewWindowRequested += (_, e) => { e.Handled = true; };
        core.WebMessageReceived += async (_, e) => {
            if (!IsTrustedWebViewOrigin(e.Source)) {
                Trace.WriteLine("Hermès rejected WebView message from an untrusted origin.");
                return;
            }
            await Handle(e.WebMessageAsJson);
        };
        var assets = Path.Combine(AppContext.BaseDirectory,"wwwroot");
        if (!System.IO.File.Exists(Path.Combine(assets, "index.html"))) throw new InvalidOperationException("Ressources ACARS introuvables dans la publication.");
        core.SetVirtualHostNameToFolderMapping("promethee.local", assets, CoreWebView2HostResourceAccessKind.DenyCors);
        var assetRevision = typeof(WebDesktop).Assembly.GetName().Version?.ToString() ?? UpdateService.CurrentVersion;
        core.Navigate($"https://promethee.local/index.html?rev={Uri.EscapeDataString(assetRevision)}");
    }
    private static bool IsTrustedWebViewOrigin(string? raw)
    {
        return Uri.TryCreate(raw, UriKind.Absolute, out var uri)
            && uri.Scheme == Uri.UriSchemeHttps
            && string.Equals(uri.Host, "promethee.local", StringComparison.OrdinalIgnoreCase)
            && uri.IsDefaultPort
            && string.IsNullOrEmpty(uri.UserInfo);
    }

    private async Task CheckForUpdatesAsync()
    {
        try {
            using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(8) };
            var release = await UpdateService.CheckAsync(http, new Uri(ServerConfiguration.Get()));
            if (release is null || !UpdateService.IsNewer(release.Version)) return;

            var notes = string.IsNullOrWhiteSpace(release.Notes) ? "" : "\n\n" + release.Notes.Trim();
            if (notes.Length > 900) notes = notes[..900] + "…";
            var prompt = $"Une nouvelle version d’Hermès est disponible.\n\nVersion installée : {UpdateService.CurrentVersion}\nNouvelle version : {release.Version}\nCanal : {release.Channel}{notes}\n\nTélécharger et installer maintenant ?";
            var buttons = release.Mandatory ? MessageBoxButton.OKCancel : MessageBoxButton.YesNo;
            var result = MessageBox.Show(this, prompt, release.Mandatory ? "Mise à jour Hermès requise" : "Mise à jour Hermès disponible", buttons, MessageBoxImage.Information);
            var accepted = release.Mandatory ? result == MessageBoxResult.OK : result == MessageBoxResult.Yes;
            if (!accepted) return;

            Title = $"Hermès ACARS — téléchargement de la version {release.Version}…";
            var installer = await UpdateService.DownloadAndVerifyAsync(release);
            Title = "Hermès ACARS — Air Inter";
            UpdateService.LaunchInstaller(installer);
            Application.Current.Shutdown();
        } catch (Exception exception) {
            Trace.WriteLine($"Hermès update check failed: {exception}");
            Title = "Hermès ACARS — Air Inter";
        }
    }

    private async Task Tick()
    {
        telemetry.Capture();
        if (ticking) return;
        ticking = true;
        try {
            await telemetry.SyncIfDueAsync();
            var operationId = recorder.Flight?.OperationId ?? presence.CurrentOperationId;
            if (client.Connected && !string.IsNullOrWhiteSpace(operationId)
                && DateTimeOffset.UtcNow >= nextDatalinkPollAt) {
                await datalink.SyncAsync(operationId);
                nextDatalinkPollAt = DateTimeOffset.UtcNow.AddSeconds(10);
            }
            if (client.Connected && !string.IsNullOrWhiteSpace(operationId))
                await presence.HeartbeatIfDueAsync(operationId, BuildPresenceHeartbeat());
        } finally {
            ticking = false;
        }
    }
    private async Task Handle(string raw)
    {
        string id=""; try { using var doc=JsonDocument.Parse(raw); var root=doc.RootElement; id=root.GetProperty("id").GetString() ?? ""; var path=root.GetProperty("path").GetString() ?? ""; var body=root.TryGetProperty("body",out var b)?b.Clone():(JsonElement?)null;
            Reply(id,true,await Route(path,body)); } catch(Exception e) { System.Diagnostics.Trace.WriteLine($"ACARS route error: {e}"); Reply(id,false,UserMessage(e)); }
    }
    private void Reply(string id,bool ok,object data) => web.CoreWebView2.PostWebMessageAsJson(JsonSerializer.Serialize(new {id,ok,data}));
    private async Task<object> Route(string path, JsonElement? body)
    {
        var uri = new Uri("https://promethee.local" + path); var route = uri.AbsolutePath;
        if (route == "/api/efb/context")
            return efb.UpdateContext(body);
        if (route == "/api/simbrief/resolve-pilot")
            return await ResolveSimBriefPilotAsync(body);
        if (route == "/api/network")
            return await Network(uri);
        if (route == "/api/datalink")
            return await Datalink(uri);
        if (route == "/api/datalink/send")
            return await DatalinkSend(uri, body);
        if (route == "/api/datalink/read")
            return await DatalinkRead(uri, body);
        if (route == "/api/datalink/ack")
            return await DatalinkAck(uri, body);
        if (route == "/api/cancel-operation")
            return await WithFlightLifecycle(() => CancelOperation(uri));
        if (route == "/api/delete-pirep")
            return await WithFlightLifecycle(() => DeletePirep(uri));
        // Compatibility with pre-1.0.1 web assets which queried /api/flights.
        // Keep this alias so a stale WebView2 cache cannot fall through to
        // "Commande ACARS inconnue." after the backend gained /api/v1/flights.
        if (route == "/api/flights")
            return await client.Send("v1/flights" + uri.Query);

        if (route.StartsWith("/api/v1/", StringComparison.Ordinal)) {
            var remote = route["/api/".Length..];
            if (body.HasValue && body.Value.ValueKind != JsonValueKind.Null) {
                return await client.Send(remote + uri.Query, body.Value);
            }
            return await client.Send(remote + uri.Query);
        }

        if (route is "/api/start" or "/api/pause" or "/api/prepare-file" or "/api/resume"
            or "/api/recovery/resume" or "/api/recovery/abandon" or "/api/abandon-pirep"
            or "/api/file" or "/api/logout" or "/api/login" or "/api/login/argos")
            return await WithFlightLifecycle(() => RouteLocal(route, body));

        return await RouteLocal(route, body);
    }

    private async Task<object> WithFlightLifecycle(Func<Task<object>> action)
    {
        if (!await flightLifecycleGate.WaitAsync(0))
            throw new InvalidOperationException("Une opération Hermès est déjà en cours. Attendez sa confirmation.");
        try { return await action(); }
        finally { flightLifecycleGate.Release(); }
    }

    private async Task<object> RouteLocal(string route, JsonElement? body)
    {
        return route switch {
            "/api/status" => Status(), "/api/about" => About(), "/api/login" => await Login(body), "/api/login/argos" => await LoginWithArgos(), "/api/logout" => await Logout(),
            "/api/start" => await Start(body), "/api/pause" => Pause(), "/api/prepare-file" => PrepareFile(), "/api/resume" => await Resume(),
            "/api/recovery" => Recovery(), "/api/recovery/resume" => await ResumeRecovery(), "/api/recovery/abandon" => await AbandonPirep(true), "/api/abandon-pirep" => await AbandonPirep(false),
            "/api/sync" => new { sent=await telemetry.SyncNow() }, "/api/report" => Report(), "/api/review" => recorder.GetReview() ?? throw new InvalidOperationException("Aucun vol en cours."), "/api/capabilities" => sim.AircraftCapabilities ?? throw new InvalidOperationException("Aucun profil de capacités avion disponible."), "/api/file" => await File(body),
            "/api/history" => recorder.History, "/api/diagnostics" => Diagnostics(), "/api/update/check" => await CheckUpdateStatusAsync(), "/api/open-external" => OpenExternal(body),
            _ => throw new InvalidOperationException("Commande ACARS inconnue.") };
    }
    private static readonly HttpClient SimBriefHttp = new() { Timeout = TimeSpan.FromSeconds(12) };

    private static async Task<object> ResolveSimBriefPilotAsync(JsonElement? body)
    {
        if (!body.HasValue || body.Value.ValueKind != JsonValueKind.Object
            || !body.Value.TryGetProperty("username", out var nameElement)
            || nameElement.ValueKind != JsonValueKind.String)
            throw new InvalidOperationException("Alias Navigraph / SimBrief manquant.");

        var username = nameElement.GetString()?.Trim() ?? "";
        if (username.Length is < 1 or > 80
            || username.Any(c => !char.IsLetterOrDigit(c) && c is not '_' and not '-' and not '.'))
            throw new InvalidOperationException("Alias Navigraph / SimBrief invalide.");

        var url = "https://www.simbrief.com/api/xml.fetcher.php?username="
            + Uri.EscapeDataString(username) + "&json=1";
        using var response = await SimBriefHttp.GetAsync(url);
        if (!response.IsSuccessStatusCode)
            throw new InvalidOperationException("SimBrief ne répond pas actuellement.");

        using var json = JsonDocument.Parse(await response.Content.ReadAsStringAsync());
        if (!json.RootElement.TryGetProperty("params", out var parameters)
            || !parameters.TryGetProperty("user_id", out var idElement))
            throw new InvalidOperationException("Aucun OFP SimBrief trouvé pour cet alias. Saisissez le Pilot ID manuellement.");

        var pilotId = idElement.ToString();
        if (pilotId.Length is < 1 or > 12 || pilotId.Any(c => c < '0' || c > '9'))
            throw new InvalidOperationException("Pilot ID SimBrief invalide.");
        return new { pilot_id = pilotId };
    }

    private async Task<object> CancelOperation(Uri uri)
    {
        var operationId = QueryParameter(uri, "operation");
        return await client.Delete("v1/operations/" + Uri.EscapeDataString(operationId));
    }

    private async Task<object> DeletePirep(Uri uri)
    {
        if (!client.Connected)
            throw new InvalidOperationException("Reconnectez-vous à votre compte Air Inter avant de supprimer ce PIREP de Prométhée.");
        var pirepId = QueryParameter(uri, "pirep");
        return await client.Delete("v1/pireps/" + Uri.EscapeDataString(pirepId));
    }

    private async Task<object> Network(Uri uri)
    {
        var operationId = OptionalQueryParameter(uri, "operation");
        if (client.Connected && !string.IsNullOrWhiteSpace(operationId)) {
            var roster = await presence.HeartbeatIfDueAsync(operationId, BuildPresenceHeartbeat());
            if (roster.HasValue) return roster.Value;
        }
        return await presence.RefreshNetworkAsync();
    }

    private object BuildEfbState(HermesEfbContext? context)
    {
        lock (recorder.Gate)
        {
            var latest = sim.LatestSnapshot;
            var review = recorder.GetReview();
            return new
            {
                hermesConnected = client.Connected,
                simulator = new
                {
                    id = HermesPresence.SimulatorId(sim),
                    linkState = sim.LinkState,
                    connector = sim.Active?.Descriptor.ConnectorId,
                    name = sim.Active?.Descriptor.DisplayName,
                    commBusAvailable = msfs.CommBusAvailable
                },
                flight = recorder.Flight,
                telemetry = latest is null ? null : new
                {
                    recordedAt = latest.RecordedAt,
                    latitude = latest.Latitude,
                    longitude = latest.Longitude,
                    altitude = latest.AltitudeMslFeet,
                    agl = latest.AltitudeAglFeet,
                    ias = latest.IndicatedAirspeedKnots,
                    gs = latest.GroundSpeedKnots,
                    heading = latest.HeadingDegrees,
                    vs = latest.VerticalSpeedFeetPerMinute,
                    fuel = latest.FuelWeight,
                    grossWeight = latest.GrossWeight,
                    onGround = latest.OnGround,
                    paused = latest.Paused
                },
                review = review is null ? null : new
                {
                    review.ReadyToFile,
                    review.Distance,
                    review.AirborneMinutes,
                    review.BlockMinutes,
                    review.FuelUsed,
                    review.LandingRate,
                    review.PauseCount,
                    review.PausedSeconds
                },
                pending = recorder.Pending.Count + recorder.PendingEvents.Count + recorder.PendingFacts.Count,
                recoveryAvailable = recorder.RecoveryAvailable,
                warning = recorder.Warning
            };
        }
    }

    private PresenceHeartbeat BuildPresenceHeartbeat()
    {
        var latest = sim.LatestSnapshot;
        var flight = recorder.Flight;
        var recording = flight?.Recording == true;
        var clientState = recorder.RecoveryAvailable ? "RECOVERY" : recording ? "TRACKING" : "READY";
        var phase = flight?.Phase ?? "STANDBY";
        var version = Assembly.GetExecutingAssembly().GetCustomAttribute<AssemblyInformationalVersionAttribute>()?.InformationalVersion ?? "dev";
        return new(
            HermesPresence.SimulatorId(sim),
            sim.Active?.Descriptor.ConnectorId,
            phase,
            latest?.Latitude,
            latest?.Longitude,
            latest?.AltitudeMslFeet,
            version,
            recording,
            clientState);
    }

    private async Task<object> Datalink(Uri uri)
    {
        var operationId = QueryParameter(uri, "operation");
        return await datalink.SyncAsync(operationId);
    }

    private async Task<object> DatalinkSend(Uri uri, JsonElement? body)
    {
        var operationId = QueryParameter(uri, "operation");
        if (!body.HasValue || body.Value.ValueKind != JsonValueKind.Object)
            throw new InvalidOperationException("Message datalink manquant.");

        var value = body.Value;
        var message = value.TryGetProperty("body", out var text) ? text.GetString() ?? "" : "";
        var category = value.TryGetProperty("category", out var categoryValue) ? categoryValue.GetString() ?? "CREW" : "CREW";
        var priority = value.TryGetProperty("priority", out var priorityValue) ? priorityValue.GetString() ?? "ROUTINE" : "ROUTINE";
        var requiresAck = value.TryGetProperty("requires_ack", out var ackValue)
            && ackValue.ValueKind is JsonValueKind.True or JsonValueKind.False
            && ackValue.GetBoolean();
        var replyTo = value.TryGetProperty("reply_to", out var replyValue) && replyValue.ValueKind == JsonValueKind.String
            ? replyValue.GetString()
            : null;

        return await datalink.SendAsync(operationId, message, category, priority, requiresAck, replyTo);
    }

    private async Task<object> DatalinkRead(Uri uri, JsonElement? body)
    {
        var operationId = QueryParameter(uri, "operation");
        if (!body.HasValue || body.Value.ValueKind != JsonValueKind.Object
            || !body.Value.TryGetProperty("message_id", out var messageValue))
            throw new InvalidOperationException("Message datalink à marquer comme lu manquant.");
        return await datalink.MarkReadAsync(operationId, messageValue.GetString() ?? "");
    }

    private async Task<object> DatalinkAck(Uri uri, JsonElement? body)
    {
        var operationId = QueryParameter(uri, "operation");
        if (!body.HasValue || body.Value.ValueKind != JsonValueKind.Object
            || !body.Value.TryGetProperty("message_id", out var messageValue))
            throw new InvalidOperationException("Message datalink à acquitter manquant.");
        return await datalink.AcknowledgeAsync(operationId, messageValue.GetString() ?? "");
    }

    private static string QueryParameter(Uri uri, string name)
    {
        return OptionalQueryParameter(uri, name)
            ?? throw new InvalidOperationException($"Paramètre {name} manquant.");
    }

    private static string? OptionalQueryParameter(Uri uri, string name)
    {
        foreach (var part in uri.Query.TrimStart('?').Split('&', StringSplitOptions.RemoveEmptyEntries)) {
            var pair = part.Split('=', 2);
            if (Uri.UnescapeDataString(pair[0]) != name) continue;
            var value = pair.Length > 1 ? Uri.UnescapeDataString(pair[1].Replace("+", " ")) : "";
            if (!string.IsNullOrWhiteSpace(value)) return value;
        }
        return null;
    }

    private async Task<object> CheckUpdateStatusAsync()
    {
        try {
            using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(8) };
            var release = await UpdateService.CheckAsync(http, new Uri(ServerConfiguration.Get()));
            if (release is null) return new { ok = true, updateAvailable = false, currentVersion = UpdateService.CurrentVersion };
            return new {
                ok = true,
                updateAvailable = UpdateService.IsNewer(release.Version),
                currentVersion = UpdateService.CurrentVersion,
                latestVersion = release.Version,
                channel = release.Channel,
                releaseUrl = release.ReleaseUrl
            };
        } catch (Exception exception) {
            return new { ok = false, updateAvailable = false, currentVersion = UpdateService.CurrentVersion, error = exception.Message };
        }
    }

    private object OpenExternal(JsonElement? body)
    {
        var raw = body?.GetProperty("url").GetString() ?? throw new InvalidOperationException("URL externe manquante.");
        if (!Uri.TryCreate(raw, UriKind.Absolute, out var uri) || uri.Scheme != Uri.UriSchemeHttps
            || (uri.Host != "www.simbrief.com"
                && uri.Host != "dispatch.simbrief.com"
                && uri.Host != "my.vatsim.net"
                && uri.Host != "fpl.ivao.aero"
                && uri.Host != "argos.airinter-va.org"))
            throw new InvalidOperationException("Hermès refuse d’ouvrir cette URL externe.");
        Process.Start(new ProcessStartInfo(uri.AbsoluteUri) { UseShellExecute = true });
        return new { ok = true };
    }
    private object Status()
    {
        if (client.Connected && !string.IsNullOrWhiteSpace(client.Server))
            recorder.EnsureRecoveryForServer(client.Server);

        return new {
            connected=client.Connected,
            authState=client.AuthState,
            sim=sim.Status,
            detectedSimulators=SimulatorDetector.DetectRunning(),
            activeConnector=sim.Active is null ? null : new {
                id=sim.Active.Descriptor.ConnectorId,
                name=sim.Active.Descriptor.DisplayName,
                state=sim.Active.ConnectionState.ToString(),
                capabilities=sim.Active.Descriptor.Capabilities.ToString(),
                experimental=sim.Active.Descriptor.IsExperimental
            },
            connectors=sim.Connectors,
            simLinkState=sim.LinkState,
            simLostAt=sim.LostAt,
            simRecoveredAt=sim.RecoveredAt,
            latest=sim.LatestSnapshot,
            aircraftCapabilities=sim.AircraftCapabilities,
            flight=recorder.Flight,
            review=recorder.GetReview(),
            track=recorder.Track,
            pending=recorder.Pending.Count+recorder.PendingEvents.Count+recorder.PendingFacts.Count,
            recoveryAvailable=recorder.RecoveryAvailable,
            recovery=recorder.GetRecoveryInfo(),
            syncState=telemetry.SyncState,
            lastSuccessfulSyncAt=telemetry.LastSuccessfulSyncAt,
            nextSyncAttemptAt=telemetry.NextSyncAttemptAt,
            syncFailures=telemetry.ConsecutiveFailures,
            syncError=telemetry.LastSyncError,
            remoteConfiguration=recorder.RemoteConfiguration,
            datalinkLastSuccessfulSyncAt=datalink.LastSuccessfulSyncAt,
            datalinkError=datalink.LastError,
            presenceLastHeartbeatAt=presence.LastHeartbeatAt,
            presenceError=presence.LastError,
            warning=recorder.Warning,
            efb=efb.Diagnostics()
        };
    }
    private object About() => new {
        version=Assembly.GetExecutingAssembly().GetCustomAttribute<AssemblyInformationalVersionAttribute>()?.InformationalVersion ?? "dev",
        product="Hermès — Air Inter Virtual Airlines"
    };
    private object Diagnostics() => new {
        generatedAt=DateTimeOffset.UtcNow, configuredServer=ServerConfiguration.Get(), serverSource=ServerConfiguration.Source(), loginEndpoint=ServerConfiguration.Get() + "/api/acars/session", activeServer=client.Server, connected=client.Connected,
        simulator=sim.Status, detectedSimulators=SimulatorDetector.DetectRunning(),
        activeConnector=sim.Active?.Descriptor, connectors=sim.Connectors,
        simLinkState=sim.LinkState, simLostAt=sim.LostAt, simRecoveredAt=sim.RecoveredAt,
        latest=sim.LatestSnapshot, aircraftCapabilities=sim.AircraftCapabilities, flight=recorder.Flight, review=recorder.GetReview(),
        pendingPositions=recorder.Pending.Count, pendingEvents=recorder.PendingEvents.Count,
        pendingSopFacts=recorder.PendingFacts.Count,
        syncState=telemetry.SyncState, lastSuccessfulSyncAt=telemetry.LastSuccessfulSyncAt,
        nextSyncAttemptAt=telemetry.NextSyncAttemptAt, syncFailures=telemetry.ConsecutiveFailures,
        syncError=telemetry.LastSyncError,
        remoteConfiguration=recorder.RemoteConfiguration,
        datalinkLastSuccessfulSyncAt=datalink.LastSuccessfulSyncAt,
        datalinkError=datalink.LastError,
        presenceLastHeartbeatAt=presence.LastHeartbeatAt,
        presenceError=presence.LastError,
        warning=recorder.Warning,
        efb=efb.Diagnostics()
    };
    private async Task<object> Login(JsonElement? body)
    {
        await client.SignIn(ServerConfiguration.Get(), body!.Value.GetProperty("login").GetString() ?? "", body.Value.GetProperty("password").GetString() ?? "");
        var user = await client.Send("v1/me");
        return new { user, configuration = await LoadRemoteConfiguration() };
    }
    private async Task<object> LoginWithArgos()
    {
        var server = ServerConfiguration.Get();
        if (string.IsNullOrWhiteSpace(server))
            throw new InvalidOperationException("Le serveur Prométhée n’est pas configuré sur cette installation Hermès.");

        var user = await argos.SignInAsync(client, server);
        return new { user, configuration = await LoadRemoteConfiguration(), provider = "argos" };
    }

    private async Task<object> Logout()
    {
        if (recorder.Flight is not null || recorder.RecoveryAvailable)
            throw new InvalidOperationException("Déconnexion refusée : terminez, déposez ou abandonnez le vol Hermès en cours avant de changer de compte.");

        await client.SignOut();
        argos.ForgetSession();
        return new { ok = true };
    }
    private async Task<RemoteAcarsConfiguration> LoadRemoteConfiguration()
    {
        RemoteAcarsConfiguration configuration;
        try {
            configuration = RemoteAcarsConfiguration.Parse(await client.Send("v1/hermes/configuration"));
        } catch (InvalidOperationException) {
            // The public site can be upgraded independently of the desktop
            // client. Authentication must remain usable during that rollout.
            configuration = RemoteAcarsConfiguration.Default;
        }
        recorder.ApplyRemoteConfiguration(configuration);
        return configuration;
    }
    private async Task<object> Start(JsonElement? body) {
        var snapshot = sim.LatestSnapshot ?? throw new InvalidOperationException("Le simulateur n’est pas encore connecté.");
        if (snapshot.OnGround != true)
            throw new InvalidOperationException("START FLIGHT refusé : l’avion doit être au sol.");
        if (!AircraftGroundSafety.CanConfirmStandForWorkflow(snapshot))
            throw new InvalidOperationException("START FLIGHT refusé : serrez le frein de parc ou, sur Fenix, installez les cales (télémétrie confirmée).");
        if (snapshot.GroundSpeedKnots is not { } speed || speed >= 2)
            throw new InvalidOperationException("START FLIGHT refusé : avion non immobilisé au parking.");
        if (snapshot.EnginesRunning?.Any(running => running) == true)
            throw new InvalidOperationException("START FLIGHT refusé : arrêtez les moteurs avant de commencer la préparation ACARS.");
        var value = body!.Value;
        var operationId = value.TryGetProperty("operationId", out var operation) ? operation.GetString() : null;
        var pirepId = value.GetProperty("pirepId").GetString() ?? "";
        if (string.IsNullOrWhiteSpace(pirepId))
            throw new InvalidOperationException("START FLIGHT refusé : le PIREP Prométhée n’est pas résolu. Revenez dans Mes opérations et actualisez le Dispatch.");
        var existing = recorder.Flight;

        if (existing is not null) {
            var samePirep = string.Equals(existing.PirepId, pirepId, StringComparison.Ordinal);
            var sameOperation = string.IsNullOrWhiteSpace(operationId)
                || string.Equals(existing.OperationId, operationId, StringComparison.Ordinal);

            if (samePirep && sameOperation) {
                await AssertPirepResumable(existing.PirepId, existing.Server);
                recorder.Resume(client.Server);
                return new { ok=true, operationId, resumed=true };
            }
            throw new InvalidOperationException("Un autre vol Hermès est conservé localement. Utilisez le Recovery Center avant de démarrer un nouveau vol.");
        }

        await AssertPirepResumable(pirepId, client.Server);

        string? Metadata(string name) => value.TryGetProperty(name, out var field) && field.ValueKind == JsonValueKind.String ? field.GetString()?.Trim() : null;
        recorder.Start(client.Server, pirepId, snapshot, operationId,
            Metadata("departure"), Metadata("arrival"), Metadata("aircraftModel"), Metadata("aircraftRegistration"), Metadata("flightNumber"));
        return new { ok=true, operationId, resumed=false };
    }
    private object Pause() { recorder.Pause(); return new {ok=true}; }
    private async Task<object> Resume()
    {
        if (!client.Connected) throw new InvalidOperationException("Reconnectez-vous à votre compte Air Inter avant de reprendre.");
        if (sim.LatestSnapshot is null) throw new InvalidOperationException("Le simulateur doit être reconnecté avant de reprendre l’enregistrement.");
        if (recorder.Flight is null)
            throw new InvalidOperationException("Aucun vol local en pause. Pour cette nouvelle opération, utilisez « Démarrer l’enregistrement ».");
        if (recorder.RecoveryAvailable)
            throw new InvalidOperationException("Ce vol est en récupération. Utilisez le Recovery Center pour le reprendre ou l’abandonner.");
        if (recorder.Flight.Recording)
            throw new InvalidOperationException("L’enregistrement ACARS est déjà actif.");
        await AssertPirepResumable(recorder.Flight.PirepId, recorder.Flight.Server);
        recorder.Resume(client.Server);
        return new {ok=true};
    }

    private object Recovery() => new {
        available = recorder.RecoveryAvailable,
        info = recorder.GetRecoveryInfo(),
        flight = recorder.RecoveryAvailable ? recorder.Flight : null,
        timeline = recorder.RecoveryAvailable ? recorder.Flight?.Timeline : null,
        journal = recorder.RecoveryAvailable ? recorder.Flight?.Journal : null,
        observations = recorder.RecoveryAvailable ? recorder.Flight?.Observations : null,
        review = recorder.RecoveryAvailable ? recorder.GetReview() : null,
        track = recorder.RecoveryAvailable ? recorder.Track : []
    };

    private async Task<object> ResumeRecovery()
    {
        if (!recorder.RecoveryAvailable) throw new InvalidOperationException("Aucun vol interrompu à reprendre.");
        if (!client.Connected) throw new InvalidOperationException("Connectez-vous à votre compte Air Inter avant de reprendre ce vol.");
        if (sim.LatestSnapshot is null) throw new InvalidOperationException("Reconnectez le simulateur avant de reprendre ce vol.");
        var flight = recorder.Flight ?? throw new InvalidOperationException("Aucun vol local à reprendre.");
        await AssertPirepResumable(flight.PirepId, flight.Server);
        recorder.Resume(client.Server);
        return new { ok = true, flight = recorder.Flight, simulator = sim.Status };
    }

    private async Task AssertPirepResumable(string pirepId, string server)
    {
        if (!client.Connected || !FlightRecorder.SameServer(server, client.Server))
            throw new InvalidOperationException("Reconnectez-vous au serveur Prométhée de ce vol.");
        var state = await client.Send("v1/pireps/" + Uri.EscapeDataString(pirepId) + "/recovery");
        if (state.ValueKind != JsonValueKind.Object
            || !state.TryGetProperty("pirep_id", out var id) || id.GetString() != pirepId
            || !state.TryGetProperty("can_resume", out var allowed) || allowed.ValueKind != JsonValueKind.True)
            throw new InvalidOperationException("Reprise refusée par Prométhée. Le vol local est conservé ; vérifiez son dépôt ou son statut.");
    }

    private async Task<object> AbandonPirep(bool recoveryOnly)
    {
        if (recoveryOnly && !recorder.RecoveryAvailable)
            throw new InvalidOperationException("Aucun vol interrompu à abandonner.");
        if (!client.Connected)
            throw new InvalidOperationException("Reconnectez-vous à votre compte Air Inter avant de supprimer ce PIREP de Prométhée.");

        var flight = recorder.Flight ?? throw new InvalidOperationException("Aucun PIREP Hermès en cours à abandonner.");
        var pirepId = flight.PirepId;
        var sameServer = FlightRecorder.SameServer(flight.Server, client.Server);
        if (!sameServer && !recoveryOnly)
            throw new InvalidOperationException("Ce vol appartient à un autre serveur Prométhée.");

        // Never send a DELETE to a different server. Recovery can still be archived locally.
        var remoteDeleted = false;
        if (sameServer) {
            if (recoveryOnly) remoteDeleted = await client.DeleteRecoveryPirep(pirepId);
            else { await client.Delete("v1/pireps/" + Uri.EscapeDataString(pirepId)); remoteDeleted = true; }
        }
        if (recoveryOnly) recorder.AbandonRecovery();
        else recorder.AbandonCurrent();

        return new { ok = true, archived = true, remoteDeleted, pirepId };
    }

    private object PrepareFile()
    {
        var flight = recorder.Flight ?? throw new InvalidOperationException("Aucun vol en cours.");
        if (flight.Phase != "IN")
            throw new InvalidOperationException("Le dépôt n'est possible qu'après l'événement IN au parking.");
        // Persist the finalized telemetry state even if MSFS or Hermès closes
        // before the pilot presses the final submit button.
        recorder.Pause();
        return new { ok = true, pirepId = flight.PirepId, pendingFiling = true };
    }
    private object Report() => recorder.GetReview() ?? throw new InvalidOperationException("Aucun vol en cours.");
    private async Task<object> File(JsonElement? body)
    {
        var current = recorder.Flight ?? throw new InvalidOperationException("Aucun vol en cours.");
        var notes = body.HasValue && body.Value.ValueKind == JsonValueKind.Object
            && body.Value.TryGetProperty("notes", out var notesValue)
            && notesValue.ValueKind == JsonValueKind.String
                ? notesValue.GetString()?.Trim()
                : null;
        if (current.Phase != "IN") throw new InvalidOperationException("Attendez l’arrivée au parking avant de déposer le PIREP.");

        // Freeze capture before the final drain. Otherwise the one-second
        // simulator loop can enqueue a new position while the PIREP is being
        // filed, leaving the server completed but the local recorder unable to
        // close. Drain every bounded telemetry batch, not just the first one.
        recorder.Pause();
        try {
            // Recover an earlier accepted FILE without sending it a second time.
            if (await PirepFilingConfirmation.IsFiledAsync(client, current.Server, current.PirepId)) {
                var recoveredReview = recorder.GetReview() ?? throw new InvalidOperationException("Flight Review indisponible.");
                recorder.Complete(); // refuses to discard any unsynchronized local evidence
                return new { ok = true, review = recoveredReview, recovered = true };
            }
            for (var batch = 0; batch < 200; batch++) {
                var sent = await TelemetryService.SendPending(client, recorder);
                if (sent == 0) break;
            }

            lock (recorder.Gate) {
                if (recorder.Pending.Count > 0 || recorder.PendingEvents.Count > 0 || recorder.PendingFacts.Count > 0)
                    throw new InvalidOperationException("La synchronisation finale ACARS n’est pas terminée. Réessayez lorsque Prométhée est disponible.");
            }

            var f = recorder.Flight ?? throw new InvalidOperationException("Aucun vol en cours.");
            if (f.BlockOff is null || f.BlockOn is null)
                throw new InvalidOperationException("Le temps bloc est incomplet. Vérifiez les événements OUT et IN avant de déposer le PIREP.");

            var review = recorder.GetReview() ?? throw new InvalidOperationException("Flight Review indisponible.");
            var report = new Dictionary<string, object?> {
                ["distance"] = Math.Round(f.Distance, 2),
                ["flight_time"] = Math.Max(1, (int)Math.Round(f.AirborneSeconds / 60)),
                ["fuel_used"] = Math.Round(f.FuelUsed),
                ["block_time"] = Math.Max(1, (int)Math.Round((f.BlockOn.Value - f.BlockOff.Value).TotalMinutes)),
                ["block_off_time"] = f.BlockOff,
                ["block_on_time"] = f.BlockOn,
                ["created_at"] = f.BlockOn,
                ["landing_rate"] = f.LandingRate
            };
            if (!string.IsNullOrWhiteSpace(notes)) report["notes"] = notes;
            await PirepFilingConfirmation.SubmitAsync(client, f.Server, f.PirepId, report);
            recorder.Complete();
            return new { ok=true, review };
        } catch {
            // Leave the IN flight safely paused and persisted if filing failed.
            // The pilot can retry submitting without recording spurious taxi/
            // simulator-shutdown samples after arrival.
            throw;
        }
    }
    private static string UserMessage(Exception e) => e is InvalidOperationException ? e.Message : "Une erreur inattendue est survenue. Réessayez plus tard.";
}
