@extends('promethee::layout')
@section('title','Missions et circuits')
@section('content')
<div class="ops-header compact">
  <div>
    <span class="eyebrow">OPÉRATIONS SPÉCIALES</span>
    <h1>Missions et circuits.</h1>
    <p>Les missions de rapatriement remettent automatiquement les appareils sur leur plateforme attitrée.</p>
  </div>
</div>
@php
  $myMissions = $missions->filter(fn ($mission) => $mission->booking && $mission->booking->status === 'reserved');
  $otherMissions = $missions->reject(fn ($mission) => $mission->booking && $mission->booking->status === 'reserved');
  $hasActiveRepatriation = $myMissions->contains(fn ($mission) => $mission->mission_type === 'repatriation');
@endphp

<nav class="pilot-hub-nav" aria-label="Navigation missions">
  <a href="#my-missions">Mes missions <span>{{ $myMissions->count() }}</span></a>
  <a href="#circuits">Circuits <span>{{ $circuits->count() }}</span></a>
  <a href="#rapatriements">Rapatriements <span>{{ $otherMissions->where("mission_type", "repatriation")->count() }}</span></a>
  <a href="#missions">Missions <span>{{ $otherMissions->where("mission_type", "!=", "repatriation")->count() }}</span></a>
</nav>

<section class="panel mission-personal" id="my-missions">
  <div class="panel-heading">
    <div>
      <span class="eyebrow">MES MISSIONS</span>
      <h2>Réservées pour moi</h2>
      <p>Vos missions actives sont regroupées ici. Préparez le vol associé ou abandonnez la mission si nécessaire.</p>
    </div>
    <span class="tag">{{ $myMissions->count() }} active(s)</span>
  </div>
  <div class="mission-owned-list">
    @forelse($myMissions as $mission)
      <article class="mission-owned-row">
        <div>
          <span class="eyebrow">{{ $mission->mission_type === 'repatriation' ? 'RAPATRIEMENT' : 'MISSION' }}</span>
          <strong>{{ $mission->mission_type === 'repatriation' && $mission->aircraft_registration ? $mission->aircraft_registration : $mission->title }}</strong>
          <small>{{ $mission->dpt_airport_id ?: 'Libre' }} → {{ $mission->arr_airport_id ?: 'Libre' }}@if($mission->ends_on) · avant le {{ $mission->ends_on }}@endif</small>
        </div>
        <div class="mission-owned-actions">
          @if($mission->mission_type === 'repatriation' && $mission->reward_multiplier)
            <span class="tag">PRIME ×{{ number_format((float) $mission->reward_multiplier, 1, ',', ' ') }}</span>
          @endif
          @if($mission->flight_id)
            <a class="button" href="{{ route('promethee.flights.briefing', $mission->flight_id) }}">Préparer la mission</a>
          @else
            <small>Aucun vol associé à cette réservation. Contactez les opérations ou abandonnez la mission.</small>
          @endif
          <form method="post" action="{{ route('promethee.missions.cancel', $mission->id) }}" onsubmit="return confirm('Abandonner cette mission ? Elle redeviendra disponible pour les autres pilotes.');">
            @csrf
            @method('DELETE')
            <button class="button outline" type="submit">Abandonner</button>
          </form>
        </div>
      </article>
    @empty
      <p class="empty">Vous n’avez aucune mission réservée. Les missions disponibles sont juste en dessous.</p>
    @endforelse
  </div>
</section>



<section class="panel" id="circuits">
  <div class="panel-heading"><div><span class="eyebrow">CIRCUITS</span><h2>Tours en plusieurs étapes</h2></div></div>
  @forelse($circuits as $circuit)
    <article class="panel">
      <div class="panel-heading">
        <div>
          <span class="eyebrow">{{ $circuit->completed ? 'CIRCUIT TERMINÉ' : 'PROGRESSION' }}</span>
          <h2>{{ $circuit->title }}</h2>
          <p>{{ $circuit->description }}</p>
        </div>
        <span class="tag">{{ $circuit->legs->where('completion')->count() }}/{{ $circuit->legs->count() }}</span>
      </div>
      @if($circuit->ends_on)
        <p><small>Fin du circuit : {{ $circuit->ends_on }}</small></p>
      @endif
      <div class="route-board">
        @foreach($circuit->legs as $leg)
          <article><b>{{ $leg->dpt_airport_id }}</b><i></i><b>{{ $leg->arr_airport_id }}</b><span>{{ $leg->completion ? 'Validée' : 'À voler' }}</span></article>
        @endforeach
      </div>
      @php($nextLeg = $circuit->legs->first(fn ($leg) => !$leg->completion))
      @if($nextLeg)
        <p><strong>Prochaine étape :</strong> {{ $nextLeg->dpt_airport_id }} → {{ $nextLeg->arr_airport_id }}</p>
        @if($nextLeg->flight_id)
          <a class="button" href="{{ route('promethee.flights.show', $nextLeg->flight_id) }}">Voir et réserver le vol de cette étape</a>
        @else
          <a class="button" href="{{ route('promethee.flights', ['departure' => $nextLeg->dpt_airport_id, 'arrival' => $nextLeg->arr_airport_id]) }}">Trouver un vol {{ $nextLeg->dpt_airport_id }} → {{ $nextLeg->arr_airport_id }}</a>
        @endif
      @endif
    </article>
  @empty
    <p class="empty">Aucun circuit actif.</p>
  @endforelse
</section>

<div id="rapatriements"></div>
<section class="panel" id="missions">
  <div class="panel-heading"><div><span class="eyebrow">MISSIONS</span><h2>Disponibles et en cours</h2><p>Choisissez une mission ou un rapatriement disponible. Les missions déjà réservées figurent dans « Mes missions ».</p></div><span class="tag">{{ $otherMissions->count() }}</span></div>
  <div class="flight-cards">
    @forelse($otherMissions as $mission)
      <article class="panel line-card">
        <div class="line-card-head">
          <div>
            <span class="eyebrow">
              @if($mission->mission_type === 'repatriation')
                RAPATRIEMENT · PRIME ×{{ number_format((float) $mission->reward_multiplier, 1, ',', ' ') }}
              @else
                {{ $mission->completion ? 'VALIDÉE' : 'EN COURS' }}
              @endif
            </span>
            <h2>
              @if($mission->mission_type === 'repatriation' && $mission->aircraft_registration)
                Rapatriement <span class="aircraft-registration">{{ $mission->aircraft_registration }}</span> vers {{ $mission->arr_airport_id }}
              @else
                {{ $mission->title }}
              @endif
            </h2>
          </div>
          <span class="tag">{{ $mission->dpt_airport_id ?: 'Libre' }} → {{ $mission->arr_airport_id ?: 'Libre' }}</span>
        </div>

        @if($mission->image_url)
          <img src="{{ $mission->image_url }}" alt="Illustration : {{ $mission->title }}" loading="lazy" decoding="async" style="display:block;width:100%;max-height:280px;object-fit:cover;border-radius:12px;margin:12px 0">
        @endif
        <p>{{ $mission->description }}</p>

        @if($mission->mission_type === 'repatriation')
          <div class="control-strip">
            <article>
              <span>Appareil imposé</span>
              <strong class="aircraft-registration">{{ $mission->aircraft_registration ?: '—' }}</strong>
              <small>Retour vers sa base attitrée</small>
            </article>
            <article>
              <span>Type d’appareil</span>
              <strong>{{ $mission->aircraft_type ?: '—' }}</strong>
              <small>
                @if($mission->aircraft_type_name)
                  {{ $mission->aircraft_type_name }} ·
                @endif
                {{ $mission->aircraft_allowed ? 'Autorisé pour votre grade' : 'Non autorisé pour votre grade' }}
              </small>
            </article>
            <article>
              <span>Rémunération</span>
              <strong>×{{ number_format((float) $mission->reward_multiplier, 1, ',', ' ') }}</strong>
              <small>par rapport au vol normal</small>
            </article>
          </div>

          @if($mission->reserved_by_other)
            <span class="tag">DÉJÀ PRISE</span>
          @elseif(!$mission->aircraft_registration)
            <span class="tag">APPAREIL INDISPONIBLE</span>
            <small>Impossible de réserver cette mission tant que l’appareil imposé n’est pas disponible.</small>
          @elseif(!$mission->aircraft_allowed)
            <span class="tag">GRADE INCOMPATIBLE</span>
            <small>Votre grade ou qualification ne permet pas de piloter ce type d’appareil.</small>
          @elseif($hasActiveRepatriation)
            <span class="tag">MISSION DÉJÀ ACTIVE</span>
            <small>Terminez ou abandonnez votre rapatriement en cours avant une nouvelle réservation.</small>
          @else
            <a class="button" href="{{ route('promethee.missions.confirm', $mission->id) }}">Voir le coût et confirmer</a>
            <small>Aucun jumpseat ne sera débité sans confirmation du montant et de votre nouvelle position.</small>
          @endif
        @endif

        <small>{{ $mission->starts_on ?: 'Sans début' }} · {{ $mission->ends_on ?: 'Sans échéance' }}</small>
      </article>
    @empty
      <p class="empty">Aucune mission active.</p>
    @endforelse
  </div>
</section>

@endsection
