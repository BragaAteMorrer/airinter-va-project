<?php

namespace App\Cron\Hourly;

use App\Contracts\Listener;
use App\Events\CronHourly;
use App\Models\Bid;
use App\Models\Enums\PirepState;
use App\Models\Pirep;
use App\Models\Flight;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

/**
 * Remove expired bids
 */
class RemoveExpiredBids extends Listener
{
    /**
     * Remove expired bids
     *
     *
     * @throws \Exception
     */
    public function handle(CronHourly $event): void
    {
        if (setting('bids.expire_time') === 0) {
            return;
        }

        $date = Carbon::now('UTC')->subHours(setting('bids.expire_time'));
        Bid::where('created_at', '<', $date)->chunkById(100, function ($bids) use ($date) {
            foreach ($bids as $candidate) {
                DB::transaction(function () use ($candidate, $date) {
                    $flight = Flight::query()->lockForUpdate()->find($candidate->flight_id);
                    $bid = Bid::query()->lockForUpdate()->find($candidate->id);
                    if (!$bid || $bid->created_at >= $date) return;
                    if (Pirep::query()->where('user_id', $bid->user_id)
                        ->where('flight_id', $bid->flight_id)
                        ->whereIn('state', [PirepState::IN_PROGRESS, PirepState::PAUSED, PirepState::DRAFT])
                        ->exists()) return;
                    $bid->delete();
                    if ($flight) {
                        $flight->has_bid = Bid::where('flight_id', $flight->id)->exists();
                        $flight->save();
                    }
                }, 3);
            }
        });
    }
}
