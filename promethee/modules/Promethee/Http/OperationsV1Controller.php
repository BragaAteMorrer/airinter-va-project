<?php

namespace Modules\Promethee\Http;

use App\Contracts\Controller;
use App\Models\Aircraft;
use App\Models\Airport;
use App\Models\Bid;
use App\Models\Flight;
use App\Models\Subfleet;
use App\Models\Enums\AircraftState;
use App\Models\Enums\AircraftStatus;
use App\Models\SimBrief;
use App\Models\Pirep;
use App\Models\PirepFare;
use App\Models\Enums\FareType;
use App\Models\Enums\PirepSource;
use App\Models\Enums\PirepState;
use App\Models\Enums\PirepStatus;
use App\Services\PirepService;
use App\Services\BidService;
use App\Services\UserService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Modules\Promethee\Services\OperationIdentityService;
use Modules\Promethee\Services\SafetyAnalyzer;
use Modules\Promethee\Services\AircraftOperationalStateService;
use Modules\Promethee\Services\DemandProfileService;
use Modules\Promethee\Services\AircraftVariantService;
use Modules\Promethee\Services\AircraftConfigurationResolver;
use Modules\Promethee\Services\HermesPirepLifecycleService;
use Modules\Promethee\Services\LegacyPirepScoringService;
use Modules\Promethee\Services\PilotPirepDeletionService;
use Modules\Promethee\Services\OperationalWeatherService;
use Modules\Promethee\Models\PirepAircraftProfile;

/**
 * Stable Air Inter operations facade.
 *
 * Hermès consumes this contract instead of depending on phpVMS resources.
 * Keep DTO names stable and additive; phpVMS remains an implementation detail.
 */
class OperationsV1Controller extends Controller
{
    private const SIMULATORS = ['fs2004', 'fsx', 'p3d', 'msfs2020', 'msfs2024', 'xplane'];

    public function __construct(
        private readonly UserService $userSvc,
        private readonly PirepService $pirepSvc,
        private readonly OperationIdentityService $operationIdentity,
        private readonly SafetyAnalyzer $safetyAnalyzer,
        private readonly AircraftOperationalStateService $aircraftState,
        private readonly DemandProfileService $demandProfile,
        private readonly AircraftVariantService $aircraftVariants,
        private readonly AircraftConfigurationResolver $aircraftConfigurations,
        private readonly HermesPirepLifecycleService $pirepLifecycle,
        private readonly LegacyPirepScoringService $legacyScoring,
        private readonly PilotPirepDeletionService $pirepDeletion,
        private readonly OperationalWeatherService $weather
    ) {}

    public function index(Request $request)
    {
        $data = $request->validate(['simulator' => 'nullable|in:'.implode(',', self::SIMULATORS)]);
        $simulator = $data['simulator'] ?? 'msfs2020';
        $bids = Bid::with(['flight.airline', 'flight.subfleets', 'aircraft.subfleet'])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get();

        $operations = $bids
            ->map(fn (Bid $bid) => $this->safeOperationDto($bid, $simulator))
            // "Mes réservations" is an active-work queue. A bid whose correlated
            // PIREP is already filed/arrived/cancelled must not look flyable.
            ->reject(fn (array $operation) => in_array(
                strtolower((string) ($operation['status'] ?? '')),
                ['completed', 'cancelled'],
                true
            ))
            ->values();

        return response()->json(['data' => [
            'contract_version' => '1.0',
            'simulator' => $simulator,
            'simulators' => self::SIMULATORS,
            'operations' => $operations,
        ]]);
    }


    public function searchFlights(Request $request)
    {
        $data = $request->validate([
            'flight_number' => 'nullable|string|max:12',
            'dep_icao' => 'nullable|string|max:8',
            'arr_icao' => 'nullable|string|max:8',
            'icao_type' => 'nullable|string|max:16',
        ]);

        $flightNumberRaw = strtoupper(trim((string) ($data['flight_number'] ?? '')));
        $flightPrefix = null;
        $flightNumber = $flightNumberRaw;
        if (preg_match('/^([A-Z]{2,3})[ -]?([A-Z0-9]+)$/', $flightNumberRaw, $matches)) {
            $flightPrefix = $matches[1];
            $flightNumber = $matches[2];
        }
        $departure = strtoupper(trim((string) ($data['dep_icao'] ?? '')));
        $arrival = strtoupper(trim((string) ($data['arr_icao'] ?? '')));
        $typeFilter = strtoupper(preg_replace('/[^A-Z0-9]+/', '', (string) ($data['icao_type'] ?? '')));

        $user = $request->user();

        // Use phpVMS' canonical eligibility resolver instead of reimplementing
        // rank/type-rating logic here. The manual relation queries used by the
        // previous implementation could throw on partially migrated pilot/rank
        // data and surface as an HTTP 503 in Hermès.
        try {
            $allowedSubfleets = $this->userSvc->getAllowableSubfleets($user)
                ->map(fn ($subfleet) => (object) [
                    'id' => (int) $subfleet->id,
                    'name' => $subfleet->name,
                    'type' => $subfleet->type,
                ])
                ->values();
        } catch (\Throwable $exception) {
            report($exception);
            $allowedSubfleets = Subfleet::query()
                ->select(['id', 'name', 'type'])
                ->get()
                ->values();
        }

        $allowedIds = $allowedSubfleets->pluck('id')->map(fn ($id) => (int) $id)->all();

        try {
            $allowedAirlineIds = app(\Modules\Promethee\Services\CompanyAccessService::class)
                ->allowedAirlineIds($user);
        } catch (\Throwable $exception) {
            report($exception);
            $allowedAirlineIds = DB::table('airlines')
                ->where('active', true)
                ->pluck('id')
                ->map(fn ($id) => (int) $id);
        }

        $query = Flight::query()
            ->with(['airline:id,icao,iata,name', 'subfleets:id,name,type'])
            ->whereIn('airline_id', $allowedAirlineIds)
            ->where('active', true)
            ->where('visible', true)
            ->when($flightNumber !== '', function ($q) use ($flightNumber, $flightPrefix, $flightNumberRaw) {
                $q->where(function ($flights) use ($flightNumber, $flightNumberRaw) {
                    $flights->where('flight_number', $flightNumber)
                        ->orWhere('flight_number', $flightNumberRaw);
                });
                if ($flightPrefix) {
                    $q->whereHas('airline', function ($airline) use ($flightPrefix) {
                        $airline->where('icao', $flightPrefix)->orWhere('iata', $flightPrefix);
                    });
                }
            })
            ->when($departure !== '', fn ($q) => $q->where('dpt_airport_id', $departure))
            ->when($arrival !== '', fn ($q) => $q->where('arr_airport_id', $arrival))
            ->orderBy('dpt_airport_id')
            ->orderBy('arr_airport_id')
            ->orderBy('flight_number')
            ->limit(100);

        $flights = $query->get()
            ->filter(function (Flight $flight) use ($allowedSubfleets, $allowedIds, $typeFilter) {
                $flightSubfleetIds = $flight->subfleets->pluck('id')->map(fn ($id) => (int) $id);
                $compatible = $flightSubfleetIds->isEmpty()
                    ? $allowedSubfleets
                    : $allowedSubfleets->filter(fn ($subfleet) => in_array((int) $subfleet->id, $allowedIds, true)
                        && $flightSubfleetIds->contains((int) $subfleet->id));

                if ($compatible->isEmpty()) return false;
                if ($typeFilter === '') return true;

                return $compatible->contains(function ($subfleet) use ($typeFilter) {
                    $type = strtoupper(preg_replace('/[^A-Z0-9]+/', '', (string) ($subfleet->type ?? '')));
                    $name = strtoupper(preg_replace('/[^A-Z0-9]+/', '', (string) ($subfleet->name ?? '')));
                    return $type === $typeFilter || str_contains($name, $typeFilter);
                });
            })
            ->map(function (Flight $flight) {
                return [
                    'id' => $flight->id,
                    'program' => true,
                    'ident' => $flight->ident,
                    'airline_id' => $flight->airline_id,
                    'airline' => $flight->airline ? [
                        'id' => $flight->airline->id,
                        'icao' => $flight->airline->icao,
                        'iata' => $flight->airline->iata,
                        'name' => $flight->airline->name,
                    ] : null,
                    'flight_number' => $flight->flight_number,
                    'departure' => $flight->dpt_airport_id,
                    'arrival' => $flight->arr_airport_id,
                    'alternate' => $flight->alt_airport_id,
                    'route' => $flight->route,
                    'level' => $flight->level,
                ];
            })
            ->values();

        return response()->json(['data' => $flights]);
    }

    public function reserveFlight(string $flightId, Request $request, BidService $bids)
    {
        $flight = Flight::query()
            ->where('id', $flightId)
            ->where('active', true)
            ->where('visible', true)
            ->firstOrFail();

        abort_unless(
            app(\Modules\Promethee\Services\CompanyAccessService::class)
                ->canAccessAirline($request->user(), (int) $flight->airline_id),
            403,
            'Cette compagnie n’est pas encore accessible avec votre nombre d’heures de vol.'
        );

        $user = $request->user();

        // Double-clicks and overlapping requests must not create two bids.
        // Lock the pilot row, not an absent bid row: an absent row cannot be
        // locked by SELECT ... FOR UPDATE. This serializes Hermès reservations
        // for the same pilot on MySQL without locking other pilots.
        try {
            [$bidId, $reused] = DB::transaction(function () use ($flight, $user, $bids) {
                \App\Models\User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $existing = Bid::query()
                    ->where('user_id', $user->id)
                    ->where('flight_id', $flight->id)
                    ->orderBy('id')
                    ->first();

                if ($existing) return [$existing->id, true];

                $created = $bids->addBid($flight, $user);
                return [$created->id, false];
            });
        } catch (\Throwable $exception) {
            report($exception);
            abort(409, 'Cette réservation ne peut pas être créée. Vérifiez vos réservations et réessayez.');
        }

        $bid = Bid::with(['flight.airline', 'flight.subfleets', 'aircraft.subfleet'])
            ->where('id', $bidId)
            ->where('user_id', $user->id)
            ->firstOrFail();

        return response()->json([
            'data' => array_merge($this->operationDto($bid, 'msfs2020'), [
                'reservation_reused' => $reused,
            ]),
        ], $reused ? 200 : 201);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        $auth = (array) $request->attributes->get('airinter_auth', [
            'provider' => 'api_key',
            'sso' => false,
        ]);
        $argosBase = rtrim((string) config('services.airinter_id.base_url', 'https://argos.airinter-va.org'), '/');

        return response()->json(['data' => [
            'id' => $user->id,
            'ident' => $user->ident,
            'name' => trim(($user->name_private ?? $user->name ?? '')),
            'contract_version' => '1.2',
            // Only expose the current authenticated pilot's network IDs.
            // phpVMS does not store a SimBrief numeric Pilot ID here; do not
            // mistake its own pilot_id for an unrelated Navigraph identity.
            'network_ids' => [
                'vatsim_cid' => preg_match('/^\\d{1,10}$/', trim((string) ($user->vatsim_id ?? '')))
                    ? trim((string) $user->vatsim_id) : null,
                'ivao_vid' => preg_match('/^\\d{1,12}$/', trim((string) ($user->ivao_id ?? '')))
                    ? trim((string) $user->ivao_id) : null,
            ],
            'auth' => [
                'provider' => (string) ($auth['provider'] ?? 'api_key'),
                'sso' => (bool) ($auth['sso'] ?? false),
                'account_url' => $argosBase !== '' ? $argosBase.'/account' : null,
            ],
        ]]);
    }

    public function myAircraftVariants(Request $request)
    {
        $data = $request->validate([
            'simulator' => 'nullable|in:'.implode(',', self::SIMULATORS),
        ]);

        return response()->json(['data' => [
            'variants' => $this->aircraftVariants->accountLibrary($request->user(), $data['simulator'] ?? null),
        ]]);
    }

    public function saveMyAircraftVariants(Request $request)
    {
        $data = $request->validate([
            'variant_ids' => 'present|array',
            'variant_ids.*' => 'string|max:80',
            'preferred_variant_id' => 'nullable|string|max:80',
        ]);

        return response()->json(['data' => [
            'variants' => $this->aircraftVariants->replaceAccountLibrary(
                $request->user(),
                $data['variant_ids'],
                $data['preferred_variant_id'] ?? null
            ),
        ]]);
    }


    public function show(string $bidId, Request $request)
    {
        $bid = $this->bid($bidId, $request);
        $simulator = $request->validate(['simulator' => 'nullable|in:'.implode(',', self::SIMULATORS)])['simulator'] ?? 'msfs2020';
        return response()->json(['data' => $this->operationDto($bid, $simulator)]);
    }

    public function destroy(string $bidId, Request $request)
    {
        $bid = $this->bid($bidId, $request);
        $ident = $bid->flight?->ident ?? $bid->flight_id;
        abort_if($this->operationPirep($bid), 409, 'Cette opération possède déjà un PIREP et ne peut plus être supprimée.');
        // A reservation is only an intention to fly. PIREPs are separate
        // operational records and are never removed by cancelling a bid.
        $bid->delete();

        return response()->json(['data' => [
            'cancelled' => true,
            'operation_id' => $this->operationIdentity->id($bid),
            'bid_id' => $bid->id,
            'flight_ident' => $ident,
        ]]);
    }

    public function aircraft(string $bidId, Request $request)
    {
        $bid = $this->bid($bidId, $request);
        $flight = $bid->flight;
        $allowed = array_values(array_unique(array_merge(
            $this->userSvc->getAllowableSubfleets($request->user())->pluck('id')->all(),
            app(\Modules\Promethee\Services\ShopEntitlementService::class)->subfleetIds($request->user())
        )));
        $flightAllowed = $flight->subfleets->pluck('id')->all();

        $operationId = $this->operationIdentity->id($bid);
        $ferryService = app(\Modules\Promethee\Services\AirframeEmergencyFerryService::class);
        $privateFerry = $ferryService->privateFlightState((string) $flight->id);
        $operationPirep = $this->operationPirep($bid);
        $lockedAircraftId = $this->lockedOperationAircraftId($bid, $operationPirep);

        $candidates = Aircraft::query()
            ->with(['subfleet:id,name,type,airline_id'])
            ->withCount(['bid', 'simbriefs' => fn ($query) => $query->whereNull('pirep_id')])
            ->orderBy('icao')->orderBy('registration')->get();

        $available = [];
        $unavailable = [];

        foreach ($candidates as $plane) {
            $reasons = [];
            $checks = [];
            $lockedToOperation = $lockedAircraftId !== null
                && (string) $plane->id === $lockedAircraftId;

            $pilotAllowed = in_array($plane->subfleet_id, $allowed, true);
            $checks[] = $this->check('pilot_qualification', $pilotAllowed, 'Qualification pilote');
            if (!$pilotAllowed) $reasons[] = $this->reason('RANK_NOT_ALLOWED', 'Votre qualification ne permet pas cette sous-flotte.');

            $companyAllowed = (int) ($plane->subfleet?->airline_id ?? 0) === (int) $flight->airline_id;
            $checks[] = $this->check('company_fleet', $companyAllowed, 'Flotte de la compagnie');
            if (!$companyAllowed) {
                $reasons[] = $this->reason(
                    'WRONG_AIRLINE_FLEET',
                    'Cet appareil appartient à une autre compagnie et ne peut pas être affecté à ce vol.'
                );
            }

            $lineAllowed = !$flightAllowed || in_array($plane->subfleet_id, $flightAllowed, true);
            $checks[] = $this->check('flight_subfleet', $lineAllowed, 'Compatible avec la ligne');
            if (!$lineAllowed) $reasons[] = $this->reason('FLIGHT_SUBFLEET_NOT_ALLOWED', 'Cette sous-flotte n’est pas autorisée sur ce vol.');

            $technicalFlightAssigned = $privateFerry
                && (int) $privateFerry->aircraft_id === (int) $plane->id
                && ($lockedToOperation || $ferryService->isAuthorized((int) $plane->id, (string) $flight->id));
            if ($privateFerry && !$technicalFlightAssigned) {
                $reasons[] = $this->reason('TECHNICAL_FERRY_RESTRICTED', 'Vol technique réservé à l’appareil autorisé.');
            }
            $active = $plane->status === AircraftStatus::ACTIVE || $technicalFlightAssigned;
            $checks[] = $this->check('active', $active, 'Appareil actif ou convoyage technique autorisé');
            if (!$active) $reasons[] = $this->reason('INACTIVE', 'Cet appareil est hors service ou inactif.');

            // Once a PIREP exists for this operation, the assigned airframe is
            // immutable. Keep that exact aircraft visible to Hermès Recovery
            // even when phpVMS reports it IN_USE/IN_AIR or no longer at the
            // scheduled departure. These are pre-departure availability checks,
            // not valid reasons to detach an aircraft from a flight in progress.
            $parked = $lockedToOperation || $plane->state === AircraftState::PARKED;
            $checks[] = $this->check(
                'parked',
                $parked,
                $lockedToOperation ? 'Appareil verrouillé sur l’opération active' : 'Appareil au parking'
            );
            if (!$parked) $reasons[] = $this->reason('NOT_PARKED', 'Cet appareil n’est pas actuellement au parking.');

            if (setting('pireps.only_aircraft_at_dpt_airport')) {
                $atDeparture = $lockedToOperation
                    || strtoupper((string) $plane->airport_id) === strtoupper((string) $flight->dpt_airport_id);
                $checks[] = $this->check(
                    'departure_airport',
                    $atDeparture,
                    $lockedToOperation ? 'Position conservée par l’opération active' : 'Position '.$flight->dpt_airport_id
                );
                if (!$atDeparture) $reasons[] = $this->reason('WRONG_AIRPORT', 'Appareil actuellement à '.($plane->airport_id ?: 'une position inconnue').'.');
            }

            if (setting('bids.block_aircraft')) {
                $free = (int) $plane->bid_count === 0 || (string) $bid->aircraft_id === (string) $plane->id;
                $checks[] = $this->check('no_other_bid', $free, 'Aucune autre réservation active');
                if (!$free) $reasons[] = $this->reason('ALREADY_BID', 'Cet appareil est déjà réservé sur une autre opération.');
            }

            if (setting('simbrief.block_aircraft')) {
                $ownOfp = $this->operationOfp($bid);
                $freeOfp = (int) $plane->simbriefs_count === 0 || (string) $ownOfp?->aircraft_id === (string) $plane->id;
                $checks[] = $this->check('no_active_ofp', $freeOfp, 'Aucun OFP actif concurrent');
                if (!$freeOfp) $reasons[] = $this->reason('ACTIVE_OFP', 'Un OFP actif utilise déjà cet appareil.');
            }

            $resolvedAircraft = $this->aircraftConfigurations->resolveAircraft($plane);
            $profile = count($reasons) === 0
                ? $this->demandProfile->profile($plane, $flight, $operationId)
                : null;

            $dto = [
                'id' => $plane->id,
                'registration' => $plane->registration,
                'name' => $plane->name,
                'icao' => $plane->icao,
                'subfleet' => $plane->subfleet?->name,
                'type_key' => $this->demandProfile->typeKey($plane),
                'type_label' => $this->demandProfile->typeLabel($plane),
                'airport' => $plane->airport_id,
                'locked_to_operation' => $lockedToOperation,
                'eligible' => count($reasons) === 0,
                'checks' => $checks,
                'reasons' => $reasons,
                'capacity' => $profile['capacity'] ?? null,
                'database_capacity' => $profile['database_capacity'] ?? null,
                'capacity_source' => $profile['capacity_source'] ?? null,
                'cabin_profile' => $profile['cabin_profile'] ?? null,
                'passengers' => $profile['passengers'] ?? null,
                'load_factor_percent' => $profile['load_factor_percent'] ?? null,
                'pricing_band' => $profile['band'] ?? null,
                'fare_percent' => $profile['fare_percent'] ?? null,
                'load_range' => $profile['load_range'] ?? null,
                'historical_variant' => $resolvedAircraft['variant'] ?? null,
                'configuration' => $resolvedAircraft['configuration'] ?? null,
                'simbrief_profile' => $resolvedAircraft['simbrief'] ?? null,
            ];

            if (count($reasons) === 0) {
                $available[] = $dto;
            } else {
                $unavailable[] = $dto;
            }
        }

        $types = collect($available)
            ->groupBy('type_key')
            ->map(function ($planes, $typeKey) {
                $primary = $planes->sortBy('registration')->first();

                return [
                    'type_key' => $typeKey,
                    'type_label' => $primary['type_label'],
                    'available_count' => $planes->count(),
                    'suggested_aircraft_id' => $primary['id'],
                    'capacity' => $primary['capacity'],
                    'database_capacity' => $primary['database_capacity'] ?? null,
                    'capacity_source' => $primary['capacity_source'] ?? null,
                    'cabin_profile' => $primary['cabin_profile'] ?? null,
                    'passengers' => $primary['passengers'],
                    'load_factor_percent' => $primary['load_factor_percent'],
                    'pricing_band' => $primary['pricing_band'],
                    'fare_percent' => $primary['fare_percent'],
                    'load_range' => $primary['load_range'],
                ];
            })
            ->sortBy('type_label')
            ->values();

        return response()->json(['data' => [
            'operation_id' => $operationId,
            'bid_id' => $bid->id,
            'types' => $types,
            'available' => $available,
            'unavailable' => $unavailable,
            'reason_codes' => [
                'RANK_NOT_ALLOWED', 'WRONG_AIRLINE_FLEET', 'FLIGHT_SUBFLEET_NOT_ALLOWED', 'WRONG_AIRPORT',
                'NOT_PARKED', 'INACTIVE', 'ALREADY_BID', 'ACTIVE_OFP',
            ],
        ]]);
    }

    public function aircraftVariants(string $bidId, Request $request)
    {
        $bid = $this->bid($bidId, $request);
        $data = $request->validate([
            'simulator' => 'nullable|in:'.implode(',', self::SIMULATORS),
        ]);
        $simulator = $data['simulator'] ?? 'msfs2020';

        return response()->json(['data' => array_merge(
            [
                'operation_id' => $this->operationIdentity->id($bid),
                'bid_id' => $bid->id,
                'simulator' => $simulator,
            ],
            $this->aircraftVariants->optionsForBid($bid, $request->user(), $simulator)
        )]);
    }

    public function selectAircraftVariant(string $bidId, Request $request)
    {
        $bid = $this->bid($bidId, $request);
        abort_if($this->operationPirep($bid), 409, 'La variante ne peut plus être modifiée après le pré-dépôt du PIREP.');

        $data = $request->validate([
            'variant_id' => 'required|string|max:80',
            'simulator' => 'required|in:'.implode(',', self::SIMULATORS),
        ]);

        $existingOfp = $this->operationOfp($bid);
        abort_if($existingOfp, 409, 'Un OFP existe déjà pour cette opération. Supprimez-le avant de changer de variante.');

        $result = $this->aircraftVariants->selectForBid(
            $bid,
            $request->user(),
            $data['variant_id'],
            $data['simulator']
        );

        return response()->json(['data' => array_merge([
            'operation_id' => $this->operationIdentity->id($bid),
            'bid_id' => $bid->id,
            'simulator' => $data['simulator'],
        ], $result)]);
    }

    public function selectAircraft(string $bidId, Request $request)
    {
        $bid = $this->bid($bidId, $request);
        abort_if($this->operationPirep($bid), 409, 'L’appareil ne peut plus être modifié après le pré-dépôt du PIREP.');

        $data = $request->validate([
            'aircraft_id' => 'nullable|integer|required_without:aircraft_type',
            'aircraft_type' => 'nullable|string|max:32|required_without:aircraft_id',
            'replace_ofp' => 'sometimes|boolean',
        ]);

        DB::transaction(function () use ($bid, $bidId, $request, $data) {
            $bid = Bid::query()->lockForUpdate()->findOrFail($bid->id);
            abort_if($this->operationPirep($bid), 409, 'Un PIREP existe déjà.');
            $eligibility = $this->aircraft($bidId, $request)->getData(true)['data'] ?? [];
            $available = collect($eligibility['available'] ?? []);
            $selected = !empty($data['aircraft_id'])
                ? $available->first(fn ($aircraft) => (string) ($aircraft['id'] ?? '') === (string) $data['aircraft_id'])
                : $available
                    ->where('type_key', strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) $data['aircraft_type'])))
                    ->sortBy('registration')
                    ->first();
            abort_if(!$selected, 409, 'Ce type d’appareil n’est pas autorisé ou aucun exemplaire n’est disponible pour cette opération.');

            $data['aircraft_id'] = (int) $selected['id'];
            Aircraft::query()->lockForUpdate()->findOrFail($data['aircraft_id']);
            if (setting('bids.block_aircraft')) {
                abort_if(Bid::query()->where('aircraft_id', $data['aircraft_id'])
                    ->where('id', '!=', $bid->id)->lockForUpdate()->first(), 409, 'Cet appareil est déjà réservé.');
            }

            // Changing aircraft invalidates any active OFP linked to the previous
            // aircraft. Do not silently switch once planning has started.
            $existingOfp = $this->operationOfp($bid);
            if ($existingOfp && (string) $bid->aircraft_id !== (string) $data['aircraft_id']) {
                abort_unless(!empty($data['replace_ofp']), 409, 'Un OFP existe déjà pour cette opération. Confirmez son remplacement avant de changer d’appareil.');
                // Only discard the unfiled OFP for this reservation, never an attached PIREP.
                SimBrief::query()->where('user_id', $bid->user_id)
                    ->where('flight_id', $bid->flight_id)->where('aircraft_id', $bid->aircraft_id)
                    ->whereNull('pirep_id')
                    ->when($bid->created_at, fn ($query) => $query->where('updated_at', '>=', $bid->created_at))
                    ->delete();
            }

            $aircraftChanged = (string) $bid->aircraft_id !== (string) $data['aircraft_id'];
            $bid->aircraft_id = (int) $data['aircraft_id'];
            $bid->save();
            if ($aircraftChanged) {
                DB::table('promethee_operation_aircraft_variants')->where('bid_id', $bid->id)->delete();
            }

        }, 3);

        $bid = $this->bid($bidId, $request);
        $ofp = $this->operationOfp($bid);
        $pirep = $this->operationPirep($bid);
        $checks = $this->readinessChecks($bid, $ofp, $pirep);
        $serverReady = collect($checks)->every(fn ($check) => $check['ready']);

        return response()->json(['data' => [
            'operation_id' => $this->operationIdentity->id($bid),
            'bid_id' => $bid->id,
            'aircraft' => $this->operationDto($bid)['aircraft'],
            'status' => $this->dispatchStatus($bid, $pirep, $serverReady),
            'server_checks' => collect($checks)->mapWithKeys(fn ($check) => [strtolower($check['code']) => $check['ready']]),
            'checks' => $checks,
        ]]);
    }

    public function briefing(string $bidId, Request $request)
    {
        $bid = $this->bid($bidId, $request);
        $flight = $bid->flight;
        $ofp = $this->operationOfp($bid);

        // phpVMS may contain several timetable rows for the same city pair
        // with different company routes. Expose them as non-destructive
        // suggestions: Hermès can still keep AUTO (empty route) and let
        // SimBrief calculate its own route.
        $routeOptions = Flight::query()
            ->where('active', true)
            ->where('dpt_airport_id', $flight->dpt_airport_id)
            ->where('arr_airport_id', $flight->arr_airport_id)
            ->whereNotNull('route')
            ->where('route', '!=', '')
            ->orderBy('flight_number')
            ->get(['id','route','route_code','flight_number'])
            ->unique(fn ($candidate) => strtoupper(trim((string) $candidate->route)))
            ->take(12)
            ->map(fn ($candidate) => [
                'route' => trim((string) $candidate->route),
                'route_code' => $candidate->route_code,
                'flight_number' => $candidate->flight_number,
                'source' => (string) $candidate->id === (string) $flight->id ? 'scheduled_flight' : 'company_schedule',
            ])
            ->values();

        return response()->json(['data' => [
            'operation' => $this->operationDto($bid),
            'route' => $flight->route,
            'route_options' => $routeOptions,
            'route_auto_available' => true,
            'level' => $flight->level,
            'alternate' => $flight->alt_airport_id,
            'ofp' => $this->ofpDto($ofp),
            'provenance' => [
                'schedule' => 'phpvms',
                'route_options' => 'phpvms_company_schedule',
                'dispatch' => 'promethee',
                'ofp' => $ofp ? 'simbrief' : null,
            ],
        ]]);
    }

    public function operationDispatch(string $bidId, Request $request)
    {
        $bid = $this->bid($bidId, $request);
        $ofp = $this->operationOfp($bid);
        $pirep = $this->operationPirep($bid);
        $legacyGhost = $pirep && $this->isLegacyHermesGhostPirep($pirep);
        $visiblePirep = $legacyGhost ? null : $pirep;
        $checks = $this->readinessChecks($bid, $ofp, $visiblePirep);
        $serverReady = collect($checks)->every(fn ($check) => $check['ready']);
        $status = $this->dispatchStatus($bid, $visiblePirep, $serverReady);
        $workflowState = $this->workflowState($bid, $visiblePirep, $serverReady, $checks);
        return response()->json(['data' => [
            'contract_version' => '1.0',
            'workflow_contract_version' => '2.0',
            'workflow_state' => $workflowState,
            'operation_id' => $this->operationIdentity->id($bid),
            'operation' => $this->operationDto($bid),
            'ofp' => $this->ofpDto($ofp),
            'status' => $status,
            'ready' => $status === 'READY',
            'can_start' => $status === 'READY',
            'server_checks' => collect($checks)->mapWithKeys(fn ($check) => [strtolower($check['code']) => $check['ready']]),
            'checks' => $checks,
            'actions' => collect($checks)->where('ready', false)->pluck('action')->filter()->values(),
            'pirep' => $this->pirepDto($visiblePirep),
            'legacy_pirep_repair_required' => $legacyGhost,
            'client_checks_required' => $status === 'READY'
                ? ['SIMULATOR_CONNECTED', 'AIRCRAFT_MATCH', 'DEPARTURE_MATCH']
                : [],
            'terminal' => in_array($status, ['COMPLETED', 'CANCELLED'], true),
        ]]);
    }

    public function operationWeather(string $bidId, Request $request)
    {
        $bid = $this->bid($bidId, $request);
        $pirep = $this->operationPirep($bid);
        $legacyGhost = $pirep && $this->isLegacyHermesGhostPirep($pirep);
        $visiblePirep = $legacyGhost ? null : $pirep;

        return response()->json(['data' => $bid->flight
            ? $this->weather->forFlight($bid->flight, $visiblePirep?->alt_airport_id)
            : [
                'contract_version' => OperationalWeatherService::CONTRACT_VERSION,
                'status' => 'DEGRADED',
                'stations' => [],
                'sigmets' => [],
                'summary' => [],
            ],
        ]);
    }

    public function readiness(string $bidId, Request $request)
    {
        $bid = $this->bid($bidId, $request);
        $ofp = $this->operationOfp($bid);
        $pirep = $this->operationPirep($bid);
        $legacyGhost = $pirep && $this->isLegacyHermesGhostPirep($pirep);
        $visiblePirep = $legacyGhost ? null : $pirep;
        $checks = $this->readinessChecks($bid, $ofp, $visiblePirep);
        $serverReady = collect($checks)->every(fn ($check) => $check['ready']);
        $status = $this->dispatchStatus($bid, $visiblePirep, $serverReady);

        return response()->json(['data' => [
            'operation_id' => $this->operationIdentity->id($bid),
            'bid_id' => $bid->id,
            'workflow_contract_version' => '2.0',
            'workflow_state' => $this->workflowState($bid, $visiblePirep, $serverReady, $checks),
            'ready' => $serverReady,
            'status' => $status,
            'checks' => $checks,
            'server_checks_complete' => true,
            'pirep' => $this->pirepDto($visiblePirep),
            'legacy_pirep_repair_required' => $legacyGhost,
            'client_checks_required' => ['SIMULATOR_CONNECTED', 'AIRCRAFT_MATCH', 'DEPARTURE_MATCH'],
        ]]);
    }

    public function debrief(string $reference, Request $request)
    {
        $pirep = $this->operationIdentity->resolvePirep($reference, (int) $request->user()->id);
        abort_if(!$pirep, 404, 'Aucun PIREP Hermès trouvé pour cette opération.');

        $samples = DB::table('promethee_telemetry')
            ->where('pirep_id', $pirep->id)
            ->orderBy('recorded_at')
            ->get()
            ->map(function ($sample) {
                $payload = json_decode($sample->payload, true) ?: [];
                $payload['recorded_at'] = (string) $sample->recorded_at;
                return $payload;
            })->all();

        $debrief = $this->safetyAnalyzer->debrief($pirep->landing_rate, $samples);
        $legacyScore = $this->legacyScoring->forPirep($pirep);
        $first = $samples[0] ?? null;
        $last = $samples ? $samples[array_key_last($samples)] : null;
        $blockMinutes = ($pirep->block_off_time && $pirep->block_on_time)
            ? $pirep->block_off_time->diffInMinutes($pirep->block_on_time)
            : null;

        return response()->json(['data' => [
            'contract_version' => '1.0',
            'operation_id' => str_starts_with($reference, 'op_') ? $reference : 'op_'.$reference,
            'pirep' => $this->pirepDto($pirep),
            'summary' => [
                'flight' => $pirep->ident,
                'departure' => $pirep->dpt_airport_id,
                'arrival' => $pirep->arr_airport_id,
                'aircraft_id' => $pirep->aircraft_id,
                'block_off_at' => optional($pirep->block_off_time)?->toIso8601String(),
                'block_on_at' => optional($pirep->block_on_time)?->toIso8601String(),
                'block_minutes' => $blockMinutes,
                'flight_minutes' => $pirep->flight_time,
                'fuel_used' => $this->scalarValue($pirep->fuel_used),
                'landing_rate_fpm' => $pirep->landing_rate,
                'telemetry_first_at' => $first['recorded_at'] ?? null,
                'telemetry_last_at' => $last['recorded_at'] ?? null,
                'telemetry_samples' => count($samples),
            ],
            'debrief' => $debrief,
            'score' => $legacyScore,
            'provenance' => [
                'flight_record' => 'phpvms_pirep',
                'telemetry' => 'hermes',
                'analysis' => 'promethee_safety_analyzer_v'.SafetyAnalyzer::VERSION,
                'scoring' => 'vmsacars_rules_v'.LegacyPirepScoringService::VERSION,
            ],
        ]]);
    }

    public function fleetState(string $reference, Request $request)
    {
        $pirep = $this->operationIdentity->resolvePirep($reference, (int) $request->user()->id);
        abort_if(!$pirep, 404, 'Aucun PIREP Hermès trouvé pour cette opération.');
        $pirep->loadMissing('aircraft');

        return response()->json(['data' => [
            'operation_id' => str_starts_with($reference, 'op_') ? $reference : 'op_'.$reference,
            'pirep_id' => $pirep->id,
            'aircraft' => $this->aircraftState->snapshot($pirep),
        ]]);
    }

    public function reconcileFleet(string $reference, Request $request)
    {
        $pirep = $this->operationIdentity->resolvePirep($reference, (int) $request->user()->id);
        abort_if(!$pirep, 404, 'Aucun PIREP Hermès trouvé pour cette opération.');
        $pirep->loadMissing('aircraft');

        return response()->json(['data' => [
            'operation_id' => str_starts_with($reference, 'op_') ? $reference : 'op_'.$reference,
            'pirep_id' => $pirep->id,
            'reconciliation' => $this->aircraftState->reconcile($pirep),
        ]]);
    }

    public function pirep(string $reference, Request $request)
    {
        $bid = $this->bid($reference, $request);
        $pirep = $this->operationPirep($bid);
        $legacyGhost = $pirep && $this->isLegacyHermesGhostPirep($pirep);
        $visiblePirep = $legacyGhost ? null : $pirep;

        return response()->json(['data' => [
            'operation_id' => $this->operationIdentity->id($bid),
            'pirep' => $this->pirepDto($visiblePirep),
            'pirep_id' => $visiblePirep?->id,
            'legacy_pirep_repair_required' => $legacyGhost,
        ]]);
    }

    public function recoveryPirep(string $pirepId, Request $request)
    {
        $pirep = Pirep::query()->where('user_id', $request->user()->id)->findOrFail($pirepId);
        $filed = $this->pirepLifecycle->isFiled($pirep);
        $cancelled = $this->pirepLifecycle->isCancelled($pirep);
        $canResume = !$filed && !$cancelled && $pirep->submitted_at === null
            && in_array((int) $pirep->state, [PirepState::IN_PROGRESS, PirepState::PAUSED], true)
            && !$this->pirepLifecycle->isAwaitingFiling($pirep)
            && $pirep->status !== PirepStatus::ARRIVED;

        return response()->json(['data' => [
            'pirep_id' => (string) $pirep->id,
            'filed' => $filed,
            'can_resume' => $canResume,
        ]]);
    }

    public function deletePirep(string $pirepId, Request $request)
    {
        $pirep = Pirep::with(['user', 'aircraft', 'flight'])->findOrFail($pirepId);
        $snapshot = $this->pirepDeletion->deleteOwn($pirep, $request->user(), 'hermes-api');

        return response()->json(['data' => [
            'deleted' => true,
            'pirep_id' => $snapshot['id'],
            'operation_id' => $snapshot['operation_id'],
        ]]);
    }

    public function prefilePirep(string $reference, Request $request)
    {
        // Serialize all prefile attempts for one bid. Without a row lock, two
        // concurrent retries can both observe no PIREP and create duplicates.
        $bid = $this->bid($reference, $request);
        return DB::transaction(function () use ($bid, $request) {
        $bid = Bid::query()->whereKey($bid->id)->lockForUpdate()->firstOrFail();
        $existing = $this->operationPirep($bid);
        if ($existing) {
            if ($this->pirepLifecycle->isActiveDraft($existing)) {
                logger()->info('hermes_operation_transition', $this->transitionLogContext($bid, $existing, 'PREFILE_IDEMPOTENT'));

                return response()->json(['data' => [
                    'operation_id' => $this->operationIdentity->id($bid),
                    'pirep' => $this->pirepDto($existing),
                    'pirep_id' => $existing->id,
                    'already_prefiled' => true,
                ]]);
            }

            if ($this->pirepLifecycle->isLegacyGhost($existing)) {
                logger()->warning('hermes_legacy_pirep_requires_manual_repair', $this->transitionLogContext($bid, $existing, 'PREFILE_BLOCKED'));
                abort(
                    409,
                    'Une ancienne donnée Hermès incohérente est liée à cette opération. Prométhée ne la modifie pas automatiquement. Faites diagnostiquer/réparer cette operation_id côté administration.'
                );
            }

            abort(409, 'Cette opération possède déjà un PIREP déposé. Un rapport réellement terminé ne peut jamais être rouvert : créez une nouvelle réservation.');
        }

        abort_if(!$bid->aircraft_id, 409, 'Sélectionnez un appareil avant de préparer le PIREP.');
        $ofp = $this->operationOfp($bid);
        if ($request->filled('level')) {
            $rawLevel = strtoupper(trim((string) $request->input('level')));
            $rawLevel = preg_replace('/^FL\\s*/', '', $rawLevel);
            if (is_numeric($rawLevel)) {
                $numericLevel = (float) $rawLevel;
                $request->merge([
                    'level' => (int) round($numericLevel > 600 ? $numericLevel / 100 : $numericLevel),
                ]);
            }
        }

        $plan = $request->validate([
            'route' => 'nullable|string|max:4000',
            'level' => 'nullable|integer|min:10|max:600',
            'block_fuel' => 'nullable|numeric|min:0',
            'passengers' => 'nullable|integer|min:0|max:1000',
            'simbrief_source' => 'nullable|string|in:simbrief_account,simbrief_api,simbrief',
        ]);
        // A client-provided label is never proof of a SimBrief OFP.
        // The OFP must already be resolved for this authenticated operation;
        // otherwise a forged simbrief_source could prefile a ready-looking PIREP.
        abort_if(!$ofp || blank($ofp->ofp_xml), 409, 'Préparez ou importez un véritable OFP SimBrief lié à cette opération avant le PIREP.');

        $flight = $bid->flight;
        $operationId = $this->operationIdentity->id($bid);
        $attrs = [
            'flight_id' => $flight->id,
            'simbrief_id' => $ofp?->id,
            'airline_id' => $flight->airline_id,
            'aircraft_id' => $bid->aircraft_id,
            'flight_number' => $flight->flight_number,
            'route_code' => $flight->route_code,
            'route_leg' => $flight->route_leg,
            'dpt_airport_id' => $flight->dpt_airport_id,
            'arr_airport_id' => $flight->arr_airport_id,
            'alt_airport_id' => $flight->alt_airport_id,
            'level' => $plan['level'] ?? $flight->level,
            'route' => $plan['route'] ?? $flight->route,
            'block_fuel' => $plan['block_fuel'] ?? null,
            'source' => PirepSource::ACARS,
            'source_name' => 'Hermes ACARS ['.$operationId.']',
        ];

        // Persist the actual SimBrief/Hermès passenger load into phpVMS
        // PIREP fares. Previously the operation API discarded this value, which
        // left completed Hermès reports at 0 pax even though the OFP contained it.
        $passengers = array_key_exists('passengers', $plan)
            ? (int) $plan['passengers']
            : $this->simBriefPassengerCount($ofp);
        $ferryService = app(\Modules\Promethee\Services\AirframeEmergencyFerryService::class);
        $ferryState = $ferryService->privateFlightState((string) $flight->id);
        if ($ferryState) {
            abort_unless((int) $ferryState->aircraft_id === (int) $bid->aircraft_id
                && $ferryService->isAuthorized((int) $bid->aircraft_id, (string) $flight->id),
                409, 'Autorisation de convoyage indisponible ou appareil incorrect.');
            abort_if($passengers !== null && $passengers !== 0, 409,
                'Convoyage technique : aucun passager n’est autorisé.');
            $passengers = 0;
        }
        // Private positioning flights carry neither passengers nor commercial cargo.
        $pirepFares = $ferryState ? [] : $this->pirepFaresForPassengers($ofp, $passengers);

        $pirep = $this->pirepSvc->prefile($request->user(), $attrs, [], $pirepFares);

        // Freeze the exact technical identity used by this operation. The
        // aircraft_id already preserves the physical registration; this
        // snapshot also preserves variant/configuration/performance data if
        // the administration changes sb-airframe later.
        PirepAircraftProfile::query()->updateOrCreate(
            ['pirep_id' => $pirep->id],
            [
                'aircraft_id' => $bid->aircraft_id,
                'snapshot' => $this->aircraftConfigurations->resolveAircraft($bid->aircraft),
            ]
        );

        // vmsACARS semantics: prefile creates the active working PIREP only.
        // It remains IN_PROGRESS/INITIATED until Hermès has actually flown and
        // the pilot files it at the end of the ACARS session. Never mutate a
        // terminal duplicate here: historical repair is an explicit CLI action.
        abort_if(
            !$this->pirepLifecycle->isActiveDraft($pirep),
            409,
            'Prométhée n’a pas pu ouvrir un brouillon PIREP actif pour cette opération. Aucun rapport terminé n’a été modifié.'
        );

        abort_if(
            (string) $pirep->source_name !== $attrs['source_name'],
            409,
            'Le brouillon PIREP retourné ne correspond pas à l’opération Hermès sélectionnée.'
        );

        logger()->info('hermes_operation_transition', $this->transitionLogContext($bid, $pirep, 'PREFILE'));

        return response()->json(['data' => [
            'operation_id' => $operationId,
            'pirep' => $this->pirepDto($pirep),
            'pirep_id' => $pirep->id,
            'simbrief_id' => $ofp?->id,
            'passengers' => $passengers,
            'correlation' => [
                'operation' => $operationId,
                'bid' => $bid->id,
                'flight' => $flight->id,
                'aircraft' => $bid->aircraft_id,
                'simbrief' => $ofp?->id,
                'pirep' => $pirep->id,
            ],
        ]], 201);
        }, 3);
    }

    private function simBriefPassengerCount(?SimBrief $ofp): ?int
    {
        if (!$ofp?->xml) return null;

        foreach ([
            (string) ($ofp->xml->weights->pax_count ?? ''),
            (string) ($ofp->xml->general->passengers ?? ''),
        ] as $candidate) {
            if ($candidate !== '' && is_numeric($candidate)) {
                return max(0, (int) round((float) $candidate));
            }
        }

        return null;
    }

    /**
     * Translate the single OFP passenger total back into phpVMS fare rows.
     * SimBrief stores the effective cabin definitions in fare_data; spread the
     * real passenger total proportionally across those passenger cabins.
     *
     * @return PirepFare[]
     */
    private function pirepFaresForPassengers(?SimBrief $ofp, ?int $passengers): array
    {
        if (!$ofp || $passengers === null || empty($ofp->fare_data)) return [];

        $decoded = json_decode((string) $ofp->fare_data, true);
        if (!is_array($decoded)) return [];

        $fares = collect($decoded)
            ->filter(function ($fare) {
                if (!is_array($fare)) return false;
                $fareId = $fare['fare_id'] ?? $fare['id'] ?? null;
                return filled($fareId) && (int) ($fare['type'] ?? -1) === FareType::PASSENGER;
            })
            ->values();

        if ($fares->isEmpty()) return [];

        $totalCapacity = (int) $fares->sum(fn (array $fare) => max(0, (int) ($fare['capacity'] ?? 0)));
        $target = max(0, $passengers);
        if ($totalCapacity > 0) $target = min($target, $totalCapacity);

        $remaining = $target;
        $lastIndex = $fares->count() - 1;
        $rows = [];

        foreach ($fares as $index => $fare) {
            $capacity = max(0, (int) ($fare['capacity'] ?? 0));
            if ($index === $lastIndex) {
                $count = $capacity > 0 ? min($remaining, $capacity) : $remaining;
            } elseif ($totalCapacity > 0) {
                $count = min($remaining, $capacity, (int) round($target * ($capacity / $totalCapacity)));
            } else {
                $count = $index === 0 ? $remaining : 0;
            }

            $remaining -= $count;
            $rows[] = new PirepFare([
                'fare_id' => $fare['fare_id'] ?? $fare['id'],
                'count' => max(0, $count),
            ]);
        }

        // Rounding may leave a few passengers undistributed. Add them to the
        // last cabin without ever exceeding its advertised capacity.
        if ($remaining > 0 && $rows !== []) {
            $lastFare = $fares[$lastIndex];
            $lastCapacity = max(0, (int) ($lastFare['capacity'] ?? 0));
            $lastRow = $rows[$lastIndex];
            $room = $lastCapacity > 0 ? max(0, $lastCapacity - (int) $lastRow->count) : $remaining;
            $lastRow->count = (int) $lastRow->count + min($remaining, $room);
        }

        return $rows;
    }

    private function bid(string $reference, Request $request): Bid
    {
        $bid = $this->operationIdentity->resolveBid($reference, (int) $request->user()->id);
        abort_if(!$bid, 404, 'Opération introuvable.');

        return Bid::with(['flight.airline', 'flight.subfleets', 'aircraft.subfleet'])
            ->where('user_id', $request->user()->id)
            ->findOrFail($bid->id);
    }

    /**
     * phpVMS stores SimBrief against a flight, not a bid. Restrict the lookup
     * to the selected aircraft and to OFPs generated after this reservation
     * was created so an older IT749 cannot leak into a newer IT749 operation.
     */
    private function operationOfp(Bid $bid): ?SimBrief
    {
        if (!$bid->aircraft_id) return null;

        // Once a PIREP is prefiled phpVMS moves the exact SimBrief row from
        // "active OFP" to that PIREP. Resolve that exact row first so Dispatch
        // never loses the OFP just because the flight moved to the next stage.
        $pirep = $this->operationPirep($bid);
        if ($pirep) {
            $attached = SimBrief::query()
                ->where('user_id', $bid->user_id)
                ->where('flight_id', $bid->flight_id)
                ->where('aircraft_id', $bid->aircraft_id)
                ->where('pirep_id', $pirep->id)
                ->latest('updated_at')
                ->first();
            if ($attached) return $attached;
        }

        return SimBrief::query()
            ->where('user_id', $bid->user_id)
            ->where('flight_id', $bid->flight_id)
            ->where('aircraft_id', $bid->aircraft_id)
            ->whereNull('pirep_id')
            ->when($bid->created_at, fn ($query) => $query->where('updated_at', '>=', $bid->created_at))
            ->latest('updated_at')
            ->first();
    }

    private function safeOperationDto(Bid $bid, string $simulator = 'msfs2020'): array
    {
        try {
            return $this->operationDto($bid, $simulator);
        } catch (\Throwable $exception) {
            report($exception);

            $flight = $bid->flight;
            $aircraft = $bid->aircraft;
            $operationId = $this->operationIdentity->id($bid);

            return [
                'id' => $operationId,
                'operation_id' => $operationId,
                'bid_id' => $bid->id,
                'status' => 'reserved',
                'pirep_id' => null,
                'created_at' => optional($bid->created_at)?->toIso8601String(),
                'flight' => [
                    'id' => $flight?->id,
                    'ident' => $flight?->ident,
                    'number' => $flight?->flight_number,
                    'flight_number' => $flight?->flight_number,
                    'departure' => $flight?->dpt_airport_id,
                    'arrival' => $flight?->arr_airport_id,
                    'alternate' => $flight?->alt_airport_id,
                    'route' => $flight?->route,
                    'level' => $flight?->level,
                ],
                'aircraft' => $aircraft ? [
                    'id' => $aircraft->id,
                    'registration' => $aircraft->registration,
                    'name' => $aircraft->name,
                    'icao' => $aircraft->icao,
                    'subfleet' => $aircraft->subfleet?->name,
                    'airport' => $aircraft->airport_id,
                ] : null,
                'simbrief' => [
                    'type' => $aircraft?->simbrief_type ?: $aircraft?->icao,
                    'addon' => null,
                    'ofp_id' => null,
                    'available' => false,
                    'company_api_available' => false,
                ],
                'operating_rules' => [
                    'passenger_weight_kg' => config('acars.passenger_weight_kg'),
                    'checked_baggage_kg' => config('acars.checked_baggage_kg'),
                    'load_factor_percent' => null,
                    'passengers' => null,
                    'capacity' => null,
                    'pricing_band' => null,
                    'fuel_policy' => 'trip + 5% + alternate + expected holding + 45 minutes reserve',
                ],
                'degraded' => true,
            ];
        }
    }

    private function operationDto(Bid $bid, string $simulator = 'msfs2020'): array
    {
        $flight = $bid->flight;
        $aircraft = $bid->aircraft;
        $subfleet = $aircraft?->subfleet ?? $flight?->subfleets->first();
        $name = (string) ($subfleet?->name ?? $aircraft?->name ?? '');
        $key = Str::of($name)->lower()->replace(['_', '-'], ' ')->squish()->toString();
        $fallback = config('acars.substitutions.'.$key.'.'.$simulator, []);
        $variantState = $aircraft
            ? $this->aircraftVariants->optionsForBid($bid, $bid->user, $simulator)
            : ['selected_variant_id' => null, 'variants' => []];
        $selectedVariant = collect($variantState['variants'] ?? [])->first(
            fn ($variant) => ($variant['id'] ?? null) === ($variantState['selected_variant_id'] ?? null)
        );
        $resolvedAircraft = $aircraft ? $this->aircraftConfigurations->resolveAircraft($aircraft) : null;
        $resolvedSimBrief = $resolvedAircraft['simbrief'] ?? [];
        $hasConfiguredTechnicalProfile = $resolvedAircraft
            && (($resolvedSimBrief['source'] ?? 'phpvms') !== 'phpvms');

        $simbriefCalculationType = $hasConfiguredTechnicalProfile
            ? ($resolvedSimBrief['value'] ?? null)
            : ($selectedVariant['simbrief_type']
                ?? $fallback['simbrief_type']
                ?? ($resolvedSimBrief['value'] ?? null)
                ?? ($aircraft?->simbrief_type ?: ($subfleet?->simbrief_type ?: $aircraft?->icao)));
        $simbriefStrategy = $hasConfiguredTechnicalProfile
            ? ($resolvedSimBrief['strategy'] ?? 'native')
            : ($selectedVariant['simbrief_strategy']
                ?? ($selectedVariant['simbrief_profile']['strategy'] ?? null)
                ?? ($resolvedSimBrief['strategy'] ?? null)
                ?? 'native');
        $simbriefDisplayType = strtoupper((string) (
            $resolvedSimBrief['actual_aircraft']
            ?? $aircraft?->icao
            ?? $subfleet?->type
            ?? $simbriefCalculationType
        ));
        $airline = Str::lower((string) ($flight?->airline?->name ?? ''));
        $loadFactor = str_contains($airline, 'charter') ? config('acars.load_factors.air_charter_international')
            : (str_contains($airline, 'cargo') ? config('acars.load_factors.inter_cargo_service') : config('acars.load_factors.air_inter'));
        $ofp = $this->operationOfp($bid);
        $pirep = $this->operationPirep($bid);
        $legacyGhost = $pirep && $this->isLegacyHermesGhostPirep($pirep);
        $visiblePirep = $legacyGhost ? null : $pirep;
        $ofpAvailable = $ofp !== null || ($pirep !== null && filled($pirep->route));
        $demand = $aircraft && $flight
            ? $this->demandProfile->profile($aircraft, $flight, $this->operationIdentity->id($bid))
            : null;
        $variantMaxPax = !$hasConfiguredTechnicalProfile
            ? ($selectedVariant['simbrief_profile']['maxpax'] ?? null)
            : null;
        if ($demand && is_numeric($variantMaxPax) && (int) $variantMaxPax > 0) {
            $demand['capacity'] = (int) $variantMaxPax;
            $demand['capacity_source'] = 'sb_airframe';
            $demand['passengers'] = min(
                (int) $variantMaxPax,
                max(0, (int) round((int) $variantMaxPax * (float) $demand['load_factor_percent'] / 100))
            );
        }

        // A maintenance ferry is not a commercial rotation. Show zero load
        // from the first Hermès screen, not only when filing the PIREP.
        $ferryState = $flight
            ? app(\Modules\Promethee\Services\AirframeEmergencyFerryService::class)
                ->privateFlightState((string) $flight->id)
            : null;
        $isFerry = $ferryState !== null
            && $aircraft !== null
            && (int) $ferryState->aircraft_id === (int) $aircraft->id
            && in_array($ferryState->ferry_status, ['authorized', 'arrived'], true);
        if ($isFerry && $demand) {
            $demand['passengers'] = 0;
            $demand['load_factor_percent'] = 0;
        }

        return [
            'id' => $this->operationIdentity->id($bid),
            'operation_id' => $this->operationIdentity->id($bid),
            'bid_id' => $bid->id,
            'status' => $this->operationListStatus($visiblePirep, $ofpAvailable),
            'pirep_id' => $visiblePirep?->id,
            'legacy_pirep_repair_required' => $legacyGhost,
            'created_at' => optional($bid->created_at)?->toIso8601String(),
            'flight' => [
                'id' => $flight?->id,
                'ident' => $flight?->ident,
                'number' => $flight?->flight_number,
                'flight_number' => $flight?->flight_number,
                'departure' => $flight?->dpt_airport_id,
                'arrival' => $flight?->arr_airport_id,
                'destination_point' => $flight && $flight->arr_airport_id
                    ? (function () use ($flight) {
                        $airport = Airport::query()->find($flight->arr_airport_id);
                        return $airport && is_numeric($airport->lat) && is_numeric($airport->lon)
                            ? ['lat' => (float) $airport->lat, 'lon' => (float) $airport->lon, 'elevation_ft' => is_numeric($airport->elevation) ? (float) $airport->elevation : null]
                            : null;
                    })()
                    : null,
                'alternate' => $flight?->alt_airport_id,
                'route' => $flight?->route,
                'level' => $flight?->level,
                'pricing_band' => $flight ? $this->demandProfile->bandForFlight($flight) : null,
            ],
            'aircraft' => $aircraft ? array_merge([
                'id' => $aircraft->id,
                'registration' => $aircraft->registration,
                'name' => $aircraft->name,
                'icao' => $aircraft->icao,
                'subfleet' => $aircraft->subfleet?->name,
                'type_key' => $this->demandProfile->typeKey($aircraft),
                'type_label' => $this->demandProfile->typeLabel($aircraft),
                'airport' => $aircraft->airport_id,
                'historical_variant' => $resolvedAircraft['variant'] ?? null,
                'configuration' => $resolvedAircraft['configuration'] ?? null,
                'resolved_profile' => $resolvedAircraft,
            ], $demand ?? []) : null,
            'simbrief' => [
                // Pilot-facing identity always remains the real aircraft.
                'type' => $simbriefDisplayType,
                'calculation_type' => $simbriefCalculationType,
                'strategy' => $simbriefStrategy,
                'profile' => $selectedVariant['simbrief_profile'] ?? null,
                'resolved_profile' => $resolvedSimBrief,
                'compatible' => filled($simbriefCalculationType),
                'addon' => $selectedVariant['label'] ?? ($fallback['addon'] ?? null),
                'variant' => $selectedVariant,
                'variants' => $variantState['variants'] ?? [],
                'selected_variant_id' => $variantState['selected_variant_id'] ?? null,
                'ofp_id' => $ofp?->id,
                'available' => $ofpAvailable,
                // Hermès only needs to know whether company generation can be
                // offered. The actual API key never leaves Prométhée.
                'company_api_available' => app(\Modules\Promethee\Services\SimBriefCompanyKeyService::class)->configured(),
            ],
            'operating_rules' => [
                'passenger_weight_kg' => config('acars.passenger_weight_kg'),
                'checked_baggage_kg' => config('acars.checked_baggage_kg'),
                'load_factor_percent' => $isFerry ? 0 : ($demand['load_factor_percent'] ?? $loadFactor),
                'passengers' => $isFerry ? 0 : ($demand['passengers'] ?? null),
                'technical_ferry' => $isFerry,
                'capacity' => $demand['capacity'] ?? null,
                'pricing_band' => $flight ? $this->demandProfile->bandForFlight($flight) : null,
                'fuel_policy' => 'trip + 5% + alternate + expected holding + 45 minutes reserve',
            ],
        ];
    }

    private function operationListStatus(?Pirep $pirep, bool $ofpAvailable): string
    {
        if ($pirep) {
            if ($this->pirepLifecycle->isCancelled($pirep)) {
                return 'cancelled';
            }

            if ($this->pirepLifecycle->isFiled($pirep)) {
                return 'completed';
            }

            // ARRIVED is explicitly non-terminal until phpVMS has a submitted
            // final report. Keep the reservation visible while filing is due.
            if ($this->pirepLifecycle->isAwaitingFiling($pirep)) {
                return 'arrived';
            }

            return 'prefiled';
        }

        return $ofpAvailable ? 'planned' : 'reserved';
    }

    private function lockedOperationAircraftId(Bid $bid, ?Pirep $pirep): ?string
    {
        if (!$pirep
            || $this->pirepLifecycle->isFiled($pirep)
            || $this->pirepLifecycle->isCancelled($pirep)
            || !$bid->aircraft_id
            || !$pirep->aircraft_id
            || (string) $bid->aircraft_id !== (string) $pirep->aircraft_id) {
            return null;
        }

        return (string) $bid->aircraft_id;
    }

    private function operationPirep(Bid $bid): ?Pirep
    {
        $operationId = $this->operationIdentity->id($bid);

        // The operation id is the immutable Hermès correlation key. Aircraft
        // selection is mutable during preparation, so it must never participate
        // in resolving the operation's PIREP. Otherwise an old zero-flight
        // PIREP can disappear when the pilot changes aircraft, then be picked
        // back up by phpVMS duplicate detection during the next prefile.
        return Pirep::query()
            ->where('user_id', $bid->user_id)
            ->where('flight_id', $bid->flight_id)
            ->where('source_name', 'Hermes ACARS ['.$operationId.']')
            ->latest('created_at')
            ->first();
    }

    private function readinessChecks(Bid $bid, ?SimBrief $ofp, ?Pirep $pirep = null): array
    {
        $aircraft = $bid->aircraft;
        $flight = $bid->flight;
        $lockedAircraftId = $this->lockedOperationAircraftId($bid, $pirep);
        $flightInProgress = $lockedAircraftId !== null
            && $pirep !== null
            && $this->pirepLifecycle->hasFlightEvidence($pirep);

        $ferryService = app(\Modules\Promethee\Services\AirframeEmergencyFerryService::class);
        $ferryState = $ferryService->privateFlightState((string) $flight?->id);
        $ferryAuthorized = $aircraft && $ferryState
            && (int) $ferryState->aircraft_id === (int) $aircraft->id
            && ($flightInProgress || $ferryService->isAuthorized((int) $aircraft->id, (string) $flight->id));
        $aircraftReady = $aircraft !== null
            && ($aircraft->status === AircraftStatus::ACTIVE || $ferryAuthorized)
            && ($pirep === null || !$pirep->aircraft_id || (string) $pirep->aircraft_id === (string) $aircraft->id)
            && ($flightInProgress || (
                $aircraft->state === AircraftState::PARKED
                && (!setting('pireps.only_aircraft_at_dpt_airport')
                    || strtoupper((string) $aircraft->airport_id) === strtoupper((string) $flight?->dpt_airport_id))
            ));
        $ofpReady = $ofp !== null && filled($ofp->ofp_xml);
        $pirepReady = $pirep !== null && $this->pirepLifecycle->isActiveDraft($pirep);

        return [
            ['code' => 'OPERATION', 'ready' => true, 'label' => 'Réservation valide', 'action' => null],
            ['code' => 'AIRCRAFT', 'ready' => $aircraftReady, 'label' => $aircraftReady ? 'Appareil autorisé et disponible' : 'Appareil non prêt', 'action' => $aircraftReady ? null : 'Sélectionnez un appareil actif, au parking et à l’aéroport de départ lorsque la règle de position est active.'],
            ['code' => 'OFP', 'ready' => $ofpReady, 'label' => $ofpReady ? 'OFP SimBrief lié à cette opération' : 'OFP à préparer', 'action' => $ofpReady ? null : 'Générez ou importez l’OFP SimBrief pour cette opération.'],
            ['code' => 'PIREP', 'ready' => $pirepReady, 'label' => $pirepReady ? 'PIREP pré-déposé et actif' : 'PIREP à préparer', 'action' => $pirepReady ? null : 'Pré-déposez le PIREP depuis Hermès.'],
        ];
    }

    private function dispatchStatus(Bid $bid, ?Pirep $pirep, bool $serverReady): string
    {
        if ($pirep) {
            if ($this->pirepLifecycle->isCancelled($pirep)) {
                return 'CANCELLED';
            }

            if ($this->pirepLifecycle->isFiled($pirep)) {
                return 'COMPLETED';
            }

            if ($this->pirepLifecycle->isAwaitingFiling($pirep)) {
                return 'AWAITING_FILING';
            }

            if ($this->pirepLifecycle->hasFlightEvidence($pirep)) {
                return 'IN_PROGRESS';
            }
        }

        return $serverReady ? 'READY' : 'PREPARATION_REQUIRED';
    }

    /**
     * Canonical pilot-facing workflow state.
     *
     * The legacy dispatch status remains available for backwards compatibility.
     * RECOVERY is intentionally a client-side override because only Hermès knows
     * whether a local interrupted recording exists on this workstation.
     */
    private function workflowState(Bid $bid, ?Pirep $pirep, bool $serverReady, array $checks): array
    {
        $legacyStatus = $this->dispatchStatus($bid, $pirep, $serverReady);
        $checkMap = collect($checks)->mapWithKeys(
            fn (array $check) => [strtoupper((string) $check['code']) => (bool) $check['ready']]
        );

        $state = match ($legacyStatus) {
            'READY', 'IN_PROGRESS', 'AWAITING_FILING', 'COMPLETED', 'CANCELLED' => $legacyStatus,
            default => !$checkMap->get('AIRCRAFT', false) ? 'RESERVED' : 'PLANNING',
        };

        [$actionCode, $actionLabel] = match ($state) {
            'RESERVED' => ['SELECT_AIRCRAFT', 'Affecter un appareil'],
            'PLANNING' => !$checkMap->get('OFP', false)
                ? ['PREPARE_OFP', 'Préparer le briefing']
                : (!$checkMap->get('PIREP', false)
                    ? ['FINALIZE_PREPARATION', 'Finaliser la préparation']
                    : ['CHECK_READINESS', 'Vérifier les contrôles avant départ']),
            'READY' => ['START_RECORDING', 'Commencer l’enregistrement'],
            'IN_PROGRESS' => ['TRACK_FLIGHT', 'Poursuivre le vol'],
            'AWAITING_FILING' => ['REVIEW_AND_FILE', 'Ouvrir le Flight Review'],
            'COMPLETED' => ['SELECT_NEW_OPERATION', 'Choisir une nouvelle opération'],
            'CANCELLED' => ['SELECT_NEW_OPERATION', 'Choisir une autre opération'],
            default => ['CHECK_OPERATION', 'Actualiser l’opération'],
        };

        $passedChecks = collect($checks)->where('ready', true)->count();
        $checkCount = max(1, count($checks));
        $preparationProgress = in_array($state, ['READY', 'IN_PROGRESS', 'AWAITING_FILING', 'COMPLETED'], true)
            ? 100
            : (int) round(($passedChecks / $checkCount) * 100);

        return [
            'state' => $state,
            'legacy_status' => $legacyStatus,
            'operation_id' => $this->operationIdentity->id($bid),
            'preparation_progress' => $preparationProgress,
            'next_action' => [
                'code' => $actionCode,
                'label' => $actionLabel,
            ],
            'terminal' => in_array($state, ['COMPLETED', 'CANCELLED'], true),
            'client_recovery_override' => true,
        ];
    }

    private function isLegacyHermesGhostPirep(Pirep $pirep): bool
    {
        return $this->pirepLifecycle->isLegacyGhost($pirep);
    }

    private function transitionLogContext(Bid $bid, ?Pirep $pirep, string $transition): array
    {
        return [
            'transition' => $transition,
            'operation_id' => $this->operationIdentity->id($bid),
            'bid_id' => $bid->id,
            'pirep_id' => $pirep?->id,
            'pirep_state' => $pirep ? (int) $pirep->state : null,
            'pirep_status' => $pirep?->status instanceof \BackedEnum ? $pirep->status->value : $pirep?->status,
            'dispatch_status' => $pirep ? $this->dispatchStatus($bid, $pirep, false) : null,
            'aircraft_id' => $bid->aircraft_id,
        ];
    }

    private function ofpDto(?SimBrief $ofp): array
    {
        if (!$ofp) {
            return [
                'id' => null,
                'available' => false,
                'aircraft_id' => null,
                'updated_at' => null,
                'route' => null,
                'initial_altitude' => null,
                'cost_index' => null,
                'block_fuel' => null,
                'estimated_time_enroute' => null,
                'route_points' => [],
            ];
        }

        $xml = $ofp->xml;

        return [
            'id' => $ofp->id,
            'available' => true,
            'aircraft_id' => $ofp->aircraft_id,
            'updated_at' => optional($ofp->updated_at)?->toIso8601String(),
            // Keep enough of the authoritative SimBrief OFP in Dispatch/Briefing
            // for Hermès to redraw the planned route after a desktop/simulator CTD.
            'route' => $xml ? trim((string) ($xml->general->route ?? '')) : null,
            'initial_altitude' => $xml?->getFlightLevel(),
            'cost_index' => $xml?->getCostIndex(),
            'block_fuel' => $xml && is_numeric((string) ($xml->fuel->plan_ramp ?? ''))
                ? (float) $xml->fuel->plan_ramp
                : null,
            'estimated_time_enroute' => $xml && is_numeric((string) ($xml->times->est_time_enroute ?? ''))
                ? (int) $xml->times->est_time_enroute
                : null,
            'route_points' => $xml ? $this->simBriefRoutePoints($xml) : [],
        ];
    }

    private function simBriefRoutePoints(\SimpleXMLElement $xml): array
    {
        $points = [];
        if (!isset($xml->navlog)) return $points;

        foreach ($xml->navlog->children()->fix as $fix) {
            $lat = (float) ($fix->pos_lat ?? 0);
            $lon = (float) ($fix->pos_long ?? 0);
            if (!is_finite($lat) || !is_finite($lon) || abs($lat) > 90 || abs($lon) > 180) continue;
            if ($lat === 0.0 && $lon === 0.0) continue;

            $points[] = [
                'ident' => trim((string) ($fix->ident ?? '')),
                'type' => trim((string) ($fix->type ?? '')),
                'lat' => round($lat, 6),
                'lon' => round($lon, 6),
                'altitude' => is_numeric((string) ($fix->altitude_feet ?? '')) ? (int) $fix->altitude_feet : null,
            ];
            if (count($points) >= 400) break;
        }

        return $points;
    }

    private function pirepDto(?Pirep $pirep): array
    {
        $technicalSnapshot = $pirep
            ? PirepAircraftProfile::query()->find($pirep->id)?->snapshot
            : null;

        return $pirep ? [
            'id' => $pirep->id,
            'available' => true,
            'state' => $pirep->state,
            'status' => $pirep->status,
            'aircraft_profile' => $technicalSnapshot,
            'created_at' => optional($pirep->created_at)?->toIso8601String(),
            'submitted_at' => optional($pirep->submitted_at)?->toIso8601String(),
        ] : [
            'id' => null,
            'available' => false,
            'state' => null,
            'status' => null,
            'aircraft_profile' => null,
            'created_at' => null,
            'submitted_at' => null,
        ];
    }

    private function scalarValue(mixed $value): mixed
    {
        if (is_scalar($value) || $value === null) return $value;
        if (is_object($value)) {
            foreach (['value', 'local', 'raw'] as $property) {
                if (isset($value->{$property}) && is_scalar($value->{$property})) return $value->{$property};
            }
            if (method_exists($value, '__toString')) return (string) $value;
        }
        return null;
    }

    private function reason(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }

    private function check(string $code, bool $passed, string $label): array
    {
        return ['code' => $code, 'passed' => $passed, 'label' => $label];
    }
}
