{{--
    Le bilan réel du dernier passage (génération, déversement) — 01/12, commun au journal et à la
    page d'imputation. « Dire la vérité » : ce que le serveur a répondu au clic (`avis`), le travail
    qui tourne — l'écran se rafraîchit toutes les deux secondes tant qu'il est là —, puis ce qui est
    revenu : créées, à vérifier, acceptées, refusées, et les motifs des refus.
--}}
@php
    $avis ??= null;
    $enCours ??= null;
    $bilan ??= null;
@endphp

@if ($avis)
    <div class="carte" style="margin-bottom:12px; font-size:12.5px; border-left:3px solid #2563EB;" role="status">{{ $avis }}</div>
@endif

@if ($enCours)
    <div wire:poll.2s class="carte" style="margin-bottom:12px; font-size:12.5px; border-left:3px solid #B45309;" role="status">
        {{ ($enCours['quoi'] ?? '') === 'deversement' ? 'Déversement vers COMPTAFLOW' : 'Propositions des écritures' }} en cours depuis {{ $enCours['depuis'] ?? '' }}…
        l'écran se met à jour seul.
    </div>
@elseif ($bilan)
    <div class="carte" style="margin-bottom:12px; font-size:12.5px; color:#4B4E55; border-left:3px solid {{ ! empty($bilan['erreur']) || ! empty($bilan['deversement']['refusees']) ? '#B91C1C' : '#15803D' }};">
        <b>Dernier passage</b>, terminé le {{ $bilan['termine_le'] ?? '' }} :
        @isset($bilan['generation'])
            {{ $bilan['generation']['creees'] }} proposée(s) ou réécrite(s), {{ $bilan['generation']['inchangees'] }} inchangée(s),
            {{ $bilan['generation']['contrepassees'] }} contre-passée(s), {{ $bilan['generation']['a_verifier'] }} à vérifier{{ ! empty($bilan['generation']['tenues_par_ia']) ? ', '.$bilan['generation']['tenues_par_ia'].' tenue(s) par l’IA' : '' }}.
        @endisset
        @isset($bilan['deversement'])
            @if (! empty($bilan['deversement']['message']))
                {{ $bilan['deversement']['message'] }}
            @endif
            {{ $bilan['deversement']['acceptees'] ?? 0 }} acceptée(s), {{ $bilan['deversement']['refusees'] ?? 0 }} refusée(s) par COMPTAFLOW{{ ! empty($bilan['deversement']['justificatifs']) ? ', '.$bilan['deversement']['justificatifs'].' justificatif(s) envoyé(s)' : '' }}.
            @if (! empty($bilan['deversement']['motifs']))
                <ul style="margin:6px 0 0 18px; padding:0; color:#B91C1C;">
                    @foreach ($bilan['deversement']['motifs'] as $motif)<li>{{ $motif }}</li>@endforeach
                </ul>
            @endif
        @endisset
        @if (! empty($bilan['erreur']))<span style="color:#B91C1C;">{{ $bilan['erreur'] }}</span>@endif
    </div>
@endif
