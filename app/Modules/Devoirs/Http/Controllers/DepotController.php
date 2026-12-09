<?php

namespace App\Modules\Devoirs\Http\Controllers;

use App\Modules\Devoirs\Services\DepotService;
use App\Modules\Devoirs\Services\RoleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Dépôts de travaux pour les devoirs non surveillés (§11, NSV-01 à NSV-07).
 */
class DepotController extends Controller
{
    public function __construct(
        private readonly DepotService $depot,
        private readonly RoleResolver $roles,
    ) {
    }

    /** Publier la consigne (NSV-01) : via le DevoirPropositionController (bloc consignes). */

    /** Déposer un travail (NSV-02). */
    public function deposer(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'fichier' => ['required', 'file'],
        ]);

        $devoir = $this->devoir($id, 'non_surveille');
        $user   = $request->user();

        $depot = $this->depot->deposer($devoir, $request->file('fichier'), $user->id, $user);

        return response()->json([
            'message' => 'Travail déposé.',
            'accuse'  => $this->depot->accuse($depot),
        ], 201);
    }

    /** Accusé de réception du propre dépôt de l'apprenant. */
    public function monAccuse(Request $request, int $id): JsonResponse
    {
        $devoir = $this->devoir($id, 'non_surveille');

        $depot = $devoir->depots()
            ->where('apprenant_id', $request->user()->id)
            ->latest()
            ->firstOrFail();

        return response()->json($this->depot->accuse($depot));
    }

    /** Rapport de dépôt (NSV-04) — enseignant et Resp. Division. */
    public function rapport(Request $request, int $id): JsonResponse
    {
        $devoir  = $this->devoir($id, 'non_surveille');
        $rapport = $this->depot->rapport($devoir);

        return response()->json($rapport);
    }

    // ── Internes ──────────────────────────────────────────────────────────

    private function devoir(int $id, string $type): \App\Modules\Devoirs\Models\Devoir
    {
        $devoir = \App\Modules\Devoirs\Models\Devoir::with(['classes', 'depots', 'consigne'])->findOrFail($id);
        abort_unless($devoir->type === $type, 422, "Ce devoir n'est pas de type {$type}.");

        return $devoir;
    }
}
