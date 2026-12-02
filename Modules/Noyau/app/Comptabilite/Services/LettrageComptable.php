<?php

namespace Modules\Noyau\Comptabilite\Services;

use App\Models\User;
use App\Support\SchemaDisponible;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Noyau\Comptabilite\Modeles\LigneComptable;
use Modules\Noyau\Comptabilite\Modeles\OperationComptable;
use Modules\Noyau\Exploitation\Services\PlanComptable;
use Modules\Noyau\IA\Services\RefusDAction;

/**
 * Le lettrage : rapprocher une facture du règlement qui la solde — 01/12.
 *
 * Repris de SELFLOW (`LettrageService`), avec ses deux règles qui ne se négocient pas :
 * - **un lettrage équilibre** : sur le compte du tiers, les débits égalent les crédits — ici au
 *   dix-millième, sans la tolérance d'un centime de SELFLOW (on n'arrondit rien, règle du 24/11) ;
 *   un règlement partiel se lettre quand le solde est atteint, pas avant ;
 * - **un lettrage ne se réécrit pas** : on le défait, on recommence. Le code (A, B… Z, AA) n'est
 *   jamais réattribué.
 *
 * Ici une ligne ne porte qu'un compte (modèle de COMPTAFLOW) : on lettre des **lignes** du compte
 * collectif client (411000) ou fournisseur (401000), d'un **même tiers**, dans des opérations
 * **au journal** (validées). L'IA peut proposer un lettrage (`ProposerUnLettrage`) ; une personne
 * le confirme ; c'est le même service qui le pose.
 */
final class LettrageComptable
{
    public static function disponible(): bool
    {
        return SchemaDisponible::table('lettrages_comptables') && SchemaDisponible::colonne('lignes_comptables', 'lettrage_id');
    }

    /** @return list<string> les comptes collectifs qui se lettrent */
    public static function comptesLettrables(int $entrepriseId): array
    {
        $plan = PlanComptable::pourLEntreprise($entrepriseId);

        return array_values(array_unique(array_filter([$plan['clients']['numero'] ?? '411000', $plan['fournisseurs']['numero'] ?? '401000'])));
    }

    /** Les lignes ouvertes (non lettrées) des comptes de tiers, au journal. */
    public static function ouvertes(int $entrepriseId, ?string $compteTiers = null)
    {
        return self::base($entrepriseId, $compteTiers)->orderBy('o.date_operation')->orderBy('l.id')
            ->select('l.*', 'o.date_operation', 'o.reference_document', 'o.numero_saisie', 'o.nature');
    }

    private static function base(int $entrepriseId, ?string $compteTiers = null)
    {
        $requete = LigneComptable::query()->from('lignes_comptables as l')
            ->join('operations_comptables as o', 'o.id', '=', 'l.operation_id')
            ->where('l.entreprise_id', $entrepriseId)->where('o.entreprise_id', $entrepriseId)
            ->whereIn('l.compte', self::comptesLettrables($entrepriseId))
            ->whereNotNull('l.compte_tiers')->whereNull('l.lettrage_id');
        ValidationDesOperations::auJournal($requete, 'o');

        return $requete->when($compteTiers, fn ($q) => $q->where('l.compte_tiers', $compteTiers));
    }

    /** @return Collection<int, object> tiers => nombre de lignes ouvertes et solde */
    public static function tiersOuverts(int $entrepriseId): Collection
    {
        return self::base($entrepriseId)->toBase()
            ->leftJoin('tiers_comptables as t', fn ($j) => $j->on('t.numero', '=', 'l.compte_tiers')->where('t.entreprise_id', $entrepriseId))
            ->groupBy('l.compte_tiers', 'l.compte', 't.nom')
            ->selectRaw('l.compte_tiers, l.compte, t.nom, count(*) as n')->orderBy('l.compte_tiers')->get();
    }

    /**
     * Les rapprochements évidents : sur un même tiers, une ligne au débit et une au crédit du même
     * montant exact — la même référence d'abord. Une ligne ne sert qu'une fois.
     *
     * @return list<array{compte_tiers: string, debit: int, credit: int, montant: string, references: string}>
     */
    public static function propositions(int $entrepriseId, int $limite = 30): array
    {
        $parTiers = self::ouvertes($entrepriseId)->get()->groupBy('compte_tiers');
        $propositions = [];

        foreach ($parTiers as $tiers => $lignes) {
            $debits = $lignes->filter(fn ($l) => Montants::unites($l->debit) > 0)->values();
            $credits = $lignes->filter(fn ($l) => Montants::unites($l->credit) > 0)->values();
            $pris = [];
            // La même référence d'abord, puis le même montant seul.
            foreach ([true, false] as $memeReference) {
                foreach ($debits as $d) {
                    if (isset($pris[$d->id])) {
                        continue;
                    }
                    $c = $credits->first(fn ($c) => ! isset($pris[$c->id]) && Montants::unites($c->credit) === Montants::unites($d->debit)
                        && (! $memeReference || $c->reference_document === $d->reference_document));
                    if ($c) {
                        $pris[$d->id] = $pris[$c->id] = true;
                        $propositions[] = ['compte_tiers' => (string) $tiers, 'debit' => (int) $d->id, 'credit' => (int) $c->id,
                            'montant' => Montants::texte(Montants::unites($d->debit)), 'references' => trim($d->reference_document.' ↔ '.$c->reference_document)];
                        if (count($propositions) >= $limite) {
                            return $propositions;
                        }
                    }
                }
            }
        }

        return $propositions;
    }

    /**
     * Le contrôle d'un lettrage, sans rien écrire.
     *
     * @param  list<int>  $ids
     * @return array{lignes: Collection<int, LigneComptable>, compte: string, compte_tiers: string, montant: int}
     *
     * @throws RefusDAction
     */
    public static function verifier(int $entrepriseId, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) < 2 || count($ids) > 100) {
            throw new RefusDAction('un lettrage rapproche de 2 à 100 lignes : une pièce et son règlement au moins.');
        }

        $lignes = LigneComptable::query()->where('entreprise_id', $entrepriseId)->whereIn('id', $ids)->get();
        if ($lignes->count() !== count($ids)) {
            throw new RefusDAction('une ligne n\'existe pas dans votre entreprise.');
        }
        if ($deja = $lignes->whereNotNull('lettrage_id')->pluck('id')->all()) {
            throw new RefusDAction('ligne(s) déjà lettrée(s) (n° '.implode(', ', $deja).') : défaites le lettrage existant d\'abord.');
        }
        if ($lignes->pluck('compte')->unique()->count() !== 1 || ! in_array($lignes->first()->compte, self::comptesLettrables($entrepriseId), true)) {
            throw new RefusDAction('un lettrage se fait sur un seul compte de tiers (client ou fournisseur).');
        }
        if ($lignes->pluck('compte_tiers')->unique()->count() !== 1 || $lignes->first()->compte_tiers === null) {
            throw new RefusDAction('un lettrage rapproche les lignes d\'un même tiers.');
        }

        $operations = OperationComptable::withoutGlobalScopes()->where('entreprise_id', $entrepriseId)->whereIn('id', $lignes->pluck('operation_id'))->get();
        if ($operations->contains(fn ($o) => ! ValidationDesOperations::estAuJournal($o))) {
            throw new RefusDAction('une ligne appartient à une opération qui n\'est pas encore au journal : validez-la d\'abord.');
        }

        $debit = $lignes->sum(fn ($l) => Montants::unites($l->debit));
        $credit = $lignes->sum(fn ($l) => Montants::unites($l->credit));
        if ($debit !== $credit) {
            throw new RefusDAction('un lettrage équilibre : débit '.Montants::texte($debit).', crédit '.Montants::texte($credit)
                .', écart '.Montants::texte(abs($debit - $credit)).'. Un règlement partiel se lettre quand le solde est atteint.');
        }

        return ['lignes' => $lignes, 'compte' => (string) $lignes->first()->compte, 'compte_tiers' => (string) $lignes->first()->compte_tiers, 'montant' => $debit];
    }

    /**
     * Poser un lettrage : `comptabilite.generer`, contrôles rejoués sous verrou.
     *
     * @param  list<int>  $ids
     *
     * @throws RefusDAction
     */
    public static function lettrer(User $compte, array $ids, bool $parIA = false): object
    {
        abort_unless(AccesALaComptabilite::peut($compte, 'generer'), 403, 'Lettrer demande l\'habilitation comptabilite.generer.');
        abort_unless(self::disponible(), 404);
        $entrepriseId = (int) $compte->entreprise_id;

        return DB::transaction(function () use ($compte, $ids, $parIA, $entrepriseId) {
            LigneComptable::query()->where('entreprise_id', $entrepriseId)->whereIn('id', $ids)->lockForUpdate()->get();
            $v = self::verifier($entrepriseId, $ids);

            $id = DB::table('lettrages_comptables')->insertGetId([
                'entreprise_id' => $entrepriseId, 'code' => self::codeSuivant($entrepriseId), 'compte' => $v['compte'],
                'compte_tiers' => $v['compte_tiers'], 'montant' => Montants::texte($v['montant']), 'par_ia' => $parIA,
                'pose_par' => $compte->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            // Seules les lignes encore ouvertes : un second clic simultané ne lettre rien deux fois.
            $n = LigneComptable::query()->whereIn('id', $v['lignes']->pluck('id'))->whereNull('lettrage_id')->update(['lettrage_id' => $id]);
            if ($n !== $v['lignes']->count()) {
                throw new RefusDAction('une ligne vient d\'être lettrée ailleurs.');
            }

            $lettrage = DB::table('lettrages_comptables')->find($id);
            activity()->causedBy($compte)->withProperties(['lettrage' => $lettrage->code, 'lignes' => $v['lignes']->pluck('id')->all(), 'par' => $parIA ? 'assistant' : 'ecran'])
                ->log('Lettrage '.$lettrage->code.' posé sur '.$v['compte'].' / '.$v['compte_tiers'].($parIA ? ' par l\'assistant, confirmé par ' : ' par ').$compte->name);

            return $lettrage;
        });
    }

    public static function delettrer(User $compte, int $lettrageId): int
    {
        abort_unless(AccesALaComptabilite::peut($compte, 'generer'), 403);
        $entrepriseId = (int) $compte->entreprise_id;
        $lettrage = DB::table('lettrages_comptables')->where('entreprise_id', $entrepriseId)->where('id', $lettrageId)->first();
        abort_unless($lettrage, 404);

        return DB::transaction(function () use ($lettrage, $compte) {
            $n = LigneComptable::query()->where('lettrage_id', $lettrage->id)->update(['lettrage_id' => null]);
            // La ligne du lettrage reste (son code n'est pas réattribué) ; elle ne retient plus de ligne.
            DB::table('lettrages_comptables')->where('id', $lettrage->id)->update(['montant' => 0, 'updated_at' => now()]);
            activity()->causedBy($compte)->log('Lettrage '.$lettrage->code.' défait par '.$compte->name);

            return $n;
        });
    }

    /** A, B… Z, AA, AB… — le suivant du plus grand déjà donné, jamais réattribué. */
    private static function codeSuivant(int $entrepriseId): string
    {
        $n = DB::table('lettrages_comptables')->where('entreprise_id', $entrepriseId)->count();
        $code = '';
        for ($i = $n; $i >= 0; $i = intdiv($i, 26) - 1) {
            $code = chr(65 + $i % 26).$code;
        }

        return $code;
    }
}
