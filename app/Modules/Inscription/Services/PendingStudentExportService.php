<?php

namespace App\Modules\Inscription\Services;

use App\Modules\Inscription\Models\PendingStudent;
use App\Modules\Inscription\Models\AcademicYear;
use App\Modules\Inscription\Models\StudentPendingStudent;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PendingStudentExportService
{
    public const STUDY_REVIEW_COLUMNS = [
        'order' => "N° d'ordre",
        'matricule' => 'Matricule (si applicable)',
        'last_name' => 'Nom(s)',
        'first_names' => 'Prénom(s)',
        'gender' => 'Sexe',
        'birth_date' => 'Date de naissance',
        'birth_place' => 'Lieu de naissance',
        'nationality' => 'Nationalité',
        'disability' => 'Handicap',
        'phone' => 'Téléphone',
        'email' => 'E-mail',
        'level' => "Année d'étude",
        'specialty' => 'Spécialité',
        'weighted_average' => 'Moy. Pondérée (si applicable)',
        'cuca_opinion' => 'Réponse CUCA',
        'cuca_comment' => 'Motifs / Observations (CUCA)',
        'cuo_opinion' => 'Décision CUO',
        'cuo_comment' => 'Motifs / Observations (CUO)',
    ];

    public function validateStudentsHaveStatus(array $filters): ?array
    {
        $query = PendingStudent::query();
        
        if (!empty($filters['year']) && $filters['year'] !== 'all' && is_numeric($filters['year'])) {
            $query->where('academic_year_id', $filters['year']);
        }
        
        if (!empty($filters['filiere']) && $filters['filiere'] !== 'all' && is_numeric($filters['filiere'])) {
            $query->where('department_id', $filters['filiere']);
        }
        
        if (!empty($filters['cohort']) && $filters['cohort'] !== 'all') {
            $cohortNum = (int) $filters['cohort'];
            $query->where(function ($q) use ($cohortNum, $filters) {
                $q->where('initial_wave', $cohortNum);

                if (!empty($filters['year']) && is_numeric($filters['year'])) {
                    $periodQuery = \DB::table('submission_periods')
                        ->where('academic_year_id', $filters['year']);

                    if (!empty($filters['filiere']) && is_numeric($filters['filiere'])) {
                        $periodQuery->where('department_id', $filters['filiere']);
                    }

                    $periods = $periodQuery->select('start_date', 'end_date')
                        ->distinct()
                        ->orderBy('start_date')
                        ->get();

                    $cohortIndex = $cohortNum - 1;
                    if (isset($periods[$cohortIndex])) {
                        $period = $periods[$cohortIndex];
                        $q->orWhere(function ($sub) use ($period) {
                            $sub->whereNull('initial_wave')
                                ->where('created_at', '>=', \Carbon\Carbon::parse($period->start_date)->startOfDay())
                                ->where('created_at', '<=', \Carbon\Carbon::parse($period->end_date)->endOfDay());
                        });
                    }
                }
            });
        }
        
        $pendingCount = $query->where('status', 'pending')->count();
        
        // if ($pendingCount > 0) {
        //     return [
        //         'error' => true,
        //         'message' => "Impossible d'exporter la liste CUCA-CUO : {$pendingCount} étudiant(s) ont un statut 'En attente'. Veuillez définir un avis CUCA (Admis/Refusé) pour tous les étudiants avant d'exporter."
        //     ];
        // }
        
        return null;
    }

    public function prepareExportData(array $filters): array
    {
        $query = PendingStudent::with(['personalInformation', 'department', 'academicYear']);
        
        if (!empty($filters['year']) && $filters['year'] !== 'all') {
            if (is_numeric($filters['year'])) {
                $query->where('academic_year_id', $filters['year']);
            } else {
                $query->whereHas('academicYear', function($q) use ($filters) {
                    $q->where('academic_year', $filters['year']);
                });
            }
        }
        
        if (!empty($filters['filiere']) && $filters['filiere'] !== 'all') {
            if (is_numeric($filters['filiere'])) {
                $query->where('department_id', $filters['filiere']);
            } else {
                $query->whereHas('department', function($q) use ($filters) {
                    $q->where('name', $filters['filiere']);
                });
            }
        }
        
        if (!empty($filters['cohort']) && $filters['cohort'] !== 'all') {
            $cohortNum = (int) $filters['cohort'];
            $query->where(function ($q) use ($cohortNum, $filters) {
                $q->where('initial_wave', $cohortNum);

                if (!empty($filters['year']) && is_numeric($filters['year'])) {
                    $periodQuery = \DB::table('submission_periods')
                        ->where('academic_year_id', $filters['year']);

                    if (!empty($filters['filiere']) && is_numeric($filters['filiere'])) {
                        $periodQuery->where('department_id', $filters['filiere']);
                    }

                    $periods = $periodQuery->select('start_date', 'end_date')
                        ->distinct()
                        ->orderBy('start_date')
                        ->get();

                    $cohortIndex = $cohortNum - 1;
                    if (isset($periods[$cohortIndex])) {
                        $period = $periods[$cohortIndex];
                        $q->orWhere(function ($sub) use ($period) {
                            $sub->whereNull('initial_wave')
                                ->where('created_at', '>=', \Carbon\Carbon::parse($period->start_date)->startOfDay())
                                ->where('created_at', '<=', \Carbon\Carbon::parse($period->end_date)->endOfDay());
                        });
                    }
                }
            });
        }
        
        $pendingStudents = $query->orderBy('id')->get();
        
        $academicYear = null;
        if (!empty($filters['year']) && is_numeric($filters['year'])) {
            $academicYear = AcademicYear::find($filters['year']);
        } else {
            $academicYear = AcademicYear::where('is_current', true)->first();
        }
        
        $department = $pendingStudents->first()?->department;
        $isPrepa = $department && str_contains(strtolower(Str::ascii($department->name)), 'prepa');
        if ($isPrepa) {
            $pendingStudents->each(
                static fn (PendingStudent $student) => $student->setRelation('studentPendingStudents', collect())
            );
        } else {
            $pendingStudents->load('studentPendingStudents.student');
        }

        $reviewRows = $pendingStudents->values()
            ->map(fn (PendingStudent $student, int $index): array => $this->formatStudyReviewRow($student, $index + 1))
            ->all();
        
        return [
            'pendingStudents' => $pendingStudents,
            'academicYear' => $academicYear?->academic_year ?? 'N/A',
            'department' => $department?->name ?? 'Toutes filières',
            'formation' => $department?->name ?? 'Formation générale',
            'isPrepa' => $isPrepa,
            'includeContact' => false,
            'cohort' => $filters['cohort'] ?? 'all',
            'reviewColumns' => self::STUDY_REVIEW_COLUMNS,
            'reviewRows' => $reviewRows,
        ];
    }

    public function formatStudyReviewRow(PendingStudent $student, int $order): array
    {
        $personalInformation = $student->personalInformation;
        $linkedStudent = $student->studentPendingStudents
            ?->first(static fn (StudentPendingStudent $studentLink): bool => $studentLink->student !== null)
            ?->student;
        $birthDate = $personalInformation?->birth_date;

        return [
            'order' => $order,
            'matricule' => $linkedStudent?->matricule ?: ($linkedStudent?->student_id_number ?? ''),
            'last_name' => $personalInformation?->last_name ?? '',
            'first_names' => $personalInformation?->first_names ?? '',
            'gender' => match (strtoupper((string) $personalInformation?->gender)) {
                'M' => 'Masculin',
                'F' => 'Féminin',
                default => '',
            },
            'birth_date' => $birthDate instanceof \DateTimeInterface ? $birthDate->format('d/m/Y') : '',
            'birth_place' => $personalInformation?->birth_place ?? '',
            'nationality' => $personalInformation?->nationality ?: ($personalInformation?->birth_country ?? ''),
            'disability' => '',
            'phone' => $this->formatPhoneContacts($personalInformation?->contacts),
            'email' => $personalInformation?->email ?? '',
            'level' => $student->level ?? '',
            'specialty' => $student->department?->name ?? '',
            'weighted_average' => '',
            'cuca_opinion' => $this->formatOpinion($student->cuca_opinion),
            'cuca_comment' => $student->cuca_comment ?? '',
            'cuo_opinion' => $this->formatOpinion($student->cuo_opinion),
            'cuo_comment' => $student->cuo_comment ?? '',
        ];
    }

    private function formatPhoneContacts(mixed $contacts): string
    {
        if (is_string($contacts)) {
            $contacts = json_decode($contacts, true) ?? [];
        }

        if (!is_array($contacts)) {
            return '';
        }

        $phones = $contacts['phone']
            ?? $contacts['telephone']
            ?? $contacts['mobile']
            ?? $contacts['tel']
            ?? (array_is_list($contacts) ? $contacts : []);
        $phones = is_array($phones) ? $phones : [$phones];

        $phones = array_map(static function ($phone): string {
            if (is_array($phone)) {
                $phone = $phone['phone'] ?? $phone['telephone'] ?? $phone['mobile'] ?? $phone['tel'] ?? '';
            }

            return is_scalar($phone) ? trim((string) $phone) : '';
        }, $phones);

        return implode(' / ', array_filter($phones, static fn (string $phone): bool => $phone !== ''));
    }

    private function formatOpinion(?string $opinion): string
    {
        return match (strtolower(trim((string) $opinion))) {
            'favorable' => 'Favorable',
            'defavorable' => 'Défavorable',
            default => '',
        };
    }

    public function generateFilename(string $extension, array $data): string
    {
        $department = str_replace(' ', '_', $data['department']);
        $academicYear = str_replace(['/', '-'], '_', $data['academicYear']);
        $cohort = $data['cohort'] ?? 'all';
        $dateTime = now()->format('Ymd_His');
        
        return "LISTE_CUCA_CUO_{$academicYear}_{$department}_{$cohort}_{$dateTime}.{$extension}";
    }

    public function getTemplate(): string
    {
        return 'liste-cuca-cuo';
    }

    public function prepareEmailsExportData(array $filters): array
    {
        \Log::info('=== prepareEmailsExportData START ===');
        $query = PendingStudent::with(['personalInformation', 'department', 'academicYear']);
        
        if (!empty($filters['year']) && $filters['year'] !== 'all') {
            if (is_numeric($filters['year'])) {
                $query->where('academic_year_id', $filters['year']);
                \Log::info('Filter by year:', ['year' => $filters['year']]);
            }
        }
        
        if (!empty($filters['filiere']) && $filters['filiere'] !== 'all') {
            if (is_numeric($filters['filiere'])) {
                $query->where('department_id', $filters['filiere']);
                \Log::info('Filter by filiere:', ['filiere' => $filters['filiere']]);
            }
        }
        
        if (!empty($filters['cohort']) && $filters['cohort'] !== 'all' && !empty($filters['year']) && is_numeric($filters['year'])) {
            $periods = \DB::table('submission_periods')
                ->where('academic_year_id', $filters['year'])
                ->select('start_date', 'end_date')
                ->groupBy('start_date', 'end_date')
                ->orderBy('start_date')
                ->get();
            
            $cohortIndex = (int)$filters['cohort'] - 1;
            if (isset($periods[$cohortIndex])) {
                $period = $periods[$cohortIndex];
                $query->whereDate('created_at', '>=', $period->start_date)
                      ->whereDate('created_at', '<=', $period->end_date);
                \Log::info('Filter by cohort:', ['cohort' => $filters['cohort']]);
            }
        }
        
        // Trier par département puis par nom
        $pendingStudents = $query->orderBy('department_id')
            ->get()
            ->sortBy(function($student) {
                return $student->personalInformation->last_name;
            });
        
        \Log::info('Students fetched:', ['count' => $pendingStudents->count()]);
        
        $academicYear = null;
        if (!empty($filters['year']) && is_numeric($filters['year'])) {
            $academicYear = AcademicYear::find($filters['year']);
        } else {
            $academicYear = AcademicYear::where('is_current', true)->first();
        }
        
        // Grouper par filière
        $studentsByDepartment = $pendingStudents->groupBy(function($student) {
            return $student->department->name ?? 'Sans filière';
        });
        
        \Log::info('Grouped by department:', ['departments' => $studentsByDepartment->keys()->toArray()]);
        
        $emails = $pendingStudents->map(function($student) {
            return [
                'name' => $student->personalInformation->last_name . ' ' . $student->personalInformation->first_names,
                'email' => $student->personalInformation->email,
                'department' => $student->department->name ?? 'N/A',
            ];
        });
        
        \Log::info('=== prepareEmailsExportData END ===');
        
        return [
            'emails' => $emails,
            'studentsByDepartment' => $studentsByDepartment,
            'academicYear' => $academicYear?->academic_year ?? 'N/A',
            'totalStudents' => $pendingStudents->count(),
            'exportDate' => now()->format('d/m/Y'),
        ];
    }

    public function generateEmailsFilename(array $data): string
    {
        $academicYear = str_replace(['/', '-'], '_', $data['academicYear']);
        $dateTime = now()->format('Ymd_His');
        
        return "EMAILS_ETUDIANTS_{$academicYear}_{$dateTime}.pdf";
    }

    /**
     * Prépare les données pour l'export des étudiants validés par type
     */
    public function prepareValidatedStudentsByTypeExportData(array $filters): array
    {
        $academicYearId = $filters['year'];
        $type = $filters['type']; // 'prepa', 'licence', 'specialite'
        
        $query = PendingStudent::with(['personalInformation', 'department.cycle', 'academicYear'])
            ->where('academic_year_id', $academicYearId);
        
        $students = collect();
        $typeLabel = '';
        $validationCriteria = '';
        
        switch ($type) {
            case 'prepa':
                $students = $query->get()->filter(function($student) {
                    $departmentName = strtolower($student->department->name ?? '');
                    $isPrepa = strpos($departmentName, 'prepa') !== false || strpos($departmentName, 'prépa') !== false;
                    return $isPrepa && $student->cuca_opinion === 'favorable';
                });
                $typeLabel = 'Classes Préparatoires';
                $validationCriteria = 'CUCA';
                break;
                
            case 'licence':
                $students = $query->get()->filter(function($student) {
                    $departmentName = strtolower($student->department->name ?? '');
                    $isPrepa = strpos($departmentName, 'prepa') !== false || strpos($departmentName, 'prépa') !== false;
                    $isSpecialite = strpos($departmentName, 'spécialité') !== false || strpos($departmentName, 'specialite') !== false;
                    return !$isPrepa && !$isSpecialite && $student->cuo_opinion === 'favorable';
                });
                $typeLabel = 'Licence / Master';
                $validationCriteria = 'CUO';
                break;
                
            case 'specialite':
                $students = $query->get()->filter(function($student) {
                    $departmentName = strtolower($student->department->name ?? '');
                    $isSpecialite = strpos($departmentName, 'spécialité') !== false || strpos($departmentName, 'specialite') !== false;
                    return $isSpecialite && $student->cuo_opinion === 'favorable';
                });
                $typeLabel = 'Première Année de Spécialité';
                $validationCriteria = 'CUO';
                break;
        }
        
        $students = $students->sortBy(function($student) {
            return $student->personalInformation->last_name;
        });
        
        $academicYear = AcademicYear::find($academicYearId);
        
        return [
            'students' => $students,
            'totalStudents' => $students->count(),
            'typeLabel' => $typeLabel,
            'validationCriteria' => $validationCriteria,
            'type' => $type,
            'academicYear' => $academicYear?->academic_year ?? 'N/A',
            'exportDate' => now()->format('d/m/Y'),
            'exportTime' => now()->format('H:i'),
        ];
    }
    
    /**
     * Génère le nom de fichier pour l'export des étudiants validés
     */
    public function generateValidatedStudentsFilename(array $data): string
    {
        $academicYear = str_replace(['/', '-'], '_', $data['academicYear']);
        $type = strtoupper($data['type']);
        $dateTime = now()->format('Ymd_His');
        
        return "ETUDIANTS_VALIDES_{$type}_{$academicYear}_{$dateTime}.pdf";
    }}
