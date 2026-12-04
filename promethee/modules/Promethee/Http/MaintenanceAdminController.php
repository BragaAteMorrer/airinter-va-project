<?php

namespace Modules\Promethee\Http;

use App\Models\{Aircraft, Subfleet};
use Illuminate\Support\Facades\{DB, Schema};
use Modules\Promethee\Services\AirframeMaintenanceService;

class MaintenanceAdminController extends PrometheeWebController
{
    use MaintenanceAirframeActions;

public function adminMaintenance(AirframeMaintenanceService $airframeService) {
        abort_unless(Schema::hasTable('promethee_engine_profiles'), 503, 'Migration maintenance moteur non appliquée.');
        abort_unless(Schema::hasTable('promethee_airframe_maintenance'), 503, 'Migration maintenance cellule non appliquée.');

        $profiles = DB::table('promethee_engine_profiles as profile')
            ->join('subfleets as subfleet', 'subfleet.id', '=', 'profile.subfleet_id')
            ->leftJoin('airlines as airline', 'airline.id', '=', 'subfleet.airline_id')
            ->select('profile.*', 'subfleet.name as subfleet_name', 'subfleet.type as subfleet_type', 'airline.icao as airline_icao')
            ->orderBy('airline.icao')->orderBy('subfleet.name')->get();

        $subfleets = Subfleet::with('airline')->orderBy('name')->get();
        $aircraft = Aircraft::with('subfleet.airline')->orderBy('registration')->get();
        $itvaEngineCategories = (array) data_get(config('promethee.engine-profiles', []), '__meta.itva_categories', []);

        $airframeSettings = $airframeService->settings();
        $airframeStates = $airframeService->fleetStatus();
        $airframeSummary = [
            'total' => $airframeStates->count(),
            'serviceable' => $airframeStates->where('maintenance_state', 'serviceable')->count(),
            'warning' => $airframeStates->where('maintenance_state', 'warning')->count(),
            'due' => $airframeStates->where('maintenance_state', 'due')->count(),
            'maintenance' => $airframeStates->where('maintenance_state', 'maintenance')->count(),
        ];
        $technicalFerryBases = app(\Modules\Promethee\Services\AirframeEmergencyFerryService::class)->technicalBases();

        $airframeEvents = DB::table('promethee_airframe_maintenance_events as event')
            ->join('aircraft', 'aircraft.id', '=', 'event.aircraft_id')
            ->select('event.*', 'aircraft.registration')
            ->latest('event.occurred_at')->limit(30)->get();

        $engineUnits = DB::table('promethee_engines as engine')
            ->join('promethee_engine_profiles as profile', 'profile.id', '=', 'engine.engine_profile_id')
            ->join('subfleets as subfleet', 'subfleet.id', '=', 'profile.subfleet_id')
            ->leftJoin('airlines as airline', 'airline.id', '=', 'subfleet.airline_id')
            ->leftJoin('promethee_aircraft_engines as installation', 'installation.engine_id', '=', 'engine.id')
            ->leftJoin('aircraft as aircraft', 'aircraft.id', '=', 'installation.aircraft_id')
            ->select([
                'engine.*',
                'profile.subfleet_id',
                'profile.warning_hours',
                'profile.warning_cycles',
                'subfleet.name as subfleet_name',
                'airline.icao as airline_icao',
                'installation.aircraft_id',
                'installation.position',
                'aircraft.registration',
                'aircraft.airport_id',
            ])
            ->orderBy('airline.icao')->orderBy('subfleet.name')->orderBy('aircraft.registration')->orderBy('installation.position')->orderBy('engine.serial_number')->get()
            ->map(function ($engine) {
                $engine->remaining_hours = $engine->tbo_hours !== null
                    ? round((float) $engine->tbo_hours - (float) $engine->hours_since_overhaul, 2)
                    : null;
                $engine->remaining_cycles = $engine->tbo_cycles !== null
                    ? (int) $engine->tbo_cycles - (int) $engine->cycles_since_overhaul
                    : null;

                $hoursPotential = $engine->tbo_hours !== null && (float) $engine->tbo_hours > 0
                    ? max(0, min(100, round(($engine->remaining_hours / (float) $engine->tbo_hours) * 100, 1)))
                    : null;
                $cyclesPotential = $engine->tbo_cycles !== null && (int) $engine->tbo_cycles > 0
                    ? max(0, min(100, round(($engine->remaining_cycles / (int) $engine->tbo_cycles) * 100, 1)))
                    : null;

                $engine->potential_hours_percent = $hoursPotential;
                $engine->potential_cycles_percent = $cyclesPotential;
                $availablePotentials = array_values(array_filter([$hoursPotential, $cyclesPotential], fn ($value) => $value !== null));
                $engine->potential_percent = $availablePotentials ? min($availablePotentials) : null;
                $engine->potential_basis = $hoursPotential !== null && $cyclesPotential !== null
                    ? ($hoursPotential <= $cyclesPotential ? 'heures' : 'cycles')
                    : ($hoursPotential !== null ? 'heures' : ($cyclesPotential !== null ? 'cycles' : null));

                return $engine;
            });

        $engineSummary = [
            'total' => $engineUnits->count(),
            'installed' => $engineUnits->whereNotNull('aircraft_id')->count(),
            'stock' => $engineUnits->whereNull('aircraft_id')->count(),
            'serviceable' => $engineUnits->where('status', 'serviceable')->count(),
            'warning' => $engineUnits->where('status', 'warning')->count(),
            'due' => $engineUnits->where('status', 'due')->count(),
        ];

        $engineSites = DB::table('promethee_operational_bases')
            ->where('active', true)->where('engine_overhaul', true)->orderBy('airport_id')->get();

        $engineEvents = DB::table('promethee_engine_maintenance_events as event')
            ->join('promethee_engines as engine', 'engine.id', '=', 'event.engine_id')
            ->leftJoin('aircraft as aircraft', 'aircraft.id', '=', 'event.aircraft_id')
            ->select('event.*', 'engine.serial_number', 'aircraft.registration')
            ->latest('event.occurred_at')->limit(30)->get();

        return $this->page('admin-maintenance', compact(
            'profiles','subfleets','aircraft','engineUnits','engineSites','engineEvents','engineSummary',
            'airframeSettings','airframeStates','airframeSummary','airframeEvents','itvaEngineCategories', 'technicalFerryBases'
        ));
    }

}
