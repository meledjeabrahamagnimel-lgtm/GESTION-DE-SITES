<?php

namespace Modules\Noyau\Comptabilite\Services;

use App\Models\User;
use App\Support\SchemaDisponible;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Noyau\Comptabilite\Modeles\LigneComptable;
use Modules\Noyau\Comptabilite\Modeles\OperationComptable;
use Modules\Noyau\Exploitation\Services\PlanComptable;
use Modules\Noyau\IA\Services\RefusDAction;

/**
 * Une opération n'entre au journal que validée par une personne — 01/12.
 *
 * « Générer devient une page d'imputation par opération, sur le modèle de SELFLOW : chaque compte
 * proposé et modifiable, un bouton Valider par opération ; rien n'entre au journal sans
 * validation. » Le moteur (`GenerateurDEcritures`) **propose** ; une personne habilitée
 * (`comptabilite.generer`, le geste qui écrit les opérations) choisit les comptes et valide ; seule
 * une opération validée paraît au journal et part vers COMPTAFLOW.
 *
 * **Ce qui compte au journal** : une opération validée ; une contre-passation (elle annule ce qui
 * est déjà parti, elle n'a rien à décider) ; et une opération déjà envoyée avant ce chantier — elle
 * est chez COMPTAFLOW, la cacher ici ferait diverger les deux livres. Aucune donnée existante n'est
 * réécrite pour cela : la règle se lit (`auJournal`).
 *
 * **Une seule source fait foi** (`verrous_ecritures`) : une pièce (facture, sortie de caisse, FNE…)
 * s'écrit par la règle **ou** par l'IA, jamais les deux. Le premier qui valide pose le verrou —
 * la contrainte unique le tient même entre deux clics simultanés — et l'autre est refusé au
 * serveur ; un brouillon de la règle couvert par l'IA n'est plus proposé.
 *
 * Changer un compte ne touche jamais un montant : l'équilibre est gardé par construction, et
 * revérifié. Le compte proposé par la règle est gardé à côté (`compte_propose`) : l'écran montre
 * les deux, et une régénération reprend le choix au lieu de l'écraser.
 */
final class ValidationDesOperations
{
    /** Les sources du moteur, et la table qui porte chacune — celles de `GenerateurDEcritures::sourcesDisparues`. */
    public const SOURCES = [
        'suivi' => 'factures_fournisseurs', 'fne' => 'factures_fne', 'reglement_fournisseur' => 'reglements_fournisseur',
        'caisse' => 'mouvements_caisse', 'charge' => 'charges', 'facture' => 'factures', 'encaissement' => 'encaissements',
    ];

    public const REGLE = 'regle';

    public const IA = 'ia';

    public static function disponible(): bool
    {
        return SchemaDisponible::colonne('operations_comptables', 'validee_le') && SchemaDisponible::table('verrous_ecritures');
    }

    /**
     * Les opérations au journal : validées, contre-passations, ou déjà parties vers COMPTAFLOW.
     * Sans la migration du 01/12, tout ce qui est généré y est, comme avant.
     */
    public static function auJournal(Builder|\Illuminate\Database\Query\Builder $requete, string $table = 'operations_comptables'): Builder|\Illuminate\Database\Query\Builder
    {
        if (! self::disponible()) {
            return $requete;
        }

        return $requete->where(fn ($q) => $q->whereNotNull($table.'.validee_le')
            ->orWhere($table.'.est_contrepassation', true)
            ->orWhere($table.'.statut_deversement', '!=', 'non_envoyee'));
    }

    /** Les propositions de la règle qui attendent une décision : ni validées, ni parties, ni annulées. */
    public static function aValider(Builder|\Illuminate\Database\Query\Builder $requete, string $table = 'operations_comptables'): Builder|\Illuminate\Database\Query\Builder
    {
        return $requete->where($table.'.est_contrepassation', false)
            ->where($table.'.statut', '!=', OperationComptable::CONTREPASSEE)
            ->when(self::disponible(), fn ($q) => $q->whereNull($table.'.validee_le'))
            ->where($table.'.statut_deversement', 'non_envoyee');
    }

    public static function estAuJournal(OperationComptable $operation): bool
    {
        return ! self::disponible() || $operation->validee_le !== null || $operation->est_contrepassation
            || $operation->statut_deversement !== 'non_envoyee';
    }

    /** Le verrou d'une source, s'il y en a un. */
    public static function verrou(int $entrepriseId, string $source, int $sourceId): ?object
    {
        return self::disponible() ? DB::table('verrous_ecritures')->where('entreprise_id', $entrepriseId)
            ->where('source', $source)->where('source_id', $sourceId)->first() : null;
    }

    /** @return array<string, object> « source:id » => verrou, pour une liste d'opérations à l'écran */
    public static function verrous(int $entrepriseId, string $origine): array
    {
        if (! self::disponible()) {
            return [];
        }

        return DB::table('verrous_ecritures')->where('entreprise_id', $entrepriseId)->where('origine', $origine)->get()
            ->keyBy(fn ($v) => $v->source.':'.$v->source_id)->all();
    }

    /**
     * Valider une opération proposée par la règle : elle entre au journal.
     *
     * @throws RefusDAction
     */
    public static function valider(User $compte, int $id): OperationComptable
    {
        abort_unless(AccesALaComptabilite::peut($compte, 'generer'), 403, 'Valider une opération demande l\'habilitation comptabilite.generer.');
        abort_unless(self::disponible(), 404);
        $entrepriseId = (int) $compte->entreprise_id;

        return DB::transaction(function () use ($compte, $id, $entrepriseId) {
            $operation = self::sienne($entrepriseId, $id, true);

            if ($operation->validee_le !== null) {
                throw new RefusDAction('l\'opération n°'.$operation->numero_saisie.' est déjà validée.');
            }
            if ($operation->est_contrepassation || $operation->statut === OperationComptable::CONTREPASSEE) {
                throw new RefusDAction('une opération contre-passée ne se valide pas.');
            }
            if ($operation->statut !== OperationComptable::PRETE) {
                throw new RefusDAction('l\'opération n°'.$operation->numero_saisie.' attend une donnée : '.($operation->motif ?: 'à vérifier').'.');
            }
            self::verifierLEquilibre($operation);

            if (array_key_exists($operation->source, self::SOURCES)) {
                self::poserLeVerrou($entrepriseId, $operation->source, (int) $operation->source_id, self::REGLE, $compte, operationId: $operation->id);
            }

            $operation->forceFill(['validee_le' => now(), 'validee_par' => $compte->id])->save();

            activity()->causedBy($compte)->performedOn($operation)
                ->withProperties(['comptes' => $operation->lignes->pluck('compte')->all()])
                ->log('Opération comptable n°'.$operation->numero_saisie.' validée au journal par '.$compte->name);

            return $operation;
        });
    }

    /**
     * La validation groupée : chaque opération passe par `valider()` ; un refus n'arrête pas les autres.
     *
     * @param  list<int>  $ids  relus en base, jamais crus du navigateur
     * @return array{validees: int, refus: list<string>}
     */
    public static function validerPlusieurs(User $compte, array $ids): array
    {
        abort_unless(AccesALaComptabilite::peut($compte, 'generer'), 403);
        $bilan = ['validees' => 0, 'refus' => []];

        foreach (array_unique(array_map('intval', $ids)) as $id) {
            try {
                self::valider($compte, $id);
                $bilan['validees']++;
            } catch (RefusDAction $e) {
                $bilan['refus'][] = 'n°'.$id.' : '.$e->getMessage();
            }
        }

        return $bilan;
    }

    /**
     * Le contrôle d'un changement de comptes, sans rien écrire : rejoué à l'écriture.
     *
     * @param  array<int|string, string>  $changements  rang de la ligne => compte choisi
     * @return array{operation: OperationComptable, lignes: list<array{rang: int, avant: string, apres: string, libelle: string}>}
     *
     * @throws RefusDAction
     */
    public static function preparerLeChangement(int $entrepriseId, int $id, array $changements): array
    {
        $operation = self::sienne($entrepriseId, $id);

        if (self::disponible() && $operation->validee_le !== null) {
            throw new RefusDAction('l\'opération n°'.$operation->numero_saisie.' est validée : ses comptes ne se changent plus.');
        }
        if ($operation->statut_deversement !== 'non_envoyee' || $operation->est_contrepassation || $operation->statut === OperationComptable::CONTREPASSEE) {
            throw new RefusDAction('l\'opération n°'.$operation->numero_saisie.' est déjà partie ou annulée : elle se contre-passe, ses comptes ne se changent pas.');
        }
        if ($operation->lignes->isEmpty()) {
            throw new RefusDAction('l\'opération n°'.$operation->numero_saisie.' n\'a pas encore de lignes : '.($operation->motif ?: 'donnée manquante').'.');
        }
        if ($changements === [] || count($changements) > 40) {
            throw new RefusDAction('donnez de 1 à 40 lignes à changer.');
        }

        $plan = self::comptesDuPlan($entrepriseId);
        $resultat = [];

        foreach ($changements as $rang => $compte) {
            $ligne = $operation->lignes->firstWhere('rang', (int) $rang);
            $compte = trim((string) $compte);

            if ($ligne === null) {
                throw new RefusDAction('l\'opération n°'.$operation->numero_saisie.' n\'a pas de ligne '.(int) $rang.'.');
            }
            if (! preg_match('/^\d{6}$/', $compte) || ! isset($plan[$compte])) {
                throw new RefusDAction('le compte « '.$compte.' » n\'est pas au plan de l\'entreprise (6 chiffres, écran Paramétrage).');
            }
            // Une ligne de tiers reste sur son compte collectif : le tiers ne se porte pas ailleurs.
            if ($ligne->compte_tiers !== null && $compte !== $ligne->compte) {
                throw new RefusDAction('la ligne '.$ligne->rang.' porte le tiers '.$ligne->compte_tiers.' : elle reste sur son compte collectif '.$ligne->compte.'.');
            }
            if ($compte !== $ligne->compte) {
                $resultat[] = ['rang' => (int) $ligne->rang, 'avant' => (string) $ligne->compte, 'apres' => $compte, 'libelle' => (string) $ligne->libelle];
            }
        }

        if ($resultat === []) {
            throw new RefusDAction('aucun compte ne change.');
        }

        return ['operation' => $operation, 'lignes' => $resultat];
    }

    /**
     * Changer le compte de lignes d'une opération proposée, jamais un montant.
     *
     * @param  array<int|string, string>  $changements  rang => compte
     *
     * @throws RefusDAction
     */
    public static function changerLesComptes(User $compte, int $id, array $changements, bool $parIA = false): OperationComptable
    {
        abort_unless(AccesALaComptabilite::peut($compte, 'generer'), 403, 'Changer un compte demande l\'habilitation comptabilite.generer.');
        $entrepriseId = (int) $compte->entreprise_id;

        return DB::transaction(function () use ($compte, $id, $changements, $parIA, $entrepriseId) {
            // Relu sous verrou : une validation ou un envoi entre-temps l'emporte.
            self::sienne($entrepriseId, $id, true);
            $prevu = self::preparerLeChangement($entrepriseId, $id, $changements);
            $operation = $prevu['operation'];

            foreach ($prevu['lignes'] as $l) {
                $ligne = $operation->lignes->firstWhere('rang', $l['rang']);
                $ligne->forceFill(array_filter([
                    'compte' => $l['apres'],
                    // Le compte de la règle, gardé une fois : un second changement ne l'efface pas.
                    'compte_propose' => SchemaDisponible::colonne('lignes_comptables', 'compte_propose') ? ($ligne->compte_propose ?? $l['avant']) : null,
                ], fn ($v) => $v !== null))->save();
            }

            $operation->load('lignes');
            self::verifierLEquilibre($operation);
            // Un compte venu du plan est à 6 chiffres : le motif « compte non paramétré » tombe s'il était le seul.
            if ($operation->statut === OperationComptable::A_VERIFIER && $operation->motif === 'Un compte n’est pas paramétré sur 6 chiffres.'
                && $operation->lignes->every(fn ($l) => preg_match('/^\d{6}$/', (string) $l->compte))) {
                $operation->forceFill(['statut' => OperationComptable::PRETE, 'motif' => null])->save();
            }

            activity()->causedBy($compte)->performedOn($operation)
                ->withProperties(['changements' => $prevu['lignes'], 'par' => $parIA ? 'assistant' : 'ecran'])
                ->log('Comptes de l\'opération n°'.$operation->numero_saisie.' changés'.($parIA ? ' par l\'assistant, confirmé par ' : ' par ').$compte->name);

            return $operation;
        });
    }

    /**
     * Le verrou d'une source : posé par le premier qui la fait valoir, refusé à l'autre origine.
     *
     * @throws RefusDAction
     */
    public static function poserLeVerrou(int $entrepriseId, string $source, int $sourceId, string $origine, User $compte,
        ?int $operationId = null, ?int $propositionId = null): void
    {
        $existant = self::verrou($entrepriseId, $source, $sourceId);

        if ($existant !== null && $existant->origine !== $origine) {
            throw new RefusDAction(self::phraseDuVerrou($existant, $source, $sourceId));
        }

        if ($existant !== null) {
            DB::table('verrous_ecritures')->where('id', $existant->id)->update(array_filter([
                'operation_id' => $operationId, 'proposition_id' => $propositionId, 'updated_at' => now(),
            ], fn ($v) => $v !== null));

            return;
        }

        try {
            DB::table('verrous_ecritures')->insert([
                'entreprise_id' => $entrepriseId, 'source' => $source, 'source_id' => $sourceId, 'origine' => $origine,
                'operation_id' => $operationId, 'proposition_id' => $propositionId, 'pose_par' => $compte->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException) {
            // Un autre clic a posé le verrou entre la lecture et l'écriture : c'est lui qui fait foi.
            $existant = self::verrou($entrepriseId, $source, $sourceId);
            if ($existant === null || $existant->origine !== $origine) {
                throw new RefusDAction($existant ? self::phraseDuVerrou($existant, $source, $sourceId) : 'la source '.$source.' n°'.$sourceId.' est en cours d\'écriture ailleurs.');
            }
        }
    }

    /**
     * Ce qui interdit à l'IA d'écrire une source : la règle l'a déjà validée, ou l'opération de la
     * règle est déjà partie vers COMPTAFLOW (avant ce chantier, sans verrou).
     */
    public static function refusPourLIA(int $entrepriseId, string $source, int $sourceId): ?string
    {
        if (! array_key_exists($source, self::SOURCES)) {
            return 'la source « '.$source.' » n\'existe pas (attendu : '.implode(', ', array_keys(self::SOURCES)).').';
        }
        if (! DB::table(self::SOURCES[$source])->where('entreprise_id', $entrepriseId)->where('id', $sourceId)->exists()) {
            return 'la pièce '.$source.' n°'.$sourceId.' n\'existe pas dans votre entreprise.';
        }

        $verrou = self::verrou($entrepriseId, $source, $sourceId);
        if ($verrou !== null && $verrou->origine === self::REGLE) {
            return self::phraseDuVerrou($verrou, $source, $sourceId);
        }

        $partie = self::auJournal(OperationComptable::withoutGlobalScopes()->where('entreprise_id', $entrepriseId)
            ->where('source', $source)->where('source_id', $sourceId)->where('est_contrepassation', false)
            ->where('statut', '!=', OperationComptable::CONTREPASSEE))->first();

        return $partie ? 'la pièce '.$source.' n°'.$sourceId.' est déjà au journal par la règle (opération n°'.$partie->numero_saisie.') : une seule source fait foi.' : null;
    }

    /**
     * L'IA écrit la source : son brouillon de la règle, jamais validé ni envoyé, disparaît ; la
     * règle ne le reproposera plus (`GenerateurDEcritures` lit les verrous « ia »).
     */
    public static function retirerLeBrouillonDeLaRegle(int $entrepriseId, string $source, int $sourceId): void
    {
        self::aValider(OperationComptable::withoutGlobalScopes()->where('entreprise_id', $entrepriseId)
            ->where('source', $source)->where('source_id', $sourceId))->get()->each->delete();
    }

    /** @return array<string, string> numéro => intitulé, les comptes (pas les journaux) du plan de l'entreprise */
    public static function comptesDuPlan(int $entrepriseId): array
    {
        $comptes = [];
        foreach (PlanComptable::pourLEntreprise($entrepriseId) as $cle => $p) {
            if (PlanComptable::type($cle) === 'compte') {
                $comptes[$p['numero']] ??= $p['libelle'];
            }
        }
        ksort($comptes, SORT_STRING);

        return $comptes;
    }

    private static function phraseDuVerrou(object $verrou, string $source, int $sourceId): string
    {
        return $verrou->origine === self::IA
            ? 'la pièce '.$source.' n°'.$sourceId.' est déjà écrite par l\'IA (proposition n°'.$verrou->proposition_id.') : une seule source fait foi.'
            : 'la pièce '.$source.' n°'.$sourceId.' est déjà validée par la règle (opération '.($verrou->operation_id ? 'n°'.$verrou->operation_id : 'générée').') : une seule source fait foi.';
    }

    /** @throws RefusDAction */
    private static function verifierLEquilibre(OperationComptable $operation): void
    {
        $debit = $operation->lignes->sum(fn (LigneComptable $l) => Montants::unites($l->debit));
        $credit = $operation->lignes->sum(fn (LigneComptable $l) => Montants::unites($l->credit));

        if ($debit !== $credit || $debit === 0) {
            throw new RefusDAction('l\'opération n°'.$operation->numero_saisie.' n\'est pas équilibrée : débit '.Montants::texte($debit).', crédit '.Montants::texte($credit).'.');
        }
    }

    /** L'opération de l'entreprise du compte, ou 404 : celle d'une autre n'existe pas pour lui. */
    private static function sienne(int $entrepriseId, int $id, bool $verrouiller = false): OperationComptable
    {
        $requete = OperationComptable::withoutGlobalScopes()->with('lignes')->where('entreprise_id', $entrepriseId);

        return ($verrouiller ? $requete->lockForUpdate() : $requete)->findOrFail($id);
    }
}
