<?php

namespace Modules\Noyau\IA\Actions;

use App\Models\User;
use Modules\Noyau\Comptabilite\Services\AccesALaComptabilite;
use Modules\Noyau\Comptabilite\Services\LettrageComptable;
use Modules\Noyau\Comptabilite\Services\Montants;
use Modules\Noyau\IA\Contrats\ActionConfirmable;

/**
 * Proposer un lettrage — règlement ↔ facture d'un même tiers — que la personne confirme (01/12).
 * Le même service que l'écran Lettrage (`LettrageComptable`) : un seul compte de tiers, un même
 * tiers, des opérations au journal, débit = crédit exactement. `comptabilite.generer`.
 */
final class ProposerUnLettrage implements ActionConfirmable
{
    public function nom(): string
    {
        return 'proposer_lettrage';
    }

    public function description(): string
    {
        return 'Propose de lettrer des lignes (lues avec lignes_a_lettrer) d\'un même tiers sur 411000 ou 401000 : une facture et le règlement qui la solde. '
            .'Le total au débit doit égaler exactement le total au crédit ; un règlement partiel ne se lettre pas.';
    }

    public function parametres(): array
    {
        return ['type' => 'object', 'properties' => [
            'ligne_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Les ligne_id lus avec lignes_a_lettrer'],
            'raison' => ['type' => 'string'],
        ], 'required' => ['ligne_ids']];
    }

    public function autorisee(User $compte): bool
    {
        return AccesALaComptabilite::peut($compte, 'generer') && LettrageComptable::disponible();
    }

    public function preparer(User $compte, array $p): array
    {
        $v = LettrageComptable::verifier((int) $compte->entreprise_id, array_map('intval', (array) ($p['ligne_ids'] ?? [])));

        return [
            'titre' => 'Lettrer '.$v['lignes']->count().' lignes du tiers '.$v['compte_tiers'].' ('.$v['compte'].') pour '.montant_nombre(Montants::texte($v['montant'])).' F',
            'lignes' => $v['lignes']->map(fn ($l) => ['libelle' => 'Ligne '.$l->id.' · '.$l->libelle,
                'avant' => Montants::unites($l->debit) ? 'débit '.montant_nombre($l->debit) : 'crédit '.montant_nombre($l->credit), 'apres' => 'lettrée'])->values()->all(),
            'avertissement' => mb_substr((string) ($p['raison'] ?? ''), 0, 300) ?: null,
        ];
    }

    public function executer(User $compte, array $p): string
    {
        $l = LettrageComptable::lettrer($compte, array_map('intval', (array) $p['ligne_ids']), parIA: true);

        return 'Lettrage '.$l->code.' posé.';
    }
}
