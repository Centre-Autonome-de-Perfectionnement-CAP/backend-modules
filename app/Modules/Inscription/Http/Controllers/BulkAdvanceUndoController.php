<?php

namespace App\Modules\Inscription\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Traits\ApiResponse;
use App\Traits\RestrictsToRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Modules\Inscription\Models\AcademicPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Annuler un passage en année supérieure.
 *
 * POST /api/inscription/students/bulk-advance-undo
 * {
 *   "pending_student_ids": [12, 45],
 *   "target_academic_year_id": 5   // l'année dans laquelle les paths ont été créés
 * }
 *
 * Pour chaque étudiant :
 *   1. Supprime le academic_path créé pour target_academic_year_id.
 *   2. Remet year_decision = null sur le path de l'année précédente.
 */
class BulkAdvanceUndoController extends Controller
{
    use ApiResponse, RestrictsToRoles;

    private const ALLOWED_ROLES = ['admin', 'chef-cap', 'responsable-division'];

    public function __construct()
    {
        $this->middleware('auth:sanctum');
        $this->restrictToRoles(self::ALLOWED_ROLES);
    }

    public function undo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pending_student_ids'   => ['required', 'array', 'min:1'],
            'pending_student_ids.*' => ['required', 'integer'],
            'target_academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
        ]);

        $undone  = 0;
        $skipped = 0;
        $errors  = [];

        foreach ($validated['pending_student_ids'] as $pendingStudentId) {
            try {
                DB::transaction(function () use ($pendingStudentId, $validated, &$undone, &$skipped) {
                    $spsIds = DB::table('student_pending_student')
                        ->where('pending_student_id', $pendingStudentId)
                        ->pluck('id');

                    if ($spsIds->isEmpty()) { $skipped++; return; }

                    foreach ($spsIds as $spsId) {
                        // Supprimer le path de l'année cible
                        $deleted = AcademicPath::where('student_pending_student_id', $spsId)
                            ->where('academic_year_id', $validated['target_academic_year_id'])
                            ->delete();

                        if (!$deleted) { $skipped++; continue; }

                        // Remettre year_decision = null sur le path précédent (le plus récent avant l'année cible)
                        $previousPath = AcademicPath::where('student_pending_student_id', $spsId)
                            ->where('academic_year_id', '<', $validated['target_academic_year_id'])
                            ->where('year_decision', 'pass')
                            ->orderByDesc('academic_year_id')
                            ->first();

                        if ($previousPath) {
                            $previousPath->year_decision    = null;
                            $previousPath->deliberation_date = null;
                            $previousPath->save();

                            // Restaurer pending_students vers l'année précédente
                            DB::table('pending_students')
                                ->where('id', $pendingStudentId)
                                ->update([
                                    'academic_year_id' => $previousPath->academic_year_id,
                                    'level'            => $previousPath->study_level,
                                ]);
                        } else {
                            // Fallback : remettre le path le plus récent marqué 'pass'
                            AcademicPath::where('student_pending_student_id', $spsId)
                                ->where('year_decision', 'pass')
                                ->orderByDesc('academic_year_id')
                                ->take(1)
                                ->update([
                                    'year_decision'    => null,
                                    'deliberation_date' => null,
                                ]);
                        }

                        $undone++;
                    }
                });
            } catch (\Throwable $e) {
                Log::error('BulkAdvanceUndo: erreur', ['pending_student_id' => $pendingStudentId, 'error' => $e->getMessage()]);
                $errors[] = ['id' => $pendingStudentId, 'error' => $e->getMessage()];
            }
        }

        return $this->successResponse(
            compact('undone', 'skipped', 'errors'),
            sprintf('%d passage(s) annulé(s), %d ignoré(s).', $undone, $skipped)
        );
    }
}
