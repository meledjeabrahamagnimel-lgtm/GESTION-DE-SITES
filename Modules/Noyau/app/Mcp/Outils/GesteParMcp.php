<?php

namespace Modules\Noyau\Mcp\Outils;

use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Modules\Noyau\IA\Contrats\ActionConfirmable;
use Modules\Noyau\IA\Services\RefusDAction;
use Modules\Noyau\Mcp\Support\GestesParMcp;
use Modules\Noyau\Mcp\Support\ReponseCompacte;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Un geste de l'application, offert à Claude comme outil MCP — 01/12.
 *
 * Une seule classe pour tous les gestes : elle enveloppe l'`ActionConfirmable` que l'Assistant
 * emploie déjà (nom, description, schéma des paramètres, habilitation, relecture, service). Le
 * chemin, les verrous et la trace sont ceux de `GestesParMcp`.
 *
 * - `shouldRegister()` : l'outil n'apparaît que si le compte a `mcp.ecrire` (et le connecteur) **et**
 *   l'habilitation que l'écran du geste demanderait ; `handle()` le relit à l'appel.
 * - **Deux temps** (`$deuxTemps`) : sans `confirmation`, l'appel rend l'aperçu « avant → après » et
 *   le jeton ; avec, il exécute ce que l'aperçu a montré.
 */
final class GesteParMcp extends Tool
{
    public function __construct(private readonly ActionConfirmable $geste, private readonly bool $deuxTemps) {}

    public function name(): string
    {
        return $this->geste->nom();
    }

    public function title(): string
    {
        return 'Geste : '.str_replace('_', ' ', $this->geste->nom());
    }

    public function description(): string
    {
        return $this->geste->description().' '.($this->deuxTemps
            ? 'EN DEUX TEMPS : un premier appel sans « confirmation » n\'écrit rien et rend l\'aperçu avant → après et un jeton de confirmation (valable '.GestesParMcp::MINUTES.' minutes, une seule fois). '
                .'Montrez l\'aperçu à l\'utilisateur ; s\'il confirme, rappelez cet outil avec confirmation=<jeton> : c\'est l\'aperçu qui s\'exécute.'
            : 'S\'exécute à l\'appel, après les mêmes contrôles qu\'à l\'écran ; rien n\'y est effacé ni réécrit.');
    }

    /** Le schéma du geste tel que l'Assistant le donne à son IA, plus le jeton de confirmation. */
    public function toArray(): array
    {
        $tableau = parent::toArray();
        $schema = $this->geste->parametres();

        if ($this->deuxTemps) {
            $schema['properties'] = (array) ($schema['properties'] ?? []) + ['confirmation' => ['type' => 'string',
                'description' => 'Le jeton rendu par l\'aperçu (gds_ok_…). Absent : aperçu seulement, rien n\'est écrit.']];
            // Au second appel, seul le jeton compte : les paramètres de l'aperçu sont repris tels quels.
            unset($schema['required']);
        }

        $tableau['inputSchema'] = $schema;

        return $tableau;
    }

    public function annotations(): array
    {
        return ['title' => $this->title(), 'readOnlyHint' => false, 'destructiveHint' => $this->deuxTemps, 'idempotentHint' => false, 'openWorldHint' => false];
    }

    public function shouldRegister(): bool
    {
        $compte = auth()->user();

        return $compte instanceof User && GestesParMcp::peutEcrire($compte) && $this->geste->autorisee($compte);
    }

    public function handle(Request $request): Response
    {
        $compte = auth()->user();

        if (! $compte instanceof User) {
            return Response::error('Refusé : aucun compte authentifié.');
        }

        // Les clés réservées (`_…`) ne viennent jamais du client, comme pour l'Assistant.
        $p = array_filter($request->all(), fn ($cle) => ! str_starts_with((string) $cle, '_') && $cle !== 'confirmation', ARRAY_FILTER_USE_KEY);
        $jeton = trim((string) $request->get('confirmation', ''));

        try {
            if (! $this->deuxTemps) {
                $fait = GestesParMcp::faire($compte, $this->geste, $p);

                return Response::json(['etat' => 'execute', 'geste' => $fait->recapitulatif['titre'] ?? $this->name(), 'resultat' => $fait->resultat]);
            }

            if ($jeton === '') {
                $apercu = GestesParMcp::apercu($compte, $this->geste, $p);

                return Response::json(ReponseCompacte::de([
                    'etat' => 'apercu, rien n\'est encore écrit',
                    'geste' => $apercu['recapitulatif']['titre'],
                    'avant_apres' => $apercu['recapitulatif']['lignes'],
                    'avertissement' => $apercu['recapitulatif']['avertissement'] ?? null,
                    'confirmation' => $apercu['jeton'],
                    'expire_le' => $apercu['proposition']->jeton_expire_le,
                    'consigne' => 'Montrez cet aperçu à l\'utilisateur. S\'il confirme, rappelez '.$this->name().' avec confirmation="'.$apercu['jeton'].'". Sinon, ne faites rien : le jeton expirera.',
                ]));
            }

            $fait = GestesParMcp::confirmer($compte, $this->geste, $jeton);

            return Response::json(['etat' => 'execute', 'geste' => $fait->recapitulatif['titre'] ?? $this->name(), 'resultat' => $fait->resultat]);
        } catch (RefusDAction $e) {
            return Response::error('Refusé : '.$e->getMessage());
        } catch (HttpExceptionInterface $e) {
            return Response::error('Refusé : '.($e->getMessage() !== '' ? $e->getMessage() : 'hors de votre périmètre ou de vos habilitations.'));
        } catch (Throwable $e) {
            report($e);

            return Response::error('Le geste a échoué côté serveur ; rien n\'est confirmé. Réessayez ou signalez-le à l\'administrateur.');
        }
    }
}
