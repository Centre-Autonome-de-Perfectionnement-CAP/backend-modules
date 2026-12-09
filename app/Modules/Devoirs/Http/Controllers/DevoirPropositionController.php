<?php

namespace App\Modules\Devoirs\Http\Controllers;

use App\Modules\Devoirs\Http\Resources\DevoirResource;
use App\Modules\Devoirs\Services\DevoirPropositionService;
use App\Modules\Devoirs\Services\DevoirService;
use App\Modules\Devoirs\Services\RoleResolver;
use App\Modules\Devoirs\Services\SujetConfidentialiteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Formulaire de proposition multi-blocs avec auto-save (PRO-04),
 * sujets chiffrés (PRO-06, SEC-03), modèles (PRO-03),
 * récurrence (PRO-05), session commune (PRO-04 bis).
 */
class DevoirPropositionController extends Controller
{
    public function __construct(
        private readonly DevoirPropositionService $proposition,
        private readonly SujetConfidentialiteService $sujets,
        private readonly DevoirService $devoirService,
        private readonly RoleResolver $roles,
    ) {
    }

    /** Reprise de la saisie : état de tous les blocs (PRO-04). */
    public function blocs(Request $request, int $id): JsonResponse
    {
        $devoir = $this->devoir($id);
        $this->peutLire($request, $devoir);

        return response()->json($this->proposition->etatBlocs($devoir));
    }

    /** Auto-save d'un bloc (PATCH). */
    public function sauvegarderBloc(Request $request, int $id, string $bloc): JsonResponse
    {
        $devoir = $this->devoir($id);
        $this->peutEcrire($request, $devoir);

        $devoir = $this->proposition->sauvegarderBloc($devoir, $bloc, $request->all(), $request->user());

        return response()->json(['message' => "Bloc {$bloc} sauvegardé.", 'devoir' => new DevoirResource($devoir)]);
    }

    /** Dépôt du sujet (POST). */
    public function deposerSujet(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'fichier' => ['required', 'file', 'max:51200',      // 50 Mo
                'mimes:pdf,doc,docx,odt,jpg,jpeg,png,zip,tar'],
        ]);

        $devoir = $this->devoir($id);
        $this->peutEcrire($request, $devoir);

        $sujet = $this->sujets->deposer(
            $devoir,
            $request->file('fichier'),
            $request->user(),
            $this->roleActif($request),
        );

        return response()->json([
            'message' => 'Sujet déposé et chiffré.',
            'sujet_id' => $sujet->id,
        ], 201);
    }

    /** Accès au sujet (journalisé SEC-03, heure d'ouverture PRO-06). */
    public function accederSujet(Request $request, int $id): JsonResponse
    {
        $devoir = $this->devoir($id);
        $fichier = $this->sujets->acceder($devoir, $request->user(), $this->roleActif($request));

        return response()->json($fichier);
    }

    /** Sauvegarder comme modèle (PRO-03). */
    public function sauvegarderModele(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'nom'     => ['required', 'string', 'max:120'],
            'partage' => ['boolean'],
        ]);

        $devoir = $this->devoir($id);
        $modele = $this->proposition->sauvegarderCommeModele(
            $devoir,
            $request->input('nom'),
            $request->boolean('partage', false),
            $request->user(),
        );

        return response()->json(['message' => 'Modèle sauvegardé.', 'modele_id' => $modele->id], 201);
    }

    /** Créer depuis un modèle (PRO-03). */
    public function depuisModele(Request $request): JsonResponse
    {
        $request->validate(['modele_id' => ['required', 'integer']]);

        $devoir = $this->proposition->depuisModele(
            $request->integer('modele_id'),
            $request->user(),
            $this->roleActif($request),
        );

        return (new DevoirResource($devoir))->response()->setStatusCode(201);
    }

    /** Générer une série récurrente (PRO-05). */
    public function recurrence(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'occurrences'                => ['required', 'array', 'min:1', 'max:52'],
            'occurrences.*.date'         => ['required', 'date'],
            'occurrences.*.heure_debut'  => ['nullable', 'date_format:H:i'],
        ]);

        $devoir = $this->devoir($id);
        $ids = $this->proposition->creerRecurrence(
            $devoir,
            $request->input('occurrences'),
            $request->user(),
            $this->roleActif($request),
        );

        return response()->json(['message' => count($ids) . ' devoir(s) créés.', 'ids' => $ids], 201);
    }

    /** Session commune créée directement par le Resp. Division (PRO-04). */
    public function sessionCommune(Request $request): JsonResponse
    {
        $request->validate([
            'intitule'   => ['required', 'string', 'max:200'],
            'type'       => ['required', 'in:surveille,non_surveille'],
            'classes'    => ['required', 'array', 'min:1'],
            'classes.*'  => ['integer'],
        ]);

        $devoir = $this->proposition->creerSessionCommune(
            $request->all(),
            $request->user(),
            $this->roleActif($request),
        );

        return (new DevoirResource($devoir))->response()->setStatusCode(201);
    }

    // ── Internes ──────────────────────────────────────────────────────────

    private function devoir(int $id): \App\Modules\Devoirs\Models\Devoir
    {
        return \App\Modules\Devoirs\Models\Devoir::with(['classes', 'salles', 'sujets', 'consigne'])->findOrFail($id);
    }

    private function peutLire(Request $request, $devoir): void
    {
        $role = $this->roleActif($request);
        $user = $request->user();

        if (in_array($role, ['admin_service', 'responsable_division'], true)) {
            return;
        }

        if ($role === 'enseignant' && (int) $devoir->enseignant_id !== (int) $user->id) {
            abort(403, 'Accès réservé à l\'enseignant de ce devoir.');
        }
    }

    private function peutEcrire(Request $request, $devoir): void
    {
        $this->peutLire($request, $devoir);

        if ($devoir->estVerrouille()) {
            abort(403, 'Le devoir est verrouillé (DEV-02).');
        }
    }

    private function roleActif(Request $request): string
    {
        $demande  = $request->header('X-Role-Actif');
        $reconnus = app(RoleResolver::class)->roles($request->user());

        if ($demande && in_array($demande, $reconnus, true)) {
            return $demande;
        }

        return $reconnus[0] ?? 'apprenant';
    }
}
