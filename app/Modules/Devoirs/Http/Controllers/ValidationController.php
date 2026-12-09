<?php

namespace App\Modules\Devoirs\Http\Controllers;

use App\Modules\Devoirs\Http\Resources\DevoirResource;
use App\Modules\Devoirs\Services\RoleResolver;
use App\Modules\Devoirs\Services\ValidationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Circuit de validation : file à valider (VAL-01), décisions (VAL-02),
 * lot (VAL-03), déplacement (DEV-02), report/annulation, dérogations
 * (REG-03), intérims (ACT-03), calendrier division (VAL-04).
 */
class ValidationController extends Controller
{
    public function __construct(
        private readonly ValidationService $validation,
        private readonly RoleResolver $roles,
    ) {
    }

    /** File "À valider" — soumis de ma division, triés par date (VAL-01). */
    public function fileAValider(Request $request): JsonResponse
    {
        $divId = $this->divisionId($request);
        $file = $this->validation->fileAValider($request->user(), $divId);

        return response()->json($file);
    }

    /** Accepter (VAL-02). */
    public function accepter(Request $request, int $id): JsonResponse
    {
        $devoir = $this->devoirSoumis($id);
        $devoir = $this->validation->accepter($devoir, $request->user(), $this->roleActif($request));

        return response()->json(['message' => 'Devoir validé.', 'devoir' => new DevoirResource($devoir)]);
    }

    /** Refuser avec motif (VAL-02). */
    public function refuser(Request $request, int $id): JsonResponse
    {
        $request->validate(['motif' => ['required', 'string', 'min:5']]);
        $devoir = $this->devoir($id);
        $devoir = $this->validation->refuser($devoir, $request->user(), $this->roleActif($request), $request->input('motif'));

        return response()->json(['message' => 'Devoir refusé.', 'devoir' => new DevoirResource($devoir)]);
    }

    /** Contre-proposition de créneau (VAL-02). */
    public function contreProposer(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'date'       => ['required', 'date'],
            'heure_debut' => ['required', 'date_format:H:i'],
            'salle_id'   => ['nullable', 'integer'],
        ]);

        $devoir = $this->devoir($id);
        $devoir = $this->validation->contreProposer($devoir, $request->user(), $this->roleActif($request), $request->only(['date', 'heure_debut', 'salle_id']));

        return response()->json(['message' => 'Contre-proposition envoyée.', 'devoir' => new DevoirResource($devoir)]);
    }

    /** Validation en lot (VAL-03) : seuls les sans-conflit sont validés. */
    public function validerLot(Request $request): JsonResponse
    {
        $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']]);
        $resultat = $this->validation->validerLot($request->input('ids'), $request->user(), $this->roleActif($request));

        return response()->json($resultat);
    }

    /** Déplacement formel (DEV-02). */
    public function deplacer(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'date'       => ['required', 'date'],
            'heure_debut' => ['nullable', 'date_format:H:i'],
            'motif'      => ['required', 'string', 'min:5'],
        ]);

        $devoir = $this->devoir($id);
        $devoir = $this->validation->deplacer(
            $devoir, $request->user(), $this->roleActif($request),
            $request->only(['date', 'heure_debut']),
            $request->input('motif'),
        );

        return response()->json(['message' => 'Devoir déplacé.', 'devoir' => new DevoirResource($devoir)]);
    }

    /** Reporter. */
    public function reporter(Request $request, int $id): JsonResponse
    {
        $request->validate(['motif' => ['required', 'string', 'min:5']]);
        $devoir = $this->validation->reporter($this->devoir($id), $request->user(), $this->roleActif($request), $request->input('motif'));

        return response()->json(['message' => 'Devoir reporté.', 'devoir' => new DevoirResource($devoir)]);
    }

    /** Annuler. */
    public function annuler(Request $request, int $id): JsonResponse
    {
        $request->validate(['motif' => ['required', 'string', 'min:5']]);
        $devoir = $this->validation->annuler($this->devoir($id), $request->user(), $this->roleActif($request), $request->input('motif'));

        return response()->json(['message' => 'Devoir annulé.', 'devoir' => new DevoirResource($devoir)]);
    }

    /** Accorder une dérogation (REG-03). */
    public function derogation(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'regle_cle' => ['required', 'string'],
            'motif'     => ['required', 'string', 'min:5'],
        ]);

        $derogation = $this->validation->accorderDerogation(
            $this->devoir($id),
            $request->user(),
            $this->roleActif($request),
            $request->input('regle_cle'),
            $request->input('motif'),
        );

        return response()->json(['message' => 'Dérogation accordée.', 'id' => $derogation->id], 201);
    }

    /** Créer un intérim (ACT-03, VAL-06). */
    public function creerInterim(Request $request): JsonResponse
    {
        $request->validate([
            'division_id'    => ['required', 'integer'],
            'titulaire_id'   => ['required', 'integer'],
            'interimaire_id' => ['required', 'integer'],
            'date_debut'     => ['required', 'date'],
            'date_fin'       => ['required', 'date', 'after_or_equal:date_debut'],
            'motif'          => ['nullable', 'string'],
        ]);

        $interim = $this->validation->creerInterim($request->validated(), $request->user());

        return response()->json(['message' => 'Intérim créé.', 'id' => $interim->id], 201);
    }

    /** Intérim actif pour une division. */
    public function interimActif(Request $request, int $divisionId): JsonResponse
    {
        $interim = $this->validation->interimActif($divisionId);

        return response()->json($interim);
    }

    /** Calendrier de la division (VAL-04). */
    public function calendrier(Request $request): JsonResponse
    {
        $request->validate([
            'du' => ['required', 'date'],
            'au' => ['required', 'date', 'after_or_equal:du'],
        ]);

        $calendrier = $this->validation->calendrierDivision(
            $this->divisionId($request),
            $request->input('du'),
            $request->input('au'),
        );

        return response()->json(['data' => $calendrier]);
    }

    // ── Internes ──────────────────────────────────────────────────────────

    private function devoir(int $id): \App\Modules\Devoirs\Models\Devoir
    {
        return \App\Modules\Devoirs\Models\Devoir::with(['classes', 'salles', 'surveillances'])->findOrFail($id);
    }

    private function devoirSoumis(int $id): \App\Modules\Devoirs\Models\Devoir
    {
        $d = $this->devoir($id);
        abort_unless($d->statut === 'soumis', 422, 'Seul un devoir soumis peut être accepté.');
        return $d;
    }

    private function divisionId(Request $request): int
    {
        return (int) ($request->user()->chef_division_type ?? $request->integer('division_id', 0));
    }

    private function roleActif(Request $request): string
    {
        $demande  = $request->header('X-Role-Actif');
        $reconnus = app(RoleResolver::class)->roles($request->user());
        return ($demande && in_array($demande, $reconnus, true)) ? $demande : ($reconnus[0] ?? 'admin_service');
    }
}
