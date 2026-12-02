<?php

namespace Modules\Noyau\IA\Actions;

use App\Models\User;
use Modules\Noyau\IA\Contrats\ActionConfirmable;
use Modules\Noyau\IA\Outils\OutilsComptables;
use Modules\Noyau\IA\Services\RefusDAction;

/**
 * Proposer des écritures — l'outil `proposer_ecritures` de l'assistant des Écritures (26/11), par le
 * connecteur MCP (01/12).
 *
 * Même habilitation (`comptabilite.imputer_ia`), mêmes contrôles (`OutilsComptables::verifierLeGroupe` :
 * équilibre au dix-millième, comptes et journaux du plan, tiers existants, aucun arrondi), même
 * écriture : des **propositions** (`propositions_ecritures_ia`), qui ne deviennent des écritures que
 * confirmées par `comptabilite.generer`. Rien n'efface ni ne réécrit : le geste se fait en un temps.
 */
final class ProposerDesEcritures implements ActionConfirmable
{
    public function nom(): string
    {
        return 'proposer_ecritures';
    }

    public function description(): string
    {
        // La définition de l'assistant des Écritures, telle quelle : les deux ne peuvent pas diverger.
        return (new OutilsComptables(new User))->definitions(['proposer_ecritures'])[0]['description'];
    }

    public function parametres(): array
    {
        return (new OutilsComptables(new User))->definitions(['proposer_ecritures'])[0]['parameters'];
    }

    public function autorisee(User $compte): bool
    {
        return OutilsComptables::peutLire($compte) && OutilsComptables::peutProposer($compte);
    }

    public function preparer(User $compte, array $p): array
    {
        $groupes = is_array($p['groupes'] ?? null) ? array_values($p['groupes']) : [];

        if ($groupes === [] || count($groupes) > 30) {
            throw new RefusDAction('donnez de 1 à 30 groupes.');
        }

        $lignes = [];

        foreach ($groupes as $i => $g) {
            try {
                $v = OutilsComptables::verifierLeGroupe((int) $compte->entreprise_id, is_array($g) ? $g : []);
                $apres = 'proposé : '.$v['journal'].' du '.$v['date'].', '.count($v['lignes']).' lignes, '.montant_nombre($v['total']).' F';
            } catch (RefusDAction $e) {
                $apres = 'refusé : '.$e->getMessage();
            }

            $lignes[] = ['libelle' => 'Groupe '.($i + 1).' : '.mb_substr(trim((string) ($g['libelle'] ?? '')), 0, 80), 'avant' => null, 'apres' => $apres];
        }

        return ['titre' => 'Proposer '.count($groupes).' groupe(s) d\'écritures', 'lignes' => $lignes,
            'avertissement' => 'Les groupes acceptés attendent la confirmation d\'une personne habilitée (comptabilite.generer).'];
    }

    public function executer(User $compte, array $p): string
    {
        // Le module de la proposition dit d'où elle vient : l'écran « Propositions IA » la montre comme les autres.
        $retour = (new OutilsComptables($compte, 'mcp'))->executer('proposer_ecritures', $p);

        if (str_starts_with($retour, 'Refusé') || str_starts_with($retour, 'Erreur')) {
            throw new RefusDAction($retour);
        }

        return $retour;
    }
}
