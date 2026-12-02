<?php

namespace Modules\Noyau\IA\Actions;

use App\Models\User;
use Modules\Noyau\Comptabilite\Services\AccesALaComptabilite;
use Modules\Noyau\Comptabilite\Services\Montants;
use Modules\Noyau\Comptabilite\Services\PropositionsDEcrituresIA;
use Modules\Noyau\IA\Contrats\ActionConfirmable;
use Modules\Noyau\IA\Modeles\PropositionEcritureIA;
use Modules\Noyau\IA\Outils\OutilsComptables;
use Modules\Noyau\IA\Services\RefusDAction;

/**
 * Confirmer un groupe d'écritures proposé — le bouton « Confirmer » de « Propositions IA » (module
 * Écritures, 26/11), par le connecteur MCP (01/12).
 *
 * Même habilitation (`comptabilite.generer`), même service (`PropositionsDEcrituresIA::confirmer`) qui
 * rejoue les contrôles du groupe et passe par le moteur des écritures, une seule fois. Une écriture
 * passée au journal ne s'efface plus que par contre-passation : le geste se fait en deux temps.
 */
final class ConfirmerUneEcritureProposee implements ActionConfirmable
{
    public function nom(): string
    {
        return 'confirmer_ecriture_proposee';
    }

    public function description(): string
    {
        return 'Confirme un groupe d\'écritures proposé (outil lire_pour_agir, quoi=ecritures_proposees) : il devient une opération du journal comptable, après les mêmes contrôles qu\'à l\'écran.';
    }

    public function parametres(): array
    {
        return ['type' => 'object', 'properties' => ['proposition_id' => ['type' => 'integer']], 'required' => ['proposition_id']];
    }

    public function autorisee(User $compte): bool
    {
        return AccesALaComptabilite::peut($compte, 'generer') && PropositionsDEcrituresIA::disponible();
    }

    private function proposition(User $compte, array $p): PropositionEcritureIA
    {
        $proposition = PropositionEcritureIA::query()->where('entreprise_id', (int) $compte->entreprise_id)->find((int) ($p['proposition_id'] ?? 0));

        if ($proposition === null) {
            throw new RefusDAction('cette proposition n\'existe pas dans votre entreprise.');
        }

        if ($proposition->statut !== PropositionEcritureIA::PROPOSEE) {
            throw new RefusDAction('ce groupe a déjà été traité.');
        }

        return $proposition;
    }

    public function preparer(User $compte, array $p): array
    {
        $proposition = $this->proposition($compte, $p);

        // Les contrôles de la confirmation, dès l'aperçu : un groupe que le plan refuse ne se montre pas comme passable.
        $groupe = OutilsComptables::verifierLeGroupe((int) $compte->entreprise_id, [
            'date' => $proposition->date_operation->toDateString(), 'journal' => $proposition->code_journal,
            'reference' => $proposition->reference, 'libelle' => $proposition->libelle, 'lignes' => $proposition->lignes,
        ]);

        $lignes = array_map(fn ($l) => ['libelle' => $l['compte'].($l['compte_tiers'] ? ' / '.$l['compte_tiers'] : '').' '.$l['libelle'], 'avant' => null,
            'apres' => (Montants::unites($l['debit']) > 0 ? 'débit '.montant_nombre($l['debit']) : 'crédit '.montant_nombre($l['credit'])).' F'], $groupe['lignes']);

        return ['titre' => 'Écrire au journal '.$groupe['journal'].' le groupe proposé n°'.$proposition->id.' : '.$groupe['libelle'].' ('.$groupe['date'].')',
            'lignes' => $lignes, 'avertissement' => 'Une fois écrite, l\'opération ne se retire que par contre-passation.'];
    }

    public function executer(User $compte, array $p): string
    {
        $proposition = PropositionsDEcrituresIA::confirmer($compte, $this->proposition($compte, $p)->id);

        return 'Groupe n°'.$proposition->id.' écrit au journal (opération n°'.$proposition->operation_id.').';
    }
}
