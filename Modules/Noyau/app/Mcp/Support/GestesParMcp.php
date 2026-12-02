<?php

namespace Modules\Noyau\Mcp\Support;

use App\Models\User;
use App\Support\SchemaDisponible;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Noyau\Entreprises\Support\HabilitationsDActions;
use Modules\Noyau\IA\Actions\ConfirmerUneEcritureProposee;
use Modules\Noyau\IA\Actions\ProposerDesEcritures;
use Modules\Noyau\IA\Actions\RejeterUneEcritureProposee;
use Modules\Noyau\IA\Actions\RelierUneProspectionASonDevis;
use Modules\Noyau\IA\Contrats\ActionConfirmable;
use Modules\Noyau\IA\Modeles\ActionIA;
use Modules\Noyau\IA\Services\ActionsConfirmables;
use Modules\Noyau\IA\Services\RefusDAction;
use Modules\Noyau\Mcp\Outils\GesteParMcp;

/**
 * Agir dans l'application depuis Claude — 01/12.
 *
 * Le propriétaire : « pourquoi en lecture seule ? le but était l'accès total : modification, édition,
 * suppression ». Le connecteur fait donc les **mêmes gestes que le module Assistant**
 * (`ActionsConfirmables::CATALOGUE['assistant']`) et les gestes des propositions d'écritures, par les
 * mêmes classes `ActionConfirmable` : même habilitation de l'écran (`autorisee`), même relecture dans
 * le périmètre du compte (`preparer`), même service (`executer`). Rien n'est réécrit à côté.
 *
 * **Trois verrous en plus de ceux du geste.** `mcp.utiliser` et le connecteur ouvert (comme la lecture),
 * puis `mcp.ecrire`, à personne au départ. Un outil d'écriture n'apparaît que si les trois et
 * l'habilitation du geste sont là ; à l'appel, tout est relu.
 *
 * **Deux temps pour ce qui efface ou réécrit.** Il n'y a pas d'écran où cliquer « Confirmer » : le
 * premier appel rend le récapitulatif « avant → après » et un **jeton de confirmation** (montré une
 * fois, gardé en empreinte, valable `MINUTES` minutes, lié au compte et au geste) ; le second appel,
 * qui le rend, exécute **les paramètres de l'aperçu**, pas ceux qu'il porte, après avoir rejoué
 * `autorisee()` et `preparer()`. Un jeton ne sert qu'une fois (passage atomique « proposée » →
 * « en cours »), comme le bouton de l'Assistant. Un geste qui n'efface ni ne réécrit
 * (`EN_UN_TEMPS`) s'exécute au premier appel.
 *
 * **La trace** dit d'où vient le geste : « par MCP (client X), compte Y ».
 */
final class GestesParMcp
{
    /** Durée de validité d'un jeton de confirmation : de quoi montrer l'aperçu et recevoir la réponse, pas plus. */
    public const MINUTES = 10;

    /** Le début d'un jeton de confirmation : Claude le reconnaît, et on ne le confond pas avec un jeton de connexion. */
    public const PREFIXE = 'gds_ok_';

    /** Les gestes des propositions d'écritures, en plus de ceux de l'Assistant. */
    public const ECRITURES = [
        ProposerDesEcritures::class,
        ConfirmerUneEcritureProposee::class,
        RejeterUneEcritureProposee::class,
    ];

    /**
     * Ce qui n'efface ni ne réécrit rien : un seul appel. Tout geste absent de cette liste passe en deux
     * temps — un geste ajouté au catalogue de l'Assistant est donc prudent par défaut.
     */
    public const EN_UN_TEMPS = [
        RelierUneProspectionASonDevis::class,   // pose un n° de devis là où il n'y en a pas
        ProposerDesEcritures::class,            // écrit des propositions, pas des écritures
        RejeterUneEcritureProposee::class,      // écarte une proposition, rien au journal
    ];

    /** La migration du 01/12 est passée : avant, aucun outil d'écriture n'apparaît. */
    public static function disponible(): bool
    {
        return ActionsConfirmables::disponible() && SchemaDisponible::colonne('actions_ia', 'jeton_empreinte');
    }

    /** Ce compte peut-il agir par le connecteur (en plus de l'habilitation propre de chaque geste) ? */
    public static function peutEcrire(?User $compte): bool
    {
        return $compte !== null && self::disponible() && ConnecteurMcp::peutUtiliser($compte)
            && HabilitationsDActions::accorde($compte, 'mcp', 'ecrire');
    }

    /** @return list<class-string<ActionConfirmable>> */
    public static function catalogue(): array
    {
        return [...ActionsConfirmables::CATALOGUE['assistant'], ...self::ECRITURES];
    }

    /** Un outil MCP par geste, instancié pour le serveur. @return list<GesteParMcp> */
    public static function outils(): array
    {
        return array_map(fn (string $classe) => new GesteParMcp(new $classe, ! in_array($classe, self::EN_UN_TEMPS, true)), self::catalogue());
    }

    // ─────────────────────────────────────────────────────────────── les deux temps

    /**
     * Premier temps : relire et montrer, sans rien écrire au-delà de la proposition et de son jeton.
     *
     * @param  array<string, mixed>  $p
     * @return array{proposition: ActionIA, recapitulatif: array<string, mixed>, jeton: string}
     *
     * @throws RefusDAction
     */
    public static function apercu(User $compte, ActionConfirmable $geste, array $p): array
    {
        self::verifier($compte, $geste);
        $recap = $geste->preparer($compte, $p);
        $jeton = self::PREFIXE.Str::random(40);

        $proposition = new ActionIA;
        $proposition->forceFill([
            'entreprise_id' => $compte->entreprise_id, 'user_id' => $compte->id, 'module' => 'mcp', 'action' => $geste->nom(),
            'parametres' => $p, 'recapitulatif' => $recap, 'statut' => ActionIA::PROPOSEE,
            'jeton_empreinte' => self::empreinte($jeton), 'jeton_expire_le' => now()->addMinutes(self::MINUTES),
            'client_mcp' => self::client(),
        ])->save();

        return ['proposition' => $proposition, 'recapitulatif' => $recap, 'jeton' => $jeton];
    }

    /**
     * Second temps : le jeton rendu, une seule fois, avant son expiration, par le compte et pour le geste
     * de l'aperçu. Droits et données revérifiés, puis le service de l'écran.
     *
     * @throws RefusDAction
     */
    public static function confirmer(User $compte, ActionConfirmable $geste, string $jeton): ActionIA
    {
        self::verifier($compte, $geste);

        $proposition = ActionIA::query()->where('entreprise_id', $compte->entreprise_id)->where('user_id', $compte->id)
            ->where('module', 'mcp')->where('jeton_empreinte', self::empreinte(trim($jeton)))->first();

        if ($proposition === null || $proposition->action !== $geste->nom()) {
            throw new RefusDAction('jeton de confirmation inconnu pour ce geste : demandez d\'abord l\'aperçu (appel sans « confirmation »).');
        }

        if ($proposition->statut !== ActionIA::PROPOSEE) {
            throw new RefusDAction('ce jeton de confirmation a déjà servi ; redemandez un aperçu pour refaire le geste.');
        }

        if ($proposition->jeton_expire_le === null || $proposition->jeton_expire_le->isPast()) {
            throw new RefusDAction('ce jeton de confirmation a expiré (valable '.self::MINUTES.' minutes) ; redemandez un aperçu.');
        }

        // Un seul passage, même si deux appels arrivent ensemble avec le même jeton.
        $pris = ActionIA::query()->whereKey($proposition->id)->where('statut', ActionIA::PROPOSEE)
            ->where('jeton_expire_le', '>', now())->update(['statut' => 'en_cours']);

        if ($pris === 0) {
            throw new RefusDAction('ce jeton de confirmation a déjà servi ; redemandez un aperçu pour refaire le geste.');
        }

        return self::executer($compte, $geste, $proposition);
    }

    /**
     * Un geste en un temps : la proposition est inscrite déjà « en cours », pour la trace, puis exécutée.
     *
     * @param  array<string, mixed>  $p
     *
     * @throws RefusDAction
     */
    public static function faire(User $compte, ActionConfirmable $geste, array $p): ActionIA
    {
        self::verifier($compte, $geste);
        $recap = $geste->preparer($compte, $p);

        $proposition = new ActionIA;
        $proposition->forceFill([
            'entreprise_id' => $compte->entreprise_id, 'user_id' => $compte->id, 'module' => 'mcp', 'action' => $geste->nom(),
            'parametres' => $p, 'recapitulatif' => $recap, 'statut' => 'en_cours', 'client_mcp' => self::client(),
        ])->save();

        return self::executer($compte, $geste, $proposition);
    }

    /** @throws RefusDAction */
    private static function executer(User $compte, ActionConfirmable $geste, ActionIA $proposition): ActionIA
    {
        try {
            // Les données ont pu changer depuis l'aperçu : on relit avant d'écrire.
            $geste->preparer($compte, $proposition->parametres);
            $resultat = DB::transaction(fn () => $geste->executer($compte, $proposition->parametres));
        } catch (\Throwable $e) {
            // Refus ou panne, la proposition ne reste pas « en cours » : son jeton est consommé, on le dit.
            $proposition->forceFill(['statut' => ActionIA::ECHOUEE, 'resultat' => mb_substr($e instanceof RefusDAction ? $e->getMessage() : 'échec : '.class_basename($e), 0, 2000),
                'decide_par' => $compte->id, 'decide_le' => now()])->save();

            throw $e;
        }

        $proposition->forceFill(['statut' => ActionIA::EXECUTEE, 'resultat' => mb_substr($resultat, 0, 2000), 'decide_par' => $compte->id, 'decide_le' => now()])->save();
        $client = $proposition->client_mcp ?: self::client();

        activity()->causedBy($compte)->performedOn($proposition)
            ->withProperties(['par' => 'mcp', 'client' => $client, 'action' => $proposition->action,
                'parametres' => $proposition->parametres, 'recapitulatif' => $proposition->recapitulatif, 'compte' => $compte->name])
            ->log('MCP : '.($proposition->recapitulatif['titre'] ?? $proposition->action).', par MCP ('.$client.'), compte '.$compte->name);

        return $proposition;
    }

    /** Les verrous du connecteur et du geste, relus à chaque appel. @throws RefusDAction */
    private static function verifier(User $compte, ActionConfirmable $geste): void
    {
        if (! self::peutEcrire($compte)) {
            throw new RefusDAction(ConnecteurMcp::refus($compte) ?? 'ce compte n\'a pas l\'habilitation d\'agir par le connecteur (mcp.ecrire), que le Super admin accorde.');
        }

        if (! $geste->autorisee($compte)) {
            throw new RefusDAction('ce compte n\'a pas l\'habilitation de ce geste à l\'écran.');
        }
    }

    public static function empreinte(string $jeton): string
    {
        return hash('sha256', $jeton);
    }

    /** Le client qui parle, tel que l'authentification l'a reconnu (`AuthentifierLeConnecteurMcp`). */
    public static function client(): string
    {
        return mb_substr((string) (request()->attributes->get('mcp_client') ?: 'client inconnu'), 0, 150);
    }
}
