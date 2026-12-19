<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Décisions du responsable sur les doublons détectés : un groupe de demandes
 * (identifiants triés, ex. « 12-40 ») gardé comme des personnes différentes.
 * Si une nouvelle demande rejoint le groupe, la clé change et il réapparaît.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stage_identity_decisions')) {
            return;
        }
        Schema::create('stage_identity_decisions', function (Blueprint $table) {
            $table->id();
            $table->string('group_key', 500)->unique();
            $table->string('decision', 20);
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stage_identity_decisions');
    }
};
