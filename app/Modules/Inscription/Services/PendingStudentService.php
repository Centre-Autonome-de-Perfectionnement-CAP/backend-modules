<?php

namespace App\Modules\Inscription\Services;

use App\Exceptions\BusinessException;
use App\Modules\Finance\Models\Transaction;
use App\Modules\Inscription\Models\PendingStudent;
use App\Modules\Inscription\Models\PersonalInformation;
use App\Modules\Stockage\Models\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PendingStudentService
{
    /**
     * Récupérer tous les étudiants en attente avec filtres
     */
    public function getAll(array $filters = [], int $perPage = 15)
    {
        $query = PendingStudent::query()->with([
            'entryDiploma',
            'personalInformation',
            'department',
            'academicYear',
        ]);
        if (! empty($filters['department_id']) && is_numeric($filters['department_id'])) {
            $query->where('department_id', $filters['department_id']);
        }

        if (! empty($filters['academic_year_id']) && is_numeric($filters['academic_year_id'])) {
            $query->where('academic_year_id', $filters['academic_year_id']);
        }

        // Filtre par diplôme d'entrée
        if (! empty($filters['entry_diploma_id']) && is_numeric($filters['entry_diploma_id'])) {
            $query->where('entry_diploma_id', $filters['entry_diploma_id']);
        }

        // Filtre par niveau
        if (! empty($filters['level'])) {
            $query->where('level', $filters['level']);
        }

        // Filtre par cohorte / vague
        if (! empty($filters['cohort'])) {
            $cohortNum = (int) $filters['cohort'];
            $query->where(function ($q) use ($cohortNum, $filters) {
                $q->where('initial_wave', $cohortNum);

                // Fallback pour anciens enregistrements sans initial_wave
                if (! empty($filters['academic_year_id'])) {
                    $periodQuery = \DB::table('submission_periods')
                        ->where('academic_year_id', $filters['academic_year_id']);

                    if (! empty($filters['department_id']) && is_numeric($filters['department_id'])) {
                        $periodQuery->where('department_id', $filters['department_id']);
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

        // Recherche
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('tracking_code', 'like', "%{$search}%")
                    ->orWhereHas('personalInformation', function ($subQuery) use ($search) {
                        $subQuery->where('first_names', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        return $query->orderBy('created_at', 'desc')->paginate($perPage);
    }

    /**
     * Créer un étudiant en attente
     */
    public function create(array $data): PendingStudent
    {
        return DB::transaction(function () use ($data) {
            // Si personal_information_id n'est pas fourni, créer d'abord PersonalInformation
            if (! isset($data['personal_information_id'])) {
                $personalInfo = \App\Modules\Inscription\Models\PersonalInformation::create([
                    'first_names' => $data['first_name'] ?? null,
                    'last_name' => $data['last_name'] ?? null,
                    'email' => $data['email'] ?? null,
                    'contacts' => isset($data['phone']) ? ['phone' => $data['phone']] : null,
                    'entry_diploma_id' => $data['entry_diploma_id'] ?? null,
                ]);
                $data['personal_information_id'] = $personalInfo->id;
            }

            $pendingStudent = PendingStudent::create([
                'personal_information_id' => $data['personal_information_id'],
                'tracking_code' => $this->generateTrackingCode(),
                'department_id' => $data['department_id'] ?? null,
                'academic_year_id' => $data['academic_year_id'] ?? null,
                'level' => $data['level'] ?? null,
                'entry_diploma_id' => $data['entry_diploma_id'],
                'status' => 'pending',
                'documents' => $data['documents'] ?? [],
            ]);

            Log::info('Étudiant en attente créé', [
                'pending_student_id' => $pendingStudent->id,
                'tracking_code' => $pendingStudent->tracking_code,
            ]);

            return $pendingStudent->load('personalInformation', 'entryDiploma');
        });
    }

    /**
     * Générer un code de suivi unique
     */
    private function generateTrackingCode(): string
    {
        do {
            $code = 'CAP-'.strtoupper(Str::random(8));
        } while (PendingStudent::where('tracking_code', $code)->exists());

        return $code;
    }

    /**
     * Récupérer un étudiant en attente par ID
     */
    public function getById(int $id): ?PendingStudent
    {
        return PendingStudent::with([
            'entryDiploma',
            'personalInformation',
            'department',
            'academicYear',
            'studentPendingStudents.student',
            'files',
        ])->find($id);
    }

    /**
     * Mettre à jour un étudiant en attente
     */
    public function update(PendingStudent $pendingStudent, array $data): PendingStudent
    {
        return DB::transaction(function () use ($pendingStudent, $data) {
            // Mettre à jour les informations personnelles si elles sont fournies
            $personalInfoData = [];
            if (isset($data['first_name'])) {
                $personalInfoData['first_names'] = $data['first_name'];
                unset($data['first_name']);
            }
            if (isset($data['last_name'])) {
                $personalInfoData['last_name'] = $data['last_name'];
                unset($data['last_name']);
            }
            if (isset($data['email'])) {
                $personalInfoData['email'] = $data['email'];
                unset($data['email']);
            }
            if (isset($data['phone'])) {
                $contacts = $pendingStudent->personalInformation->contacts ?? [];
                $contacts['phone'] = $data['phone'];
                $personalInfoData['contacts'] = $contacts;
                unset($data['phone']);
            }

            // Mettre à jour PersonalInformation si nécessaire
            if (! empty($personalInfoData) && $pendingStudent->personalInformation) {
                $pendingStudent->personalInformation->update($personalInfoData);
            }

            // Mettre à jour PendingStudent
            $pendingStudent->update($data);

            Log::info('Étudiant en attente mis à jour', [
                'pending_student_id' => $pendingStudent->id,
                'tracking_code' => $pendingStudent->tracking_code,
            ]);

            return $pendingStudent->fresh([
                'entryDiploma',
                'personalInformation',
                'department',
                'academicYear',
            ]);
        });
    }

    /**
     * Suppression définitive d'un dossier : le dossier, ses pièces (fichiers
     * compris), sa fiche de confirmation et, si plus aucun autre dossier ne
     * l'utilise, la fiche d'identité du candidat. Refusée pour un dossier déjà
     * rattaché à un étudiant inscrit ou portant un paiement : ce serait effacer
     * un parcours ou une trace financière.
     */
    public function delete(PendingStudent $pendingStudent): void
    {
        if ($pendingStudent->studentPendingStudents()->exists()) {
            throw new BusinessException(
                'Ce dossier est rattaché à un étudiant inscrit : il ne peut pas être supprimé.',
                'DOSSIER_LIE_ETUDIANT', 409
            );
        }
        if (Transaction::where('pending_student_id', $pendingStudent->id)->exists()) {
            throw new BusinessException(
                'Ce dossier porte un paiement enregistré : il ne peut pas être supprimé.',
                'DOSSIER_LIE_PAIEMENT', 409
            );
        }

        $disk = [];
        DB::transaction(function () use ($pendingStudent, &$disk) {
            // Extraire les IDs de fichiers — compatible avec l'ancien format (int)
            // et le nouveau format ({ id, url, custom_name } ou { url, custom_name }).
            $rawDocs = is_array($pendingStudent->documents) ? $pendingStudent->documents : [];
            $ids = [];
            foreach ($rawDocs as $val) {
                if (is_int($val) || (is_string($val) && ctype_digit($val))) {
                    $ids[] = (int) $val;
                } elseif (is_array($val) && isset($val['id']) && is_numeric($val['id'])) {
                    $ids[] = (int) $val['id'];
                }
            }
            $ids = array_filter($ids);
            $files = File::withTrashed()->where(function ($q) use ($pendingStudent, $ids) {
                $q->whereIn('id', $ids ?: [0])->orWhere(function ($r) use ($pendingStudent) {
                    $r->where('module_name', 'inscription')->where('module_resource_type', 'pending_student')
                      ->where('module_resource_id', $pendingStudent->id);
                });
            })->get();
            foreach ($files as $file) {
                if ($file->disk && $file->disk !== 'external' && $file->extension !== 'url' && $file->path) {
                    $disk[] = [$file->disk, $file->path];
                }
                $file->forceDelete();
            }
            if ($pendingStudent->tracking_code) {
                $disk[] = ['local', 'inscriptions/fiches-confirmation/fiche_confirmation_' . $pendingStudent->tracking_code . '.pdf'];
            }

            $personId = $pendingStudent->personal_information_id;
            $pendingStudent->forceDelete();

            $person = $personId ? PersonalInformation::find($personId) : null;
            if ($person && !PendingStudent::withTrashed()->where('personal_information_id', $personId)->exists()) {
                $person->tokens()->delete();
                $person->delete();
            }
        });

        // Fichiers retirés du disque une fois la base à jour (une annulation
        // ne laisse jamais un dossier sans ses pièces).
        foreach ($disk as [$name, $path]) {
            try {
                Storage::disk($name)->delete($path);
            } catch (\Throwable $e) {
                Log::warning('Suppression de dossier : fichier non retiré du disque', ['path' => $path, 'error' => $e->getMessage()]);
            }
        }

        Log::info('Dossier supprimé définitivement', [
            'pending_student_id' => $pendingStudent->id,
            'tracking_code' => $pendingStudent->tracking_code,
            'by' => auth()->id(),
        ]);
    }

    /**
     * Changer le statut d'un étudiant en attente
     */
    public function changeStatus(PendingStudent $pendingStudent, string $status): PendingStudent
    {
        return DB::transaction(function () use ($pendingStudent, $status) {
            $oldStatus = $pendingStudent->status;

            Log::info('=== CHANGE STATUS START ===', [
                'pending_student_id' => $pendingStudent->id,
                'old_status' => $oldStatus,
                'new_status' => $status,
            ]);

            $pendingStudent->update(['status' => $status]);

            // Si le statut passe à "approved", créer l'étudiant officiel
            if ($status === 'approved' && $oldStatus !== 'approved') {
                Log::info('Status changed to approved, checking if student should be created');

                // Vérifier le cycle et le nom du département
                $department = $pendingStudent->department;
                $cycle = $department ? strtolower($department->cycle->name ?? '') : '';
                $departmentName = $department ? strtolower($department->name ?? '') : '';

                // Prépa = cycle Ingénierie ET nom contient "prepa"
                $isPrepa = (str_contains($cycle, 'ingénierie') || str_contains($cycle, 'ingenierie')) &&
                           (str_contains($departmentName, 'prépa') || str_contains($departmentName, 'prepa'));

                Log::info('Department and cycle info', [
                    'department_id' => $department?->id,
                    'department_name' => $department?->name,
                    'cycle' => $cycle,
                    'isPrepa' => $isPrepa,
                    'cuca_opinion' => $pendingStudent->cuca_opinion,
                    'cuo_opinion' => $pendingStudent->cuo_opinion,
                ]);

                $canCreateStudent = false;

                if ($isPrepa) {
                    // Prépa: seule CUCA décide
                    $canCreateStudent = true;
                    Log::info('Prépa detected, can create student');
                } else {
                    // Licence/Master et autres Ingénierie: seule CUO décide
                    $canCreateStudent = ($pendingStudent->cuo_opinion === 'favorable');
                    Log::info('Licence/Master/Autre Ingénierie detected', [
                        'cuo_opinion' => $pendingStudent->cuo_opinion,
                        'canCreateStudent' => $canCreateStudent,
                    ]);
                }

                if ($canCreateStudent) {
                    Log::info('Creating official student');
                    $this->createOfficialStudent($pendingStudent);
                } else {
                    Log::info('NOT creating student - conditions not met');
                }
            }

            Log::info('=== CHANGE STATUS END ===');

            return $pendingStudent->fresh();
        });
    }

    /**
     * Mettre à jour l'opinion CUCA
     */
    public function updateCucaOpinion(PendingStudent $pendingStudent, string $opinion, ?string $comment = null): PendingStudent
    {
        $pendingStudent->update([
            'cuca_opinion' => $opinion,
            'cuca_comment' => $comment,
        ]);

        Log::info('Opinion CUCA mise à jour', [
            'pending_student_id' => $pendingStudent->id,
            'tracking_code' => $pendingStudent->tracking_code,
            'opinion' => $opinion,
        ]);

        return $pendingStudent->fresh();
    }

    /**
     * Récupérer les statistiques
     */
    public function getStatistics(): array
    {
        return [
            'total' => PendingStudent::count(),
            'pending' => PendingStudent::where('status', 'pending')->count(),
            'documents_submitted' => PendingStudent::where('status', 'documents_submitted')->count(),
            'approved' => PendingStudent::where('status', 'approved')->count(),
            'rejected' => PendingStudent::where('status', 'rejected')->count(),
            'waiting_cuca' => PendingStudent::where('status', 'waiting_cuca')->count(),
        ];
    }

    /**
     * Récupérer par code de suivi
     */
    public function getByTrackingCode(string $trackingCode): ?PendingStudent
    {
        return PendingStudent::with([
            'entryDiploma',
            'personalInformation',
            'department',
            'academicYear',
            'files',
        ])->where('tracking_code', $trackingCode)->first();
    }

    /**
     * Créer un étudiant officiel à partir d'un étudiant en attente approuvé
     */
    /**
     * Ajoute l'étudiant au groupe de sa classe si celle-ci n'a qu'un groupe.
     * N'interrompt jamais l'approbation en cas d'échec.
     */
    public function assignToClassGroup(int $studentId, PendingStudent $pendingStudent): void
    {
        try {
            app(ClassGroupService::class)->assignStudentToSingleGroup(
                $studentId,
                $pendingStudent->academic_year_id,
                $pendingStudent->department_id,
                $pendingStudent->level
            );
        } catch (\Throwable $e) {
            Log::warning('Affectation automatique au groupe impossible', [
                'student_id' => $studentId,
                'pending_student_id' => $pendingStudent->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function createOfficialStudent(PendingStudent $pendingStudent): void
    {
        Log::info('=== DÉBUT createOfficialStudent ===', [
            'pending_student_id' => $pendingStudent->id,
            'tracking_code' => $pendingStudent->tracking_code,
            'personal_information_id' => $pendingStudent->personal_information_id,
            'department_id' => $pendingStudent->department_id,
            'level' => $pendingStudent->level,
        ]);

        // Vérifier qu'un tarif existe pour ce niveau et cette filière
        // COMMENTÉ TEMPORAIREMENT - À réactiver plus tard
        /*
        $fee = \App\Modules\Finance\Models\AcademicLevelFee::where('academic_year_id', $pendingStudent->academic_year_id)
            ->where('department_id', $pendingStudent->department_id)
            ->where('study_level', $pendingStudent->level)
            ->where('is_active', true)
            ->first();

        if (!$fee) {
            $department = $pendingStudent->department;
            $departmentName = $department ? $department->name : 'inconnue';

            Log::error('Impossible de créer l\'étudiant: aucun tarif défini', [
                'pending_student_id' => $pendingStudent->id,
                'academic_year_id' => $pendingStudent->academic_year_id,
                'department_id' => $pendingStudent->department_id,
                'level' => $pendingStudent->level,
                'department_name' => $departmentName,
            ]);

            throw new \Exception(
                "Impossible d'accepter cet étudiant. Aucun tarif actif n'est défini pour le niveau {$pendingStudent->level} " .
                "de la filière {$departmentName}. Veuillez configurer les tarifs dans le module Finance avant d'accepter des étudiants."
            );
        }

        Log::info('Tarif trouvé, création de l\'étudiant autorisée', ['fee_id' => $fee->id]);
        */

        // Chercher si un Student existe déjà pour cette personne
        // D'abord la liaison exacte de CE dossier (le rattachement LegacyPrepa peut
        // l'avoir créée avant l'approbation) : évite un doublon sur l'index unique
        $spsForThisDossier = \App\Modules\Inscription\Models\StudentPendingStudent::where('pending_student_id', $pendingStudent->id)
            ->with('student')
            ->first();

        if (! $spsForThisDossier) {
            Log::info('Recherche d\'un Student existant via personal_information_id', [
                'personal_information_id' => $pendingStudent->personal_information_id,
            ]);

            $spsForThisDossier = \App\Modules\Inscription\Models\StudentPendingStudent::whereHas('pendingStudent', function ($q) use ($pendingStudent) {
                $q->where('personal_information_id', $pendingStudent->personal_information_id);
            })->with('student')->first();
        }

        if ($spsForThisDossier && $spsForThisDossier->student) {
            // Réutiliser le Student existant
            $student = $spsForThisDossier->student;
            Log::info('✅ Student existant TROUVÉ et RÉUTILISÉ', [
                'student_id' => $student->id,
                'student_id_number' => $student->student_id_number,
                'personal_information_id' => $pendingStudent->personal_information_id,
                'existing_student_pending_student_id' => $spsForThisDossier->id,
            ]);
        } else {
            // Créer un nouveau Student
            Log::info('Aucun Student existant trouvé, création d\'un nouveau Student');
            $studentIdNumber = $this->generateStudentIdNumber();
            $student = \App\Modules\Inscription\Models\Student::create([
                'student_id_number' => $studentIdNumber,
                'password' => bcrypt($studentIdNumber),
            ]);
            Log::info('✅ Nouveau Student CRÉÉ', [
                'student_id' => $student->id,
                'student_id_number' => $studentIdNumber,
            ]);
        }

        // Créer la liaison dans student_pending_student (ou réutiliser celle déjà présente)
        if ($spsForThisDossier && $spsForThisDossier->student_id === $student->id) {
            $studentPendingStudent = $spsForThisDossier;
            Log::info('✅ Liaison StudentPendingStudent existante RÉUTILISÉE', [
                'student_pending_student_id' => $studentPendingStudent->id,
            ]);
        } else {
            Log::info('Création de StudentPendingStudent (liaison)', [
                'student_id' => $student->id,
                'pending_student_id' => $pendingStudent->id,
            ]);

            $studentPendingStudent = \App\Modules\Inscription\Models\StudentPendingStudent::create([
                'student_id' => $student->id,
                'pending_student_id' => $pendingStudent->id,
            ]);

            Log::info('✅ StudentPendingStudent créé', [
                'student_pending_student_id' => $studentPendingStudent->id,
            ]);
        }

        // Déterminer la cohorte basée sur la période de dépôt
        $cohort = $this->determineCohort($pendingStudent);
        Log::info('Cohorte déterminée', ['cohort' => $cohort]);

        // Récupérer le role_id étudiant
        $studentRoleId = DB::table('roles')->where('name', 'etudiant')->value('id');
        Log::info('Role étudiant récupéré', ['role_id' => $studentRoleId]);

        // Créer l'entrée dans academic_paths pour l'année académique actuelle
        $financialStatus = $pendingStudent->exonere ? 'Exonéré' : 'Non exonéré';
        Log::info('Création de AcademicPath', [
            'student_pending_student_id' => $studentPendingStudent->id,
            'academic_year_id' => $pendingStudent->academic_year_id,
            'study_level' => $pendingStudent->level,
            'cohort' => $cohort,
            'role_id' => $studentRoleId,
            'financial_status' => $financialStatus,
        ]);

        $existingAcademicPath = \App\Modules\Inscription\Models\AcademicPath::where('student_pending_student_id', $studentPendingStudent->id)
            ->where('academic_year_id', $pendingStudent->academic_year_id)
            ->where('study_level', $pendingStudent->level)
            ->first();

        if ($existingAcademicPath) {
            $academicPath = $existingAcademicPath;
            Log::info('AcademicPath existant RÉUTILISÉ', [
                'academic_path_id' => $academicPath->id,
            ]);
        } else {
            $academicPath = \App\Modules\Inscription\Models\AcademicPath::create([
                'student_pending_student_id' => $studentPendingStudent->id,
                'academic_year_id' => $pendingStudent->academic_year_id,
                'study_level' => $pendingStudent->level,
                'cohort' => $cohort,
                'role_id' => $studentRoleId,
                'financial_status' => $financialStatus,
            ]);

            Log::info('✅ AcademicPath créé', [
                'academic_path_id' => $academicPath->id,
            ]);
        }

        $this->assignToClassGroup($student->id, $pendingStudent);

        Log::info('=== FIN createOfficialStudent - SUCCÈS ===', [
            'student_id' => $student->id,
            'student_id_number' => $student->student_id_number,
            'pending_student_id' => $pendingStudent->id,
            'tracking_code' => $pendingStudent->tracking_code,
            'student_pending_student_id' => $studentPendingStudent->id,
            'academic_path_id' => $academicPath->id,
            'student_reused' => isset($spsForThisDossier),
        ]);
    }

    /**
     * Déterminer la cohorte basée sur la période de dépôt
     */
    private function determineCohort(PendingStudent $pendingStudent): ?string
    {
        if (! empty($pendingStudent->initial_wave)) {
            return (string) $pendingStudent->initial_wave;
        }

        $academicYearService = app(AcademicYearService::class);
        $wave = $academicYearService->resolveWave(
            (int) $pendingStudent->academic_year_id,
            (int) $pendingStudent->department_id,
            $pendingStudent->created_at
        );

        return (string) $wave;
    }

    /**
     * Transférer un dossier de candidature vers une autre vague
     */
    public function transferWave(PendingStudent $pendingStudent, int $toWave, ?string $reason = null, $user = null): PendingStudent
    {
        $fromWave = (int) ($pendingStudent->initial_wave ?? 1);

        if ($fromWave === $toWave) {
            throw new \App\Exceptions\BusinessException(
                message: "Le candidat est déjà dans la Vague {$toWave}.",
                errorCode: 'SAME_WAVE_TRANSFER'
            );
        }

        $history = $pendingStudent->transfer_history ?? [];

        $actorName = 'Scolarité / Administration';
        if ($user) {
            $actorName = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));
            if (empty($actorName)) {
                $actorName = $user->email ?? 'Agent Scolarité';
            }
        }

        $history[] = [
            'from_wave' => $fromWave,
            'to_wave' => $toWave,
            'transferred_at' => now()->toDateTimeString(),
            'transferred_by' => $actorName,
            'reason' => $reason ?: "Transfert de la Vague {$fromWave} vers la Vague {$toWave}",
        ];

        $pendingStudent->transferred_from_wave = $pendingStudent->transferred_from_wave ?? $fromWave;
        $pendingStudent->initial_wave = $toWave;
        $pendingStudent->transfer_history = $history;
        $pendingStudent->save();

        Log::info('Candidat transféré de vague', [
            'pending_student_id' => $pendingStudent->id,
            'tracking_code' => $pendingStudent->tracking_code,
            'from_wave' => $fromWave,
            'to_wave' => $toWave,
            'transferred_by' => $actorName,
        ]);

        return $pendingStudent->fresh([
            'entryDiploma',
            'personalInformation',
            'department',
            'academicYear',
        ]);
    }

    /**
     * Transférer un dossier vers une autre année académique.
     * Recalcule automatiquement la vague (cohorte) selon les périodes de
     * soumission de la nouvelle année.
     */
    public function transferAcademicYear(PendingStudent $pendingStudent, int $toAcademicYearId, ?string $reason = null, $user = null): PendingStudent
    {
        $fromYearId = (int) $pendingStudent->academic_year_id;

        if ($fromYearId === $toAcademicYearId) {
            throw new \App\Exceptions\BusinessException(
                message: "Le dossier est déjà rattaché à cette année académique.",
                errorCode: 'SAME_ACADEMIC_YEAR_TRANSFER'
            );
        }

        $toYear = \App\Modules\Inscription\Models\AcademicYear::findOrFail($toAcademicYearId);
        $fromYear = \App\Modules\Inscription\Models\AcademicYear::find($fromYearId);

        $actorName = 'Scolarité / Administration';
        if ($user) {
            $actorName = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
            if (empty($actorName)) {
                $actorName = $user->email ?? 'Agent Scolarité';
            }
        }

        // Recalcul de la vague dans la nouvelle année
        $academicYearService = app(\App\Modules\Inscription\Services\AcademicYearService::class);
        $newWave = $academicYearService->resolveWave(
            $toAcademicYearId,
            (int) $pendingStudent->department_id,
            now()
        );

        $history = $pendingStudent->transfer_history ?? [];
        $history[] = [
            'type'            => 'academic_year',
            'from_year'       => $fromYear?->academic_year ?? $fromYearId,
            'to_year'         => $toYear->academic_year,
            'from_wave'       => (int) ($pendingStudent->initial_wave ?? 1),
            'to_wave'         => $newWave,
            'transferred_at'  => now()->toDateTimeString(),
            'transferred_by'  => $actorName,
            'reason'          => $reason ?: "Transfert vers l'année académique {$toYear->academic_year}",
        ];

        $pendingStudent->academic_year_id  = $toAcademicYearId;
        $pendingStudent->initial_wave      = $newWave;
        $pendingStudent->transfer_history  = $history;
        $pendingStudent->save();

        Log::info('Dossier transféré vers une autre année académique', [
            'pending_student_id' => $pendingStudent->id,
            'tracking_code'      => $pendingStudent->tracking_code,
            'from_year_id'       => $fromYearId,
            'to_year_id'         => $toAcademicYearId,
            'new_wave'           => $newWave,
            'transferred_by'     => $actorName,
        ]);

        return $pendingStudent->fresh(['entryDiploma', 'personalInformation', 'department', 'academicYear']);
    }

    /**
     * Générer un numéro d'étudiant unique
     */
    private function generateStudentIdNumber(): string
    {
        do {
            // Format: ANNEE + 4 chiffres aléatoires (ex: 20240001)
            $year = date('Y');
            $number = str_pad(mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
            $studentId = $year.$number;
        } while (\App\Modules\Inscription\Models\Student::where('student_id_number', $studentId)->exists());

        return $studentId;
    }
}
