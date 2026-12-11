<?php

namespace Tests\Unit\Modules\Notes;

use App\Modules\Inscription\Models\AcademicPath;
use App\Modules\Notes\Services\DecisionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;

class DecisionServiceProgressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $app = require dirname(__DIR__, 4) . '/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::create('academic_years', function (Blueprint $table): void {
            $table->id();
            $table->date('year_start');
        });
        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('class_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('department_id');
            $table->string('study_level');
            $table->float('validation_average')->nullable();
            $table->timestamps();
        });
        Schema::create('academic_paths', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid');
            $table->unsignedBigInteger('student_pending_student_id');
            $table->unsignedBigInteger('academic_year_id');
            $table->string('study_level')->nullable();
            $table->string('year_decision')->nullable();
            $table->date('deliberation_date')->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->string('financial_status')->default('Non exonéré');
            $table->string('cohort')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        restore_error_handler();
        restore_exception_handler();

        parent::tearDown();
    }

    public function test_late_deliberation_promotes_existing_next_year_path_without_duplicating_it(): void
    {
        DB::table('academic_years')->insert([
            ['id' => 1, 'year_start' => '2024-09-01'],
            ['id' => 2, 'year_start' => '2025-09-01'],
        ]);
        DB::table('departments')->insert(['id' => 1, 'name' => 'Informatique']);
        DB::table('academic_paths')->insert([
            [
                'id' => 10,
                'uuid' => 'source-path',
                'student_pending_student_id' => 100,
                'academic_year_id' => 1,
                'study_level' => '1',
                'financial_status' => 'Non exonéré',
                'cohort' => '1',
            ],
            [
                'id' => 11,
                'uuid' => 'next-year-path',
                'student_pending_student_id' => 100,
                'academic_year_id' => 2,
                'study_level' => '1',
                'financial_status' => 'Non exonéré',
                'cohort' => '1',
            ],
        ]);

        $sourcePath = AcademicPath::findOrFail(10);
        $sourcePath->setRelation('studentPendingStudent', (object) [
            'student' => (object) ['id' => 50],
        ]);

        $service = new class(collect([$sourcePath])) extends DecisionService {
            private $paths;

            public function __construct($paths)
            {
                $this->paths = $paths;
            }

            public function getAcademicPaths(int $academicYearId, int $departmentId, ?string $level = null, ?string $cohort = null)
            {
                return $this->paths;
            }
        };

        $studentData = [[
            'id' => 50,
            'moyenneAnnuelle' => 14.5,
            'hasZero' => false,
        ]];

        $service->processYearDeliberationAndProgression(
            1,
            1,
            '1',
            '1',
            12,
            '2025-07-01',
            $studentData
        );
        $service->processYearDeliberationAndProgression(
            1,
            1,
            '1',
            '1',
            12,
            '2025-07-01',
            $studentData
        );

        $this->assertSame('pass', DB::table('academic_paths')->where('id', 10)->value('year_decision'));
        $this->assertSame('2', DB::table('academic_paths')->where('id', 11)->value('study_level'));
        $this->assertSame(2, DB::table('academic_paths')->count());
    }
}
