<?php

namespace Modules\Noyau\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Noyau\Exploitation\Modeles\Facture;
use Modules\Noyau\Exploitation\Services\Recouvrement;

/**
 * Les avoirs sans facture désignée : le constat, et le rattachement des seuls cas sûrs — 01/12.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────
 *
 * **Le constat du propriétaire, en ligne** : « la facture avoirée se retrouve toujours dans les
 * états du recouvrement du client avec un solde inchangé ». Depuis le 24/11, le reste dû d'une
 * facture compte **les avoirs qui la désignent** (`avoir_de_id`). Un avoir qui n'en désigne aucune
 * ne retire rien à personne : sa ligne tombe à zéro sur elle-même, et la facture garde tout son
 * reste. C'est le cas de tous les avoirs nés hors du bouton « Avoir » du 27/10 — les 44 lignes
 * négatives du classeur des impayés, et les avoirs saisis en créance négative avant le 27/10.
 *
 * **Ce que fait la commande.** Pour chaque avoir sans facture, elle cherche la facture qu'il
 * corrige probablement : même entreprise, **même montant** en valeur absolue (au dix-millième de
 * la colonne, sans arrondi), un nom commun (client, ou l'un des tiers : déposé chez, courtier,
 * assureur), une date proche (de 365 jours avant l'avoir à 31 jours après), pas déjà entièrement
 * avoirée. Elle range chaque avoir :
 *
 * - **sûr** : une seule facture candidate, que nul autre avoir ne vise, **et** un second indice —
 *   même immatriculation, ou le numéro de la facture cité dans le numéro ou le commentaire de
 *   l'avoir ;
 * - **probable** : une seule candidate, sans second indice (ou plusieurs dont une seule l'a) ;
 * - **ambigu** : plusieurs candidates, ou une facture visée par deux avoirs ;
 * - **aucune** : rien ne ressemble.
 *
 * Elle signale aussi, en lecture seule, **les factures entièrement avoirées dont un double** (même
 * numéro, même montant) **reste ouvert** au recouvrement : l'avoir est bien fait, mais sur l'une
 * des deux lignes, et l'autre reste due.
 *
 * **Base réelle** (règle 1) : sans `--appliquer`, rien n'est écrit. `--appliquer` n'écrit que les
 * cas **sûrs**, une colonne (`avoir_de_id`), seulement si elle est encore vide, et trace chaque
 * rattachement au journal. À ne lancer qu'avec l'accord du propriétaire, après lecture du
 * `--details`. Elle ne s'inscrit pas dans `app:deployer`.
 */
class RattacherLesAvoirs extends Command
{
    protected $signature = 'avoirs:rattacher
        {--appliquer : rattache réellement les seuls cas sûrs}
        {--entreprise= : ne traiter qu-une entreprise, par son identifiant}
        {--details : nomme chaque avoir, la facture proposée et la raison}';

    protected $description = 'Constat des avoirs sans facture désignée, avec le rattachement probable (rien n\'est écrit sans --appliquer, qui ne prend que les cas sûrs)';

    /** La fenêtre de date : une facture précède son avoir, et pas de plus d'un an. */
    private const JOURS_AVANT = 365;

    private const JOURS_APRES = 31;

    public function handle(): int
    {
        if (! Facture::avoirsDisponibles()) {
            $this->error("La colonne factures.avoir_de_id n'existe pas encore : passer les migrations (app:deployer).");

            return self::FAILURE;
        }

        $appliquer = (bool) $this->option('appliquer');

        if (! $appliquer) {
            $this->warn('Mode constat : rien ne sera écrit. --appliquer ne rattache que les cas « sûr », avec l\'accord du propriétaire.');
        }

        $entreprises = DB::table('entreprises')
            ->when($this->option('entreprise'), fn ($q, $id) => $q->where('id', (int) $id))
            ->orderBy('id')->pluck('nom', 'id');

        foreach ($entreprises as $id => $nom) {
            $this->info("— {$nom}");
            $this->traiter((int) $id, $appliquer);
        }

        return self::SUCCESS;
    }

    private function traiter(int $entrepriseId, bool $appliquer): void
    {
        $propositions = $this->propositions($entrepriseId);
        $compte = ['sur' => 0, 'probable' => 0, 'ambigu' => 0, 'aucune' => 0];

        foreach ($propositions as $p) {
            $compte[$p['verdict']]++;
        }

        $ecrits = $appliquer ? $this->appliquer($propositions->where('verdict', 'sur')) : 0;
        $doubles = $this->doublesOuverts($entrepriseId);

        $this->table(['Constat', 'Nombre'], [
            ['Avoirs sans facture désignée', (string) $propositions->count()],
            ['… rattachement sûr (une candidate, un second indice)', (string) $compte['sur']],
            ['… rattachement probable (à regarder)', (string) $compte['probable']],
            ['… ambigus (plusieurs candidates)', (string) $compte['ambigu']],
            ['… sans facture ressemblante', (string) $compte['aucune']],
            [$appliquer ? 'Avoirs rattachés à l\'instant' : 'Avoirs qui seraient rattachés avec --appliquer', (string) ($appliquer ? $ecrits : $compte['sur'])],
            ['Factures entièrement avoirées dont un double reste ouvert', (string) $doubles->count()],
        ]);

        if (! $this->option('details')) {
            return;
        }

        if ($propositions->isNotEmpty()) {
            $this->table(
                ['Avoir (id)', 'N° avoir', 'Date', 'Montant', 'Client / tiers', 'Verdict', 'Facture proposée (id)', 'N° facture', 'Date fact.', 'Raison'],
                $propositions->map(fn (array $p) => [
                    (string) $p['avoir']->id,
                    (string) ($p['avoir']->n_facture ?: $p['avoir']->numero),
                    (string) substr((string) $p['avoir']->date, 0, 10),
                    montant_nombre(montant_de($p['avoir']->montant)),
                    $this->noms($p['avoir']),
                    $p['verdict'],
                    $p['facture'] ? (string) $p['facture']->id : '—',
                    $p['facture'] ? (string) ($p['facture']->n_facture ?: $p['facture']->numero) : '—',
                    $p['facture'] ? (string) substr((string) $p['facture']->date, 0, 10) : '—',
                    $p['raison'],
                ])->all(),
            );
        }

        if ($doubles->isNotEmpty()) {
            $this->table(
                ['Facture avoirée (id)', 'Double ouvert (id)', 'N° facture', 'Montant', 'Tiers payant du double', 'Reste du double'],
                $doubles->all(),
            );
        }
    }

    /**
     * Une proposition par avoir sans facture : verdict, facture retenue, raison.
     *
     * @return Collection<int, array{avoir: object, verdict: string, facture: ?object, raison: string}>
     */
    private function propositions(int $entrepriseId): Collection
    {
        // Les avoirs du recouvrement seulement (état des impayés et saisies) : un avoir du CATTC
        // corrige une vente du fichier du CA, qui n'est pas une créance suivie ici.
        $avoirs = $this->duRecouvrement($entrepriseId)
            ->whereNull('avoir_de_id')
            ->where('montant', '<', 0)
            ->orderBy('date')->orderBy('id')
            ->get(['id', 'numero', 'n_facture', 'date', 'montant', 'client', 'assureur', 'courtier', 'depose_chez', 'immatriculation', 'observations']);

        // Ce que les avoirs déjà rattachés ont retiré à chaque facture : une facture entièrement
        // avoirée n'est plus candidate.
        $dejaAvoire = DB::table('factures')
            ->where('entreprise_id', $entrepriseId)
            ->whereNotNull('avoir_de_id')->where('montant', '<', 0)
            ->groupBy('avoir_de_id')
            ->selectRaw('avoir_de_id, sum(montant) as total')
            ->pluck('total', 'avoir_de_id');

        $propositions = $avoirs->map(function (object $avoir) use ($entrepriseId, $dejaAvoire) {
            $candidates = $this->candidates($entrepriseId, $avoir, $dejaAvoire);

            return ['avoir' => $avoir, 'candidates' => $candidates];
        });

        // Une facture visée par deux avoirs n'est sûre pour aucun : on ne choisit pas lequel.
        $visees = $propositions->flatMap(fn (array $p) => $p['candidates']->count() === 1 ? [$p['candidates']->first()->id] : [])
            ->countBy();

        return $propositions->map(function (array $p) use ($visees) {
            $avoir = $p['avoir'];
            $candidates = $p['candidates'];

            if ($candidates->isEmpty()) {
                return ['avoir' => $avoir, 'verdict' => 'aucune', 'facture' => null, 'raison' => 'aucune facture du même montant, au même nom, à une date proche'];
            }

            if ($candidates->count() === 1) {
                $facture = $candidates->first();
                $indice = $this->indice($avoir, $facture);

                if (($visees[$facture->id] ?? 0) > 1) {
                    return ['avoir' => $avoir, 'verdict' => 'ambigu', 'facture' => $facture, 'raison' => 'cette facture est aussi la seule candidate d\'un autre avoir'];
                }

                return $indice !== null
                    ? ['avoir' => $avoir, 'verdict' => 'sur', 'facture' => $facture, 'raison' => 'seule candidate ; '.$indice]
                    : ['avoir' => $avoir, 'verdict' => 'probable', 'facture' => $facture, 'raison' => 'seule candidate, sans second indice (immatriculation ou n° cité)'];
            }

            $corroborees = $candidates->filter(fn (object $f) => $this->indice($avoir, $f) !== null);

            if ($corroborees->count() === 1) {
                return ['avoir' => $avoir, 'verdict' => 'probable', 'facture' => $corroborees->first(),
                    'raison' => $candidates->count().' candidates, une seule avec '.$this->indice($avoir, $corroborees->first())];
            }

            return ['avoir' => $avoir, 'verdict' => 'ambigu', 'facture' => null,
                'raison' => $candidates->count().' candidates : '.$candidates->map(fn ($f) => '#'.$f->id.' ('.($f->n_facture ?: $f->numero).')')->implode(', ')];
        })->values();
    }

    /**
     * Les factures que l'avoir peut corriger : même montant, un nom commun, une date proche, pas
     * déjà entièrement avoirée.
     *
     * @return Collection<int, object>
     */
    private function candidates(int $entrepriseId, object $avoir, Collection $dejaAvoire): Collection
    {
        $montant = montant_de(-montant_de($avoir->montant));
        $date = $avoir->date ? Carbon::parse($avoir->date) : null;
        $noms = $this->nomsNormalises($avoir);

        if ($montant <= 0 || $noms === []) {
            return collect();
        }

        return $this->duRecouvrement($entrepriseId)
            ->where('id', '!=', $avoir->id)
            ->where('montant', '>', 0)
            ->where(fn ($q) => $q->whereNull('est_avoir')->orWhere('est_avoir', false))
            // Le montant de la colonne, au dix-millième près — sa précision (decimal 18,4) : on
            // compare, on n'arrondit pas.
            ->whereBetween('montant', [$montant - 0.00005, $montant + 0.00005])
            ->when($date, fn ($q) => $q->whereBetween('date', [
                $date->copy()->subDays(self::JOURS_AVANT)->toDateString(),
                $date->copy()->addDays(self::JOURS_APRES)->toDateString(),
            ]))
            ->get(['id', 'numero', 'n_facture', 'date', 'montant', 'client', 'assureur', 'courtier', 'depose_chez', 'immatriculation'])
            ->filter(fn (object $f) => array_intersect($noms, $this->nomsNormalises($f)) !== [])
            ->filter(fn (object $f) => montant_de($f->montant) + min(0, montant_de($dejaAvoire[$f->id] ?? 0)) >= Recouvrement::SEUIL_SOLDE)
            ->values();
    }

    /**
     * Les lignes du recouvrement d'une entreprise — la règle de `Recouvrement::requete()`
     * (`avecHistoriqueDeReglement`), lue brute : la commande n'a pas d'utilisateur, donc pas de
     * périmètre ni de ville regardée, et l'entreprise est posée à la main.
     */
    private function duRecouvrement(int $entrepriseId): \Illuminate\Database\Query\Builder
    {
        return Facture::withoutGlobalScopes()
            ->where('factures.entreprise_id', $entrepriseId)
            ->avecHistoriqueDeReglement()
            ->toBase();
    }

    /** Le second indice qui rend un rattachement sûr, dit en clair ; null s'il n'y en a pas. */
    private function indice(object $avoir, object $facture): ?string
    {
        $plaque = fn ($v) => preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $v));

        if ($plaque($avoir->immatriculation) !== '' && $plaque($avoir->immatriculation) === $plaque($facture->immatriculation)) {
            return 'même immatriculation';
        }

        $numero = trim((string) $facture->n_facture);

        // Un numéro trop court (« 17 ») se retrouve partout : il ne prouve rien.
        if (mb_strlen($numero) >= 3) {
            $texte = mb_strtoupper((string) $avoir->n_facture.' '.(string) $avoir->observations);

            if (preg_match('/(?<![0-9A-Z])'.preg_quote(mb_strtoupper($numero), '/').'(?![0-9A-Z])/u', $texte) === 1) {
                return 'n° de la facture cité par l\'avoir';
            }
        }

        return null;
    }

    /** @return list<string> les noms d'une ligne (client et tiers), sans casse ni espaces de bord */
    private function nomsNormalises(object $ligne): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($v) => mb_strtoupper(trim((string) $v)),
            [$ligne->client, $ligne->depose_chez, $ligne->courtier, $ligne->assureur],
        ), fn ($v) => $v !== '')));
    }

    private function noms(object $ligne): string
    {
        $payeur = Facture::tiersPayantParmi($ligne->depose_chez, $ligne->courtier, $ligne->assureur, $ligne->client);
        $client = trim((string) $ligne->client);

        return $client !== '' && $client !== $payeur ? $client.' / '.$payeur : $payeur;
    }

    /**
     * Écrit les rattachements sûrs : la seule colonne `avoir_de_id`, seulement si elle est encore
     * vide (un second passage ne réécrit rien), et une trace au journal pour chacun.
     *
     * @param  Collection<int, array>  $surs
     */
    private function appliquer(Collection $surs): int
    {
        $ecrits = 0;

        DB::transaction(function () use ($surs, &$ecrits) {
            foreach ($surs as $p) {
                $fait = DB::table('factures')
                    ->where('id', $p['avoir']->id)->whereNull('avoir_de_id')
                    ->update(['avoir_de_id' => $p['facture']->id]);

                if ($fait === 1) {
                    $ecrits++;

                    activity()
                        ->performedOn(Facture::withoutGlobalScopes()->find($p['avoir']->id))
                        ->withProperties(['facture' => $p['facture']->id, 'raison' => $p['raison']])
                        ->log('Avoir rattaché à sa facture (avoirs:rattacher)');
                }
            }
        });

        return $ecrits;
    }

    /**
     * Les factures entièrement avoirées dont un double — même numéro de document, même montant —
     * reste ouvert au recouvrement. Lecture seule : laquelle des deux est la bonne ne se devine pas.
     *
     * @return Collection<int, list<string>>
     */
    private function doublesOuverts(int $entrepriseId): Collection
    {
        $avoirees = Facture::withoutGlobalScopes()
            ->where('factures.entreprise_id', $entrepriseId)
            ->whereRaw('factures.id in ('.Facture::FACTURES_AVOIREES_SQL.')', [Recouvrement::SEUIL_SOLDE])
            ->whereNotNull('factures.n_facture')->where('factures.n_facture', '!=', '')
            ->toBase()
            ->get(['factures.id', 'factures.n_facture', 'factures.montant']);

        $lignes = collect();

        foreach ($avoirees as $f) {
            $doubles = Facture::withoutGlobalScopes()
                ->where('factures.entreprise_id', $entrepriseId)
                ->where('factures.id', '!=', $f->id)
                ->where('factures.n_facture', $f->n_facture)
                ->whereBetween('factures.montant', [montant_de($f->montant) - 0.00005, montant_de($f->montant) + 0.00005])
                ->avecHistoriqueDeReglement()
                ->horsAvoirs()
                ->avecResteAEncaisser()
                ->avecEncaisseEtAvoirs()
                ->get();

            foreach ($doubles as $d) {
                $lignes->push([
                    (string) $f->id, (string) $d->id, (string) $f->n_facture,
                    montant_nombre(montant_de($f->montant)), $d->tiersPayant(), montant_nombre(Recouvrement::reste($d)),
                ]);
            }
        }

        return $lignes;
    }
}
