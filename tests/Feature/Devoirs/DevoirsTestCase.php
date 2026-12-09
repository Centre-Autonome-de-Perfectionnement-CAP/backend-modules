<?php

namespace Tests\Feature\Devoirs;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

/**
 * TestCase du module Devoirs.
 *
 * Contrairement au TestCase racine (RefreshDatabase : rejoue TOUTE la
 * suite de migrations, dont certaines MySQL-only), ce TestCase exécute
 * directement la migration du module et crée les tables sources
 * minimales (EDT, cours, inscription) nécessaires aux contrôles.
 * Aucune migration existante n'est touchée.
 */
abstract class DevoirsTestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 1. Tables du module — exécution directe de la migration.
        $migration = require app_path('Modules/Devoirs/database/migrations/2026_12_08_000001_create_devoirs_tables.php');
        $migration->up();

        // 2. Tables sources minimales pour le moteur de règles.
        $this->creerTablesSources();
    }

    protected function tearDown(): void
    {
        $migration = require app_path('Modules/Devoirs/database/migrations/2026_12_08_000001_create_devoirs_tables.php');
        $migration->down();

        foreach (['devoir_regle_historiques', 'devoir_regles', 'professors',
                  'personal_access_tokens', 'scheduled_courses', 'programs',
                  'time_slots', 'rooms', 'course_element_professor',
                  'class_groups', 'student_groups', 'students',
                  'pending_students', 'student_pending_student'] as $t) {
            Schema::dropIfExists($t);
        }

        parent::tearDown();
    }

    /** Tables minimales des modules sources (seules colonnes utilisées). */
    protected function creerTablesSources(): void
    {
        // Emploi du temps
        if (!Schema::hasTable('time_slots')) {
            Schema::create('time_slots', function (Blueprint $t) {
                $t->id();
                $t->string('day_of_week', 10);
                $t->time('start_time');
                $t->time('end_time');
                $t->decimal('duration_in_hours', 4, 2)->default(2);
            });
        }

        if (!Schema::hasTable('rooms')) {
            Schema::create('rooms', function (Blueprint $t) {
                $t->id();
                $t->string('name');
                $t->integer('capacity')->default(30);
                $t->boolean('is_available')->default(true);
            });
        }

        // Cours
        if (!Schema::hasTable('course_element_professor')) {
            Schema::create('course_element_professor', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('course_element_id');
                $t->unsignedBigInteger('professor_id');
                $t->boolean('is_primary')->default(true);
                $t->unsignedBigInteger('academic_year_id')->nullable();
                $t->unsignedBigInteger('class_group_id')->nullable();
            });
        }

        if (!Schema::hasTable('programs')) {
            Schema::create('programs', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('class_group_id');
                $t->unsignedBigInteger('course_element_professor_id');
                $t->unsignedBigInteger('academic_year_id')->nullable();
                $t->unsignedTinyInteger('semester')->nullable();
            });
        }

        if (!Schema::hasTable('scheduled_courses')) {
            Schema::create('scheduled_courses', function (Blueprint $t) {
                $t->id();
                $t->uuid('uuid')->nullable();
                $t->unsignedBigInteger('program_id');
                $t->unsignedBigInteger('time_slot_id');
                $t->unsignedBigInteger('room_id')->nullable();
                $t->date('start_date')->nullable();
                $t->date('end_date')->nullable();
                $t->date('recurrence_end_date')->nullable();
                $t->boolean('is_recurring')->default(true);
                $t->boolean('is_cancelled')->default(false);
            });
        }

        // RH
        if (!Schema::hasTable('professors')) {
            Schema::create('professors', function (Blueprint $t) {
                $t->id();
                $t->string('uuid', 36)->unique()->nullable();
                $t->string('first_name');
                $t->string('last_name');
                $t->string('email')->unique();
                $t->string('password')->nullable();
                $t->rememberToken();
                $t->softDeletes();
                $t->timestamps();
            });
        }

        // Inscription (pour effectifs et classes)
        if (!Schema::hasTable('class_groups')) {
            Schema::create('class_groups', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('academic_year_id')->nullable();
                $t->unsignedBigInteger('department_id')->nullable();
                $t->string('group_name');
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('students')) {
            Schema::create('students', function (Blueprint $t) {
                $t->id();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('student_groups')) {
            Schema::create('student_groups', function (Blueprint $t) {
                $t->id();
                $t->string('uuid', 36)->unique()->nullable();
                $t->unsignedBigInteger('class_group_id');
                $t->unsignedBigInteger('student_id');
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('pending_students')) {
            Schema::create('pending_students', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('personal_information_id')->nullable();
            });
        }

        Schema::hasTable('student_pending_student') || Schema::create('student_pending_student', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('pending_student_id');
            $t->unsignedBigInteger('student_id');
        });

        // Sanctum
        if (!Schema::hasTable('personal_access_tokens')) {
            Schema::create('personal_access_tokens', function (Blueprint $t) {
                $t->id();
                $t->morphs('tokenable');
                $t->string('name');
                $t->string('token', 64)->unique();
                $t->text('abilities')->nullable();
                $t->timestamp('last_used_at')->nullable();
                $t->timestamp('expires_at')->nullable();
                $t->timestamps();
            });
        }
    }
}
