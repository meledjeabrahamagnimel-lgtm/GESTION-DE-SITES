<?php

namespace Modules\Noyau\IA\Actions;

use App\Models\User;
use Modules\Noyau\Comptabilite\Services\AccesALaComptabilite;
use Modules\Noyau\Comptabilite\Services\PropositionsDEcrituresIA;
use Modules\Noyau\IA\Contrats\ActionConfirmable;
use Modules\Noyau\IA\Modeles\PropositionEcritureIA;
use Modules\Noyau\IA\Services\RefusDAction;

/**
 * Rejeter un groupe d'écritures proposé — le bouton « Rejeter » de « Propositions IA » (26/11), par le
 * connecteur MCP (01/12). Même règle qu'à l'écran : proposer (`comptabilite.imputer_ia`) suffit pour
 * écarter, confirmer (`comptabilite.generer`) aussi (`PropositionsDEcrituresIA::rejeter`). Rien n'est
 * écrit au journal ni effacé : la proposition passe « rejetée », en un temps.
 */
final class RejeterUneEcritureProposee implements ActionConfirmable
{
    public function nom(): string
    {
        return 'rejeter_ecriture_proposee';
    }

    public function description(): string
    {
        return 'Écarte un groupe d\'écritures proposé et encore en attente (outil lire_pour_agir, quoi=ecritures_proposees). Rien n\'est écrit au journal.';
    }

    public function parametres(): array
    {
        return ['type' => 'object', 'properties' => ['proposition_id' => ['type' => 'integer']], 'required' => ['proposition_id']];
    }

    public function autorisee(User $compte): bool
    {
        return PropositionsDEcrituresIA::disponible()
            && (AccesALaComptabilite::peut($compte, 'generer') || AccesALaComptabilite::peut($compte, 'imputer_ia'));
    }

    public function preparer(User $compte, array $p): array
    {
        $proposition = PropositionEcritureIA::query()->where('entreprise_id', (int) $compte->entreprise_id)->find((int) ($p['proposition_id'] ?? 0));

        if ($proposition === null || $proposition->statut !== PropositionEcritureIA::PROPOSEE) {
            throw new RefusDAction('ce groupe n\'est pas une proposition en attente de votre entreprise.');
        }

        return ['titre' => 'Rejeter le groupe proposé n°'.$proposition->id.' : '.$proposition->libelle, 'lignes' => [
            ['libelle' => 'Proposition', 'avant' => 'en attente, '.montant_nombre($proposition->total).' F', 'apres' => 'rejetée'],
        ]];
    }

    public function executer(User $compte, array $p): string
    {
        PropositionsDEcrituresIA::rejeter($compte, (int) ($p['proposition_id'] ?? 0));

        return 'Groupe n°'.(int) ($p['proposition_id'] ?? 0).' rejeté.';
    }
}
