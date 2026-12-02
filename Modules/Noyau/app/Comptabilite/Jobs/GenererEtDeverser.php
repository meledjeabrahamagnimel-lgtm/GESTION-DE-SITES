<?php

namespace Modules\Noyau\Comptabilite\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Modules\Noyau\Comptabilite\Services\DeversementComptable;
use Modules\Noyau\Comptabilite\Services\GenerateurDEcritures;
use Modules\Noyau\Comptabilite\Services\LancementsComptables;
use Throwable;

/**
 * Génère les écritures d'une période puis, si demandé, les déverse — 24/11.
 *
 * En tâche de fond : une génération d'exercice relit des milliers de lignes, et un déversement
 * attend COMPTAFLOW. Une seule à la fois par entreprise (`ShouldBeUnique`). Le bilan est gardé une
 * heure pour l'écran, qui l'affiche à son retour.
 *
 * 01/12 — « dire la vérité » : le travail retire sa marque « en cours » quoi qu'il arrive, et une
 * panne devient un bilan qui la dit, au lieu d'un écran qui attendrait pour rien.
 */
class GenererEtDeverser implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(
        public readonly int $entrepriseId,
        public readonly ?string $debut,
        public readonly ?string $fin,
        public readonly bool $deverser = false,
    ) {}

    public function uniqueId(): string
    {
        return 'comptabilite-'.$this->entrepriseId;
    }

    public static function cleDuBilan(int $entrepriseId): string
    {
        return 'comptabilite:bilan:'.$entrepriseId;
    }

    public function handle(): void
    {
        $bilan = ['commence_le' => now()->toDateTimeString()];

        try {
            if ($this->debut && $this->fin) {
                $bilan['generation'] = (new GenerateurDEcritures($this->entrepriseId))->generer($this->debut, $this->fin);
            }
            if ($this->deverser) {
                $bilan['deversement'] = (new DeversementComptable($this->entrepriseId))->deverser();
            }
        } catch (Throwable $e) {
            report($e);
            $bilan['erreur'] = mb_substr('Le passage s’est arrêté : '.$e->getMessage(), 0, 500);
        } finally {
            $bilan['termine_le'] = now()->toDateTimeString();
            Cache::put(self::cleDuBilan($this->entrepriseId), $bilan, now()->addHour());
            Cache::forget(LancementsComptables::cleEnCours($this->entrepriseId));
        }
    }

    /** Tué par le délai ou la file : la marque « en cours » tombe, l'écran cesse d'attendre. */
    public function failed(?Throwable $e): void
    {
        Cache::forget(LancementsComptables::cleEnCours($this->entrepriseId));
    }
}
