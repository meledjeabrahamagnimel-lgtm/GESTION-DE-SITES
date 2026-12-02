<?php

namespace Modules\Noyau\IA\Actions;

use App\Models\User;
use Modules\Noyau\Comptabilite\Services\AccesALaComptabilite;
use Modules\Noyau\Comptabilite\Services\ValidationDesOperations;
use Modules\Noyau\IA\Contrats\ActionConfirmable;

/**
 * Changer les numéros de compte d'une opération proposée par la règle — la page d'imputation
 * (01/12), par l'Assistant IA des écritures. Même service que le menu déroulant de l'écran
 * (`ValidationDesOperations::changerLesComptes`) : un compte du plan seulement, jamais un montant
 * (l'équilibre est gardé, et revérifié), une ligne de tiers reste sur son collectif, et une
 * opération validée ou envoyée ne se change plus. Demande `comptabilite.generer`, le geste de l'écran.
 */
final class ModifierLesComptesDUneEcriture implements ActionConfirmable
{
    public function nom(): string
    {
        return 'modifier_comptes_ecriture';
    }

    public function description(): string
    {
        return 'Change le numéro de compte de lignes d\'une opération proposée par la règle et pas encore validée (lue avec operations_a_valider). '
            .'Le compte doit être au plan de l\'entreprise ; les montants ne changent jamais ; une ligne de tiers (411000/401000 avec numéro de tiers) ne se change pas.';
    }

    public function parametres(): array
    {
        return ['type' => 'object', 'properties' => [
            'operation_id' => ['type' => 'integer', 'description' => 'L\'id lu avec operations_a_valider'],
            'changements' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'rang' => ['type' => 'integer', 'description' => 'Le rang de la ligne dans l\'opération'],
                'compte' => ['type' => 'string', 'description' => 'Compte à 6 chiffres du plan'],
            ], 'required' => ['rang', 'compte']]],
            'raison' => ['type' => 'string', 'description' => 'Pourquoi ce compte, d\'après quelle donnée lue'],
        ], 'required' => ['operation_id', 'changements']];
    }

    public function autorisee(User $compte): bool
    {
        return AccesALaComptabilite::peut($compte, 'generer') && ValidationDesOperations::disponible();
    }

    /** @return array<int, string> rang => compte */
    private function changements(array $p): array
    {
        $c = [];
        foreach ((array) ($p['changements'] ?? []) as $l) {
            if (is_array($l) && isset($l['rang'])) {
                $c[(int) $l['rang']] = (string) ($l['compte'] ?? '');
            }
        }

        return $c;
    }

    public function preparer(User $compte, array $p): array
    {
        $prevu = ValidationDesOperations::preparerLeChangement((int) $compte->entreprise_id, (int) ($p['operation_id'] ?? 0), $this->changements($p));
        $op = $prevu['operation'];

        return [
            'titre' => 'Changer les comptes de l\'opération n°'.$op->numero_saisie.' ('.$op->reference_document.')',
            'lignes' => array_map(fn ($l) => ['libelle' => 'Ligne '.$l['rang'].' · '.$l['libelle'], 'avant' => $l['avant'], 'apres' => $l['apres']], $prevu['lignes']),
            'avertissement' => trim('Les montants ne changent pas ; l\'opération restera à valider. '.mb_substr((string) ($p['raison'] ?? ''), 0, 300)),
        ];
    }

    public function executer(User $compte, array $p): string
    {
        $op = ValidationDesOperations::changerLesComptes($compte, (int) $p['operation_id'], $this->changements($p), parIA: true);

        return 'Comptes de l\'opération n°'.$op->numero_saisie.' changés ; elle reste à valider à la page d\'imputation.';
    }
}
