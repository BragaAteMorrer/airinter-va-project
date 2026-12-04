using Promethee;
using Xunit;

namespace Promethee.Acars.Tests;

public sealed class FlightRecorderRecoveryTests
{
    [Theory]
    [InlineData("https://promethee.example", "https://promethee.example/", true)]
    [InlineData("https://promethee.example", "https://other.example", false)]
    [InlineData("https://promethee.example", "https://promethee.example:8443", false)]
    [InlineData("https://promethee.example/old", "https://promethee.example/new", false)]
    public void Recovery_server_identity_must_match(string recorded, string connected, bool expected)
    {
        Assert.Equal(expected, FlightRecorder.SameServer(recorded, connected));
    }

    [Fact]
    public void Recorder_preserves_operation_identity_while_flight_is_active()
    {
        var recorder = NewRecorder();
        var sample = Ground(DateTimeOffset.Parse("2026-09-22T10:00:00Z"));
        recorder.Start("https://promethee.example", "pirep-42", sample, "op_bid-42");

        Assert.Equal("pirep-42", recorder.Flight?.PirepId);
        Assert.Equal("op_bid-42", recorder.Flight?.OperationId);
        Assert.Equal("BOARDING", recorder.Flight?.Phase);
        Assert.Empty(recorder.PendingEvents);
        Assert.Null(recorder.Flight?.BlockOff);
    }

    [Fact]
    public void Queued_positions_keep_the_phase_from_capture_time()
    {
        var recorder = NewRecorder();
        var t = DateTimeOffset.Parse("2026-09-22T10:00:00Z");
        recorder.Start("https://promethee.example", "pirep-phase", Ground(t), "op-phase");

        Assert.Equal("BOARDING", Assert.Single(recorder.Pending).Phase);

        recorder.Capture(Ground(t.AddSeconds(20)) with {
            SampleId = Guid.NewGuid(),
            Gs = 5,
            ParkingBrake = false
        });

        Assert.Equal("TAXI_OUT", recorder.Pending.Last().Phase);
    }

    [Fact]
    public void Acknowledgements_remove_only_the_confirmed_messages()
    {
        var recorder = NewRecorder();
        var t = DateTimeOffset.Parse("2026-09-22T10:00:00Z");
        recorder.Start("https://promethee.example", "pirep-42", Ground(t), "op_bid-42");
        recorder.Capture(Ground(t.AddSeconds(20)) with { SampleId = Guid.NewGuid(), Gs = 5, ParkingBrake = false });

        var keepPosition = recorder.Pending.Last().Sample.SampleId;
        var ackPosition = recorder.Pending.First().Sample.SampleId;
        recorder.AcknowledgePositions([ackPosition]);
        Assert.DoesNotContain(recorder.Pending, x => x.Sample.SampleId == ackPosition);
        Assert.Contains(recorder.Pending, x => x.Sample.SampleId == keepPosition);

        var keepEvent = recorder.PendingEvents.Last().EventId;
        var ackEvent = recorder.PendingEvents.First().EventId;
        recorder.AcknowledgeEvents([ackEvent]);
        Assert.DoesNotContain(recorder.PendingEvents, x => x.EventId == ackEvent);
        if (keepEvent != ackEvent) Assert.Contains(recorder.PendingEvents, x => x.EventId == keepEvent);
    }



    [Fact]
    public void Operational_interruption_events_are_persisted_without_duplicates()
    {
        var folder = NewFolder();
        var recorder = new FlightRecorder(folder);
        var at = DateTimeOffset.Parse("2026-09-23T11:00:00Z");
        recorder.Start("https://promethee.example", "pirep-events", Ground(at));
        recorder.RecordLocalOperationalEvent("SIMULATOR_LOST", at.AddMinutes(1));
        recorder.RecordLocalOperationalEvent("SIMULATOR_LOST", at.AddMinutes(1));

        Assert.Single(recorder.Flight!.Journal, x => x.Name == "SIMULATOR_LOST");

        var recovered = new FlightRecorder(folder);
        Assert.Contains(recovered.Flight!.Journal, x => x.Name == "SIMULATOR_LOST");
    }

    [Fact]
    public void Manual_pause_is_not_reported_as_crash_recovery()
    {
        var recorder = NewRecorder();
        recorder.Start("https://promethee.example", "pirep-pause", Ground(DateTimeOffset.Parse("2026-09-23T10:00:00Z")));
        recorder.Pause();

        Assert.False(recorder.RecoveryAvailable);
        Assert.Null(recorder.GetRecoveryInfo());
    }

    [Fact]
    public void Restart_exposes_recovery_and_resume_preserves_flight_identity()
    {
        var folder = NewFolder();
        var first = new FlightRecorder(folder);
        var t = DateTimeOffset.Parse("2026-09-23T10:00:00Z");
        first.Start("https://promethee.example", "pirep-recovery", Ground(t), "op-recovery");
        first.Capture(Ground(t.AddSeconds(20)) with { SampleId = Guid.NewGuid(), Gs = 7, ParkingBrake = false });

        var recovered = new FlightRecorder(folder);
        var info = recovered.GetRecoveryInfo();

        Assert.True(recovered.RecoveryAvailable);
        Assert.NotNull(info);
        Assert.Equal("pirep-recovery", info!.PirepId);
        Assert.Equal("op-recovery", info.OperationId);
        Assert.True(info.PendingMessages > 0);
        Assert.Equal(2, recovered.Track.Count);
        Assert.Equal(first.Track.Select(point => point.RecordedAt), recovered.Track.Select(point => point.RecordedAt));

        recovered.Resume("https://promethee.example");

        Assert.False(recovered.RecoveryAvailable);
        Assert.True(recovered.Flight?.Recording);
        Assert.Equal("pirep-recovery", recovered.Flight?.PirepId);
        Assert.Equal(2, recovered.Track.Count);
    }

    [Fact]
    public void Abandon_current_archives_state_before_clearing_active_session()
    {
        var folder = NewFolder();
        var recorder = new FlightRecorder(folder);
        recorder.Start("https://promethee.example", "pirep-active-abandon", Ground(DateTimeOffset.Parse("2026-10-04T21:15:00Z")), "op-active-abandon");

        Assert.True(recorder.Flight?.Recording);

        recorder.AbandonCurrent();

        Assert.Null(recorder.Flight);
        Assert.Empty(recorder.Pending);
        Assert.Empty(recorder.PendingEvents);
        Assert.Empty(recorder.PendingFacts);
        Assert.Single(Directory.GetFiles(Path.Combine(folder, "recovery-archive"), "abandoned-*.json"));
    }

    [Fact]
    public void Abandon_recovery_archives_state_before_clearing_session()
    {
        var folder = NewFolder();
        var first = new FlightRecorder(folder);
        first.Start("https://promethee.example", "pirep-abandon", Ground(DateTimeOffset.Parse("2026-09-23T10:00:00Z")));

        var recovered = new FlightRecorder(folder);
        Assert.True(recovered.RecoveryAvailable);

        recovered.AbandonRecovery();

        Assert.False(recovered.RecoveryAvailable);
        Assert.Null(recovered.Flight);
        Assert.Empty(recovered.Pending);
        Assert.Empty(recovered.PendingEvents);
        Assert.Single(Directory.GetFiles(Path.Combine(folder, "recovery-archive"), "abandoned-*.json"));
    }

    [Fact]
    public void Corrupted_primary_checkpoint_restores_last_valid_backup()
    {
        var folder = NewFolder();
        var recorder = new FlightRecorder(folder);
        var at = DateTimeOffset.Parse("2026-10-11T15:00:00Z");
        recorder.Start("https://promethee.example", "pirep-backup", Ground(at), "op-backup");
        recorder.RecordLocalOperationalEvent("PREFLIGHT_READY", at.AddSeconds(1));

        Assert.True(File.Exists(Path.Combine(folder, "state.backup.json")));
        File.WriteAllText(Path.Combine(folder, "state.json"), "{corrupt");

        var restored = new FlightRecorder(folder);
        Assert.True(restored.RecoveryAvailable);
        Assert.Equal("pirep-backup", restored.Flight?.PirepId);
        Assert.Equal("op-backup", restored.Flight?.OperationId);
        Assert.Contains("secours", restored.Warning ?? "", StringComparison.OrdinalIgnoreCase);
    }

    [Fact]
    public void True_sensor_outage_resets_transient_detection_without_losing_the_pirep()
    {
        var recorder = NewRecorder();
        var at = DateTimeOffset.Parse("2026-10-11T16:00:00Z");
        recorder.Start("https://promethee.example", "pirep-gap", Ground(at), "op-gap");
        recorder.Capture(Ground(at.AddSeconds(20)) with { SampleId = Guid.NewGuid(), Gs = 5, ParkingBrake = false });
        var previousPhase = recorder.Flight?.Phase;

        // Simulate a real 2-minute silence without slowing down the test suite.
        typeof(FlightRecorder).GetField("lastCaptureWallClock",
            System.Reflection.BindingFlags.NonPublic | System.Reflection.BindingFlags.Instance)!
            .SetValue(recorder, DateTimeOffset.UtcNow.AddMinutes(-2));
        recorder.Capture(Ground(at.AddMinutes(2)) with { SampleId = Guid.NewGuid(), Gs = 40, ParkingBrake = false });

        Assert.Equal(previousPhase, recorder.Flight?.Phase);
        Assert.Contains(recorder.Flight!.Journal, e => e.Name == "TELEMETRY_GAP");
        Assert.Equal("pirep-gap", recorder.Flight.PirepId);
    }

    [Fact]
    public void Incomplete_json_checkpoint_does_not_hide_valid_recovery_backup()
    {
        var folder = NewFolder();
        var recorder = new FlightRecorder(folder);
        var at = DateTimeOffset.Parse("2026-10-11T15:00:00Z");
        recorder.Start("https://promethee.example", "pirep-incomplete", Ground(at), "op-incomplete");
        recorder.RecordLocalOperationalEvent("PREFLIGHT_READY", at.AddSeconds(1));
        File.WriteAllText(Path.Combine(folder, "state.json"), "{}");

        var restored = new FlightRecorder(folder);
        Assert.True(restored.RecoveryAvailable);
        Assert.Equal("pirep-incomplete", restored.Flight?.PirepId);
        Assert.Equal("op-incomplete", restored.Flight?.OperationId);
        restored.Resume("https://promethee.example");

        var backup = File.ReadAllText(Path.Combine(folder, "state.backup.json"));
        Assert.Contains("pirep-incomplete", backup);
    }

    [Fact]
    public async Task Pending_telemetry_is_preserved_when_connected_server_does_not_match()
    {
        var recorder = NewRecorder();
        recorder.Start("https://promethee.example", "pirep-server", Ground(DateTimeOffset.UtcNow), "op-server");
        var client = new PhpVmsClient();
        var pendingIds = recorder.Pending.Select(x => x.Sample.SampleId).ToArray();

        var error = await Assert.ThrowsAsync<InvalidOperationException>(() => TelemetryService.SendPending(client, recorder));

        Assert.Contains("autre serveur", error.Message);
        Assert.Equal(pendingIds, recorder.Pending.Select(x => x.Sample.SampleId).ToArray());
        Assert.Equal("pirep-server", recorder.Flight?.PirepId);
        Assert.Equal(1, recorder.NetworkGate.CurrentCount);
    }

    private static string NewFolder() =>
        Path.Combine(Path.GetTempPath(), "AirInter-Hermes-Tests", Guid.NewGuid().ToString("N"));

    private static FlightRecorder NewRecorder() => new(NewFolder());

    private static Sample Ground(DateTimeOffset at) =>
        new(Guid.NewGuid(), at, 48.7, 2.3, 300, 0, 0, 0, 0, 180, 8000, true,
            0, true, 0, 0, false, 0, 0, true);
}
