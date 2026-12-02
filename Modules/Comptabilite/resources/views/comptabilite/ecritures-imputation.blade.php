<?php

use Modules\Noyau\Comptabilite\Modeles\OperationComptable;
use Modules\Noyau\Comptabilite\Services\AccesALaComptabilite;
use Modules\Noyau\Comptabilite\Services\GenerateurDEcritures;
use Modules\Noyau\Comptabilite\Services\ImputationParOperation;
use Modules\Noyau\Comptabilite\Services\LancementsComptables;
use Modules\Noyau\Comptabilite\Services\Montants;
use Modules\Noyau\Comptabilite\Services\TvaLueSurLaFacture;
use Modules\Noyau\Comptabilite\Services\ValidationDesOperations;
use Modules\Noyau\IA\Services\RefusDAction;

use function Livewire\Volt\{computed, mount, protect, state, updated};

/*
|--------------------------------------------------------------------------
| Écritures comptables : l'imputation par opération — 01/12
|--------------------------------------------------------------------------
| « Générer devient une page d'imputation par opération, sur le modèle de SELFLOW. » Deux parties :
| les ventes (une ligne par facture du CA, puis les encaissements) et les charges, les FNE d'abord —
| ce sont les achats réels, imputés avant la caisse — puis par catégorie de la caisse. Chaque
| opération montre ses écritures proposées par la règle ; chaque compte se choisit dans le plan ;
| un bouton Valider la fait entrer au journal, une validation groupée valide la page affichée.
|
| « Proposer pour toute la période » lance le moteur en tâche de fond (bilan réel au retour,
| rafraîchissement court tant qu'il tourne) ; « Proposer » sur une ligne ne propose que sa pièce.
| Rien n'entre au journal sans validation.
|
| Tout se décide au serveur : `comptabilite.voir` pour lire, `comptabilite.generer` pour proposer,
| changer un compte et valider — revérifiés dans chaque action ; l'entreprise vient du compte ; les
| opérations validées en groupe sont relues depuis les filtres, jamais reçues du navigateur.
*/

state([
    'annee' => fn () => (int) now()->year,
    'onglet' => 'fne',
    'etat' => 'a_valider',
    'recherche' => '',
    'page' => 1,
    'refus' => [],
    'avis' => null,
    'ouverte' => null,
    'ht' => '',
    'tva' => '',
]);

updated([
    'onglet' => fn () => [$this->page = 1, $this->refus = [], $this->onglet = ImputationParOperation::ongletValide($this->onglet) ? $this->onglet : 'fne'],
    'etat' => fn () => [$this->page = 1, $this->etat = array_key_exists($this->etat, ImputationParOperation::ETATS) ? $this->etat : 'a_valider'],
    'recherche' => fn () => $this->page = 1,
    'annee' => fn () => [$this->page = 1, $this->annee = max(2000, min(2100, (int) $this->annee))],
]);

mount(function () {
    $this->garder();
});

$garder = protect(function (string $geste = 'voir') {
    AccesALaComptabilite::exiger($geste);
});

$entreprise = protect(fn () => (int) auth()->user()->entreprise_id);
$service = protect(fn () => new ImputationParOperation($this->entreprise(), max(2000, min(2100, (int) $this->annee))));

$peutGenerer = computed(fn () => AccesALaComptabilite::peut(auth()->user(), 'generer'));
$peutLireTva = computed(fn () => AccesALaComptabilite::peut(auth()->user(), 'lire_tva'));
$disponible = computed(fn () => GenerateurDEcritures::disponible() && ValidationDesOperations::disponible());
$partie = computed(fn () => ImputationParOperation::partieDe($this->onglet));

/** La page affichée : des pièces (ventes, FNE) ou des opérations (les autres onglets), 25 par page. */
$lignes = computed(function () {
    $s = $this->service();
    $requete = match ($this->onglet) {
        'ventes' => $s->ventes($this->etat, $this->recherche),
        'fne' => $s->fne($this->etat, $this->recherche),
        default => $s->deLOnglet($this->onglet, $this->etat, $this->recherche),
    };

    return $requete?->paginate(25, ['*'], 'p', max(1, (int) $this->page));
});

/** Les opérations de la page, avec leurs lignes — une seule lecture. */
$operations = computed(function () {
    if (! $this->lignes) {
        return collect();
    }
    $ids = in_array($this->onglet, ['ventes', 'fne'], true)
        ? $this->lignes->getCollection()->pluck('operation_id')->filter()->map(fn ($v) => (int) $v)->all()
        : $this->lignes->getCollection()->pluck('id')->all();

    return $this->service()->chargerLesOperations($ids);
});

$tiers = computed(fn () => $this->service()->nomsDesTiers($this->operations));
$notes = computed(fn () => $this->service()->notes($this->operations));
$comptes = computed(fn () => ValidationDesOperations::comptesDuPlan($this->entreprise()));
$aValider = computed(fn () => $this->disponible ? $this->service()->aValiderParOnglet() : []);
$verrousIA = computed(fn () => ValidationDesOperations::verrous($this->entreprise(), ValidationDesOperations::IA));
$bilan = computed(fn () => LancementsComptables::bilan($this->entreprise()));
$enCours = computed(fn () => LancementsComptables::enCours($this->entreprise()));

$oublier = protect(function () {
    unset($this->lignes, $this->operations, $this->tiers, $this->notes, $this->aValider, $this->verrousIA, $this->bilan, $this->enCours);
});

/** « Proposer pour toute la période » : le moteur en tâche de fond, son bilan réel au retour. */
$proposerToutLaPeriode = function () {
    $this->garder('generer');
    $r = LancementsComptables::lancerLaGeneration(auth()->user(), (int) $this->annee);
    $this->avis = $r['message'];
    $this->oublier();
};

/** Proposer la seule pièce d'une ligne qui n'a pas encore d'écritures. */
$proposer = function (string $source, int $id) {
    $this->garder('generer');
    abort_unless(array_key_exists($source, ValidationDesOperations::SOURCES), 404);
    // La pièce est relue dans l'entreprise du compte : un identifiant d'ailleurs n'existe pas.
    abort_unless(\Illuminate\Support\Facades\DB::table(ValidationDesOperations::SOURCES[$source])
        ->where('entreprise_id', $this->entreprise())->where('id', $id)->exists(), 404);
    (new GenerateurDEcritures($this->entreprise()))->genererLaSource($source, $id);
    $this->oublier();
};

/** Le compte d'une ligne, choisi dans le plan : jamais un montant, le tiers reste sur son collectif. */
$changerLeCompte = function (int $operation, int $rang, string $compte) {
    $this->garder('generer');
    $this->refus = [];
    try {
        ValidationDesOperations::changerLesComptes(auth()->user(), $operation, [$rang => $compte]);
    } catch (RefusDAction $e) {
        $this->refus = ['Compte non changé : '.$e->getMessage()];
    }
    $this->oublier();
};

$valider = function (int $operation) {
    $this->garder('generer');
    $this->refus = [];
    try {
        $op = ValidationDesOperations::valider(auth()->user(), $operation);
        $this->dispatch('annonce', ton: 'succes', texte: 'Opération n°'.$op->numero_saisie.' validée : elle est au journal.');
    } catch (RefusDAction $e) {
        $this->refus = ['Non validée : '.$e->getMessage()];
    }
    $this->oublier();
};

/**
 * Valider la page : les opérations prêtes et non validées **de la page affichée**, relues au serveur
 * depuis les filtres — aucun identifiant ne vient du navigateur.
 */
$validerLaPage = function () {
    $this->garder('generer');
    $ids = $this->operations->filter(fn (OperationComptable $o) => $o->statut === OperationComptable::PRETE
        && ! ValidationDesOperations::estAuJournal($o) && ! isset($this->verrousIA[$o->source.':'.$o->source_id]))->keys()->all();
    $bilan = ValidationDesOperations::validerPlusieurs(auth()->user(), $ids);
    $this->refus = $bilan['refus'];
    $this->dispatch('annonce', ton: 'succes', texte: $bilan['validees'].' opération(s) validée(s) : elles sont au journal.');
    $this->oublier();
};

$ouvrir = function (int $operation) {
    $this->garder('lire_tva');
    $this->ouverte = $this->ouverte === $operation ? null : $operation;
    $this->ht = '';
    $this->tva = '';
};

/** La TVA lue sur la facture — le chemin de l'écran Écritures (24/11) et de l'Assistant (26/11). */
$lireLaTva = function () {
    $this->garder('lire_tva');
    $op = OperationComptable::withoutGlobalScopes()->where('entreprise_id', $this->entreprise())
        ->whereKey($this->ouverte)->where('source', 'facture')->firstOrFail();
    $facture = TvaLueSurLaFacture::facture($this->entreprise(), (int) $op->source_id);
    abort_unless($facture, 404);
    try {
        TvaLueSurLaFacture::enregistrer(auth()->user(), $facture, trim((string) $this->ht), trim((string) $this->tva), $op);
    } catch (\RuntimeException $e) {
        $this->addError('ht', $e->getMessage());

        return;
    }
    $this->ouverte = null;
    $this->oublier();
    $this->dispatch('annonce', ton: 'succes', texte: 'TVA enregistrée ; la vente est reproposée, à valider.');
};

?>

<div>
    <x-titre-ecran titre="Écritures comptables : imputation par opération"
        sous-titre="Chaque opération avec ses écritures proposées : vérifiez les comptes, changez-les dans le plan si besoin, puis validez. Rien n'entre au journal sans validation ; rien n'est arrondi." />

    <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px; align-items:end;">
        <a href="{{ route('ecritures.index') }}" wire:navigate class="bouton bouton-secondaire">← Journal</a>
        <label>Exercice<br><input type="number" wire:model.live.debounce.500ms="annee" class="champ" style="width:100px;" min="2000" max="2100"></label>
        @if ($this->peutGenerer && $this->disponible)
            <button type="button" wire:click="proposerToutLaPeriode" wire:loading.attr="disabled" class="bouton" @disabled($this->enCours)>Proposer pour toute la période {{ $annee }}</button>
        @endif
        <a href="{{ route('ecritures.parametrage') }}" wire:navigate class="bouton bouton-secondaire">Paramétrage des comptes</a>
        @if ($this->peutGenerer && $this->disponible)
            <a href="{{ route('ecritures.lettrage') }}" wire:navigate class="bouton bouton-secondaire">Lettrage</a>
        @endif
    </div>

    @if (! $this->disponible)
        <div class="carte"><p style="margin:0; color:#B45309;">La mise à jour du serveur n'est pas encore passée (migration du 01/12) : l'imputation par opération attend <code>php artisan migrate</code>.</p></div>
    @else
        @include('comptabilite::comptabilite.partiels.bilan-du-passage', ['avis' => $avis, 'enCours' => $this->enCours, 'bilan' => $this->bilan])

        {{-- Les deux grandes parties, puis leurs onglets ; le nombre d'opérations prêtes à valider en regard. --}}
        <div style="display:flex; gap:18px; flex-wrap:wrap; margin-bottom:10px;">
            @foreach (ImputationParOperation::ONGLETS as $nomPartie => $onglets)
                <div>
                    <div style="font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:#6B6E76; margin-bottom:4px;">
                        {{ $nomPartie === 'ventes' ? 'Ventes (CA)' : 'Charges' }}
                    </div>
                    <div style="display:flex; gap:6px; flex-wrap:wrap;">
                        @foreach ($onglets as $cle => $nom)
                            <button type="button" wire:click="$set('onglet', '{{ $cle }}')" class="bouton {{ $onglet === $cle ? '' : 'bouton-secondaire' }}" style="padding:4px 10px; font-size:12px;">
                                {{ $nom }}@if (($this->aValider[$cle] ?? 0) > 0) ({{ $this->aValider[$cle] }})@endif
                            </button>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>

        <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px; align-items:center;">
            @foreach (ImputationParOperation::ETATS as $cle => $nom)
                <button type="button" wire:click="$set('etat', '{{ $cle }}')" class="bouton {{ $etat === $cle ? '' : 'bouton-secondaire' }}" style="padding:3px 10px; font-size:12px;">{{ $nom }}</button>
            @endforeach
            <input type="search" wire:model.live.debounce.400ms="recherche" class="champ" style="width:240px;" placeholder="Pièce, client, fournisseur, libellé">
            @if ($this->peutGenerer && $this->operations->contains(fn ($o) => $o->statut === 'prete' && ! ValidationDesOperations::estAuJournal($o)))
                <button type="button" wire:click="validerLaPage" wire:loading.attr="disabled" class="bouton" style="margin-left:auto;">Valider les opérations prêtes de cette page</button>
            @endif
        </div>

        @foreach ($this->refus as $r)
            <div style="color:#C8102E; font-weight:700; font-size:12.5px; margin-bottom:6px;">{{ $r }}</div>
        @endforeach

        @if ($onglet === 'fne')
            <p style="font-size:12px; color:#4B4E55; margin:0 0 8px;">Les FNE d'abord : ce sont les achats réels, certifiés par la DGI. Une FNE rattachée à une pièce du suivi est portée par cette pièce, au détail certifié — jamais deux charges.</p>
        @endif

        @php
            $page = $this->lignes;
            $pieces = in_array($onglet, ['ventes', 'fne'], true);
        @endphp

        <div class="carte">
            @if ($page === null || $page->total() === 0)
                <p style="margin:0; font-size:12.5px; color:#6B6E76;">Rien ici pour {{ $annee }}. @if ($this->peutGenerer) Lancez « Proposer pour toute la période ». @endif</p>
            @else
                @foreach ($page as $ligne)
                    @php
                        $op = $pieces ? ($ligne->operation_id ? ($this->operations[(int) $ligne->operation_id] ?? null) : null) : $ligne;
                        $source = $onglet === 'ventes' ? 'facture' : ($onglet === 'fne' ? ($ligne->facture_fournisseur_id ? 'suivi' : 'fne') : $op->source);
                        $sourceId = $onglet === 'ventes' ? (int) $ligne->id : ($onglet === 'fne' ? (int) ($ligne->facture_fournisseur_id ?: $ligne->id) : (int) $op->source_id);
                        $tenueParIA = $this->verrousIA[$source.':'.$sourceId] ?? null;
                        $auJournal = $op && ValidationDesOperations::estAuJournal($op);
                        $modifiable = $op && ! $auJournal && $op->statut_deversement === 'non_envoyee' && $this->peutGenerer && ! $tenueParIA;
                        $couleur = $auJournal ? '#15803D' : ($op?->statut === 'a_verifier' ? '#B45309' : '#2563EB');
                    @endphp
                    <div wire:key="imp-{{ $onglet }}-{{ $ligne->id }}" style="border:1px solid #E2E0D8; border-left:5px solid {{ $couleur }}; border-radius:8px; padding:10px 12px; margin-bottom:10px; background:#fff;">
                        {{-- L'en-tête : la pièce. --}}
                        <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:baseline;">
                            @if ($onglet === 'ventes')
                                <b>Facture {{ $ligne->n_facture ?: $ligne->numero }}</b>
                                <span>{{ \Illuminate\Support\Carbon::parse($ligne->date)->format('d/m/Y') }}</span>
                                <span>{{ $ligne->client ?: 'Client divers' }}@if ($ligne->assureur) (assureur {{ $ligne->assureur }})@endif</span>
                                <span style="color:#6B6E76;">{{ $ligne->activite ?: 'activité non précisée' }}@if ($ligne->immatriculation) · {{ $ligne->immatriculation }}@endif</span>
                                <span style="margin-left:auto; font-variant-numeric:tabular-nums; font-weight:700;">{{ montant_nombre($ligne->montant) }} F TTC</span>
                            @elseif ($onglet === 'fne')
                                <b>FNE n° {{ $ligne->reference }}</b>
                                <span>{{ $ligne->date_facture ? \Illuminate\Support\Carbon::parse($ligne->date_facture)->format('d/m/Y') : '' }}</span>
                                <span>{{ $ligne->emetteur_nom }}@if ($ligne->emetteur_ncc) · NCC {{ $ligne->emetteur_ncc }}@endif</span>
                                @if ($ligne->est_avoir)<span style="color:#B45309;">avoir</span>@endif
                                @if ($ligne->facture_fournisseur_id)<span style="color:#6B6E76;">portée par sa pièce du suivi</span>@endif
                                <span style="margin-left:auto; font-variant-numeric:tabular-nums; font-weight:700;">{{ montant_nombre($ligne->montant_ttc) }} F TTC</span>
                            @else
                                <b>{{ $op->reference_document }}</b>
                                <span>{{ $op->date_operation->format('d/m/Y') }} · journal {{ $op->code_journal }}</span>
                                <span>{{ $op->libelle }}</span>
                                <span style="margin-left:auto; font-variant-numeric:tabular-nums; font-weight:700;">{{ montant_nombre($op->total_debit) }} F</span>
                            @endif
                        </div>

                        @if ($op && isset($this->notes[$op->id]))
                            <div style="font-size:12px; color:#1D4ED8; margin-top:4px;">{{ $this->notes[$op->id] }}</div>
                        @endif

                        @if ($tenueParIA)
                            <div style="font-size:12px; color:#6B6E76; margin-top:6px;">Écrite par l'IA (proposition n°{{ $tenueParIA->proposition_id }}, confirmée) : la règle ne la propose plus — une seule source fait foi.</div>
                        @elseif (! $op)
                            <div style="font-size:12px; color:#6B6E76; margin-top:6px; display:flex; gap:10px; align-items:center;">
                                Pas encore d'écritures proposées.
                                @if ($this->peutGenerer)
                                    <button type="button" class="bouton bouton-secondaire" style="padding:2px 10px; font-size:12px;" wire:click="proposer('{{ $source }}', {{ $sourceId }})">Proposer</button>
                                @endif
                            </div>
                        @else
                            {{-- Une opération = ses écritures. --}}
                            <div class="tableau-conteneur" style="margin-top:6px;">
                                <table class="tableau">
                                    <thead><tr><th>Compte</th><th>Libellé</th><th style="text-align:right;">Débit</th><th style="text-align:right;">Crédit</th><th>Tiers</th></tr></thead>
                                    <tbody>
                                        @foreach ($op->lignes as $l)
                                            <tr wire:key="l-{{ $l->id }}">
                                                <td style="white-space:nowrap;">
                                                    @if ($modifiable && ! $l->compte_tiers)
                                                        <select class="champ" style="width:260px;" aria-label="Compte de la ligne {{ $l->rang }}"
                                                            wire:change="changerLeCompte({{ $op->id }}, {{ $l->rang }}, $event.target.value)">
                                                            @unless (isset($this->comptes[$l->compte]))<option value="{{ $l->compte }}" selected>{{ $l->compte }} : hors plan</option>@endunless
                                                            @foreach ($this->comptes as $numero => $intitule)
                                                                <option value="{{ $numero }}" @selected($numero === $l->compte)>{{ $numero }} : {{ $intitule }}</option>
                                                            @endforeach
                                                        </select>
                                                    @else
                                                        {{ $l->compte }}@if (isset($this->comptes[$l->compte]))<span style="color:#6B6E76;"> : {{ $this->comptes[$l->compte] }}</span>@endif
                                                    @endif
                                                    @if (($l->compte_propose ?? null) && $l->compte_propose !== $l->compte)
                                                        <div style="font-size:11px; color:#6B6E76;">proposé {{ $l->compte_propose }}, choisi {{ $l->compte }}</div>
                                                    @endif
                                                </td>
                                                <td>{{ $l->libelle }}</td>
                                                <td style="text-align:right; white-space:nowrap;">{{ Montants::unites($l->debit) !== 0 ? montant_nombre($l->debit) : '' }}</td>
                                                <td style="text-align:right; white-space:nowrap;">{{ Montants::unites($l->credit) !== 0 ? montant_nombre($l->credit) : '' }}</td>
                                                <td>@if ($l->compte_tiers){{ $l->compte_tiers }} <span style="color:#6B6E76;">{{ $this->tiers[$l->compte_tiers] ?? '' }}</span>@endif</td>
                                            </tr>
                                        @endforeach
                                        @if ($op->lignes->isEmpty())
                                            <tr><td colspan="5" style="color:#B45309;">{{ $op->motif ?: 'Aucune ligne.' }}</td></tr>
                                        @endif
                                    </tbody>
                                </table>
                            </div>

                            <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-top:8px; font-size:12px;">
                                @if ($auJournal)
                                    <span style="color:#15803D; font-weight:700;">Au journal</span>
                                    <span style="color:#6B6E76;">
                                        @if ($op->validee_le) validée le {{ $op->validee_le instanceof \DateTimeInterface ? $op->validee_le->format('d/m/Y H:i') : $op->validee_le }} @else déjà envoyée à COMPTAFLOW @endif
                                        · saisie n°{{ $op->numero_saisie }}
                                    </span>
                                @elseif ($op->statut === 'a_verifier')
                                    <span style="color:#B45309; font-weight:700;">À vérifier</span> <span style="color:#B45309;">{{ $op->motif }}</span>
                                    @if ($op->source === 'facture' && $this->peutLireTva)
                                        <button type="button" wire:click="ouvrir({{ $op->id }})" style="background:none; border:0; padding:0; color:#2563EB; cursor:pointer; font-size:12px;">{{ $ouverte === $op->id ? 'Fermer' : 'Lire la TVA' }}</button>
                                    @endif
                                @else
                                    @if ($this->peutGenerer)
                                        <button type="button" class="bouton" style="padding:3px 14px;" wire:click="valider({{ $op->id }})" wire:loading.attr="disabled">Valider</button>
                                    @endif
                                    <span style="color:#2563EB;">Proposée par la règle, à valider · saisie n°{{ $op->numero_saisie }}</span>
                                @endif
                            </div>

                            @if ($ouverte === $op->id && $op->source === 'facture' && $this->peutLireTva)
                                <form wire:submit="lireLaTva" style="display:flex; gap:10px; align-items:end; margin-top:8px; flex-wrap:wrap;">
                                    <span style="font-size:12.5px;">Recopiez ce qu'imprime la facture {{ $op->reference_document }} :</span>
                                    <label>HT<br><input type="text" wire:model="ht" class="champ" style="width:150px;" inputmode="decimal"></label>
                                    <label>TVA (0 si exonérée)<br><input type="text" wire:model="tva" class="champ" style="width:150px;" inputmode="decimal"></label>
                                    <button type="submit" class="bouton">Enregistrer</button>
                                    @error('ht')<div class="champ-erreur">{{ $message }}</div>@enderror
                                </form>
                            @endif
                        @endif
                    </div>
                @endforeach
                <x-pagination :page="$page->currentPage()" :total="$page->total()" prop="page" :par-page="25" />
            @endif
        </div>
    @endif
</div>
