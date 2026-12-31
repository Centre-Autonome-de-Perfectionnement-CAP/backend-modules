<?php

namespace App\Modules\Inscription\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Traits\ApiResponse;
use App\Traits\RestrictsToRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Modules\Inscription\Models\PendingStudent;
use App\Modules\Inscription\Services\PendingStudentService;
use Illuminate\Support\Facades\Log;

/**
 * Changement d'année académique en masse.
 *
 * POST /api/inscription/students/bulk-transfer-year
 * {
 *   "pending_student_ids": [12, 45, 78],
 *   "to_academic_year_id": 5,
 *   "reason": "Correction d'affectation"   // optionnel
 * }
 */
class BulkTransferYearController extends Controller
{
    use ApiResponse, RestrictsToRoles;

    private const ALLOWED_ROLES = ['admin', 'chef-cap', 'responsable-division', 'secretaire'];

    public function __construct(private readonly PendingStudentService $service)
    {
        $this->middleware('auth:sanctum');
        $this->restrictToRoles(self::ALLOWED_ROLES);
    }

    public function transfer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pending_student_ids'   => ['required', 'array', 'min:1'],
            'pending_student_ids.*' => ['required', 'integer', 'exists:pending_students,id'],
            'to_academic_year_id'   => ['required', 'integer', 'exists:academic_years,id'],
            'reason'                => ['nullable', 'string', 'max:500'],
        ]);

        $transferred = 0;
        $skipped     = 0;
        $errors      = [];

        foreach ($validated['pending_student_ids'] as $id) {
            try {
                $pendingStudent = PendingStudent::findOrFail($id);

                // Déjà dans cette année → ignorer
                if ((int) $pendingStudent->academic_year_id === (int) $validated['to_academic_year_id']) {
                    $skipped++;
                    continue;
                }

                $this->service->transferAcademicYear(
                    $pendingStudent,
                    (int) $validated['to_academic_year_id'],
                    $validated['reason'] ?? null,
                    $request->user()
                );

                $transferred++;
            } catch (\App\Exceptions\BusinessException $e) {
                $skipped++;
                Log::info('BulkTransferYear: ignoré', ['id' => $id, 'reason' => $e->getMessage()]);
            } catch (\Throwable $e) {
                $errors[] = ['id' => $id, 'error' => $e->getMessage()];
                Log::error('BulkTransferYear: erreur', ['id' => $id, 'error' => $e->getMessage()]);
            }
        }

        return $this->successResponse(
            compact('transferred', 'skipped', 'errors'),
            sprintf('%d dossier(s) transféré(s), %d ignoré(s).', $transferred, $skipped)
        );
    }
}
