<?php

namespace Modules\Noyau\Mcp\Outils;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Modules\Noyau\Comptabilite\Services\PropositionsDEcrituresIA;
use Modules\Noyau\IA\Actions\ConfirmerUneEcritureProposee;
use Modules\Noyau\IA\Actions\CorrigerUnClient;
use Modules\Noyau\IA\Actions\EnregistrerLaTvaLue;
use Modules\Noyau\IA\Actions\ModifierUnObjectif;
use Modules\Noyau\IA\Actions\RejeterUneEcritureProposee;
use Modules\Noyau\IA\Actions\RelierUneProspectionASonDevis;
use Modules\Noyau\IA\Actions\SupprimerUnePieceImportee;
use Modules\Noyau\IA\Agents\AgentDeLApplication;
use Modules\Noyau\Mcp\Support\GestesParMcp;

/**
 * Trouver la ligne d'un geste — 01/12.
 *
 * Un geste désigne sa ligne par son identifiant (`piece_id`, `objectif_id`, `proposition_id`…).
 * Claude les lit ici, par les mêmes lectures que le module Assistant (`AgentDeLApplication::lire`,
 * bornées à l'entreprise et au périmètre du compte), et seulement celles des gestes que le compte
 * peut faire : on ne montre pas les pièces à supprimer à qui ne peut pas les supprimer.
 */
class LirePourAgir extends OutilDeLecture
{
    /** Chaque lecture et le geste qui la justifie. */
    public const LECTURES = [
        'pieces_fournisseurs' => [SupprimerUnePieceImportee::class],
        'prospections_sans_devis' => [RelierUneProspectionASonDevis::class],
        'objectifs' => [ModifierUnObjectif::class],
        'clients_recouvrement' => [CorrigerUnClient::class],
        'factures_tva_a_lire' => [EnregistrerLaTvaLue::class],
        'ecritures_proposees' => [ConfirmerUneEcritureProposee::class, RejeterUneEcritureProposee::class],
    ];

    protected string $name = 'lire_pour_agir';

    protected string $title = 'Trouver la ligne d\'un geste';

    protected string $description = 'Les lignes que les gestes désignent, avec leur identifiant : pieces_fournisseurs (piece_id), prospections_sans_devis (prospection_id), '
        .'objectifs (objectif_id), clients_recouvrement (nom exact du client), factures_tva_a_lire (facture_id), ecritures_proposees (proposition_id). '
        .'Seules les lectures des gestes ouverts à ce compte répondent.';

    protected string $refus = 'ce compte n\'a pas l\'habilitation d\'agir par le connecteur (mcp.ecrire).';

    /** @return list<string> */
    public static function ouvertes(User $compte): array
    {
        return array_keys(array_filter(self::LECTURES, fn (array $gestes) => collect($gestes)->contains(fn ($classe) => (new $classe)->autorisee($compte))));
    }

    protected function autorise(User $compte): bool
    {
        return GestesParMcp::peutEcrire($compte) && self::ouvertes($compte) !== [];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'quoi' => $schema->string()->enum(array_keys(self::LECTURES))->description('La lecture voulue.')->required(),
            'fournisseur' => $schema->string()->description('pieces_fournisseurs : une partie du nom.'),
            'numero' => $schema->string()->description('pieces_fournisseurs, factures_tva_a_lire : une partie du numéro.'),
            'nom' => $schema->string()->description('clients_recouvrement : une partie du nom (obligatoire).'),
            'limite' => $schema->integer()->description('Nombre de lignes, 30 par défaut, 80 au plus.'),
        ];
    }

    protected function lire(Request $request, User $compte): mixed
    {
        $quoi = (string) $request->get('quoi', '');

        if (! in_array($quoi, self::ouvertes($compte), true)) {
            throw new ArgumentRefuse('Refusé : la lecture « '.$quoi.' » n\'est pas ouverte à ce compte. Ouvertes : '.(implode(', ', self::ouvertes($compte)) ?: 'aucune').'.');
        }

        if ($quoi === 'ecritures_proposees') {
            return PropositionsDEcrituresIA::enAttente($compte)->take($this->limite($request, 30, 80))
                ->map(fn ($p) => ['proposition_id' => $p->id, 'date' => $p->date_operation, 'journal' => $p->code_journal, 'reference' => $p->reference,
                    'libelle' => $p->libelle, 'total' => montant_de($p->total), 'lignes' => $p->lignes, 'justification' => $p->justification, 'origine' => $p->module])
                ->values();
        }

        $arguments = array_filter([
            'fournisseur' => $this->texte($request, 'fournisseur'), 'numero' => $this->texte($request, 'numero'),
            'nom' => $this->texte($request, 'nom'), 'limite' => $this->limite($request, 30, 80),
        ], fn ($v) => $v !== null);

        return (new AgentDeLApplication($compte))->lire($quoi, $arguments);
    }
}
