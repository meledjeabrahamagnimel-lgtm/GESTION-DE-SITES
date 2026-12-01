<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Les opérations comptables se valident une à une, et se lettrent — 01/12.
 *
 * « Générer devient une page d'imputation par opération : chaque compte proposé et modifiable, un
 * bouton Valider ; rien n'entre au journal sans validation. » Additive seulement (règle de la base
 * en ligne) : des colonnes facultatives et deux tables neuves, rien d'écrit dans l'existant. Tant
 * qu'elle n'est pas jouée, les écrans gardent la conduite d'avant (`ValidationDesOperations::disponible`).
 *
 * - `operations_comptables.validee_le` / `validee_par` : la personne qui a validé l'opération.
 *   Aucune valeur n'est posée ici sur les opérations déjà générées : celles déjà parties vers
 *   COMPTAFLOW comptent au journal par leur envoi, les autres attendent une validation.
 * - `operations_comptables.rubrique` : la partie et l'onglet de l'opération à la page d'imputation.
 * - `lignes_comptables.compte_propose` : le compte que la règle avait proposé, gardé quand une
 *   personne (ou l'IA, confirmée) en choisit un autre — l'écran montre les deux, et une
 *   régénération reprend le choix au lieu de l'écraser.
 * - `lignes_comptables.lettrage_id` : la ligne d'un compte de tiers rapprochée (facture ↔ règlement).
 * - `verrous_ecritures` : **une source ne fait foi qu'une fois** — la règle ou l'IA, jamais les deux.
 *   La contrainte unique tient le verrou même entre deux clics simultanés.
 * - `propositions_ecritures_ia.source` / `source_id` : la pièce que couvre un groupe proposé par l'IA.
 * - `lettrages_comptables` : un lettrage posé, son code (A, B… AA), son compte et son tiers.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operations_comptables') && ! Schema::hasColumn('operations_comptables', 'validee_le')) {
            Schema::table('operations_comptables', function (Blueprint $t) {
                $t->timestamp('validee_le')->nullable();
                $t->unsignedBigInteger('validee_par')->nullable();
            });
        }
        if (Schema::hasTable('operations_comptables') && ! Schema::hasColumn('operations_comptables', 'rubrique')) {
            // L'onglet de la page d'imputation (ventes, fne, salaires…), lu une fois à la génération :
            // la catégorie d'une sortie se lit dans son texte, que SQL ne sait pas lire.
            Schema::table('operations_comptables', fn (Blueprint $t) => $t->string('rubrique', 20)->nullable());
        }

        if (Schema::hasTable('lignes_comptables') && ! Schema::hasColumn('lignes_comptables', 'compte_propose')) {
            Schema::table('lignes_comptables', fn (Blueprint $t) => $t->string('compte_propose', 20)->nullable());
        }
        if (Schema::hasTable('lignes_comptables') && ! Schema::hasColumn('lignes_comptables', 'lettrage_id')) {
            Schema::table('lignes_comptables', fn (Blueprint $t) => $t->unsignedBigInteger('lettrage_id')->nullable());
        }

        if (Schema::hasTable('propositions_ecritures_ia') && ! Schema::hasColumn('propositions_ecritures_ia', 'source')) {
            Schema::table('propositions_ecritures_ia', function (Blueprint $t) {
                $t->string('source', 30)->nullable();
                $t->unsignedBigInteger('source_id')->nullable();
            });
        }

        if (! Schema::hasTable('verrous_ecritures')) {
            Schema::create('verrous_ecritures', function (Blueprint $t) {
                $t->id();
                $t->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
                $t->string('source', 30);                 // facture, caisse, suivi, fne…
                $t->unsignedBigInteger('source_id');
                $t->string('origine', 10);                // regle | ia
                $t->unsignedBigInteger('operation_id')->nullable();
                $t->unsignedBigInteger('proposition_id')->nullable();
                $t->unsignedBigInteger('pose_par')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('lettrages_comptables')) {
            Schema::create('lettrages_comptables', function (Blueprint $t) {
                $t->id();
                $t->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
                $t->string('code', 10);                   // A, B… Z, AA — la convention du grand livre
                $t->string('compte', 20);                 // 411000 | 401000
                $t->string('compte_tiers', 20)->nullable();
                $t->decimal('montant', 18, 4)->default(0);
                $t->boolean('par_ia')->default(false);
                $t->unsignedBigInteger('pose_par')->nullable();
                $t->timestamps();
            });
        }

        // Index nommés court (MySQL : 64 caractères au plus — erreur 1059 du 24/11), posés s'ils manquent.
        $this->index('verrous_ecritures', 'verrou_ecr_source_unique', ['entreprise_id', 'source', 'source_id'], true);
        $this->index('lettrages_comptables', 'lettr_cpt_code_unique', ['entreprise_id', 'code'], true);
        $this->index('lignes_comptables', 'lig_cpt_lettrage_index', ['lettrage_id']);
        $this->index('operations_comptables', 'ope_cpt_validee_index', ['entreprise_id', 'validee_le']);
    }

    /** @param  list<string>  $colonnes */
    private function index(string $table, string $nom, array $colonnes, bool $unique = false): void
    {
        if (! Schema::hasTable($table) || Schema::hasIndex($table, $nom)) {
            return;
        }
        foreach ($colonnes as $colonne) {
            if (! Schema::hasColumn($table, $colonne)) {
                return;
            }
        }
        Schema::table($table, fn (Blueprint $t) => $unique ? $t->unique($colonnes, $nom) : $t->index($colonnes, $nom));
    }

    public function down(): void
    {
        Schema::dropIfExists('lettrages_comptables');
        Schema::dropIfExists('verrous_ecritures');
        foreach (['operations_comptables' => ['validee_le', 'validee_par', 'rubrique'],'lignes_comptables' => ['compte_propose', 'lettrage_id'],
            'propositions_ecritures_ia' => ['source', 'source_id']] as $table => $colonnes) {
            foreach ($colonnes as $colonne) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $colonne)) {
                    if ($table === 'lignes_comptables' && $colonne === 'lettrage_id' && Schema::hasIndex($table, 'lig_cpt_lettrage_index')) {
                        Schema::table($table, fn (Blueprint $t) => $t->dropIndex('lig_cpt_lettrage_index'));
                    }
                    if ($table === 'operations_comptables' && $colonne === 'validee_le' && Schema::hasIndex($table, 'ope_cpt_validee_index')) {
                        Schema::table($table, fn (Blueprint $t) => $t->dropIndex('ope_cpt_validee_index'));
                    }
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($colonne));
                }
            }
        }
    }
};
