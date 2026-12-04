<?php
namespace Modules\Promethee\Http;
use App\Models\{Bid,Pirep};
use App\Models\Enums\PirepState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Promethee\Services\RegionalOperationsService;

class MissionsController extends PrometheeWebController
{
    use MissionReservationActions, MissionAdminActions;

public function missions(Request $r, RegionalOperationsService $regionalOperations) {
        $regionalOperations->sync();
        $today = today('Europe/Paris')->toDateString(); $userId = $r->user()->id;
        $reports = Pirep::where('user_id',$userId)->where('state',PirepState::ACCEPTED)
            ->get(['id','flight_id','dpt_airport_id','arr_airport_id','submitted_at']);
        $matches = function ($item) use ($reports) {
            return $reports->first(fn ($report) =>
                (!$item->flight_id || (string)$report->flight_id === (string)$item->flight_id) &&
                (!$item->dpt_airport_id || $report->dpt_airport_id === $item->dpt_airport_id) &&
                (!$item->arr_airport_id || $report->arr_airport_id === $item->arr_airport_id)
            );
        };
        $missions = $regionalOperations->decorateMissionsForPilot(
            DB::table('promethee_missions')
                // Always display a pilot's still-reserved missions, even when
                // the mission was deactivated/expired. Otherwise the booking
                // continues blocking new repatriations but cannot be cancelled
                // from "Mes missions".
                ->where(function ($query) use ($today, $userId) {
                    $query->where(function ($available) use ($today) {
                        $available->where('active', true)
                            ->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $today))
                            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today));
                    })->orWhereIn('id', DB::table('promethee_mission_bookings')
                        ->select('mission_id')
                        ->where('user_id', $userId)
                        ->where('status', 'reserved'));
                })
                ->orderBy('ends_on')->get(),
            $r->user()
        )->map(function ($mission) use ($matches, $userId) {
            $mission->completion = $matches($mission);
            $mission->booking = DB::table('promethee_mission_bookings')
                ->where('mission_id', $mission->id)
                ->where('user_id', $userId)
                ->latest('created_at')->first();
            $mission->reserved_by_other = DB::table('promethee_mission_bookings')
                ->where('mission_id', $mission->id)
                ->where('user_id', '!=', $userId)
                ->where('status', 'reserved')->exists();
            return $mission;
        });
        $circuits = DB::table('promethee_circuits')->where('active',true)
            ->where(fn($q)=>$q->whereNull('starts_on')->orWhere('starts_on','<=',$today))
            ->where(fn($q)=>$q->whereNull('ends_on')->orWhere('ends_on','>=',$today))->orderBy('ends_on')->get()
            ->map(function ($circuit) use ($matches) { $circuit->legs=DB::table('promethee_circuit_legs')->where('circuit_id',$circuit->id)->orderBy('position')->get()->map(function($leg) use($matches){ $leg->completion=$matches($leg); return $leg; }); $circuit->completed=$circuit->legs->isNotEmpty() && $circuit->legs->every(fn($leg)=>$leg->completion); return $circuit; });
        return $this->page('missions', compact('missions','circuits'));
    }

public function cancelMissionReservation(int $id, Request $r) {
        DB::transaction(function () use ($id, $r) {
            $mission = DB::table('promethee_missions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($mission, 404);

            // Re-read the reservation under the same mission lock used for booking.
            // A concurrent cancellation must not remove a newer bid.
            $booking = DB::table('promethee_mission_bookings')
                ->where('mission_id', $id)
                ->where('user_id', $r->user()->id)
                ->where('status', 'reserved')
                ->lockForUpdate()
                ->first();

            abort_unless($booking, 404, 'Aucune réservation active pour cette mission.');
            if ($mission->flight_id) {
                $ferry = app(\Modules\Promethee\Services\AirframeEmergencyFerryService::class)
                    ->privateFlightState((string) $mission->flight_id);
                if ($ferry && (int) $ferry->ferry_mission_id === (int) $mission->id
                    && $ferry->ferry_status === 'authorized') {
                    abort_if(Pirep::where('flight_id', $mission->flight_id)
                        ->where('user_id', $r->user()->id)->exists(), 409,
                        'Un PIREP de convoyage est déjà lié à ce pilote. Annulez d’abord le PIREP ou faites intervenir l’administration.');
                }
                $bid = Bid::where('user_id', $r->user()->id)
                    ->where('flight_id', $mission->flight_id)->first();
                if ($bid) {
                    app(\App\Services\BidService::class)->removeBid($bid->flight, $r->user());
                }
            }
            DB::table('promethee_mission_bookings')->where('id', $booking->id)
                ->update(['status' => 'cancelled', 'updated_at' => now()]);
        });

        return back()->with(
            'success',
            'Mission abandonnée et de nouveau disponible. Un éventuel jumpseat déjà effectué n’est pas annulé.'
        );
    }

}
