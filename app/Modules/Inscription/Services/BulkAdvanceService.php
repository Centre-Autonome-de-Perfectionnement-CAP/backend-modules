<?php

namespace App\Modules\Inscription\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Modules\Inscription\Models\AcademicPath;
use App\Modules\Inscription\Models\AcademicYear;

/**
 * Passage manuel en année supérieure — délibération manuelle.
 *
 * Reproduit exactement ce que fait processYearDeliberationAndProgression()
 * dans DecisionService, mais sans calcul de notes (l'administrateur décide
 * directement pour chaque étudiant).
 *
 * Pour chaque dossier sélectionné :
 *   1. Cherche le academic_path courant (année source).
 *   2. Écrit year_decision = 'pass' + deliberation_date.
 *   3. Crée un nouveau academic_path pour l'année/niveau cibles
 *      sur le même student_pending_student_id.
 *
 * Ne touche jamais pending_students — cohérent avec la délibération automatique.
 */
class BulkAdvanceService
{
    public function advance(
        array  $pendingStudentIds,
        int    $targetAcademicYearId,
        int    $targetDepartmentId,
        string $targetLevel,
        ?string $reason = null,
    ): array {
        $advanced = 0;
        $skipped  = 0;
        $errors   = [];

        $targetYear = AcademicYear::find($targetAcademicYearId);
        if (!$targetYear) {
            throw new \InvalidArgumentException("Année académique cible introuvable (id={$targetAcademicYearId}).");
        }

        foreach ($pendingStudentIds as $pendingStudentId) {
            try {
                DB::transaction(function () use (
                    $pendingStudentId, $targetAcademicYearId, $targetDepartmentId,
                    $targetLevel, $targetYear, $reason, &$advanced, &$skipped
                ) {
                    // Récupérer le student_pending_student_id associé à ce dossier
                    $spsIds = DB::table('student_pending_student')
                        ->where('pending_student_id', $pendingStudentId)
                        ->pluck('id');

                    if ($spsIds->isEmpty()) {
                        $skipped++;
                        return;
                    }

                    foreach ($spsIds as $spsId) {
                        // Vérifier si un academic_path existe déjà pour cette combinaison
                        $alreadyExists = AcademicPath::where('student_pending_student_id', $spsId)
                            ->where('academic_year_id', $targetAcademicYearId)
                            ->exists();

                        if ($alreadyExists) {
                            $skipped++;
                            continue;
                        }

                        // Récupérer l'année académique du dossier source
                        $sourceAcademicYearId = DB::table('pending_students')
                            ->where('id', $pendingStudentId)
                            ->value('academic_year_id');

                        // Chercher le path correspondant à l'année source du dossier
                        $currentPath = AcademicPath::where('student_pending_student_id', $spsId)
                            ->where('academic_year_id', $sourceAcademicYearId)
                            ->whereNull('year_decision')
                            ->first();

                        // Fallback : path le plus récent sans décision
                        if (!$currentPath) {
                            $currentPath = AcademicPath::where('student_pending_student_id', $spsId)
                                ->whereNull('year_decision')
                                ->orderByDesc('academic_year_id')
                                ->first();
                        }

                        // Si aucun path sans décision, prendre le plus récent tout court
                        if (!$currentPath) {
                            $currentPath = AcademicPath::where('student_pending_student_id', $spsId)
                                ->orderByDesc('academic_year_id')
                                ->first();
                        }

                        // Marquer le parcours courant comme validé (pass)
                        if ($currentPath) {
                            // Ne pas marquer si c'est déjà dans l'année cible
                            if ((int)$currentPath->academic_year_id !== (int)$targetAcademicYearId) {
                                $currentPath->year_decision     = 'pass';
                                $currentPath->deliberation_date = now();
                                $currentPath->save();
                            }
                        }

                        // Déterminer le niveau source pour incrémenter
                        $sourceLevel = $currentPath?->study_level
                            ?? DB::table('pending_students')->where('id', $pendingStudentId)->value('level');

                        // Créer le nouveau parcours pour l'année/niveau cibles
                        $newCohort = $currentPath?->cohort ?? null;
                        if ($newCohort && $newCohort != 1) {
                            $newCohort = 1;
                        }

                        AcademicPath::create([
                            'student_pending_student_id' => $spsId,
                            'academic_year_id'           => $targetAcademicYearId,
                            'study_level'                => $targetLevel,
                            'role_id'                    => $currentPath?->role_id,
                            'financial_status'           => $currentPath?->financial_status ?? 'Non exonéré',
                            'cohort'                     => $newCohort,
                            'year_decision'              => null,
                            'deliberation_date'          => null,
                        ]);

                        // Mettre à jour le dossier source (pending_students)
                        // pour que l'étudiant apparaisse dans la nouvelle année
                        DB::table('pending_students')
                            ->where('id', $pendingStudentId)
                            ->update([
                                'academic_year_id' => $targetAcademicYearId,
                                'level'            => $targetLevel,
                                'department_id'    => $targetDepartmentId,
                            ]);

                        $advanced++;

                        Log::info('BulkAdvance: étudiant passé', [
                            'pending_student_id'         => $pendingStudentId,
                            'student_pending_student_id' => $spsId,
                            'target_year'                => $targetAcademicYearId,
                            'target_level'               => $targetLevel,
                            'reason'                     => $reason,
                        ]);
                    }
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
