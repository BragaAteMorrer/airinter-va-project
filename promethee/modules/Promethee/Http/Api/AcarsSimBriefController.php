<?php

namespace Modules\Promethee\Http\Api;

use App\Contracts\Controller;
use App\Services\SimBriefService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Modules\Promethee\Services\SimBriefApiSessionService;
use Modules\Promethee\Services\SimBriefOperationResolver;

class AcarsSimBriefController extends Controller
{
    public function __construct(
        private readonly SimBriefService $simBriefSvc,
        private readonly SimBriefApiSessionService $apiSessions,
        private readonly SimBriefOperationResolver $resolver
    ) {}

    /**
     * Prepare a signed SimBrief API v1 request for the authenticated ACARS pilot.
     * The VA API key stays server-side; only the short-lived request signature is returned.
     */
    public function session(Request $request, string $flight_id): JsonResponse
    {
        $attrs = $this->validatePlanningRequest($request);
        $user = Auth::user();
        $resolved = $this->resolver->resolveFlightAircraft(
            $flight_id,
            $attrs['aircraft_id'],
            $user,
            $request->input('operation_id'),
            $attrs
        );
        $flight = $resolved['flight_model'];
        $aircraft = $resolved['aircraft_model'];

        $apiKey = app(\Modules\Promethee\Services\SimBriefCompanyKeyService::class)->get();
        abort_if(empty($apiKey), 503, 'La clé API SimBrief de la compagnie n’est pas configurée.');

        $timestamp = now()->timestamp;
        $operationId = $resolved['operation_id'];
        $staticId = $this->staticId($request, $user->ident, (string) $flight->id, (string) $aircraft->id);
        $parameters = $resolved['parameters'];

        // SimBrief API v1 computes the OFP identifier client-side before
        // generation. Mirror the official phpVMS implementation so Hermès does
        // not wait for a callback value SimBrief never sends.
        $ofpHash = strtoupper(substr(md5(
            $parameters['orig'].$parameters['dest'].$parameters['type']
        ), 0, 10));
        $expectedOfpId = $timestamp.'_'.$ofpHash;

        $apiSession = $this->apiSessions->create(
            (int) $user->id,
            $operationId,
            (string) $flight->id,
            (string) $aircraft->id,
            $staticId,
            $expectedOfpId
        );

        $outputPage = route('promethee.simbrief.callback', ['state' => $apiSession['state']]);
        $signatureInput = $parameters['orig'].$parameters['dest'].$parameters['type'].$timestamp.$outputPage;
        $parameters['static_id'] = $staticId;
        $parameters['outputpage'] = $outputPage;
        $parameters['timestamp'] = $timestamp;
        $parameters['apicode'] = md5($apiKey.$signatureInput);

        return response()->json([
            'operation_id' => $operationId,
            'worker_url' => 'https://www.simbrief.com/ofp/ofp.loader.api.php',
            'state' => $apiSession['state'],
            'expected_ofp_id' => $expectedOfpId,
            'expires_in' => 1800,
            'flight_id' => $flight->id,
            'aircraft_id' => $aircraft->id,
            'resolved' => $this->resolver->publicView($resolved),
            'parameters' => $parameters,
        ]);
    }


    /**
     * Account mode: return a SimBrief Dispatch Redirect URL with the operation
     * pre-filled. This does not require the VA API key and never handles the
     * pilot's Navigraph password.
     */
    public function redirect(Request $request, string $flight_id): JsonResponse
    {
        $attrs = $this->validatePlanningRequest($request);
        $user = Auth::user();
        $resolved = $this->resolver->resolveFlightAircraft(
            $flight_id,
            $attrs['aircraft_id'],
            $user,
            $request->input('operation_id'),
            $attrs
        );
        $flight = $resolved['flight_model'];
        $aircraft = $resolved['aircraft_model'];

        $staticId = $this->staticId($request, (string) $user->ident, (string) $flight->id, (string) $aircraft->id);
        $parameters = $resolved['parameters'];
        $parameters['static_id'] = $staticId;

        return response()->json([
            'operation_id' => $resolved['operation_id'],
            'url' => 'https://dispatch.simbrief.com/options/custom?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986),
            'edit_url' => 'https://www.simbrief.com/system/dispatch.php?editflight=last&static_id='.rawurlencode($staticId),
            'static_id' => $staticId,
            'resolved' => $this->resolver->publicView($resolved),
            'parameters' => $parameters,
        ]);
    }

    /**
     * Account mode: fetch the latest OFP explicitly requested by the pilot.
     * SimBrief documents this endpoint for user-triggered imports only.
     */
    public function importAccount(Request $request, string $flight_id): JsonResponse
    {
        $attrs = $request->validate([
            'aircraft_id' => 'required|string',
            'username' => ['nullable', 'string', 'max:100'],
            'pilot_id' => ['nullable', 'regex:/^\d{1,7}$/'],
        ]);
        abort_if(empty($attrs['username']) && empty($attrs['pilot_id']), 422,
            'Renseignez votre alias Navigraph ou votre Pilot ID SimBrief.');

        $resolved = $this->resolver->resolveFlightAircraft(
            $flight_id,
            $attrs['aircraft_id'],
            Auth::user(),
            $request->input('operation_id')
        );
        $flight = $resolved['flight_model'];
        $aircraft = $resolved['aircraft_model'];
        $staticId = $this->staticId($request, (string) Auth::id(), (string) $flight->id, (string) $aircraft->id);

        // The Dispatch Redirect is created with a deterministic static_id per
        // Prométhée operation. SimBrief's XML Fetcher supports static_id-only
        // lookups; use that first so we import the exact OFP just generated
        // instead of whichever flight happens to be the account's latest one.
        $response = Http::accept('application/xml')->timeout(15)
            ->get('https://www.simbrief.com/api/xml.fetcher.php', ['static_id' => $staticId]);

        // Compatibility fallback for accounts/plans generated without preserving
        // static_id. This still validates origin/destination below before import.
        if (!$response->successful()) {
            $fallbackQuery = !empty($attrs['pilot_id'])
                ? ['userid' => $attrs['pilot_id']]
                : ['username' => $attrs['username']];

            $response = Http::accept('application/xml')->timeout(15)
                ->get('https://www.simbrief.com/api/xml.fetcher.php', $fallbackQuery);
        }

        abort_unless(
            $response->successful(),
            502,
            'SimBrief n’a pas pu retourner l’OFP généré. Vérifiez que la génération est terminée, puis réessayez.'
        );

        $body = $response->body();
        $ofp = @simplexml_load_string($body, \App\Models\SimBriefXML::class);
        abort_if($ofp === false, 502, 'Réponse XML SimBrief invalide.');

        $origin = strtoupper((string) $ofp->origin->icao_code);
        $destination = strtoupper((string) $ofp->destination->icao_code);
        abort_unless(
            $origin === $resolved['origin']['icao'] && $destination === $resolved['destination']['icao'],
            409,
            "Le dernier OFP SimBrief est {$origin} → {$destination}, mais l’opération résolue est "
            .$resolved['origin']['icao'].' → '.$resolved['destination']['icao'].'.'
        );

        $requestId = trim((string) $ofp->params->request_id);
        abort_if($requestId === '', 502, 'SimBrief n’a pas retourné l’identifiant interne de l’OFP généré.');

        $persisted = $this->simBriefSvc->persistFetchedXml(
            (string) Auth::id(),
            $requestId,
            (string) $flight->id,
            (string) $aircraft->id,
            $body,
            $resolved['fares']
        );
        abort_if($persisted === null, 502,
            'L’OFP SimBrief a été reçu mais sa persistance dans Prométhée a échoué. Consultez les logs SimBrief pour le détail.');

        return response()->json([
            'operation_id' => $resolved['operation_id'],
            'id' => $persisted->id,
            'source' => 'simbrief_account',
            'static_id' => $staticId,
            'edit_url' => 'https://www.simbrief.com/system/dispatch.php?editflight=last&static_id='.rawurlencode($staticId),
            'aircraft_id' => $aircraft->id,
            'origin' => $origin,
            'destination' => $destination,
            'alternate' => (string) $ofp->alternate->icao_code,
            'route' => (string) $ofp->general->route,
            'initial_altitude' => $ofp->getFlightLevel(),
            'cost_index' => $ofp->getCostIndex(),
            'block_fuel' => (float) $ofp->fuel->plan_ramp,
            'estimated_time_enroute' => (int) $ofp->times->est_time_enroute,
            'generated_at' => (string) $ofp->params->time_generated,
            // Never let the SimBrief calculation base replace the real aircraft
            // identity in Hermès/Prométhée (e.g. N262 planned through SH33).
            'aircraft_type' => $resolved['aircraft']['icao'],
            'simbrief_calculation_type' => (string) $ofp->aircraft->icaocode,
            'simbrief_profile' => $resolved['aircraft']['simbrief_profile'] ?? null,
            'passengers' => $this->ofpPassengerCount($ofp),
            'requested_passengers' => isset($resolved['parameters']['pax']) ? (int) $resolved['parameters']['pax'] : null,
            'network_prefiles' => $this->networkPrefiles($ofp, $resolved['airline']['name'] ?? ''),
            'route_points' => $this->routePoints($ofp),
            'resolved' => $this->resolver->publicView($resolved),
        ]);
    }

    /** Import the generated OFP into Promethee and return data useful to Hermes. */
    public function import(Request $request, string $flight_id): JsonResponse
    {
        $attrs = $request->validate([
            'aircraft_id' => 'required|string',
            'state' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{64}$/', 'required_without:ofp_id'],
            'ofp_id' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/', 'required_without:state'],
        ]);

        $state = $attrs['state'] ?? null;
        if ($state !== null) {
            return $this->apiSessions->withSessionLock($state, fn () =>
                $this->importResolved($request, $flight_id, $attrs));
        }

        return $this->importResolved($request, $flight_id, $attrs);
    }

    private function importResolved(Request $request, string $flight_id, array $attrs): JsonResponse
    {
        $resolved = $this->resolver->resolveFlightAircraft(
            $flight_id,
            $attrs['aircraft_id'],
            Auth::user(),
            $request->input('operation_id')
        );
        $flight = $resolved['flight_model'];
        $aircraft = $resolved['aircraft_model'];
        $ofpId = $attrs['ofp_id'] ?? null;
        $apiSession = null;

        if (!empty($attrs['state'])) {
            $apiSession = $this->apiSessions->forUser($attrs['state'], (int) Auth::id());
            abort_if($apiSession === null, 410, 'La session de génération SimBrief a expiré. Relancez la génération.');

            $sameOperation = (string) ($apiSession['flight_id'] ?? '') === (string) $flight->id
                && (string) ($apiSession['aircraft_id'] ?? '') === (string) $aircraft->id
                && (!$request->filled('operation_id')
                    || (string) ($apiSession['operation_id'] ?? '') === (string) $resolved['operation_id']);
            abort_unless($sameOperation, 409, 'La réponse SimBrief ne correspond pas à l’opération sélectionnée.');

            $ofpId = $apiSession['ofp_id'] ?? null;
            abort_if(empty($ofpId), 409,
                'SimBrief n’a pas encore renvoyé l’OFP. Terminez la génération dans la fenêtre SimBrief.');
        }

        $simbrief = $this->simBriefSvc->downloadOfp(
            (string) Auth::id(),
            (string) $ofpId,
            (string) $flight->id,
            (string) $aircraft->id,
            $resolved['fares']
        );
        abort_if($simbrief === null, 404, 'L’OFP SimBrief n’est pas encore disponible.');

        $xml = $simbrief->xml;
        $origin = strtoupper((string) $xml->origin->icao_code);
        $destination = strtoupper((string) $xml->destination->icao_code);
        if ($origin !== $resolved['origin']['icao'] || $destination !== $resolved['destination']['icao']) {
            $simbrief->delete();
            abort(409,
                "L’OFP SimBrief reçu est {$origin} → {$destination}, mais l’opération résolue est "
                .$resolved['origin']['icao'].' → '.$resolved['destination']['icao'].'.'
            );
        }

        if (!empty($attrs['state'])) {
            $this->apiSessions->forget($attrs['state']);
        }

        $staticId = $apiSession['static_id'] ?? null;

        return response()->json([
            'operation_id' => $resolved['operation_id'],
            'id' => $simbrief->id,
            'source' => 'simbrief_company_api',
            'static_id' => $staticId,
            'edit_url' => $staticId
                ? 'https://www.simbrief.com/system/dispatch.php?editflight=last&static_id='.rawurlencode($staticId)
                : null,
            'aircraft_id' => $simbrief->aircraft_id,
            'origin' => $origin,
            'destination' => $destination,
            'alternate' => (string) $xml->alternate->icao_code,
            'route' => (string) $xml->general->route,
            'initial_altitude' => $xml->getFlightLevel(),
            'cost_index' => $xml->getCostIndex(),
            'block_fuel' => (float) $xml->fuel->plan_ramp,
            'estimated_time_enroute' => (int) $xml->times->est_time_enroute,
            'briefing_url' => route('api.flights.briefing', ['id' => $simbrief->id]),
            'network_prefiles' => $this->networkPrefiles($xml, $resolved['airline']['name'] ?? ''),
            'route_points' => $this->routePoints($xml),
            'aircraft_type' => $resolved['aircraft']['icao'],
            'simbrief_calculation_type' => (string) $xml->aircraft->icaocode,
            'simbrief_profile' => $resolved['aircraft']['simbrief_profile'] ?? null,
            'resolved' => $this->resolver->publicView($resolved),
        ]);
    }

    public function readinessOperation(Request $request, string $operation): JsonResponse
    {
        [, $aircraftId, $operationId] = $this->operationContext($operation);
        $request->merge(['aircraft_id' => $aircraftId, 'operation_id' => $operationId]);
        $attrs = $this->validatePlanningRequest($request);
        $resolved = $this->resolver->resolveOperation($operation, Auth::user(), $attrs);

        return response()->json([
            'data' => $this->resolver->publicView($resolved),
        ]);
    }

    public function sessionOperation(Request $request, string $operation): JsonResponse
    {
        [$flightId, $aircraftId, $operationId] = $this->operationContext($operation);
        $request->merge(['aircraft_id' => $aircraftId, 'operation_id' => $operationId]);

        return $this->session($request, $flightId);
    }

    public function redirectOperation(Request $request, string $operation): JsonResponse
    {
        [$flightId, $aircraftId, $operationId] = $this->operationContext($operation);
        $request->merge(['aircraft_id' => $aircraftId, 'operation_id' => $operationId]);

        return $this->redirect($request, $flightId);
    }

    public function importAccountOperation(Request $request, string $operation): JsonResponse
    {
        [$flightId, $aircraftId, $operationId] = $this->operationContext($operation);
        $request->merge(['aircraft_id' => $aircraftId, 'operation_id' => $operationId]);

        return $this->importAccount($request, $flightId);
    }

    public function importOperation(Request $request, string $operation): JsonResponse
    {
        [$flightId, $aircraftId, $operationId] = $this->operationContext($operation);
        $request->merge(['aircraft_id' => $aircraftId, 'operation_id' => $operationId]);

        return $this->import($request, $flightId);
    }

    private function routePoints(\SimpleXMLElement $xml): array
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

    private function networkPrefiles(\SimpleXMLElement $xml, string $airlineName = ''): array
    {
        $atc = $xml->atc;
        $aircraft = $xml->aircraft;
        $equipmentRaw = trim((string) $aircraft->equip);
        $wake = '';
        $equipment = '';
        $transponder = '';

        if (preg_match('/^([^\-]+)-([^\/]+)\/(.+)$/', $equipmentRaw, $matches)) {
            $wake = trim($matches[1]);
            $equipment = trim($matches[2]);
            $transponder = trim($matches[3]);
        }

        $secondsToHhmm = static function ($seconds): string {
            $seconds = max(0, (int) $seconds);
            $hours = intdiv($seconds, 3600);
            $minutes = intdiv($seconds % 3600, 60);
            return sprintf('%02d%02d', $hours, $minutes);
        };

        $raw = trim((string) $atc->flightplan_text);
        // The ICAO airline identification (item 7) stays unchanged. Add the
        // operator's spoken radiotelephony designator only to item 18 RMK/.
        // Resolve from the booked airline, not a pilot's global AIRINTER setting.
        $name = strtoupper(preg_replace('/[^A-Z0-9]+/', ' ', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $airlineName) ?: $airlineName));
        $radio = null;
        if (preg_match('/\\bINTER\\s*CARGO\\b|\\bINTERCARGO\\b/', $name)) {
            $radio = 'INTERCARGO';
        } elseif (preg_match('/\\bAIR\\s*CHARTER\\b/', $name)) {
            $radio = 'AIR CHARTER';
        } elseif (preg_match('/\\bAIR\\s*INTER\\b/', $name)) {
            $radio = 'AIRINTER';
        }
        if ($radio !== null && $raw !== '') {
            // Remove a previous operator designator to keep one consistent RMK
            // even if SimBrief generated a different one.
            $raw = preg_replace('/\\b(?:AIRINTER|INTERCARGO|AIR CHARTER)\\b\\s*/i', '', $raw);
            if (preg_match('/\\bRMK\\//i', $raw)) {
                $raw = preg_replace('/\\bRMK\\//i', 'RMK/'.$radio.' ', $raw, 1);
            } else {
                $raw = rtrim($raw). ' RMK/'.$radio;
            }
        }
        $fuelEnduranceSeconds = max(0, (int) ($xml->times->endurance ?? 0));
        $fuelEndurance = $fuelEnduranceSeconds > 0
            ? $secondsToHhmm($fuelEnduranceSeconds)
            : null;

        // myVATSIM's raw ICAO parser does not carry ICAO item 19 (E/) from
        // SimBrief's flightplan_text. SimBrief itself therefore sends fuel_time
        // as a dedicated query parameter. Mirror that behaviour so the VATSIM
        // Fuel Endurance field is actually populated instead of left blank.
        $vatsimQuery = [];
        if ($raw !== '') {
            $vatsimQuery['raw'] = $raw;
        }
        if ($fuelEndurance !== null) {
            $vatsimQuery['fuel_time'] = $fuelEndurance;
        }

        $vatsimUrl = 'https://my.vatsim.net/pilots/flightplan'
            .($vatsimQuery !== []
                ? '?'.http_build_query($vatsimQuery, '', '&', PHP_QUERY_RFC3986)
                : '');

        $offTimestamp = (int) ($xml->times->est_off ?: $xml->times->sched_off);
        $departureTime = $offTimestamp > 0
            ? gmdate('Hi', $offTimestamp)
            : gmdate('Hi');

        return [
            'icao_flightplan' => $raw,
            'vatsim' => [
                'method' => 'GET',
                'url' => $vatsimUrl,
                'fuel_time' => $fuelEndurance,
            ],
            'ivao' => [
                'method' => 'GET',
                'url' => 'https://fpl.ivao.aero/flight-plans/create',
                'prefill_supported' => false,
                'vid_required' => true,
            ],
        ];
    }

    /**
     * Planning overrides are intentionally ephemeral. They are validated here,
     * then resolved against the existing DB by SimBriefOperationResolver.
     */
    private function ofpPassengerCount(\SimpleXMLElement $ofp): ?int
    {
        $candidates = [
            (string) ($ofp->weights->pax_count ?? ''),
            (string) ($ofp->general->passengers ?? ''),
        ];

        foreach ($candidates as $value) {
            if ($value !== '' && is_numeric($value)) return max(0, (int) round((float) $value));
        }

        return null;
    }

    private function validatePlanningRequest(Request $request): array
    {
        $alternate = trim((string) $request->input('alternate', ''));
        $route = trim((string) $request->input('route', ''));
        $rawLevel = $request->input('level');
        $level = null;

        if ($rawLevel !== null && trim((string) $rawLevel) !== '') {
            $level = $this->normalizeFlightLevel($rawLevel);
            abort_if($level === null, 422,
                'Le niveau de vol doit être compris entre FL010 et FL600 (ex. 350, FL350 ou 35000 ft).');
        }

        $uppercase = [
            'alternate', 'simbrief_type', 'callsign', 'units', 'planformat',
            'maps', 'cruise', 'civalue', 'find_sidstar', 'selcal',
            'deprwy', 'arrrwy',
        ];
        foreach ($uppercase as $key) {
            if ($request->has($key) && is_string($request->input($key))) {
                $request->merge([$key => strtoupper(trim((string) $request->input($key)))]);
            }
        }

        $request->merge([
            'alternate' => $alternate === '' ? null : strtoupper($alternate),
            'route' => $route === '' ? null : $route,
            'level' => $level,
        ]);

        return $request->validate([
            'aircraft_id' => ['required', 'string'],
            'alternate' => ['nullable', 'string', 'max:8', 'regex:/^[A-Z0-9]{3,8}$/'],
            'route' => ['nullable', 'string', 'max:2000'],
            'level' => ['nullable', 'integer', 'between:10,600'],

            // Ephemeral SimBrief dispatch overrides. These are deliberately not
            // persisted to phpVMS: Hermès may tailor one OFP without mutating
            // the scheduled flight, aircraft or database schema.
            'simbrief_type' => ['nullable', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'callsign' => ['nullable', 'string', 'max:16', 'regex:/^[A-Z0-9_-]+$/'],
            'units' => ['nullable', 'in:KGS,LBS'],
            'planformat' => ['nullable', 'string', 'max:32', 'regex:/^[A-Z0-9_-]+$/'],
            'maps' => ['nullable', 'in:DETAIL,SIMPLE,NONE'],
            'navlog' => ['nullable', 'in:0,1'],
            'tlr' => ['nullable', 'in:0,1'],
            'notams' => ['nullable', 'in:0,1'],
            'firnot' => ['nullable', 'in:0,1'],
            'stepclimbs' => ['nullable', 'in:0,1'],
            'etops' => ['nullable', 'in:0,1'],
            'find_sidstar' => ['nullable', 'in:C,R'],
            'cruise' => ['nullable', 'string', 'max:16', 'regex:/^[A-Z0-9.\/-]+$/'],
            'civalue' => ['nullable', 'string', 'max:16', 'regex:/^(AUTO|[0-9]{1,3})$/'],
            'contpct' => ['nullable', 'string', 'max:16', 'regex:/^[A-Za-z0-9.\/-]+$/'],
            'resvrule' => ['nullable', 'string', 'max:16', 'regex:/^[A-Za-z0-9.\/-]+$/'],
            'selcal' => ['nullable', 'string', 'max:16', 'regex:/^[A-Z0-9-]+$/'],
            'deprwy' => ['nullable', 'string', 'max:4', 'regex:/^[0-9]{1,2}[LCR]?$/'],
            'arrrwy' => ['nullable', 'string', 'max:4', 'regex:/^[0-9]{1,2}[LCR]?$/'],
            'taxiout' => ['nullable', 'integer', 'between:0,180'],
            'taxiin' => ['nullable', 'integer', 'between:0,180'],
            'pax' => ['nullable', 'integer', 'between:0,999'],
            'manualrmk' => ['nullable', 'string', 'max:2000'],
        ], [
            'aircraft_id.required' => 'Sélectionnez un appareil avant de préparer SimBrief.',
            'alternate.regex' => 'Le dégagement doit être un code aéroport valide ou rester vide pour AUTO.',
            'alternate.max' => 'Le code de dégagement est trop long.',
            'route.max' => 'La route SimBrief dépasse 2000 caractères.',
            'level.integer' => 'Le niveau de vol doit être un entier, par exemple 350.',
            'level.between' => 'Le niveau de vol doit être compris entre FL010 et FL600.',
            'simbrief_type.regex' => 'Le profil SimBrief doit être un type ICAO ou un Internal ID SimBrief valide.',
            'deprwy.regex' => 'La piste de départ doit être du type 25, 25L, 08R, etc.',
            'arrrwy.regex' => 'La piste d’arrivée doit être du type 33, 33R, 02L, etc.',
        ]);
    }

    private function normalizeFlightLevel(mixed $value): ?int
    {
        if ($value === null) return null;

        $raw = strtoupper(trim((string) $value));
        if ($raw === '') return null;

        $raw = preg_replace('/^FL\s*/', '', $raw);
        $raw = preg_replace('/\s*(?:FT|FEET|PIEDS?)$/', '', $raw);
        $raw = str_replace([' ', ','], ['', '.'], $raw);

        if (!is_numeric($raw)) return null;

        $numeric = (float) $raw;
        if ($numeric <= 0) return null;

        $level = $numeric > 600
            ? (int) round($numeric / 100)
            : (int) round($numeric);

        return $level >= 10 && $level <= 600 ? $level : null;
    }

    private function operationContext(string $reference): array
    {
        $resolved = $this->resolver->resolveOperation($reference, Auth::user());

        return [
            (string) $resolved['flight']['id'],
            (string) $resolved['aircraft']['id'],
            (string) $resolved['operation_id'],
        ];
    }

    private function staticId(Request $request, string $pilot, string $flightId, string $aircraftId): string
    {
        if ($request->filled('operation_id')) {
            // The operation is the public correlation key. SimBrief receives the
            // same deterministic static_id for create/edit/import, so Hermès never
            // has to guess from the pilot + flight + aircraft + timestamp tuple.
            $operation = preg_replace('/[^A-Za-z0-9_]/', '_', (string) $request->input('operation_id'));

            return 'AIRINTER_OP_'.strtoupper($operation);
        }

        // Legacy flight endpoints remain available during the Prometheus ->
        // Prométhée transition, but new Hermès flows use operation_id above.
        return 'AIRINTER_'.strtoupper(str_replace('-', '_', $pilot.'_'.$flightId.'_'.$aircraftId));
    }


}
