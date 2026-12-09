<?php

namespace App\Modules\Devoirs\Http\Controllers;

use App\Modules\Devoirs\Services\AffectationSurveillantService;
use App\Modules\Devoirs\Services\RoleResolver;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Affectation des surveillants, empêchements, remplacements,
 * état des surveillances (§10.1, SUR-01 à SUR-06).
 */
class SurveillantController extends Controller
{
    public function __construct(
        private readonly AffectationSurveillantService $service,
        private readonly RoleResolver $roles,
    ) {
    }

    /** Agents disponibles à ce créneau, triés par charge (SUR-02). */
    public function disponibles(Request $request, int $id): JsonResponse
    {
        $devoir = $this->devoir($id);

        return response()->json(['data' => $this->service->disponibles($devoir)]);
    }

    /** Affecter un ou plusieurs surveillants (SUR-01). */
    public function affecter(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'surveillants'               => ['required', 'array', 'min:1'],
            'surveillants.*.agent_id'    => ['required', 'integer'],
            'surveillants.*.agent_type'  => ['required', 'in:professor,user'],
            'surveillants.*.role'        => ['required', 'in:principal,appui'],
        ]);

        $devoir = $this->devoir($id);
        $ids = $this->service->affecter($devoir, $request->input('surveillants'), $request->user(), $this->roleActif($request));

        return response()->json(['message' => count($ids) . ' surveillant(s) affecté(s).', 'ids' => $ids], 201);
    }

    /** Signaler un empêchement (SUR-04). */
    public function empechement(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'agent_id'   => ['required', 'integer'],
            'agent_type' => ['required', 'in:professor,user'],
            'motif'      => ['required', 'string', 'min:5'],
        ]);

        $devoir = $this->devoir($id);
        $surv = $this->service->signalerEmpêchement(
            $devoir,
            $request->integer('agent_id'),
            $request->input('agent_type'),
            $request->input('motif'),
            $request->user(),
        );

        $remplacants = $this->service->remplacantsDisponibles($devoir);

        return response()->json([
            'message'      => 'Empêchement signalé.',
            'surveillance' => $surv->id,
            'remplacants'  => $remplacants,
        ]);
    }

    /** Affecter un remplaçant. */
    public function remplacer(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'ancien_agent_id'   => ['required', 'integer'],
            'ancien_agent_type' => ['required', 'in:professor,user'],
            'nouvel_agent_id'   => ['required', 'integer'],
            'nouvel_agent_type' => ['required', 'in:professor,user'],
        ]);

        $devoir = $this->devoir($id);
        $this->service->remplacer(
            $devoir,
            $request->integer('ancien_agent_id'),
            $request->input('ancien_agent_type'),
            $request->integer('nouvel_agent_id'),
            $request->input('nouvel_agent_type'),
            $request->user(),
            $this->roleActif($request),
        );

        return response()->json(['message' => 'Remplacement effectué.']);
    }

    /** État des surveillances par agent sur une période (SUR-06). */
    public function etatAgents(Request $request): JsonResponse
    {
        $request->validate([
            'du' => ['required', 'date'],
            'au' => ['required', 'date', 'after_or_equal:du'],
        ]);

        $data = $this->service->etatAgents(
            Carbon::parse($request->input('du')),
            Carbon::parse($request->input('au')),
        );

        return response()->json(['data' => $data]);
    }

    // ── Internes ──────────────────────────────────────────────────────────

    private function devoir(int $id): \App\Modules\Devoirs\Models\Devoir
    {
        return \App\Modules\Devoirs\Models\Devoir::with(['classes', 'salles', 'surveillances'])->findOrFail($id);
    }

    private function roleActif(Request $request): string
    {
        $demande  = $request->header('X-Role-Actif');
        $reconnus = app(RoleResolver::class)->roles($request->user());
        return ($demande && in_array($demande, $reconnus, true)) ? $demande : ($reconnus[0] ?? 'responsable_division');
    }
}
