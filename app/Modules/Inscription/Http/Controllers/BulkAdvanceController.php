<?php

namespace App\Modules\Inscription\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Traits\ApiResponse;
use App\Traits\RestrictsToRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Modules\Inscription\Services\BulkAdvanceService;

/**
 * Passage en année supérieure — individuel ou en masse.
 *
 * POST /api/inscription/students/bulk-advance
 * Corps JSON :
 * {
 *   "pending_student_ids": [12, 45, 78],  // dossiers à faire passer
 *   "target_academic_year_id": 3,          // année cible (obligatoire)
 *   "target_department_id": 2,             // filière cible (obligatoire)
 *   "target_level": "2",                   // niveau cible (obligatoire)
 *   "reason": "Passage automatique"         // motif (optionnel)
 * }
 */
class BulkAdvanceController extends Controller
{
    use ApiResponse, RestrictsToRoles;

    private const ALLOWED_ROLES = ['admin', 'chef-cap', 'responsable-division', 'secretaire'];

    public function __construct(private readonly BulkAdvanceService $service)
    {
        $this->middleware('auth:sanctum');
        $this->restrictToRoles(self::ALLOWED_ROLES);
    }

    public function advance(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pending_student_ids'       => ['required', 'array', 'min:1'],
            'pending_student_ids.*'     => ['required', 'integer', 'exists:pending_students,id'],
            'target_academic_year_id'   => ['required', 'integer', 'exists:academic_years,id'],
            'target_department_id'      => ['required', 'integer', 'exists:departments,id'],
            'target_level'              => ['required', 'string', 'max:20'],
            'reason'                    => ['nullable', 'string', 'max:500'],
        ]);

        $result = $this->service->advance(
            pendingStudentIds:     $validated['pending_student_ids'],
            targetAcademicYearId:  $validated['target_academic_year_id'],
            targetDepartmentId:    $validated['target_department_id'],
            targetLevel:           $validated['target_level'],
            reason:                $validated['reason'] ?? null,
        );

        return $this->successResponse($result, sprintf(
            '%d étudiant(s) passé(s) en %s — %d déjà inscrit(s) ignoré(s).',
            $result['advanced'],
            $validated['target_level'],
            $result['skipped']
        ));
    }
}
