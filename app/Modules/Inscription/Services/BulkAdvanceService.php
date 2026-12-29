<?php

namespace App\Modules\Inscription\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Modules\Inscription\Models\PendingStudent;

/**
 * Passage en année supérieure.
 *
 * Pour chaque dossier sélectionné :
 *   1. Marque l'ancien dossier avec year_decision = 'pass' (academic_paths).
 *   2. Crée un nouveau pending_student pour la nouvelle année/filière/niveau.
 *   3. Relie le même étudiant (Student) au nouveau dossier via student_pending_student.
 *
 * Si l'étudiant a déjà un dossier approuvé dans l'année/filière/niveau cibles,
 * il est ignoré (skipped) pour éviter les doublons.
 */
class BulkAdvanceService
{
    public function advance(
        array $pendingStudentIds,
        int   $targetAcademicYearId,
        int   $targetDepartmentId,
        string $targetLevel,
        ?string $reason = null,
    ): array {
        $advanced = 0;
        $skipped  = 0;
        $errors   = [];

        foreach ($pendingStudentIds as $pendingStudentId) {
            try {
                DB::transaction(function () use (
                    $pendingStudentId, $targetAcademicYearId, $targetDepartmentId,
                    $targetLevel, $reason, &$advanced, &$skipped
                ) {
                    $source = PendingStudent::with(['students', 'studentPendingStudents'])
                        ->findOrFail($pendingStudentId);

                    // Récupérer les student_ids liés à ce dossier
                    $studentIds = $source->studentPendingStudents->pluck('student_id');

                    if ($studentIds->isEmpty()) {
                        $skipped++;
                        return;
                    }

                    // Vérifier si l'un de ces étudiants a déjà un dossier approuvé
                    // dans la combinaison cible
                    $alreadyExists = DB::table('student_pending_student as sps')
                        ->join('pending_students as ps', 'ps.id', '=', 'sps.pending_student_id')
                        ->whereIn('sps.student_id', $studentIds)
                        ->where('ps.academic_year_id', $targetAcademicYearId)
                        ->where('ps.department_id',    $targetDepartmentId)
                        ->where('ps.level',            $targetLevel)
                        ->whereIn('ps.status', ['approved', 'pending'])
                        ->whereNull('ps.deleted_at')
                        ->exists();

                    if ($alreadyExists) {
                        $skipped++;
                        return;
                    }

                    // Marquer l'ancien parcours comme validé
                    DB::table('academic_paths')
                        ->whereIn('student_pending_student_id', $source->studentPendingStudents->pluck('id'))
                        ->whereNull('year_decision')
                        ->update(['year_decision' => 'pass']);

                    // Créer le nouveau dossier
                    $newDossier = PendingStudent::create([
                        'personal_information_id' => $source->personal_information_id,
                        'tracking_code'           => strtoupper(Str::random(10)),
                        'academic_year_id'        => $targetAcademicYearId,
                        'department_id'           => $targetDepartmentId,
                        'level'                   => $targetLevel,
                        'entry_diploma_id'        => $source->entry_diploma_id,
                        'status'                  => 'approved',
                        'documents'               => [],
                        'sponsorise'              => $source->sponsorise ?? 'Non',
                        'exonere'                 => $source->exonere ?? 'Non',
                    ]);

                    // Lier chaque étudiant au nouveau dossier
                    foreach ($studentIds as $studentId) {
                        $spsId = DB::table('student_pending_student')->insertGetId([
                            'uuid'               => (string) Str::uuid(),
                            'student_id'         => $studentId,
                            'pending_student_id' => $newDossier->id,
                            'created_at'         => now(),
                            'updated_at'         => now(),
                        ]);

                        // Créer un academic_path pour la nouvelle année
                        DB::table('academic_paths')->insert([
                            'uuid'                       => (string) Str::uuid(),
                            'student_pending_student_id' => $spsId,
                            'academic_year_id'           => $targetAcademicYearId,
                            'study_level'                => $targetLevel,
                            'year_decision'              => null,
                            'financial_status'           => 'Non exonéré',
                            'created_at'                 => now(),
                            'updated_at'                 => now(),
                        ]);
                    }

                    $advanced++;

                    Log::info('BulkAdvance: étudiant passé', [
                        'source_pending_student_id' => $pendingStudentId,
                        'new_pending_student_id'    => $newDossier->id,
                        'target_year'               => $targetAcademicYearId,
                        'target_level'              => $targetLevel,
                        'reason'                    => $reason,
                    ]);
                });
            } catch (\Throwable $e) {
                Log::error('BulkAdvance: erreur', [
                    'pending_student_id' => $pendingStudentId,
                    'error'              => $e->getMessage(),
                ]);
                $errors[] = ['id' => $pendingStudentId, 'error' => $e->getMessage()];
            }
        }

        return compact('advanced', 'skipped', 'errors');
    }
}
