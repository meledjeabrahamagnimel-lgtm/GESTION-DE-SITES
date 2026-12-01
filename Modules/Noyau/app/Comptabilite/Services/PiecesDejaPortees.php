<?php

namespace Modules\Noyau\Comptabilite\Services;

use App\Support\SchemaDisponible;
use Illuminate\Support\Facades\DB;
use Modules\Noyau\Exploitation\Modeles\Tiers;
use Modules\Noyau\Exploitation\Services\CategorieDeSortie;

/**
 * La pièce qu'une sortie de caisse paie déjà — l'anti-doublon des charges, écrit une fois — 01/12.
 *
 * « Une sortie de caisse qui paie une pièce déjà portée par la FNE ou le suivi ne devient pas une
 * seconde charge : c'est un règlement (401 / caisse). » La règle de `GenerateurDEcritures` (24/11,
 * celle de `ChargesDeLaPeriode`) le faisait déjà pour deux cas ; ce service les **nomme**, pour que
 * l'écran d'imputation montre la pièce (« déjà portée par la FNE n°… »), et en ajoute un troisième :
 *
 * 1. **réglée par le suivi** : un règlement fournisseur dit la sortie qui le paie
 *    (`reglements_fournisseur.mouvement_caisse_id`) — la sortie ne s'écrit pas, le règlement la porte ;
 * 2. **même fournisseur, même montant** : la sortie nomme un bénéficiaire, et une FNE (puis, à
 *    défaut, une pièce du suivi) de ce fournisseur porte exactement ce TTC — au franc et au
 *    centime près, rien n'est arrondi. Chaque pièce ne sert qu'une fois (piège « une ligne ne sert
 *    qu'une fois »), la plus ancienne sortie d'abord. La sortie devient un règlement, même rangée en
 *    « Fonctionnement » par son libellé : sans cela la FNE et la sortie feraient deux charges ;
 * 3. une sortie « fournisseurs » (pièces, travaux…) sans pièce retrouvée reste un règlement : le
 *    suivi porte la charge (règle du 26/10) — l'écran le dit, sans nommer de pièce.
 *
 * Les FNE d'abord : ce sont les achats réels, certifiés ; le suivi ensuite.
 */
final class PiecesDejaPortees
{
    /** @var array<int, array{type: string, id: int, reference: string, fne: ?string, texte: string}>|null */
    private ?array $parSortie = null;

    public function __construct(private readonly int $entrepriseId) {}

    /**
     * La pièce qui porte déjà la charge de cette sortie, ou null.
     *
     * @return array{type: string, id: int, reference: string, fne: ?string, texte: string}|null
     */
    public function de(int $mouvementId): ?array
    {
        return $this->tout()[$mouvementId] ?? null;
    }

    /** @return array<int, array{type: string, id: int, reference: string, fne: ?string, texte: string}> */
    public function tout(): array
    {
        if ($this->parSortie !== null) {
            return $this->parSortie;
        }

        $this->parSortie = [];
        $fneDuSuivi = SchemaDisponible::table('factures_fne')
            ? DB::table('factures_fne')->where('entreprise_id', $this->entrepriseId)->whereNotNull('facture_fournisseur_id')
                ->pluck('reference', 'facture_fournisseur_id')
            : collect();

        // 1. Les sorties réglées par un règlement du suivi.
        $prisesDuSuivi = [];
        if (SchemaDisponible::colonne('reglements_fournisseur', 'mouvement_caisse_id')) {
            $pieces = DB::table('factures_fournisseurs')->where('entreprise_id', $this->entrepriseId)->pluck('numero_piece', 'id');
            foreach (DB::table('reglements_fournisseur')->where('entreprise_id', $this->entrepriseId)->whereNotNull('mouvement_caisse_id')
                ->orderBy('id')->get(['id', 'code_reglement', 'facture_fournisseur_id', 'mouvement_caisse_id']) as $r) {
                $piece = $r->facture_fournisseur_id ? ($pieces[$r->facture_fournisseur_id] ?? null) : null;
                $fne = $r->facture_fournisseur_id ? ($fneDuSuivi[$r->facture_fournisseur_id] ?? null) : null;
                if ($r->facture_fournisseur_id) {
                    $prisesDuSuivi[(int) $r->facture_fournisseur_id] = true;
                }
                $this->parSortie[(int) $r->mouvement_caisse_id] ??= [
                    'type' => 'reglement', 'id' => (int) $r->id, 'reference' => (string) ($r->code_reglement ?: 'RF-'.$r->id), 'fne' => $fne,
                    'texte' => 'Payée par le règlement '.($r->code_reglement ?: 'n°'.$r->id).($piece ? ' de la pièce '.$piece : '')
                        .($fne ? ' (FNE n° '.$fne.')' : '').' : la sortie ne fait ni une charge ni un second règlement.',
                ];
            }
        }

        // 2. Même fournisseur, même montant : les FNE d'abord, puis les pièces du suivi sans FNE.
        $disponibles = [];
        if (SchemaDisponible::table('factures_fne')) {
            foreach (DB::table('factures_fne')->where('entreprise_id', $this->entrepriseId)->where('est_avoir', false)
                ->orderBy('date_facture')->orderBy('id')->get(['id', 'reference', 'emetteur_nom', 'montant_ttc', 'facture_fournisseur_id']) as $f) {
                $disponibles[$this->cle($f->emetteur_nom, $f->montant_ttc)][] = ['type' => 'fne', 'id' => (int) $f->id, 'reference' => (string) $f->reference,
                    'fne' => (string) $f->reference, 'suivi' => $f->facture_fournisseur_id ? (int) $f->facture_fournisseur_id : null];
            }
        }
        foreach (DB::table('factures_fournisseurs')->where('entreprise_id', $this->entrepriseId)->orderBy('date_facture')->orderBy('id')
            ->get(['id', 'numero_piece', 'fournisseur', 'montant']) as $p) {
            if (isset($fneDuSuivi[$p->id])) {
                continue; // sa FNE est déjà dans la liste, et c'est elle qu'on nomme
            }
            $disponibles[$this->cle($p->fournisseur, $p->montant)][] = ['type' => 'suivi', 'id' => (int) $p->id,
                'reference' => (string) ($p->numero_piece ?: 'FF-'.$p->id), 'fne' => null, 'suivi' => (int) $p->id];
        }
        foreach (DB::table('mouvements_caisse')->where('entreprise_id', $this->entrepriseId)->where('sens', 'sortie')
            ->whereNotNull('beneficiaire')->where('beneficiaire', '!=', '')->orderBy('date')->orderBy('id')
            ->get(['id', 'libelle', 'motif', 'beneficiaire', 'montant']) as $m) {
            if (isset($this->parSortie[(int) $m->id]) || ! CategorieDeSortie::estUneCharge(CategorieDeSortie::de($m->libelle, $m->motif, $m->beneficiaire))) {
                continue;
            }
            $cle = $this->cle($m->beneficiaire, $m->montant);
            if ($cle === '' || empty($disponibles[$cle])) {
                continue;
            }
            while (($piece = array_shift($disponibles[$cle])) !== null) {
                // Une pièce déjà réglée par une sortie nommée au § 1 ne sert pas une seconde fois.
                if ($piece['suivi'] === null || ! isset($prisesDuSuivi[$piece['suivi']])) {
                    break;
                }
            }
            if ($piece === null) {
                continue;
            }
            $this->parSortie[(int) $m->id] = [
                'type' => $piece['type'], 'id' => $piece['id'], 'reference' => $piece['reference'], 'fne' => $piece['fne'],
                'texte' => $piece['type'] === 'fne'
                    ? 'Déjà portée par la FNE n° '.$piece['reference'].' (même fournisseur, même montant) : règlement 401 / caisse, pas une seconde charge.'
                    : 'Déjà portée par la pièce du suivi '.$piece['reference'].' (même fournisseur, même montant) : règlement 401 / caisse, pas une seconde charge.',
            ];
        }

        return $this->parSortie;
    }

    /** Le fournisseur normalisé et le montant exact, en dix-millièmes : la clé du rapprochement. */
    private function cle(?string $nom, mixed $montant): string
    {
        $normal = Tiers::normaliser((string) $nom);

        return $normal === '' ? '' : $normal.'|'.abs(Montants::unites($montant));
    }
}
