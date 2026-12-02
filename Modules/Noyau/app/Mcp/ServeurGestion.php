<?php

namespace Modules\Noyau\Mcp;

use Laravel\Mcp\Server;
use Modules\Noyau\Mcp\Outils\Charges;
use Modules\Noyau\Mcp\Outils\ChiffreDAffaires;
use Modules\Noyau\Mcp\Outils\DevisEtProspections;
use Modules\Noyau\Mcp\Outils\EcrituresComptables;
use Modules\Noyau\Mcp\Outils\ImpayesEtRecouvrement;
use Modules\Noyau\Mcp\Outils\LirePourAgir;
use Modules\Noyau\Mcp\Outils\Perimetre;
use Modules\Noyau\Mcp\Outils\SyntheseDuRapport;
use Modules\Noyau\Mcp\Support\GestesParMcp;

/**
 * Le serveur MCP de GESTION-DE-SITES — 30/11.
 *
 * « Que le propriétaire puisse brancher Claude (Claude Code, Claude Desktop, puis claude.ai) sur
 * GESTION-DE-SITES. » Il sert à `/mcp/gestion` (`routes/ai.php`), derrière
 * `AuthentifierLeConnecteurMcp`.
 *
 * **Lire.** Chaque outil de lecture lit ce que l'écran correspondant lit, par le même service (le
 * rapport, les devis, le journal comptable), pour le compte authentifié, dans son périmètre et selon
 * ses habilitations.
 *
 * **Agir (01/12).** « Pourquoi en lecture seule ? Le but était l'accès total. » Les gestes du module
 * Assistant et des propositions d'écritures deviennent des outils (`GestesParMcp`), pour qui a
 * `mcp.ecrire` et l'habilitation du geste ; ce qui efface ou réécrit se fait en deux temps (aperçu,
 * puis jeton de confirmation). Ils sont ajoutés au démarrage (`boot`) : un outil par geste, une
 * seule classe qui enveloppe l'`ActionConfirmable`.
 */
class ServeurGestion extends Server
{
    protected string $name = 'GESTION-DE-SITES';

    protected string $version = '1.0.0';

    protected string $instructions = <<<'MARKDOWN'
        Serveur de GESTION-DE-SITES, application de gestion d'un groupe de garages automobiles en Côte d'Ivoire.
        Les outils de lecture LISENT les données réelles de l'entreprise du compte connecté, dans son périmètre
        (villes, ateliers) et selon ses habilitations. Appelez d'abord `perimetre` : il donne les villes et ateliers
        (avec leurs identifiants), les lectures et les gestes ouverts à ce compte.

        Si le compte peut agir, des outils de GESTES écrivent dans les données réelles (supprimer une pièce importée,
        corriger un client, mettre à jour un objectif, recopier une TVA lue, relier une prospection, proposer,
        confirmer ou rejeter des écritures). Trouvez d'abord la ligne avec `lire_pour_agir`. Un geste qui efface ou
        réécrit se fait en DEUX TEMPS : le premier appel rend un aperçu avant → après et un jeton de confirmation ;
        montrez l'aperçu à l'utilisateur et n'appelez de nouveau avec `confirmation` que s'il l'a approuvé. Ne dites
        jamais qu'un geste est fait avant la réponse « execute ».

        Périodes : `exercice` (1er janvier à aujourd'hui), `semaine` (du jeudi au mercredi, désignée par
        n'importe lequel de ses jours), `mois` (AAAA-MM) ou `dates` (du … au …). Activités : Mécanique, Sinistre.

        Les montants sont en FCFA, exacts : ne les arrondissez pas et ne les abrégez pas en millions ; écrivez-les
        en entier. Ne citez que ce que les outils ont rendu ; dites quand une donnée manque.
    MARKDOWN;

    protected array $tools = [
        Perimetre::class,
        SyntheseDuRapport::class,
        ChiffreDAffaires::class,
        ImpayesEtRecouvrement::class,
        Charges::class,
        DevisEtProspections::class,
        EcrituresComptables::class,
        LirePourAgir::class,
    ];

    /** Les gestes : un outil par `ActionConfirmable`, que `shouldRegister()` montre ou cache compte par compte. */
    protected function boot(): void
    {
        array_push($this->tools, ...GestesParMcp::outils());
    }

    // Ni ressource ni invite pour l'instant : les annoncer vides ferait chercher le client pour rien.
    protected array $capabilities = [
        self::CAPABILITY_TOOLS => ['listChanged' => false],
    ];
}
