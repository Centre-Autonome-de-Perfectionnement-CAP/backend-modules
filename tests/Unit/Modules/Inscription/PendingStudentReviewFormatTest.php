<?php

namespace Tests\Unit\Modules\Inscription;

use App\Modules\Inscription\Models\Department;
use App\Modules\Inscription\Models\PendingStudent;
use App\Modules\Inscription\Models\PersonalInformation;
use App\Modules\Inscription\Models\Student;
use App\Modules\Inscription\Models\StudentPendingStudent;
use App\Modules\Inscription\Services\PendingStudentExportService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;

class PendingStudentReviewFormatTest extends TestCase
{
    private Capsule $capsule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->capsule = new Capsule();
        $this->capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();
    }

    public function test_it_formats_candidate_data_in_the_cuca_cuo_review_order(): void
    {
        $personalInformation = new PersonalInformation();
        $personalInformation->setAttribute('last_name', 'TEST');
        $personalInformation->setAttribute('first_names', 'Candidate');
        $personalInformation->setAttribute('gender', 'F');
        $personalInformation->setAttribute('birth_date', new \DateTimeImmutable('2000-02-01'));
        $personalInformation->setAttribute('birth_place', 'Cotonou');
        $personalInformation->setAttribute('nationality', 'Béninoise');
        $personalInformation->setAttribute('contacts', ['phone' => ['0102030405', '0198765432']]);
        $personalInformation->setAttribute('email', 'candidate@example.test');

        $linkedStudent = new Student();
        $linkedStudent->setAttribute('matricule', 'CAP-2026-001');
        $studentLink = new StudentPendingStudent();
        $studentLink->setRelation('student', $linkedStudent);

        $pendingStudent = new PendingStudent();
        $pendingStudent->setAttribute('level', 'Première année');
        $pendingStudent->setAttribute('cuca_opinion', 'favorable');
        $pendingStudent->setAttribute('cuca_comment', 'Avis favorable');
        $pendingStudent->setAttribute('cuo_opinion', 'defavorable');
        $pendingStudent->setAttribute('cuo_comment', 'Pièce à compléter');
        $pendingStudent->setRelation('personalInformation', $personalInformation);
        $pendingStudent->setRelation('studentPendingStudents', collect([$studentLink]));

        $department = new Department();
        $department->setAttribute('name', 'Génie électrique');
        $pendingStudent->setRelation('department', $department);

        $row = (new PendingStudentExportService())->formatStudyReviewRow($pendingStudent, 1);

        $this->assertSame([
            "N° d'ordre",
            'Matricule (si applicable)',
            'Nom(s)',
            'Prénom(s)',
            'Sexe',
            'Date de naissance',
            'Lieu de naissance',
            'Nationalité',
            'Handicap',
            'Téléphone',
            'E-mail',
            "Année d'étude",
            'Spécialité',
            'Moy. Pondérée (si applicable)',
            'Réponse CUCA',
            'Motifs / Observations (CUCA)',
            'Décision CUO',
            'Motifs / Observations (CUO)',
        ], array_values(PendingStudentExportService::STUDY_REVIEW_COLUMNS));
        $this->assertSame(array_keys(PendingStudentExportService::STUDY_REVIEW_COLUMNS), array_keys($row));
        $this->assertSame([
            'order' => 1,
            'matricule' => 'CAP-2026-001',
            'last_name' => 'TEST',
            'first_names' => 'Candidate',
            'gender' => 'Féminin',
            'birth_date' => '01/02/2000',
            'birth_place' => 'Cotonou',
            'nationality' => 'Béninoise',
            'disability' => '',
            'phone' => '0102030405 / 0198765432',
            'email' => 'candidate@example.test',
            'level' => 'Première année',
            'specialty' => 'Génie électrique',
            'weighted_average' => '',
            'cuca_opinion' => 'Favorable',
            'cuca_comment' => 'Avis favorable',
            'cuo_opinion' => 'Défavorable',
            'cuo_comment' => 'Pièce à compléter',
        ], $row);
    }

    public function test_optional_data_and_pending_opinions_are_exported_as_empty_cells(): void
    {
        $pendingStudent = new PendingStudent();
        $pendingStudent->setAttribute('cuca_opinion', 'pending');
        $pendingStudent->setAttribute('cuo_opinion', 'pending');
        $pendingStudent->setRelation('personalInformation', null);
        $pendingStudent->setRelation('studentPendingStudents', collect());
        $pendingStudent->setRelation('department', null);

        $row = (new PendingStudentExportService())->formatStudyReviewRow($pendingStudent, 2);

        $this->assertSame(2, $row['order']);
        $this->assertSame('', $row['matricule']);
        $this->assertSame('', $row['gender']);
        $this->assertSame('', $row['birth_date']);
        $this->assertSame('', $row['phone']);
        $this->assertSame('', $row['disability']);
        $this->assertSame('', $row['weighted_average']);
        $this->assertSame('', $row['cuca_opinion']);
        $this->assertSame('', $row['cuo_opinion']);
    }

    public function test_accented_prepa_export_uses_the_cuca_cuo_review_format(): void
    {
        $schema = $this->capsule->getConnection()->getSchemaBuilder();
        $schema->create('academic_years', function (Blueprint $table): void {
            $table->id();
            $table->string('academic_year');
            $table->boolean('is_current')->default(false);
        });
        $schema->create('departments', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        $schema->create('personal_information', function (Blueprint $table): void {
            $table->id();
            $table->string('last_name')->nullable();
            $table->string('first_names')->nullable();
            $table->string('email')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('birth_place')->nullable();
            $table->string('birth_country')->nullable();
            $table->string('gender')->nullable();
            $table->json('contacts')->nullable();
            $table->string('nationality')->nullable();
        });
        $schema->create('pending_students', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('personal_information_id');
            $table->unsignedBigInteger('academic_year_id');
            $table->unsignedBigInteger('department_id');
            $table->string('level')->nullable();
            $table->string('status')->nullable();
            $table->string('cuca_opinion')->nullable();
            $table->text('cuca_comment')->nullable();
            $table->string('cuo_opinion')->nullable();
            $table->text('cuo_comment')->nullable();
            $table->json('documents')->nullable();
            $table->softDeletes();
        });
        $schema->create('students', function (Blueprint $table): void {
            $table->id();
            $table->string('student_id_number')->nullable();
            $table->string('matricule')->nullable();
            $table->softDeletes();
        });
        $schema->create('student_pending_student', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('pending_student_id');
        });

        $connection = $this->capsule->getConnection();
        $connection->table('academic_years')->insert(['id' => 25, 'academic_year' => '2026-2027']);
        $connection->table('departments')->insert(['id' => 26, 'name' => 'Prépa Génie Electrique']);
        $connection->table('personal_information')->insert(['id' => 1, 'last_name' => 'TEST']);
        $connection->table('pending_students')->insert([
            'id' => 1,
            'personal_information_id' => 1,
            'academic_year_id' => 25,
            'department_id' => 26,
            'status' => 'pending',
        ]);

        $data = (new PendingStudentExportService())->prepareExportData([
            'year' => '25',
            'filiere' => '26',
        ]);

        $this->assertTrue($data['isPrepa']);
        $this->assertSame('liste-cuca-cuo', (new PendingStudentExportService())->getTemplate());
        $this->assertCount(1, $data['reviewRows']);
        $this->assertSame('TEST', $data['reviewRows'][0]['last_name']);
        $this->assertSame('', $data['reviewRows'][0]['disability']);
        $this->assertSame('', $data['reviewRows'][0]['weighted_average']);
    }
}
