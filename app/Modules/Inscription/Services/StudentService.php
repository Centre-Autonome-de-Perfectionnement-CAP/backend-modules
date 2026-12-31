<?php

namespace App\Modules\Inscription\Services;

use App\Services\DatabaseAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Modules\Core\Services\PdfService;
use App\Modules\Core\Services\NationalityService;
use App\Modules\Inscription\Exports\PresenceSheetExport;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Service de gestion des étudiants
 */
class StudentService
{
    /**
     * Sous-requête SQL retournant le nom du groupe de classe d'un étudiant (un seul).
     *
     * On n'utilise pas de jointure sur student_groups : un étudiant présent dans
     * plusieurs groupes de la même classe (ex. groupes "A" créés en double) produirait
     * une ligne par groupe, donc des doublons dans les listes et les fiches PDF.
     * Nécessite les tables student_pending_student et pending_students dans la requête.
     */
    public static function groupNameSql(): string
    {
        return "SELECT cg.group_name FROM student_groups sg "
            . "JOIN class_groups cg ON cg.id = sg.class_group_id "
            . "WHERE sg.student_id = student_pending_student.student_id "
            . "AND cg.academic_year_id = pending_students.academic_year_id "
            . "AND cg.department_id = pending_students.department_id "
            . "AND cg.study_level = pending_students.level "
            . "ORDER BY cg.id LIMIT 1";
    }

    /**
     * Récupère tous les étudiants avec pagination et filtres
     */
    public function getAll(array $filters = [], int $perPage = 10)
    {
        $query = DB::table('pending_students')
            ->join('personal_information', 'pending_students.personal_information_id', '=', 'personal_information.id')
            ->join('departments', 'pending_students.department_id', '=', 'departments.id')
            ->join('academic_years', 'pending_students.academic_year_id', '=', 'academic_years.id')
            ->join('student_pending_student', 'pending_students.id', '=', 'student_pending_student.pending_student_id')
            ->leftJoin('entry_diplomas', 'pending_students.entry_diploma_id', '=', 'entry_diplomas.id')
            ->select(
                'pending_students.id',
                'student_pending_student.id as student_pending_student_id',
                'student_pending_student.student_id',
                // ✅ AJOUT : personal_information.id pour les appels assign/remove
                'personal_information.id as personal_information_id',
                DB::raw(DatabaseAdapter::concat(['personal_information.last_name', "' '", 'personal_information.first_names']) . ' as nomPrenoms'),
                'personal_information.gender as sexe',
                'personal_information.birth_date as dateNaissance',
                // ✅ AJOUT : photo de l'étudiant
                'personal_information.photo',
                'departments.name as filiere',
                'pending_students.level as niveau',
                'academic_years.academic_year as annee',
                'entry_diplomas.name as entryDiploma',
                'pending_students.status as status',
                'pending_students.status as statut', // FUSION : clé historique (main) conservée en plus de 'status' (develop)
                'personal_information.email',
                DB::raw(DatabaseAdapter::jsonExtract('personal_information.contacts', '$.phone') . ' as telephone'),
                DB::raw("(SELECT student_id_number FROM students WHERE students.id = student_pending_student.student_id) as matricule"),
                // FUSION develop/main : 'groupe' (main, sous-requête sans doublons)
                // + 'classGroupName' (develop, verrouillage côté frontend) - même valeur,
                // la jointure class_groups ayant été remplacée sur main par groupNameSql().
                DB::raw('(' . self::groupNameSql() . ') as groupe'),
                DB::raw('(' . self::groupNameSql() . ') as classGroupName'),
                // ✅ (develop) role_id depuis personal_information pour détecter le responsable
                'personal_information.role_id'
            )
            ->where('pending_students.status', '!=', 'pending');

        // Filtre année
        if (!empty($filters['year']) && $filters['year'] !== 'all') {
            // Inclut les étudiants dont le dossier courant est de cette année,
            // OU qui possèdent un parcours académique (ex. historique Prépa
            // rattaché) pour cette année. Ainsi un étudiant rattaché à une année
            // antérieure (ex. Prépa 2022) apparaît aussi en filtrant sur 2022,
            // en plus de son année courante.
            $query->where(function ($q) use ($filters) {
                if (is_numeric($filters['year'])) {
                    $q->where('academic_years.id', $filters['year']);
                } else {
                    $q->where('academic_years.academic_year', $filters['year']);
                }

                // N'inclure via academic_paths que les parcours ACTIFS (sans décision finale)
                // pour éviter qu'un étudiant transféré ou passé apparaisse encore dans l'ancienne année
                $q->orWhereExists(function ($sub) use ($filters) {
                    $sub->select(DB::raw(1))
                        ->from('academic_paths')
                        ->join('academic_years as path_year', 'path_year.id', '=', 'academic_paths.academic_year_id')
                        ->whereColumn('academic_paths.student_pending_student_id', 'student_pending_student.id')
                        ->whereNull('academic_paths.year_decision'); // parcours actif uniquement

                    if (is_numeric($filters['year'])) {
                        $sub->where('path_year.id', $filters['year']);
                    } else {
                        $sub->where('path_year.academic_year', $filters['year']);
                    }
                });
            });
        }

        // Filtre filière
        if (!empty($filters['filiere']) && $filters['filiere'] !== 'all') {
            if (is_numeric($filters['filiere'])) {
                $query->where('departments.id', $filters['filiere']);
            } else {
                $query->where('departments.name', $filters['filiere']);
            }
        }

        // Filtre diplôme d'entrée
        if (!empty($filters['entry_diploma']) && $filters['entry_diploma'] !== 'all') {
            $query->where('entry_diplomas.name', $filters['entry_diploma']);
        }

        // Filtre niveau
        if (!empty($filters['niveau']) && $filters['niveau'] !== 'all') {
            $query->where('pending_students.level', $filters['niveau']);
        }

        // Filtre cohorte
        if (!empty($filters['cohort']) && $filters['cohort'] !== 'all') {
            $query->whereNotNull('student_pending_student.id')
                  ->whereExists(function ($subQuery) use ($filters) {
                      $subQuery->select(DB::raw(1))
                          ->from('academic_paths')
                          ->whereColumn('academic_paths.student_pending_student_id', 'student_pending_student.id')
                          ->where('academic_paths.cohort', $filters['cohort']);
                  });
        }

        // Filtre redoublant
        if (!empty($filters['redoublant']) && $filters['redoublant'] !== 'all') {
            // Ce filtre est appliqué après la transformation (voir ci-dessous)
        }

        // Recherche texte
        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where(
                    DB::raw(DatabaseAdapter::concat(['personal_information.last_name', "' '", 'personal_information.first_names'])),
                    'like',
                    "%{$search}%"
                )->orWhere(
                    DB::raw("(SELECT student_id_number FROM students WHERE students.id = student_pending_student.student_id)"),
                    'like',
                    "%{$search}%"
                );
            });
        }

        $query->orderBy('personal_information.last_name')
              ->orderBy('personal_information.first_names');

        $results = $query->paginate($perPage);

        // Transformation : ajout des champs calculés
        $results->getCollection()->transform(function ($student) use ($filters) {
            // status redoublant
            $student->redoublant = (
                $student->niveau &&
                $this->isRepeatingStudent($student->student_pending_student_id, $student->niveau)
            ) ? 'Oui' : 'Non';

            // ✅ AJOUT : booléen isClassResponsible (role_id = 9 dans personal_information)
            $student->isClassResponsible = ((int) $student->role_id === 9);

            return $student;
        });

        // Filtre redoublant appliqué après transformation
        if (!empty($filters['redoublant']) && $filters['redoublant'] !== 'all') {
            $filteredItems = $results->getCollection()->filter(function ($student) use ($filters) {
                return $student->redoublant === $filters['redoublant'];
            })->values();
            $results->setCollection($filteredItems);
        }

        return $results;
    }

    /**
     * Récupère les détails d'un étudiant par ID
     */
    public function getById(int $id)
    {
        $student = DB::table('pending_students')
            ->join('personal_information', 'pending_students.personal_information_id', '=', 'personal_information.id')
            ->join('departments', 'pending_students.department_id', '=', 'departments.id')
            ->join('academic_years', 'pending_students.academic_year_id', '=', 'academic_years.id')
            ->join('student_pending_student', 'pending_students.id', '=', 'student_pending_student.pending_student_id')
            ->leftJoin('entry_diplomas', 'pending_students.entry_diploma_id', '=', 'entry_diplomas.id')
            ->select(
                'pending_students.id',
                'student_pending_student.id as student_pending_student_id',
                'personal_information.id as personal_information_id',
                DB::raw(DatabaseAdapter::concat(['personal_information.last_name', "' '", 'personal_information.first_names']) . ' as nomPrenoms'),
                'personal_information.gender as sexe',
                'personal_information.birth_date as dateNaissance',
                'personal_information.photo',
                'departments.name as filiere',
                'pending_students.level as niveau',
                'academic_years.academic_year as annee',
                'entry_diplomas.name as entryDiploma',
                'pending_students.status as status',
                'pending_students.status as statut', // FUSION : clé historique (main) conservée en plus de 'status' (develop)
                'personal_information.email',
                DB::raw(DatabaseAdapter::jsonExtract('personal_information.contacts', '$.phone') . ' as telephone'),
                DB::raw("(SELECT student_id_number FROM students WHERE students.id = student_pending_student.student_id) as matricule"),
                DB::raw('(' . self::groupNameSql() . ') as groupe'),
                // Année de l'historique Prépa rattaché (academic_paths), si présente :
                // elle doit primer sur l'année du dossier courant pour l'affichage.
                DB::raw("(SELECT ay.academic_year FROM academic_paths ap JOIN academic_years ay ON ay.id = ap.academic_year_id WHERE ap.student_pending_student_id = student_pending_student.id AND (ap.study_level LIKE '%prepa%' OR ap.study_level LIKE '%prépa%') ORDER BY ap.academic_year_id ASC LIMIT 1) as annee_prepa"),
                DB::raw('(' . self::groupNameSql() . ') as classGroupName'), // FUSION : clé develop conservée
                'personal_information.role_id'
            )
            ->where('pending_students.id', $id)
            ->first();

        if ($student) {
            if (!empty($student->annee_prepa)) {
                $student->annee = $student->annee_prepa;
            }
            $student->redoublant = (
                $student->niveau &&
                $this->isRepeatingStudent($student->student_pending_student_id, $student->niveau)
            ) ? 'Oui' : 'Non';

            $student->isClassResponsible = ((int) $student->role_id === 9);
        }

        return $student;
    }

    /**
     * Vérifie si un étudiant est redoublant pour un niveau donné
     */
    public function isRepeatingStudent(?int $studentPendingStudentId, string $level): bool
    {
        if (!$studentPendingStudentId) {
            return false;
        }

        try {
            $count = DB::table('academic_paths')
                ->where('student_pending_student_id', $studentPendingStudentId)
                ->where('study_level', $level)
                ->distinct()
                ->count('academic_year_id');

            return $count > 1;
        } catch (\Exception $e) {
            Log::error('Erreur lors de la vérification du status redoublant', [
                'student_pending_student_id' => $studentPendingStudentId,
                'level' => $level,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Exporter la liste des étudiants en PDF
     */
    public function exportListePdf(array $filters = [])
    {
        $pdfService = app(PdfService::class);
        $students   = $this->getAllForExport($filters);

        $academicYear = null;
        $department   = null;

        if (!empty($filters['year']) && is_numeric($filters['year'])) {
            $academicYear = DB::table('academic_years')->where('id', $filters['year'])->first();
        }
        if (!empty($filters['filiere']) && is_numeric($filters['filiere'])) {
            $department = DB::table('departments')->where('id', $filters['filiere'])->first();
        }

        $classeLabel = ($department && $department->abbreviation
            ? $department->abbreviation
            : ($filters['filiere'] ?? 'N/A')) . '-' . ($filters['niveau'] ?? 'N/A');

        $data = [
            'annee'    => $academicYear ? $academicYear->academic_year : ($filters['year'] ?? 'N/A'),
            'filiere'  => $department ? $department->name : ($filters['filiere'] ?? 'N/A'),
            'classe'   => $classeLabel,
            'cohort'   => $filters['cohort'] ?? 'all',
            'etudiants' => $students,
        ];

        $dateTime = now()->format('Ymd_His');
        $filename = 'LISTE_ETUDIANTS_'
            . ($academicYear ? str_replace(['/', '-'], '_', $academicYear->academic_year) : 'N_A')
            . '_' . ($department && $department->abbreviation ? $department->abbreviation : 'N_A')
            . '_' . ($filters['niveau'] ?? 'N_A')
            . '_' . $dateTime . '.pdf';

        return $pdfService->downloadWithTemplate(
            'liste-etudiants',
            $data,
            $filename,
            ['orientation' => 'portrait']
        );
    }

    /**
     * Exporter la liste des étudiants en Excel
     */
    public function exportListeExcel(array $filters = [])
    {
        $students     = $this->getAllForExport($filters);
        $academicYear = null;
        $department   = null;

        if (!empty($filters['year']) && is_numeric($filters['year'])) {
            $academicYear = DB::table('academic_years')->where('id', $filters['year'])->first();
        }
        if (!empty($filters['filiere']) && is_numeric($filters['filiere'])) {
            $department = DB::table('departments')->where('id', $filters['filiere'])->first();
        }

        $classeLabel = ($department && $department->abbreviation
            ? $department->abbreviation
            : ($filters['filiere'] ?? 'N/A')) . '-' . ($filters['niveau'] ?? 'N/A');

        $filename = 'LISTE_ETUDIANTS_'
            . ($academicYear ? str_replace(['/', '-'], '_', $academicYear->academic_year) : 'N_A')
            . '_' . ($department && $department->abbreviation ? $department->abbreviation : 'N_A')
            . '_' . ($filters['niveau'] ?? 'N_A')
            . '_' . now()->format('Ymd_His') . '.xlsx';

        return Excel::download(
            new \App\Modules\Inscription\Exports\StudentsListExport($students->all(), [
                'annee'   => $academicYear?->academic_year ?? ($filters['year'] ?? 'N/A'),
                'filiere' => $department?->name ?? ($filters['filiere'] ?? 'N/A'),
                'classe'  => $classeLabel,
            ]),
            $filename
        );
    }

    /**
     * Exporter la fiche de présence en PDF
     */
    public function exportFichePresence(array $filters = [])
    {
        $pdfService = app(PdfService::class);
        $students = $this->getAllForExport($filters);

        $academicYear = null;
        $department = null;

        if (!empty($filters['year']) && is_numeric($filters['year'])) {
            $academicYear = DB::table('academic_years')->where('id', $filters['year'])->first();
        }
        if (!empty($filters['filiere']) && is_numeric($filters['filiere'])) {
            $department = DB::table('departments')->where('id', $filters['filiere'])->first();
        }

        $etudiantsEnAttente = $students->map(function ($student) {
            return [
                'matricule' => $student->matricule ?? 'N/A',
                'nom'       => explode(' ', $student->nomPrenoms)[0] ?? '',
                'prenoms'   => implode(' ', array_slice(explode(' ', $student->nomPrenoms), 1)) ?: '',
                'red'       => $student->redoublant === 'Oui',
                'nationalite' => NationalityService::getNationality($student->nationality ?? ''),
            ];
        });

        $classeLabel = ($department && $department->abbreviation
            ? $department->abbreviation
            : ($filters['filiere'] ?? 'N/A')) . '-' . ($filters['niveau'] ?? 'N/A');

        $data = [
            'annee'              => $academicYear ? $academicYear->academic_year : ($filters['year'] ?? 'N/A'),
            'filiere'            => $department ? $department->name : ($filters['filiere'] ?? 'N/A'),
            'classe'             => $classeLabel,
            'etudiantsEnAttente' => $etudiantsEnAttente,
        ];

        $cohort   = $filters['cohort'] ?? 'all';
        $dateTime = now()->format('Ymd_His');
        $filename = 'FICHE_PRESENCE_'
            . ($academicYear ? str_replace(['/', '-'], '_', $academicYear->academic_year) : 'N_A')
            . '_COHORTE_' . $cohort
            . '_' . ($department && $department->abbreviation ? $department->abbreviation : 'N_A')
            . '_' . ($filters['niveau'] ?? 'N_A');
        if (!empty($filters['groupe'])) {
            $filename .= '_GROUPE_' . $filters['groupe'];
        }
        $filename .= '_' . $dateTime . '.pdf';

        return $pdfService->downloadWithTemplate(
            'liste-presence',
            $data,
            $filename,
            ['orientation' => 'portrait']
        );
    }

    public function exportFichePresenceExcel(array $filters = [])
    {
        $students = $this->getAllForExport($filters);
        $academicYear = null;
        $department = null;

        if (!empty($filters['year']) && is_numeric($filters['year'])) {
            $academicYear = DB::table('academic_years')->where('id', $filters['year'])->first();
        }
        if (!empty($filters['filiere']) && is_numeric($filters['filiere'])) {
            $department = DB::table('departments')->where('id', $filters['filiere'])->first();
        }

        $classeLabel = ($department && $department->abbreviation
            ? $department->abbreviation
            : ($filters['filiere'] ?? 'N/A')) . '-' . ($filters['niveau'] ?? 'N/A');
        $cohort = $filters['cohort'] ?? 'all';
        $filename = 'FICHE_PRESENCE_'
            . ($academicYear ? str_replace(['/', '-'], '_', $academicYear->academic_year) : 'N_A')
            . '_COHORTE_' . $cohort
            . '_' . ($department && $department->abbreviation ? $department->abbreviation : 'N_A')
            . '_' . ($filters['niveau'] ?? 'N_A');
        if (!empty($filters['groupe'])) {
            $filename .= '_GROUPE_' . $filters['groupe'];
        }

        return Excel::download(
            new PresenceSheetExport($students->all(), [
                'annee' => $academicYear?->academic_year ?? ($filters['year'] ?? 'N/A'),
                'filiere' => $department?->name ?? ($filters['filiere'] ?? 'N/A'),
                'classe' => $classeLabel,
            ]),
            $filename . '_' . now()->format('Ymd_His') . '.xlsx'
        );
    }

    /**
     * Exporter la fiche d'émargement en PDF
     */
    public function exportFicheEmargement(array $filters = [])
    {
        $pdfService = app(PdfService::class);
        $students = $this->getAllForExport($filters);

        $academicYear = null;
        $department = null;

        if (!empty($filters['year']) && is_numeric($filters['year'])) {
            $academicYear = DB::table('academic_years')->where('id', $filters['year'])->first();
        }
        if (!empty($filters['filiere']) && is_numeric($filters['filiere'])) {
            $department = DB::table('departments')->where('id', $filters['filiere'])->first();
        }

        $etudiants = $students->map(function ($student) {
            return (object) [
                'etudiant' => (object) [
                    'matricule' => $student->matricule ?? 'N/A',
                    'nom'       => explode(' ', $student->nomPrenoms)[0] ?? '',
                    'prenoms'   => implode(' ', array_slice(explode(' ', $student->nomPrenoms), 1)) ?: '',
                    'red'       => $student->redoublant === 'Oui',
                ],
            ];
        });

        $classeLabel = ($department && $department->abbreviation
            ? $department->abbreviation
            : ($filters['filiere'] ?? 'N/A')) . '-' . ($filters['niveau'] ?? 'N/A');

        $data = [
            'annee'    => $academicYear ? $academicYear->academic_year : ($filters['year'] ?? 'N/A'),
            'filiere'  => $department ? $department->name : ($filters['filiere'] ?? 'N/A'),
            'classe'   => $classeLabel,
            'etudiants' => $etudiants,
        ];

        $cohort   = $filters['cohort'] ?? 'all';
        $dateTime = now()->format('Ymd_His');
        $filename = 'FICHE_EMARGEMENT_'
            . ($academicYear ? str_replace(['/', '-'], '_', $academicYear->academic_year) : 'N_A')
            . '_COHORTE_' . $cohort
            . '_' . ($department && $department->abbreviation ? $department->abbreviation : 'N_A')
            . '_' . ($filters['niveau'] ?? 'N_A');
        if (!empty($filters['groupe'])) {
            $filename .= '_GROUPE_' . $filters['groupe'];
        }
        $filename .= '_' . $dateTime . '.pdf';

        return $pdfService->downloadWithTemplate(
            'liste-emargement',
            $data,
            $filename,
            ['orientation' => 'portrait']
        );
    }

    /**
     * Récupère tous les étudiants pour l'export (sans pagination)
     */
    private function getAllForExport(array $filters = [])
    {
        $query = DB::table('students')
            ->join('student_pending_student', 'students.id', '=', 'student_pending_student.student_id')
            ->join('pending_students', 'student_pending_student.pending_student_id', '=', 'pending_students.id')
            ->join('personal_information', 'pending_students.personal_information_id', '=', 'personal_information.id')
            ->join('departments', 'pending_students.department_id', '=', 'departments.id')
            ->join('academic_years', 'pending_students.academic_year_id', '=', 'academic_years.id')
            ->select(
                'students.id',
                'student_pending_student.id as student_pending_student_id',
                'students.student_id_number as matricule',
                DB::raw("CONCAT(personal_information.last_name, ' ', personal_information.first_names) as nomPrenoms"),
                'pending_students.level as niveau',
                'personal_information.gender as sexe',
                'personal_information.birth_date as dateNaissance',
                'personal_information.birth_place as lieuNaissance',
                'personal_information.email',
                DB::raw(DatabaseAdapter::jsonExtract('personal_information.contacts', '$.phone') . ' as telephone'),
                'personal_information.nationality'
            );

        if (!empty($filters['year']) && $filters['year'] !== 'all') {
            if (is_numeric($filters['year'])) {
                $query->where('academic_years.id', $filters['year']);
            } else {
                $query->where('academic_years.academic_year', $filters['year']);
            }
        }

        if (!empty($filters['filiere']) && $filters['filiere'] !== 'all') {
            if (is_numeric($filters['filiere'])) {
                $query->where('departments.id', $filters['filiere']);
            } else {
                $query->where('departments.name', $filters['filiere']);
            }
        }

        if (!empty($filters['niveau']) && $filters['niveau'] !== 'all') {
            $query->where('pending_students.level', $filters['niveau']);
        }

        if (!empty($filters['cohort']) && $filters['cohort'] !== 'all') {
            $query->whereNotNull('student_pending_student.id')
                  ->whereExists(function ($subQuery) use ($filters) {
                      $subQuery->select(DB::raw(1))
                          ->from('academic_paths')
                          ->whereColumn('academic_paths.student_pending_student_id', 'student_pending_student.id')
                          ->where('academic_paths.cohort', $filters['cohort']);
                  });
        }

        if (!empty($filters['groupe']) && $filters['groupe'] !== 'all') {
            $query->whereExists(function ($subQuery) use ($filters) {
                $subQuery->select(DB::raw(1))
                    ->from('student_groups')
                    ->join('class_groups', 'class_groups.id', '=', 'student_groups.class_group_id')
                    ->whereColumn('student_groups.student_id', 'student_pending_student.student_id')
                    ->whereColumn('class_groups.academic_year_id', 'pending_students.academic_year_id')
                    ->whereColumn('class_groups.department_id', 'pending_students.department_id')
                    ->whereColumn('class_groups.study_level', 'pending_students.level')
                    ->where('class_groups.group_name', $filters['groupe']);
            });
        }

        $query->orderBy('personal_information.last_name')
              ->orderBy('personal_information.first_names');

        $results = collect($query->get());

        $results->transform(function ($student) {
            $student->redoublant = (
                $student->niveau &&
                $this->isRepeatingStudent($student->student_pending_student_id, $student->niveau)
            ) ? 'Oui' : 'Non';
            return $student;
        });

        return $results;
    }

    /**
     * Met à jour les informations d'un étudiant
     */
    public function update(int $id, array $data)
    {
        try {
            DB::beginTransaction();

            $pendingStudent = DB::table('pending_students')->where('id', $id)->first();

            if (!$pendingStudent) {
                DB::rollBack();
                return null;
            }

            $personalInfoData = [];
            if (isset($data['first_name']))    $personalInfoData['first_names'] = $data['first_name'];
            if (isset($data['last_name']))     $personalInfoData['last_name']   = $data['last_name'];
            if (isset($data['email']))         $personalInfoData['email']       = $data['email'];
            if (isset($data['gender'])) {
                $gender = $data['gender'];
                if (in_array($gender, ['Masculin', 'M'])) $gender = 'M';
                elseif (in_array($gender, ['Féminin', 'F'])) $gender = 'F';
                $personalInfoData['gender'] = $gender;
            }
            if (isset($data['date_of_birth'])) $personalInfoData['birth_date'] = $data['date_of_birth'];

            if (!empty($personalInfoData)) {
                DB::table('personal_information')
                    ->where('id', $pendingStudent->personal_information_id)
                    ->update($personalInfoData);
            }

            if (isset($data['phone'])) {
                $personalInfo = DB::table('personal_information')
                    ->where('id', $pendingStudent->personal_information_id)
                    ->first();
                $contacts = json_decode($personalInfo->contacts ?? '{}', true);
                $contacts['phone'] = $data['phone'];
                DB::table('personal_information')
                    ->where('id', $pendingStudent->personal_information_id)
                    ->update(['contacts' => json_encode($contacts)]);
            }

            DB::commit();
            return $this->getById($id);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erreur lors de la mise à jour de l\'étudiant', [
                'id'    => $id,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }
}
