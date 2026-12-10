<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pending_students', function (Blueprint $table) {
            $table->boolean('complement_authorized')->default(false)->after('is_updated_by_student')
                ->comment('Autorisé par un admin à compléter son dossier hors période de soumission');
        });
    }

    public function down(): void
    {
        Schema::table('pending_students', function (Blueprint $table) {
            $table->dropColumn('complement_authorized');
        });
    }
};
