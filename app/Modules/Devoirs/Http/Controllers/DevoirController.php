<?php

namespace App\Modules\Devoirs\Http\Controllers;

use App\Modules\Devoirs\Http\Requests\CreateDevoirRequest;
use App\Modules\Devoirs\Http\Requests\CreateDraftDevoirRequest;
use App\Modules\Devoirs\Http\Requests\UpdateDevoirRequest;
use App\Modules\Devoirs\Http\Resources\DevoirResource;
use App\Modules\Devoirs\Services\DevoirService;
use App\Modules\Devoirs\Services\RoleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Contrôleur principal du module CAP Devoirs.
 *
 * Toutes les routes sont derrière auth:sanctum (enregistré dans le
 * provider du module). Les contrôles de périmètre sont faits dans
 * les services, côté serveur (§5.1).
 */
class DevoirController extends Controller
{
    public function __construct(
        private readonly DevoirService $devoirs,
        private readonly RoleResolver $roles,
    ) {
    }

    /** Mes rôles reconnus (§4 : cumul possible, sélecteur de rôle actif). */
    public function mesRoles(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'roles'  => $this->roles->roles($user),
            'principal' => $this->roles->rolePrincipal($user),
        ]);
    }

    /** Listes sources filtrées selon le rôle (PRO-01). */
    public function mesClasses(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user instanceof \App\Modules\RH\Models\Professor) {
            return response()->json(
                $this->roles->affectationsEnseignant($user, $request->integer('annee_academique_id') ?: null)
            );
        }

        // Autres rôles : toutes les classes de l'année en cours.
        $annee = $request->integer('annee_academique_id')
            ?: \App\Modules\Inscription\Models\AcademicYear::latest('id')->value('id');

        $classes = \App\Modules\Inscription\Models\ClassGroup::with(['academicYear', 'department'])
            ->where('academic_year_id', $annee)
            ->orderBy('group_name')
            ->get()
            ->map(fn ($c) => [
                'id'    => $c->id,
                'nom'   => $c->group_name,
                'filiere' => $c->department?->name,
                'effectif' => \App\Modules\Inscription\Models\StudentGroup::where('class_group_id', $c->id)->count(),
            ]);

        return response()->json(['classes' => $classes->all()]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $role = $this->roleActif($request);

        $devoirs = $this->devoirs->listePourRole($user, $role)
            ->when($request->input('statut'), fn ($q, $s) => $q->where('statut', $s))
            ->when($request->input('type'), fn ($q, $t) => $q->where('type', $t))
            ->when($request->date('du'), fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($request->date('au'), fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->paginate(min(100, $request->integer('per_page', 15)));

        return DevoirResource::collection($devoirs)->response();
    }

    public function store(CreateDevoirRequest $request): JsonResponse
    {
        $user = $request->user();
        $devoir = $this->devoirs->creerBrouillon($user, $this->roleActif($request), $request->validated());

        return (new DevoirResource($devoir))->response()->setStatusCode(201);
    }

    /** Crée un brouillon minimal depuis le wizard (étape 0 : intitulé + type uniquement). */
    public function storeDraft(CreateDraftDevoirRequest $request): JsonResponse
    {
        $user   = $request->user();
        $devoir = $this->devoirs->creerBrouillon($user, $this->roleActif($request), $request->validated());

        return (new DevoirResource($devoir))->response()->setStatusCode(201);
    }

    public function show(Request $request, int $id): DevoirResource
    {
        $devoir = \App\Modules\Devoirs\Models\Devoir::with([
            'classes', 'salles', 'surveillances', 'consigne', 'historique',
        ])->findOrFail($id);

        $this->autoriserConsultation($request, $devoir);

        return new DevoirResource($devoir);
    }

    public function update(UpdateDevoirRequest $request, int $id): DevoirResource
    {
        $devoir = \App\Modules\Devoirs\Models\Devoir::findOrFail($id);
        $devoir = $this->devoirs->modifier($devoir, $request->user(), $this->roleActif($request), $request->validated());

        return new DevoirResource($devoir);
    }

    /** Brouillon → Soumis, avec contrôles complets (REG-05). */
    public function soumettre(Request $request, int $id): JsonResponse
    {
        $devoir = \App\Modules\Devoirs\Models\Devoir::with(['classes', 'salles', 'surveillances'])->findOrFail($id);
        $resultat = $this->devoirs->soumettre($devoir, $request->user(), $this->roleActif($request));

        if (!$resultat->estValide()) {
            return response()->json([
                'message' => 'La soumission est bloquée par les contrôles de planification.',
                'controles' => $resultat->toArray(),
            ], 422);
        }

        return response()->json([
            'message' => 'Devoir soumis au Responsable Division.',
            'devoir'  => new DevoirResource($devoir->fresh()),
        ]);
    }

    /** Contrôle en lecture seule : rejoue le moteur sans soumettre (REG-02, REG-04). */
    public function controler(Request $request, int $id): JsonResponse
    {
        $devoir = \App\Modules\Devoirs\Models\Devoir::with(['classes', 'salles', 'surveillances'])->findOrFail($id);
        $resultat = app(\App\Modules\Devoirs\Services\MoteurReglesService::class)->verifier($devoir);

        return response()->json($resultat->toArray());
    }

    /** Duplication depuis un devoir antérieur (PRO-03). */
    public function dupliquer(Request $request, int $id): JsonResponse
    {
        $source = \App\Modules\Devoirs\Models\Devoir::with(['classes', 'consigne'])->findOrFail($id);

        $nouveau = $this->devoirs->creerBrouillon($request->user(), $this->roleActif($request), [
            'annee_academique_id' => $source->annee_academique_id,
            'semestre'           => $source->semestre,
            'matiere_id'         => $source->matiere_id,
            'enseignant_id'      => $source->enseignant_id,
            'division_id'        => $source->division_id,
            'intitule'          => $source->intitule . ' (copie)',
            'type'              => $source->type,
            'nature'            => $source->nature,
            'ponderation'       => $source->ponderation,
            'duree_minutes'     => $source->duree_minutes,
            'classes'           => $source->classes->pluck('class_group_id')->all(),
        ]);

        return (new DevoirResource($nouveau))->response()->setStatusCode(201);
    }

    // ── Internes ──────────────────────────────────────────────────────────

    /** Rôle actif : l'utilisateur a le rôle (AUT-07), sinon son rôle principal. */
    private function roleActif(Request $request): string
    {
        $demande = $request->header('X-Role-Actif');
        $reconnus = $this->roles->roles($request->user());

        if ($demande && in_array($demande, $reconnus, true)) {
            return $demande;
        }

        return $reconnus[0] ?? 'apprenant';
    }

    /** Périmètre de consultation : l'utilisateur voit-il ce devoir ? (SEC-01) */
    private function autoriserConsultation(Request $request, $devoir): void
    {
        $user = $request->user();
        $role = $this->roleActif($request);

        $visible = match ($role) {
            'admin_service', 'responsable_division' => true,
            'enseignant' => (int) $devoir->enseignant_id === (int) $user->id
                || $devoir->statut !== 'brouillon',
            'surveillant' => $devoir->surveillances->contains(
                fn ($s) => (int) $s->agent_id === (int) $user->id
            ) || $devoir->statut !== 'brouillon',
            'responsable_classe', 'apprenant' => in_array($devoir->statut, ['planifie', 'en_cours', 'termine', 'cloture']),
            default => false,
        };

        abort_unless($visible, 403, 'Ce devoir n\'est pas dans votre périmètre.');
    }
}
