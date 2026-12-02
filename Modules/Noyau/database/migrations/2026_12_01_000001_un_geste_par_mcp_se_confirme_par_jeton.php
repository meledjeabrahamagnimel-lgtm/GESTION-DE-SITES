<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un geste fait depuis Claude (MCP) se confirme par un jeton à usage unique — 01/12.
 *
 * « Pourquoi en lecture seule ? Le but était l'accès total : modification, édition, suppression. »
 * Un geste qui efface ou réécrit passe en deux temps : l'outil MCP rend d'abord « avant → après » et
 * un jeton de confirmation ; seul l'appel qui rend ce jeton, dans les minutes qui suivent, exécute.
 * La proposition est une ligne de `actions_ia` (module `mcp`), comme celles de l'Assistant.
 *
 * - `jeton_empreinte` : l'empreinte SHA-256 du jeton, jamais le jeton (il n'est montré qu'à Claude,
 *   une fois) ;
 * - `jeton_expire_le` : passé ce moment, le jeton est refusé ;
 * - `client_mcp` : le client qui a parlé (le nom du jeton personnel, ou le client OAuth), pour la trace.
 *
 * Additive : trois colonnes nullables et un index nommé court (erreur 1059 du 24/11). Tant qu'elle
 * n'est pas passée, les outils d'écriture n'apparaissent pas (`GestesParMcp::disponible`) ; la
 * lecture continue comme avant.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('actions_ia') || Schema::hasColumn('actions_ia', 'jeton_empreinte')) {
            return;
        }

        Schema::table('actions_ia', function (Blueprint $t) {
            $t->char('jeton_empreinte', 64)->nullable();
            $t->timestamp('jeton_expire_le')->nullable();
            $t->string('client_mcp', 150)->nullable();

            $t->index('jeton_empreinte', 'actions_ia_jeton');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('actions_ia', 'jeton_empreinte')) {
            return;
        }

        Schema::table('actions_ia', function (Blueprint $t) {
            $t->dropIndex('actions_ia_jeton');
            $t->dropColumn(['jeton_empreinte', 'jeton_expire_le', 'client_mcp']);
        });
    }
};
