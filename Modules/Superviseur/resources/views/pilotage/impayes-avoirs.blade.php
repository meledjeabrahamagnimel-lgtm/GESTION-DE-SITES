<?php

use App\Models\User;
use Modules\Noyau\Entreprises\Modeles\Site;
use Modules\Noyau\Entreprises\Support\PerimetreSites;
use Modules\Noyau\Exploitation\Modeles\Facture;
use Modules\Noyau\Exploitation\Services\EtatDesImpayes;
use Modules\Noyau\Exploitation\Services\RegistreDesAvoirs;

use function Livewire\Volt\{computed, mount, protect, state};

/*
|--------------------------------------------------------------------------
| Les avoirs — 01/12
|--------------------------------------------------------------------------
| « L'avoir doit être tracé dans l'application : un bouton Avoirs qui dit voici les avoirs, et sur
| quelle facture. L'avoir ne doit plus figurer au recouvrement ni dans l'extrait du client/tiers,
| mais doit rester tracé. »
|
| Le recouvrement a cessé de montrer les avoirs et les factures qu'ils soldent ; c'est ici qu'ils
| restent : date, numéro, montant, la facture qu'ils corrigent (son détail en un clic), le client,
| le tiers payant, et qui l'a fait. Un avoir repris du classeur sans facture désignée le dit — il
| ne retire rien à aucune facture tant qu'il n'est pas rattaché (`avoirs:rattacher`, en constat).
|
| Lecture seule. Mêmes rôles que l'état des impayés, d'où l'avoir se fait, vérifiés à l'ouverture
| et à chaque appel (`RegistreDesAvoirs::peutLire`) ; même périmètre que l'état, lu sur l'identité.
*/

state(['du' => ''])->url(except: '');
state(['au' => ''])->url(except: '');
state(['recherche' => ''])->url(except: '');
state(['rattachement' => ''])->url(except: '');
state(['page' => 1]);

mount(function () {
    $this->garder();

    if (! array_key_exists($this->rattachement, RegistreDesAvoirs::RATTACHEMENTS)) {
        $this->rattachement = '';
    }
});

$garder = protect(function () {
    abort_unless(RegistreDesAvoirs::peutLire(auth()->user()), 403);
});

/** Vingt avoirs par page. */
$parPage = computed(fn () => 20);

$idsSites = computed(fn () => PerimetreSites::idsRetenus(auth()->user(), '', ''));
$idsVilles = computed(fn () => EtatDesImpayes::villesDesSites($this->idsSites));

$requete = protect(fn () => RegistreDesAvoirs::filtrer(
    RegistreDesAvoirs::requete($this->idsSites, $this->idsVilles),
    (string) $this->du, (string) $this->au, (string) $this->recherche,
    array_key_exists((string) $this->rattachement, RegistreDesAvoirs::RATTACHEMENTS) ? (string) $this->rattachement : '',
));

/** Le nombre et le total des avoirs filtrés — un avoir est négatif, son total aussi. */
$totaux = computed(function () {
    $this->garder();
    $ligne = $this->requete()->toBase()->selectRaw('count(*) as nombre, coalesce(sum(factures.montant), 0) as total')->first();

    return ['nombre' => (int) ($ligne->nombre ?? 0), 'total' => montant_de($ligne->total ?? 0)];
});

/** La page d'avoirs, chacun avec sa facture d'origine. */
$avoirs = computed(function () {
    $this->garder();
    $page = max(1, min((int) $this->page, (int) ceil(max(1, $this->totaux['nombre']) / $this->parPage)));

    return $this->requete()
        ->when(Facture::avoirsDisponibles(), fn ($q) => $q->with('avoirDe'))
        ->orderByDesc('factures.date')->orderByDesc('factures.id')
        ->forPage($page, $this->parPage)
        ->get();
});

/** Les auteurs de la page, en une requête. */
$auteurs = computed(fn () => User::query()
    ->whereIn('id', $this->avoirs->pluck('cree_par')->filter()->unique())
    ->pluck('name', 'id'));

/** L'avoir peut-il être fait d'ici ? Le bouton mène à l'état, où il se saisit (il faut un atelier). */
$peutFaire = computed(fn () => Site::visiblesPour(auth()->user())->isNotEmpty());

$updatedDu = function () { $this->page = 1; };
$updatedAu = function () { $this->page = 1; };
$updatedRecherche = function () { $this->page = 1; };
$updatedRattachement = function () { $this->page = 1; };

?>

<div>
    <x-titre-ecran titre="Avoirs"
        sous-titre="Chaque avoir, la facture qu'il corrige, et qui l'a fait. Ils ne paraissent plus au recouvrement ni dans l'extrait." />

    <div class="carte" style="margin-bottom:16px;">
        <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end;">
            <x-champ label="Du" model="du" type="date" :live="true" width="150" />
            <x-champ label="au" model="au" type="date" :live="true" width="150" />
            <x-champ label="Facture d'origine" model="rattachement" type="select" :live="true" width="210"
                :options="RegistreDesAvoirs::RATTACHEMENTS" />
            <x-champ label="Recherche" model="recherche" :live="true"
                placeholder="N° d'avoir ou de facture, client, tiers, commentaire…" />

            <a href="{{ route('impayes') }}" class="bouton bouton-secondaire" style="padding:9px 16px; white-space:nowrap; text-decoration:none;">État des impayés</a>
            @if ($this->peutFaire)
                <a href="{{ route('impayes', ['avoir' => 1]) }}" class="bouton" style="padding:9px 16px; white-space:nowrap; text-decoration:none;">Faire un avoir</a>
            @endif
        </div>
    </div>

    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:10px; margin-bottom:16px;">
        <x-kpi-card label="Avoirs" :value="(string) $this->totaux['nombre']" sub="selon les filtres" />
        <x-kpi-card label="Total des avoirs" :value="ae($this->totaux['total'])" />
    </div>

    <div class="carte">
        <div class="tableau-conteneur">
            <table class="tableau">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>N° de l'avoir</th>
                        <th style="text-align:right;">Montant</th>
                        <th>Facture d'origine</th>
                        <th>Client</th>
                        <th>Tiers payant</th>
                        <th>Auteur</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($this->avoirs as $avoir)
                        @php $origine = $avoir->avoir_de_id ? $avoir->avoirDe : null; @endphp
                        <tr wire:key="avoir-{{ $avoir->id }}">
                            <td style="white-space:nowrap;">{{ $avoir->date?->format('d/m/Y') ?? '—' }}</td>
                            <td>
                                <a href="{{ route('impayes.detail', $avoir->id) }}">{{ $avoir->n_facture ?: $avoir->numero }}</a>
                                @if ($avoir->observations)
                                    <div style="font-size:11px; color:#9A9DA5; max-width:260px;">{{ \Illuminate\Support\Str::limit($avoir->observations, 90) }}</div>
                                @endif
                            </td>
                            <td style="text-align:right; white-space:nowrap; font-weight:700; color:#B45309;">{{ ae(montant_de($avoir->montant)) }}</td>
                            <td>
                                @if ($origine)
                                    <a href="{{ route('impayes.detail', $origine->id) }}">{{ $origine->n_facture ?: $origine->numero }}</a>
                                    <div style="font-size:11px; color:#6B6E76;">{{ $origine->date?->format('d/m/Y') }} · {{ ae(montant_de($origine->montant)) }}</div>
                                @else
                                    {{-- Repris du classeur sans facture désignée : il ne retire rien à aucune facture. --}}
                                    <span style="color:#C8102E; font-size:12px;">Sans facture désignée</span>
                                @endif
                            </td>
                            <td style="font-size:12.5px;">{{ $avoir->client ?: '—' }}</td>
                            <td style="font-size:12.5px;">{{ $avoir->tiersPayant() }}</td>
                            <td style="font-size:12.5px;">
                                {{ $this->auteurs[$avoir->cree_par] ?? ($avoir->lot_import_id ? 'Import du classeur' : ($avoir->code_auteur ?: '—')) }}
                            </td>
                        </tr>
                    @empty
                        <x-table-vide :colspan="7" texte="Aucun avoir pour ces filtres dans votre périmètre." />
                    @endforelse
                </tbody>
            </table>
        </div>

        <x-pagination :page="$page" :total="$this->totaux['nombre']" prop="page" :par-page="$this->parPage" />
    </div>
</div>
