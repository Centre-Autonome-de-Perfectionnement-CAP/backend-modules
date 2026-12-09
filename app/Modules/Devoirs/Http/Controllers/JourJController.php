<?php

namespace App\Modules\Devoirs\Http\Controllers;

use App\Modules\Devoirs\Services\EmargementService;
use App\Modules\Devoirs\Services\PVService;
use App\Modules\Devoirs\Services\RoleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * Écran du Jour J : ouverture (SUR-07), émargement (SUR-08),
 * incidents (SUR-09), clôture (SUR-10), PV (SUR-11 à SUR-13),
 * sync offline (SUR-14, PWA-05).
 */
class JourJController extends Controller
{
    public function __construct(
        private readonly EmargementService $emargement,
        private readonly PVService $pv,
        private readonly RoleResolver $roles,
    ) {
    }

    /** Ouvrir le devoir — heure réelle enregistrée (SUR-07). */
    public function ouvrir(Request $request, int $id): JsonResponse
    {
        $devoir = $this->devoirAvecRelations($id);
        $this->verifierSurveillant($request, $devoir);

        $devoir = $this->emargement->ouvrir($devoir, $request->user(), $this->roleActif($request));

        return response()->json(['message' => 'Devoir ouvert.', 'statut' => $devoir->statut]);
    }

    /** Liste des apprenants pour l'émargement (SUR-08). */
    public function apprenants(Request $request, int $id): JsonResponse
    {
        $devoir = $this->devoirAvecRelations($id);
        $this->verifierSurveillant($request, $devoir);

        // Apprenants des classes du devoir
        $apprenants = [];
        foreach ($devoir->classes as $dc) {
            $etudiants = \App\Modules\Inscription\Models\StudentGroup::with('student')
                ->where('class_group_id', $dc->class_group_id)->get();

            foreach ($etudiants as $sg) {
                $em = $devoir->emargements->firstWhere('apprenant_id', $sg->student_id);
                $apprenants[] = [
                    'apprenant_id' => $sg->student_id,
                    'statut'       => $em?->statut ?? 'non_pointe',
                    'pointe_le'    => $em?->pointe_le?->toISOString(),
                ];
            }
        }

        return response()->json(['data' => $apprenants]);
    }

    /** Émargement en lot (SUR-08). */
    public function emarger(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'pointages'                   => ['required', 'array', 'min:1'],
            'pointages.*.apprenant_id'    => ['required', 'integer'],
            'pointages.*.statut'          => ['required', 'in:present,absent,retard'],
            'pointages.*.methode'         => ['nullable', 'in:manuel,qr'],
        ]);

        $devoir = $this->devoirAvecRelations($id);
        $this->verifierSurveillant($request, $devoir);

        $ids = $this->emargement->emarger($devoir, $request->input('pointages'), $request->user(), $this->roleActif($request));

        return response()->json(['message' => count($ids) . ' pointage(s) enregistré(s).']);
    }

    /** Saisie d'un incident (SUR-09). */
    public function incident(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'type'                 => ['required', 'in:fraude_presumee,telephone,sortie,malaise,panne,interruption,conflit_signale'],
            'heure_incident'       => ['required', 'date_format:H:i'],
            'description'          => ['required', 'string', 'min:5'],
            'apprenants_concernes' => ['nullable', 'array'],
        ]);

        $devoir = $this->devoirAvecRelations($id);
        $this->verifierSurveillant($request, $devoir);

        $incident = $devoir->incidents()->create([
            'type'                => $request->input('type'),
            'heure_incident'      => $request->input('heure_incident'),
            'description'         => $request->input('description'),
            'apprenants_concernes' => $request->input('apprenants_concernes'),
            'saisi_par'           => $request->user()->id,
            'dossier_suite'       => $request->input('type') === 'fraude_presumee',
        ]);

        // SUR-15 : fraude → alerte Resp. Division (notification en tâche 08)
        if ($incident->dossier_suite) {
            \App\Modules\Devoirs\Models\AuditLog::ecrire(
                $request->user(), $this->roleActif($request),
                'fraude_presumee', 'devoir_incident', $incident->id,
                $incident->description
            );
        }

        return response()->json(['message' => 'Incident enregistré.', 'id' => $incident->id], 201);
    }

    /** Clôture (SUR-10). */
    public function cloturer(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'copies_ramassees' => ['required', 'integer', 'min:0'],
            'observations'     => ['nullable', 'string'],
            'fin_reelle'       => ['nullable', 'date_format:H:i'],
        ]);

        $devoir = $this->devoirAvecRelations($id);
        $this->verifierSurveillant($request, $devoir);

        $devoir  = $this->emargement->cloturer($devoir, $request->all(), $request->user(), $this->roleActif($request));
        $pv = $this->pv->generer($devoir, $request->all(), $request->user(), $this->roleActif($request));

        return response()->json(['message' => 'Devoir clôturé.', 'pv_id' => $pv->id]);
    }

    /** Récupérer le PV (SUR-11). */
    public function pv(Request $request, int $id): JsonResponse
    {
        $devoir = $this->devoirAvecRelations($id);
        $pv     = $devoir->pv()->firstOrFail();

        return response()->json($pv->load('devoir'));
    }

    /** Valider le PV — signature numérique (SUR-12). */
    public function validerPV(Request $request, int $id): JsonResponse
    {
        $devoir = $this->devoirAvecRelations($id);
        $this->verifierSurveillantPrincipal($request, $devoir);

        $pv = $devoir->pv()->firstOrFail();
        $pv = $this->pv->valider($pv, $request->user(), $this->roleActif($request));

        return response()->json(['message' => 'PV validé.', 'numero' => $pv->numero]);
    }

    /** Confirmation de présence par surveillant appui (SUR-12). */
    public function confirmerAppui(Request $request, int $id): JsonResponse
    {
        $devoir = $this->devoirAvecRelations($id);
        $pv     = $devoir->pv()->firstOrFail();
        $this->pv->confirmerPresenceAppui($pv, $request->user()->id);

        return response()->json(['message' => 'Présence confirmée.']);
    }

    /** Export PDF du PV (SUR-13). */
    public function exporterPdf(Request $request, int $id): Response
    {
        $devoir  = $this->devoirAvecRelations($id);
        $pv      = $devoir->pv()->firstOrFail();
        $contenu = $this->pv->exporterPdf($pv);

        return response($contenu, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"PV-{$pv->numero}.pdf\"",
        ]);
    }

    /** Synchronisation offline (SUR-14, PWA-05). */
    public function syncOffline(Request $request): JsonResponse
    {
        $request->validate([
            'batch'              => ['required', 'array', 'min:1', 'max:200'],
            'batch.*.client_uuid' => ['required', 'string'],
            'batch.*.type'       => ['required', 'in:emargement,incident,cloture'],
            'batch.*.devoir_id'  => ['required', 'integer'],
        ]);

        $resultats = $this->pv->syncOffline($request->input('batch'), $request->user(), $this->roleActif($request));

        return response()->json(['resultats' => $resultats]);
    }

    /** Vérification QR (publique, DOC-04). */
    public function verifierQR(string $token): JsonResponse
    {
        $info = $this->pv->verifier($token);
        abort_unless($info !== null, 404, 'PV introuvable ou token invalide.');

        return response()->json($info);
    }

    // ── Internes ──────────────────────────────────────────────────────────

    private function devoirAvecRelations(int $id): \App\Modules\Devoirs\Models\Devoir
    {
        return \App\Modules\Devoirs\Models\Devoir::with(['classes', 'salles', 'surveillances', 'emargements', 'incidents', 'pv'])->findOrFail($id);
    }

    /** Le requérant est-il un surveillant affecté à ce devoir ? (SEC-01) */
    private function verifierSurveillant(Request $request, $devoir): void
    {
        $userId   = $request->user()->id;
        $userType = $this->typeAuteur($request->user());

        $affecte = $devoir->surveillances->contains(
            fn ($s) => (int) $s->agent_id === (int) $userId
                && $s->agent_type === $userType
                && !$s->estLibere()
        );

        // Admin et Resp. Division peuvent aussi agir
        $role = $this->roleActif($request);
        abort_unless($affecte || in_array($role, ['admin_service', 'responsable_division'], true), 403, 'Vous n\'êtes pas affecté à ce devoir.');
    }

    private function verifierSurveillantPrincipal(Request $request, $devoir): void
    {
        $userId   = $request->user()->id;
        $userType = $this->typeAuteur($request->user());

        $principal = $devoir->surveillances->contains(
            fn ($s) => (int) $s->agent_id === (int) $userId
                && $s->agent_type === $userType
                && $s->role_surveillance === 'principal'
        );

        $role = $this->roleActif($request);
        abort_unless($principal || in_array($role, ['admin_service', 'responsable_division'], true), 403, 'Seul le surveillant principal peut valider le PV.');
    }

    private function roleActif(Request $request): string
    {
        $demande  = $request->header('X-Role-Actif');
        $reconnus = app(RoleResolver::class)->roles($request->user());
        return ($demande && in_array($demande, $reconnus, true)) ? $demande : ($reconnus[0] ?? 'surveillant');
    }

    private function typeAuteur(object $a): string
    {
        return match (true) {
            $a instanceof \App\Models\User                 => 'user',
            $a instanceof \App\Modules\RH\Models\Professor => 'professor',
            default                                        => 'personal_information',
        };
    }
}
