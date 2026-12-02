<?php

namespace Modules\Noyau\Comptabilite\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Modules\Noyau\Comptabilite\Jobs\GenererEtDeverser;

/**
 * Lancer une génération ou un déversement, et dire la vérité — 01/12.
 *
 * « Le bouton affiche “Déversement lancé” alors qu'il n'y a aucune écriture et que la liaison est
 * “non liée”. Il doit dire la vérité. » Le serveur vérifie donc **avant** de lancer : une liaison
 * active, au moins une opération prête à partir ; sinon il le dit, mot pour mot, et ne lance rien.
 * Lancé, le travail est marqué « en cours » (l'écran se rafraîchit tant qu'il tourne) puis son bilan
 * réel est gardé une heure : acceptées, refusées, et les motifs.
 *
 * Un seul passage à la fois par entreprise : le travail est unique (`ShouldBeUnique`) ; un second
 * clic pendant qu'il tourne n'en lance pas un autre, et l'écran le dit au lieu d'annoncer un
 * lancement qui n'a pas eu lieu.
 */
final class LancementsComptables
{
    public const SANS_LIAISON = 'Aucune liaison COMPTAFLOW active : rien n’a été lancé. La liaison se pose au Super admin.';

    public const RIEN_A_ENVOYER = 'Aucune écriture prête à envoyer : rien n’a été lancé. Validez des opérations à la page d’imputation.';

    public const DEJA_EN_COURS = 'Un passage est déjà en cours : son bilan s’affichera ici à son retour.';

    /** Le temps qu'un travail peut tourner (celui du job), plus une marge. */
    private const DUREE_MAX_MINUTES = 35;

    public static function cleEnCours(int $entrepriseId): string
    {
        return 'comptabilite:en_cours:'.$entrepriseId;
    }

    /** @return array{quoi: string, depuis: string}|null le travail qui tourne */
    public static function enCours(int $entrepriseId): ?array
    {
        return Cache::get(self::cleEnCours($entrepriseId));
    }

    /** @return array<string, mixed>|null le bilan du dernier passage terminé */
    public static function bilan(int $entrepriseId): ?array
    {
        return Cache::get(GenererEtDeverser::cleDuBilan($entrepriseId));
    }

    /** @return array{lance: bool, message: string} */
    public static function lancerLeDeversement(User $compte): array
    {
        abort_unless(AccesALaComptabilite::peut($compte, 'deverser'), 403, 'Ce geste comptable ne vous est pas ouvert.');
        $entrepriseId = (int) $compte->entreprise_id;

        if (DeversementComptable::liaisonActive($entrepriseId) === null) {
            return ['lance' => false, 'message' => self::SANS_LIAISON];
        }

        $nombre = DeversementComptable::aEnvoyer($entrepriseId)->count();
        if ($nombre === 0) {
            return ['lance' => false, 'message' => self::RIEN_A_ENVOYER];
        }

        return self::lancer($entrepriseId, 'deversement', null, null, true,
            'Déversement lancé : '.$nombre.' opération(s) prête(s) à envoyer. Le bilan réel s’affiche à son retour.');
    }

    /** @return array{lance: bool, message: string} */
    public static function lancerLaGeneration(User $compte, int $annee): array
    {
        abort_unless(AccesALaComptabilite::peut($compte, 'generer'), 403, 'Ce geste comptable ne vous est pas ouvert.');

        if (! GenerateurDEcritures::disponible()) {
            return ['lance' => false, 'message' => 'La mise à jour du serveur n’est pas encore passée (migration du 24/11) : rien n’a été lancé.'];
        }

        $annee = max(2000, min(2100, $annee));

        return self::lancer((int) $compte->entreprise_id, 'generation', $annee.'-01-01', $annee.'-12-31', false,
            'Propositions de '.$annee.' en cours : le bilan réel s’affiche à leur retour. Rien n’entre au journal sans validation.');
    }

    /** @return array{lance: bool, message: string} */
    private static function lancer(int $entrepriseId, string $quoi, ?string $debut, ?string $fin, bool $deverser, string $message): array
    {
        if (self::enCours($entrepriseId) !== null) {
            return ['lance' => false, 'message' => self::DEJA_EN_COURS];
        }

        Cache::put(self::cleEnCours($entrepriseId), ['quoi' => $quoi, 'depuis' => now()->toDateTimeString()], now()->addMinutes(self::DUREE_MAX_MINUTES));
        GenererEtDeverser::dispatch($entrepriseId, $debut, $fin, $deverser);

        // En file synchrone (épreuves, poste de dev), le travail est déjà fini : on le dit tel quel.
        return ['lance' => true, 'message' => self::enCours($entrepriseId) === null && self::bilan($entrepriseId) !== null
            ? 'Passage terminé : voir le bilan ci-dessous.' : $message];
    }
}
