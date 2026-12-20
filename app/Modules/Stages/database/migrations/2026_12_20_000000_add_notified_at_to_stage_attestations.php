<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Attestation de stage : date a laquelle le stagiaire a ete prevenu qu'elle est prete.
 * Avant ce changement, il etait prevenu a l'impression : les attestations deja
 * imprimees ou remises sont donc considerees comme prevenues a leur date d'impression.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('stage_attestations') || Schema::hasColumn('stage_attestations', 'notified_at')) {
            return;
        }
        Schema::table('stage_attestations', function (Blueprint $t) {
            $t->timestamp('notified_at')->nullable()->after('printed_at');
        });
        DB::table('stage_attestations')
            ->whereIn('status', ['imprimee', 'remise'])
            ->whereNotNull('printed_at')
            ->update(['notified_at' => DB::raw('printed_at')]);
    }

    public function down(): void
    {
        if (Schema::hasTable('stage_attestations') && Schema::hasColumn('stage_attestations', 'notified_at')) {
            Schema::table('stage_attestations', function (Blueprint $t) {
                $t->dropColumn('notified_at');
            });
        }
    }
};
