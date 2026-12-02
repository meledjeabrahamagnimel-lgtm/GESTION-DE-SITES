<?php

use Illuminate\Support\Facades\DB;
use Modules\Noyau\Comptabilite\Services\AccesALaComptabilite;
use Modules\Noyau\Comptabilite\Services\LettrageComptable;
use Modules\Noyau\Comptabilite\Services\Montants;
use Modules\Noyau\IA\Services\RefusDAction;

use function Livewire\Volt\{computed, mount, protect, state, updated};

/*
|--------------------------------------------------------------------------
| Écritures comptables : le lettrage — 01/12
|--------------------------------------------------------------------------
| Rapprocher, sur le compte d'un tiers (411000 / 401000), la facture du règlement qui la solde — sur
| le modèle de l'écran Lettrage de SELFLOW. On choisit le tiers, on coche ses lignes ouvertes, et le
| serveur ne pose le lettrage que si débit = crédit exactement. Les rapprochements évidents (même
| tiers, même montant, la même référence d'abord) sont proposés en tête, un clic chacun.
|
| Lire : `comptabilite.voir` ; lettrer et défaire : `comptabilite.generer`, revérifié dans l'action
| (`LettrageComptable`) ; les lignes cochées sont relues en base, dans l'entreprise du compte.
*/

state(['tiers' => '', 'cochees' => [], 'refus' => null]);

updated(['tiers' => fn () => [$this->cochees = [], $this->refus = null]]);

mount(function () {
    AccesALaComptabilite::exiger('voir');
});

$entreprise = protect(fn () => (int) auth()->user()->entreprise_id);
$peutLettrer = computed(fn () => AccesALaComptabilite::peut(auth()->user(), 'generer'));
$disponible = computed(fn () => LettrageComptable::disponible());
$listeTiers = computed(fn () => $this->disponible ? LettrageComptable::tiersOuverts($this->entreprise()) : collect());
$lignes = computed(fn () => $this->disponible && $this->tiers !== '' ? LettrageComptable::ouvertes($this->entreprise(), (string) $this->tiers)->limit(300)->get() : collect());
$propositions = computed(fn () => $this->disponible ? LettrageComptable::propositions($this->entreprise()) : []);
$recents = computed(fn () => $this->disponible ? DB::table('lettrages_comptables')->where('entreprise_id', $this->entreprise())
    ->where('montant', '!=', 0)->latest('id')->limit(15)->get() : collect());

/** Les totaux des lignes cochées — un retour à l'écran, le serveur recompte au lettrage. */
$totaux = computed(function () {
    $choisies = $this->lignes->whereIn('id', array_map('intval', (array) ($this->cochees ?? [])));
    $d = $choisies->sum(fn ($l) => Montants::unites($l->debit));
    $c = $choisies->sum(fn ($l) => Montants::unites($l->credit));

    return ['debit' => Montants::texte($d), 'credit' => Montants::texte($c), 'ecart' => Montants::texte($d - $c), 'equilibre' => $d === $c && $d > 0];
});

$poser = protect(function (array $ids) {
    $this->refus = null;
    try {
        $l = LettrageComptable::lettrer(auth()->user(), $ids);
        $this->cochees = [];
        $this->dispatch('annonce', ton: 'succes', texte: 'Lettrage '.$l->code.' posé.');
    } catch (RefusDAction $e) {
        $this->refus = 'Non lettré : '.$e->getMessage();
    }
    unset($this->lignes, $this->propositions, $this->recents, $this->listeTiers, $this->totaux);
});

$lettrer = function () {
    AccesALaComptabilite::exiger('generer');
    $this->poser(array_map('intval', (array) ($this->cochees ?? [])));
};

$lettrerLaProposition = function (int $debit, int $credit) {
    AccesALaComptabilite::exiger('generer');
    $this->poser([$debit, $credit]);
};

$delettrer = function (int $id) {
    AccesALaComptabilite::exiger('generer');
    $n = LettrageComptable::delettrer(auth()->user(), $id);
    $this->dispatch('annonce', ton: 'succes', texte: 'Lettrage défait : '.$n.' ligne(s) redeviennent ouvertes.');
    unset($this->lignes, $this->propositions, $this->recents, $this->listeTiers);
};

?>

<div>
    <x-titre-ecran titre="Écritures comptables : lettrage"
        sous-titre="Rapprochez sur le compte d'un tiers la facture et le règlement qui la solde. Un lettrage équilibre exactement : un règlement partiel se lettre quand le solde est atteint." />

    <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px;">
        <a href="{{ route('ecritures.index') }}" wire:navigate class="bouton bouton-secondaire">← Journal</a>
        <a href="{{ route('ecritures.imputation') }}" wire:navigate class="bouton bouton-secondaire">Imputation par opération</a>
    </div>

    @if (! $this->disponible)
        <div class="carte"><p style="margin:0; color:#B45309;">La mise à jour du serveur n'est pas encore passée (migration du 01/12).</p></div>
    @else
        @if ($refus)<div style="color:#C8102E; font-weight:700; font-size:12.5px; margin-bottom:8px;">{{ $refus }}</div>@endif

        <x-carte-section titre="Rapprochements proposés (même tiers, même montant)">
            @if ($this->propositions === [])
                <p style="margin:0; font-size:12.5px; color:#6B6E76;">Aucun rapprochement évident parmi les lignes au journal.</p>
            @else
                <table class="tableau">
                    <thead><tr><th>Tiers</th><th>Pièces</th><th style="text-align:right;">Montant</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($this->propositions as $p)
                            <tr wire:key="pl-{{ $p['debit'] }}-{{ $p['credit'] }}">
                                <td>{{ $p['compte_tiers'] }}</td><td>{{ $p['references'] }}</td>
                                <td style="text-align:right;">{{ montant_nombre($p['montant']) }}</td>
                                <td>@if ($this->peutLettrer)<button type="button" class="bouton" style="padding:2px 10px; font-size:12px;" wire:click="lettrerLaProposition({{ $p['debit'] }}, {{ $p['credit'] }})">Lettrer</button>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </x-carte-section>

        <x-carte-section titre="Lettrer à la main">
            <label>Tiers<br>
                <select wire:model.live="tiers" class="champ" style="width:360px;">
                    <option value="">Choisir un tiers…</option>
                    @foreach ($this->listeTiers as $t)
                        <option value="{{ $t->compte_tiers }}">{{ $t->compte_tiers }} · {{ $t->nom }} ({{ $t->compte }}, {{ $t->n }} ligne(s) ouverte(s))</option>
                    @endforeach
                </select>
            </label>
            @if ($this->lignes->isNotEmpty())
                <table class="tableau" style="margin-top:8px;">
                    <thead><tr><th></th><th>Date</th><th>Pièce</th><th>Libellé</th><th style="text-align:right;">Débit</th><th style="text-align:right;">Crédit</th></tr></thead>
                    <tbody>
                        @foreach ($this->lignes as $l)
                            <tr wire:key="lo-{{ $l->id }}">
                                <td><input type="checkbox" wire:model.live="cochees" value="{{ $l->id }}"></td>
                                <td>{{ \Illuminate\Support\Carbon::parse($l->date_operation)->format('d/m/Y') }}</td>
                                <td>{{ $l->reference_document }}</td><td>{{ $l->libelle }}</td>
                                <td style="text-align:right;">{{ Montants::unites($l->debit) ? montant_nombre($l->debit) : '' }}</td>
                                <td style="text-align:right;">{{ Montants::unites($l->credit) ? montant_nombre($l->credit) : '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div style="display:flex; gap:14px; align-items:center; margin-top:8px; font-size:12.5px;">
                    <span>Débit {{ montant_nombre($this->totaux['debit']) }} · Crédit {{ montant_nombre($this->totaux['credit']) }} · Écart {{ montant_nombre($this->totaux['ecart']) }}</span>
                    @if ($this->peutLettrer)<button type="button" class="bouton" wire:click="lettrer" @disabled(! $this->totaux['equilibre'])>Lettrer les lignes cochées</button>@endif
                </div>
            @endif
        </x-carte-section>

        @if ($this->recents->isNotEmpty())
            <x-carte-section titre="Derniers lettrages">
                @foreach ($this->recents as $r)
                    <div style="font-size:12.5px; display:flex; gap:10px; align-items:center;">
                        <b>{{ $r->code }}</b> {{ $r->compte }} / {{ $r->compte_tiers }} · {{ montant_nombre($r->montant) }} F @if ($r->par_ia) · proposé par l'IA @endif
                        @if ($this->peutLettrer)<button type="button" style="background:none; border:0; color:#2563EB; cursor:pointer; font-size:12px;" wire:click="delettrer({{ $r->id }})">Défaire</button>@endif
                    </div>
                @endforeach
            </x-carte-section>
        @endif
    @endif
</div>
