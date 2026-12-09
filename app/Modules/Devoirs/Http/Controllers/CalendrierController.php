<?php

namespace App\Modules\Devoirs\Http\Controllers;

use App\Modules\Devoirs\Models\AuditLog;
use App\Modules\Devoirs\Services\CalendrierService;
use App\Modules\Devoirs\Services\DashboardService;
use App\Modules\Devoirs\Services\ExportService;
use App\Modules\Devoirs\Services\RoleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * Calendriers (§15), tableaux de bord (Tableau 10), exports ICS/PDF,
 * audit (§17), liaison Notes (§15.1).
 */
class CalendrierController extends Controller
{
    public function __construct(
        private readonly CalendrierService $calendrier,
        private readonly DashboardService  $dashboard,
        private readonly ExportService     $export,
        private readonly RoleResolver      $roles,
    ) {
    }

    /** Calendrier de l'utilisateur filtré par rôle. */
    public function calendrier(Request $request): JsonResponse
    {
        $request->validate([
            'du' => ['required', 'date'],
            'au' => ['required', 'date', 'after_or_equal:du'],
        ]);

        $data = $this->calendrier->evenements(
            $request->user(),
            $this->roleActif($request),
            $request->input('du'),
            $request->input('au'),
        );

        return response()->json(['data' => $data]);
    }

    /** Calendrier d'une classe spécifique. */
    public function calendrierClasse(Request $request, int $classeId): JsonResponse
    {
        $request->validate(['du' => ['required', 'date'], 'au' => ['required', 'date']]);

        $data = $this->calendrier->evenementsClasse(
            $classeId,
            $request->input('du'),
            $request->input('au'),
        );

        return response()->json(['data' => $data]);
    }

    /** Export ICS du calendrier (DOC-02). */
    public function ics(Request $request): Response
    {
        $request->validate(['du' => ['required', 'date'], 'au' => ['required', 'date']]);

        $evenements = $this->calendrier->evenements(
            $request->user(),
            $this->roleActif($request),
            $request->input('du'),
            $request->input('au'),
        );

        $contenu = $this->export->ics($evenements, 'CAP Devoirs — ' . now()->format('Y'));

        return response($contenu, 200, [
            'Content-Type'        => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="cap-devoirs.ics"',
        ]);
    }

    /** Tableau de bord avec indicateurs (Tableau 10). */
    public function dashboard(Request $request): JsonResponse
    {
        $request->validate([
            'du'          => ['required', 'date'],
            'au'          => ['required', 'date', 'after_or_equal:du'],
            'division_id' => ['nullable', 'integer'],
        ]);

        $divId = $request->integer('division_id')
            ?: ($request->user()->chef_division_type ?? null);

        $data = $this->dashboard->indicateurs(
            $divId ? (int) $divId : null,
            $request->input('du'),
            $request->input('au'),
        );

        return response()->json($data);
    }

    /** Export PDF de la convocation d'un surveillant (DOC-01, DOC-04). */
    public function convocationPdf(Request $request, int $surveillanceId): Response
    {
        $contenu = $this->export->convocationPdf($surveillanceId);

        return response($contenu, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"convocation-{$surveillanceId}.pdf\"",
        ]);
    }

    /** Pré-créer l'évaluation dans CAP Notes (§15.1). */
    public function preparerNotes(Request $request, int $id): JsonResponse
    {
        $devoir = \App\Modules\Devoirs\Models\Devoir::findOrFail($id);
        $ok     = $this->export->preparerNotes($devoir, $request->user(), $this->roleActif($request));

        return response()->json([
            'message' => $ok ? 'Évaluation pré-créée dans CAP Notes.' : 'Module Notes indisponible ou déjà créé.',
            'ok'      => $ok,
        ]);
    }

    /** Journal d'audit (§17) — lecture seule, filtrée par périmètre. */
    public function audit(Request $request): JsonResponse
    {
        $request->validate([
            'du'          => ['nullable', 'date'],
            'au'          => ['nullable', 'date'],
            'action'      => ['nullable', 'string'],
            'ressource'   => ['nullable', 'string'],
            'division_id' => ['nullable', 'integer'],
        ]);

        $role = $this->roleActif($request);
        $user = $request->user();

        $query = AuditLog::query()
            ->when($request->input('du'), fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($request->input('au'), fn ($q, $d) => $q->where('created_at', '<=', $d . ' 23:59:59'))
            ->when($request->input('action'), fn ($q, $a) => $q->where('action', 'like', "%{$a}%"))
            ->when($request->input('ressource'), fn ($q, $r) => $q->where('ressource', $r))
            ->orderByDesc('created_at');

        // Périmètre : Resp. Division voit uniquement les actions de sa division
        if ($role === 'responsable_division') {
            $divId = (int) ($user->chef_division_type ?? 0);
            $devoirIds = \App\Modules\Devoirs\Models\Devoir::where('division_id', $divId)->pluck('id');
            $query->where(function ($q) use ($devoirIds, $user) {
                $q->where('auteur_id', $user->id)
                  ->orWhere(fn ($q2) => $q2->where('ressource', 'devoir')
                      ->whereIn('ressource_id', $devoirIds));
            });
        } elseif (!in_array($role, ['admin_service'], true)) {
            $query->where('auteur_id', $user->id);
        }

        return response()->json($query->paginate(50));
    }

    // ── Internes ──────────────────────────────────────────────────────────

    private function roleActif(Request $request): string
    {
        $demande  = $request->header('X-Role-Actif');
        $reconnus = app(RoleResolver::class)->roles($request->user());
        return ($demande && in_array($demande, $reconnus, true)) ? $demande : ($reconnus[0] ?? 'admin_service');
    }
}
