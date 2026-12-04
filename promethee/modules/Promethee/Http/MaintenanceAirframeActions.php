<?php

namespace Modules\Promethee\Http;

use Illuminate\Http\Request;
use Modules\Promethee\Services\AirframeMaintenanceService;

trait MaintenanceAirframeActions
{
public function saveAirframeMaintenanceSettings(Request $r, AirframeMaintenanceService $airframeService) {
        $data = $r->validate([
            'a_time_limit_hours'=>'required|numeric|min:0.1|max:100000',
            'a_cycle_limit'=>'required|integer|min:1|max:100000',
            'a_duration_hours'=>'required|numeric|min:0|max:10000',
            'b_time_limit_hours'=>'required|numeric|min:0.1|max:100000',
            'b_cycle_limit'=>'required|integer|min:1|max:100000',
            'b_duration_hours'=>'required|numeric|min:0|max:10000',
            'c_time_limit_hours'=>'required|numeric|min:0.1|max:100000',
            'c_cycle_limit'=>'required|integer|min:1|max:100000',
            'c_duration_hours'=>'required|numeric|min:0|max:10000',
            'warning_percent'=>'required|numeric|min:0|max:100',
        ]);

        $airframeService->saveSettings($data);

        return back()->with('success','Référentiel A/B/C synchronisé avec les fiches appareils.');
    }


public function authorizeEmergencyFerry(
    int $aircraft,
    Request $r,
    \Modules\Promethee\Services\AirframeEmergencyFerryService $ferry
) {
        $data = $r->validate([
            'destination' => 'required|string|size:4',
            'repair_hours' => 'required|integer|min:1|max:48',
            'notes' => 'required|string|min:12|max:1000',
        ]);
        try {
            $result = $ferry->authorize(
                $aircraft,
                $data['destination'],
                (int) $data['repair_hours'],
                (int) $r->user()->id,
                $data['notes']
            );
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['airframe' => $exception->getMessage()]);
        }

        return back()->with('success',
            'Dépannage d’urgence enregistré. Mission de convoyage n°'.$result['mission_id'].
            ' vers '.strtoupper($data['destination']).'. Appareil toujours immobilisé pour les vols commerciaux.');
    }

public function cancelEmergencyFerry(
    int $aircraft,
    Request $r,
    \Modules\Promethee\Services\AirframeEmergencyFerryService $ferry
) {
        $data = $r->validate(['notes' => 'required|string|min:12|max:1000']);
        try {
            $ferry->cancel($aircraft, (int) $r->user()->id, $data['notes']);
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['airframe' => $exception->getMessage()]);
        }
        return back()->with('success',
            'Convoyage annulé, mission et vol privé désactivés. L’appareil reste immobilisé pour inspection.');
    }

public function finalizeEmergencyFerry(
    int $aircraft,
    Request $r,
    \Modules\Promethee\Services\AirframeEmergencyFerryService $ferry
) {
        $data = $r->validate(['notes' => 'required|string|min:12|max:1000']);
        try {
            $ferry->finalize($aircraft, (int) $r->user()->id, $data['notes']);
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['airframe' => $exception->getMessage()]);
        }
        return back()->with('success', 'Réparation définitive validée et immobilisation technique clôturée.');
    }

public function releaseAirframeSafetyHold(int $aircraft, Request $r, AirframeMaintenanceService $airframeService) {
        $data = $r->validate(['notes'=>'nullable|string|max:1000']);

        try {
            $released = $airframeService->releaseSafetyHold(
                $aircraft,
                (int) $r->user()->id,
                $data['notes'] ?? null
            );
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['airframe'=>$exception->getMessage()]);
        }

        if (!$released) {
            return back()->withErrors(['airframe'=>'Aucune immobilisation FDM active sur cet appareil.']);
        }

        return back()->with('success','Immobilisation FDM levée après inspection technique.');
    }

public function completeAirframeCheck(int $aircraft, Request $r, AirframeMaintenanceService $airframeService) {
        // No force-complete: only a valid, elapsed planned deadline may be finalized.
        if (!$airframeService->completeCheck($aircraft, false, (int) $r->user()->id)) {
            return back()->withErrors(['airframe'=>'La visite n’est pas arrivée à échéance, son échéance est absente ou une autre opération technique est active.']);
        }

        return back()->with('success','Check cellule échu clôturé. Les éventuelles immobilisations FDM restent en vigueur.');
    }

public function startAirframeCheck(int $aircraft, Request $r, AirframeMaintenanceService $airframeService) {
        $data = $r->validate(['check'=>'required|in:a,b,c']);
        try {
            $airframeService->startCheck($aircraft, $data['check'], (int) $r->user()->id);
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['airframe'=>$exception->getMessage()]);
        }

        return back()->with('success',strtoupper($data['check']).' Check démarré ; l’appareil est immobilisé pendant la durée configurée.');
    }
}
