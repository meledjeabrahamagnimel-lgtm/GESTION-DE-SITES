<?php

namespace Modules\Noyau\Comptabilite\Services;

use App\Support\SchemaDisponible;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Noyau\Comptabilite\Modeles\OperationComptable;
use Modules\Noyau\Exploitation\Modeles\Facture;

/**
 * Ce que montre la page d'imputation par opération — 01/12.
 *
 * Sur le modèle de SELFLOW : la page Facture y montre, article par article, le compte qu'imputera
 * l'écriture — proposé par la chaîne article → rayon → configuration (`ImputationService`), et
 * modifiable — et la facture reçue de la DGI passe en écriture **en priorité** sur les achats saisis
 * (`EcritureFactureRecueService`, règle du 06/10/2026). Ici, une opération par pièce, ses lignes
 * proposées par la règle (`GenerateurDEcritures`), chaque compte modifiable dans le plan, et un
 * bouton Valider.
 *
 * Deux parties : **les ventes** (une ligne par facture du chiffre d'affaires, `duChiffreDAffaires`,
 * même sans proposition encore ; puis les encaissements) et **les charges**, par onglet — les FNE
 * d'abord (les achats réels, certifiés), puis les catégories de la caisse (`CategorieDeSortie`).
 *
 * Tout se lit dans l'entreprise du compte, jamais d'un paramètre ; une opération écrite par l'IA
 * (source `ia`) n'est pas ici : elle a été confirmée dans l'Assistant IA.
 */
final class ImputationParOperation
{
    /** Les onglets, dans l'ordre de la page : partie => [clé => intitulé]. */
    public const ONGLETS = [
        'ventes' => ['ventes' => 'Factures du CA', 'encaissements' => 'Encaissements'],
        'charges' => [
            'fne' => 'FNE (achats normalisés)',
            'salaires' => 'Salaires & personnel',
            'fonctionnement' => 'Fonctionnement',
            'pieces' => 'Achats pièces',
            'impots' => 'Impôts',
            'taxes' => 'Taxes & frais administratifs',
            'autres' => 'Autres décaissements',
        ],
    ];

    public const ETATS = ['a_valider' => 'À valider', 'validees' => 'Validées (au journal)', 'toutes' => 'Toutes'];

    public function __construct(private readonly int $entrepriseId, private readonly int $annee) {}

    public static function partieDe(string $onglet): string
    {
        return isset(self::ONGLETS['ventes'][$onglet]) ? 'ventes' : 'charges';
    }

    public static function ongletValide(string $onglet): bool
    {
        return isset(self::ONGLETS['ventes'][$onglet]) || isset(self::ONGLETS['charges'][$onglet]);
    }

    /**
     * L'onglet d'une opération, en SQL : la colonne posée à la génération, sinon (opération d'avant le
     * 01/12) la nature de sa source — le prochain « Proposer pour toute la période » la range.
     */
    public static function rubriqueSql(string $table = 'operations_comptables'): string
    {
        $parSource = "case {$table}.source when 'facture' then 'ventes' when 'encaissement' then 'encaissements' when 'fne' then 'fne' "
            ."when 'suivi' then 'pieces' when 'reglement_fournisseur' then 'pieces' else 'autres' end";

        return SchemaDisponible::colonne('operations_comptables', 'rubrique') ? "coalesce({$table}.rubrique, {$parSource})" : $parSource;
    }

    /** Les opérations de la règle de l'exercice, vivantes (ni contre-passées ni contre-passations). */
    public function operations(): Builder
    {
        return OperationComptable::withoutGlobalScopes()
            ->where('operations_comptables.entreprise_id', $this->entrepriseId)
            ->whereYear('operations_comptables.date_operation', $this->annee)
            ->whereIn('operations_comptables.source', array_keys(ValidationDesOperations::SOURCES))
            ->where('operations_comptables.est_contrepassation', false)
            ->where('operations_comptables.statut', '!=', OperationComptable::CONTREPASSEE);
    }

    public function filtrerParEtat(Builder $requete, string $etat): Builder
    {
        return match ($etat) {
            'a_valider' => ValidationDesOperations::aValider($requete),
            'validees' => ValidationDesOperations::auJournal($requete),
            default => $requete,
        };
    }

    /** Les opérations d'un onglet de charges, ou des encaissements. */
    public function deLOnglet(string $onglet, string $etat, string $recherche = ''): Builder
    {
        $recherche = trim($recherche);

        return $this->filtrerParEtat($this->operations(), $etat)
            ->whereRaw(self::rubriqueSql().' = ?', [$onglet])
            ->when($recherche !== '', fn ($q) => $q->where(fn ($r) => $r
                ->where('reference_document', 'like', '%'.$recherche.'%')->orWhere('libelle', 'like', '%'.$recherche.'%')))
            ->orderBy('date_operation')->orderBy('numero_saisie');
    }

    /**
     * Les factures du chiffre d'affaires de l'exercice, chacune avec son opération si elle en a une —
     * une facture sans proposition se montre aussi, avec « Proposer ».
     */
    public function ventes(string $etat, string $recherche = ''): \Illuminate\Database\Query\Builder
    {
        return $this->piecesAvecLeurOperation(
            Facture::withoutGlobalScopes()->duChiffreDAffaires()->where('factures.entreprise_id', $this->entrepriseId)
                ->whereYear('factures.date', $this->annee)->toBase(),
            'factures', 'facture', $etat, $recherche, ['factures.n_facture', 'factures.numero', 'factures.client'],
        )->select('factures.id', 'factures.date', 'factures.n_facture', 'factures.numero', 'factures.client', 'factures.assureur',
            'factures.activite', 'factures.immatriculation', 'factures.montant', 'o.id as operation_id')
            ->orderBy('factures.date')->orderBy('factures.id');
    }

    /**
     * Les FNE de l'exercice, chacune avec l'opération qui la porte : la sienne (FNE seule) ou celle de
     * la pièce du suivi qu'elle certifie — une FNE ne fait jamais deux charges.
     */
    public function fne(string $etat, string $recherche = ''): ?\Illuminate\Database\Query\Builder
    {
        if (! SchemaDisponible::table('factures_fne')) {
            return null;
        }

        $requete = DB::table('factures_fne')->where('factures_fne.entreprise_id', $this->entrepriseId)
            ->whereYear('factures_fne.date_facture', $this->annee)
            ->leftJoin('operations_comptables as o', fn ($j) => $j->on('o.entreprise_id', '=', 'factures_fne.entreprise_id')
                ->where('o.est_contrepassation', false)->where('o.statut', '!=', OperationComptable::CONTREPASSEE)
                ->where(fn ($w) => $w->where(fn ($a) => $a->where('o.source', 'fne')->whereColumn('o.source_id', 'factures_fne.id'))
                    ->orWhere(fn ($b) => $b->where('o.source', 'suivi')->whereColumn('o.source_id', 'factures_fne.facture_fournisseur_id'))));

        $this->filtrerLaJointure($requete, $etat);
        $recherche = trim($recherche);

        return $requete
            ->when($recherche !== '', fn ($q) => $q->where(fn ($r) => $r->where('factures_fne.reference', 'like', '%'.$recherche.'%')
                ->orWhere('factures_fne.emetteur_nom', 'like', '%'.$recherche.'%')))
            ->select('factures_fne.id', 'factures_fne.reference', 'factures_fne.date_facture', 'factures_fne.emetteur_nom', 'factures_fne.emetteur_ncc',
                'factures_fne.montant_ttc', 'factures_fne.est_avoir', 'factures_fne.facture_fournisseur_id', 'o.id as operation_id')
            ->orderBy('factures_fne.date_facture')->orderBy('factures_fne.id');
    }

    /** @param  list<string>  $colonnesRecherche */
    private function piecesAvecLeurOperation(\Illuminate\Database\Query\Builder $requete, string $table, string $source, string $etat,
        string $recherche, array $colonnesRecherche): \Illuminate\Database\Query\Builder
    {
        $requete->leftJoin('operations_comptables as o', fn ($j) => $j->on('o.entreprise_id', '=', $table.'.entreprise_id')
            ->where('o.source', $source)->whereColumn('o.source_id', $table.'.id')
            ->where('o.est_contrepassation', false)->where('o.statut', '!=', OperationComptable::CONTREPASSEE));
        $this->filtrerLaJointure($requete, $etat);
        $recherche = trim($recherche);

        return $requete->when($recherche !== '', fn ($q) => $q->where(function ($r) use ($colonnesRecherche, $recherche) {
            foreach ($colonnesRecherche as $c) {
                $r->orWhere($c, 'like', '%'.$recherche.'%');
            }
        }));
    }

    /** « À valider » : sans opération encore, ou proposée et pas validée ; « validées » : au journal. */
    private function filtrerLaJointure(\Illuminate\Database\Query\Builder $requete, string $etat): void
    {
        if ($etat === 'a_valider') {
            $requete->where(fn ($q) => $q->whereNull('o.id')->orWhere(fn ($r) => ValidationDesOperations::aValider($r, 'o')));
        } elseif ($etat === 'validees') {
            $requete->whereNotNull('o.id');
            ValidationDesOperations::auJournal($requete, 'o');
        }
    }

    /** @return array<string, int> onglet => opérations prêtes qui attendent leur validation */
    public function aValiderParOnglet(): array
    {
        return ValidationDesOperations::aValider($this->operations())->where('statut', OperationComptable::PRETE)
            ->toBase()->selectRaw(self::rubriqueSql().' as onglet, count(*) as n')->groupByRaw(self::rubriqueSql())
            ->pluck('n', 'onglet')->map(fn ($n) => (int) $n)->all();
    }

    /** @param  list<int>  $ids  @return Collection<int, OperationComptable> */
    public function chargerLesOperations(array $ids): Collection
    {
        return OperationComptable::withoutGlobalScopes()->with('lignes')->where('entreprise_id', $this->entrepriseId)
            ->whereIn('id', $ids ?: [0])->get()->keyBy('id');
    }

    /** @param  iterable<OperationComptable>  $operations  @return array<string, string> numéro de tiers => nom */
    public function nomsDesTiers(iterable $operations): array
    {
        $numeros = [];
        foreach ($operations as $op) {
            foreach ($op->lignes as $l) {
                if ($l->compte_tiers) {
                    $numeros[$l->compte_tiers] = true;
                }
            }
        }

        return $numeros === [] ? [] : DB::table('tiers_comptables')->where('entreprise_id', $this->entrepriseId)
            ->whereIn('numero', array_keys($numeros))->pluck('nom', 'numero')->all();
    }

    /**
     * Ce qu'il faut savoir d'une opération de charge avant de la valider : la pièce qu'une sortie de
     * caisse paie déjà (anti-doublon), la FNE qui certifie une pièce du suivi.
     *
     * @param  iterable<OperationComptable>  $operations
     * @return array<int, string> opération => phrase
     */
    public function notes(iterable $operations): array
    {
        $notes = [];
        $portees = null;
        $fneDuSuivi = null;

        foreach ($operations as $op) {
            if ($op->source === 'caisse') {
                $portees ??= new PiecesDejaPortees($this->entrepriseId);
                $piece = $portees->de((int) $op->source_id);
                if ($piece !== null) {
                    $notes[$op->id] = $piece['texte'];
                } elseif ($op->nature === 'ReglementAchat') {
                    $notes[$op->id] = 'Sortie « fournisseurs » : un règlement 401 / caisse, pas une charge — la pièce du suivi ou la FNE porte la charge.';
                } elseif ($op->nature === 'VirementDeFonds') {
                    $notes[$op->id] = 'Versement ou transfert : l\'argent change de poche, ce n\'est pas une charge (585).';
                }
            } elseif ($op->source === 'suivi' && SchemaDisponible::table('factures_fne')) {
                $fneDuSuivi ??= DB::table('factures_fne')->where('entreprise_id', $this->entrepriseId)->whereNotNull('facture_fournisseur_id')
                    ->pluck('reference', 'facture_fournisseur_id');
                if (isset($fneDuSuivi[$op->source_id])) {
                    $notes[$op->id] = 'Pièce du suivi certifiée par la FNE n° '.$fneDuSuivi[$op->source_id].' : une seule charge, au détail certifié.';
                }
            } elseif ($op->source === 'reglement_fournisseur') {
                $notes[$op->id] = 'Règlement d\'une pièce du suivi : il solde le fournisseur (401), il ne fait pas de charge.';
            }
        }

        return $notes;
    }
}
