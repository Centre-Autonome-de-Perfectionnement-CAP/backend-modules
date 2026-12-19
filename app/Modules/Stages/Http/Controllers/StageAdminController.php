<?php

namespace App\Modules\Stages\Http\Controllers;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Modules\Core\Support\FilePreview;
use App\Modules\Stages\Models\StageHistory;
use App\Modules\Stages\Models\StageRequest;
use App\Modules\Stages\Services\InternActivationService;
use App\Modules\Stages\Services\NoteSignatureService;
use App\Modules\Stages\Services\StageEndService;
use App\Modules\Stages\Services\StageIdentityService;
use App\Modules\Stages\Services\StageRequestService;
use App\Modules\Stages\Services\StageNotifier;
use App\Modules\Stages\Services\StageSettingsService;
use App\Modules\Stages\Support\StageAccess;
use App\Modules\Stages\Support\StageStatus;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Support\UploadLimit;

/**
 * Progiciel : gestion des demandes de stage par le Responsable de division
 * (formation continue) et l'administrateur. Accès : gate `stages.manage`.
 */
class StageAdminController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly StageRequestService $service,
        private readonly StageSettingsService $settings,
        private readonly StageNotifier $notifier,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status'   => ['nullable', Rule::in(array_merge(array_keys(StageStatus::LABELS), ['all', 'to_handle', 'ended']))],
            'q'        => ['nullable', 'string', 'max:100'],
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $query = StageRequest::query();
        $status = $data['status'] ?? 'to_handle';
        if ($status === 'to_handle') {
            $query->whereIn('status', [StageStatus::SUBMITTED, StageStatus::COUNTER_PROPOSED]);
        } elseif ($status === 'ended') {
            $query->whereIn('status', StageStatus::ENDED);
        } elseif ($status !== 'all') {
            $query->where('status', $status);
        }

        if (!empty($data['q'])) {
            $q = '%' . addcslashes(trim($data['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->where('reference', 'like', $q)->orWhere('nom', 'like', $q)
                ->orWhere('prenoms', 'like', $q)->orWhere('email', 'like', $q)->orWhere('whatsapp', 'like', $q)
                ->orWhere('etablissement_origine', 'like', $q));
        }

        $page = $query->orderByRaw('CASE WHEN status IN (?, ?) THEN 0 ELSE 1 END', [StageStatus::SUBMITTED, StageStatus::COUNTER_PROPOSED])
            ->orderByDesc('updated_at')
            ->paginate($data['per_page'] ?? 20);

        $counts = StageRequest::query()->select('status', DB::raw('COUNT(*) as n'))->groupBy('status')->pluck('n', 'status');

        return response()->json([
            'success' => true,
            'data'    => collect($page->items())->map(fn (StageRequest $r) => $this->listRow($r))->values(),
            'meta'    => [
                'total' => $page->total(), 'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            ],
            'counts'  => array_merge(array_fill_keys(array_keys(StageStatus::LABELS), 0), $counts->map(fn ($n) => (int) $n)->all(),
                ['ended' => (int) $counts->only(StageStatus::ENDED)->sum()]),
            'labels'  => StageStatus::LABELS,
        ]);
    }

    /** Doublons probables : une même personne avec plusieurs demandes ou stages en même temps. */
    public function duplicates(): JsonResponse
    {
        return $this->successResponse(app(StageIdentityService::class)->duplicateGroups());
    }

    /** Le responsable garde un groupe détecté comme des personnes différentes. */
    public function separateDuplicates(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:500', 'regex:/^\d+(-\d+)+$/']]);
        try {
            app(StageIdentityService::class)->separate($data['key'], $request->user());
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->getStatusCode(), $e->getErrorCode());
        }

        return $this->successResponse(null, 'Ces demandes sont gardées comme des personnes différentes.');
    }

    /** Le responsable renseigne ou corrige le NPI d'un stagiaire. */
    public function updateNpi(Request $request, string $id): JsonResponse
    {
        $request->merge(['npi' => StageIdentityService::cleanNpi($request->input('npi'))]);
        $data = $request->validate(['npi' => ['required', 'digits:' . StageIdentityService::NPI_LENGTH]], [
            'npi.required' => 'Indiquez le NPI.',
            'npi.digits'   => 'Le NPI comporte ' . StageIdentityService::NPI_LENGTH . ' chiffres.',
        ]);
        $req = $this->findOrFail($id);

        return $this->act(function () use ($req, $data, $request) {
            $identity = app(StageIdentityService::class);
            if (StageIdentityService::isLive($req)) {
                $identity->assertFree([
                    'npi' => $data['npi'], 'whatsapp' => $req->whatsapp, 'email' => $req->email,
                    'nom' => $req->nom, 'prenoms' => $req->prenoms, 'date_naissance' => $req->date_naissance?->toDateString(),
                ], $req->id);
            }
            $req->forceFill(['npi' => $data['npi']])->save();
            StageHistory::create([
                'stage_request_id' => $req->id, 'action' => 'npi_updated', 'from_status' => $req->status, 'to_status' => $req->status,
                'actor' => 'staff', 'user_id' => $request->user()->id, 'comment' => 'NPI renseigné ou corrigé',
            ]);

            return $req;
        }, fn () => 'NPI enregistré.');
    }

    public function show(string $id): JsonResponse
    {
        $req = $this->findOrFail($id);

        return $this->successResponse($this->detail($req));
    }

    /** Pièce du demandeur : flux inline, ou JSON base64 (?format=json, par tranches avec ?from=) pour le visualiseur. */
    public function file(Request $request, string $id, string $key)
    {
        if (!array_key_exists($key, StageRequestService::FILE_KEYS)) {
            return $this->errorResponse('Pièce inconnue.', 404, 'STAGE_FILE_NOT_FOUND');
        }
        $req  = $this->findOrFail($id);
        $path = $this->service->filePath($req, $key);
        if (!$path) {
            return $this->errorResponse('Fichier introuvable.', 404, 'STAGE_FILE_NOT_FOUND');
        }

        $disk = Storage::disk(StageRequestService::DISK);
        $mime = $disk->mimeType($path) ?: 'application/octet-stream';
        $name = StageRequestService::FILE_KEYS[$key] . ' - ' . $req->reference . '.' . pathinfo($path, PATHINFO_EXTENSION);

        if ($request->query('format') === 'json') {
            return response()->json(FilePreview::payload($request, $disk, $path, $name, $mime))->header('Cache-Control', 'private, no-store');
        }

        return response($disk->get($path), 200, [
            'Content-Type'           => $mime,
            'Content-Disposition'    => 'inline; filename="' . addcslashes($name, '"\\') . '"',
            'Cache-Control'          => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function propose(Request $request, string $id): JsonResponse
    {
        $terms = $this->validatedTerms($request);
        $message = $this->cleanText($request->validate(['message' => ['nullable', 'string', 'max:1000']])['message'] ?? null);

        return $this->act(fn () => $this->service->propose($this->findOrFail($id), $terms, $message, $request->user()), function (StageRequest $r) {
            $both = $r->team_id ? ' Demande en binôme : la même décision vaut pour les deux.' : '';

            return ($r->status === StageStatus::ACCEPTED
                ? 'Les dates correspondent à la demande : la note de service a été émise et envoyée.'
                : 'Proposition envoyée au demandeur par WhatsApp et email.') . $both;
        });
    }

    public function acceptCounter(Request $request, string $id): JsonResponse
    {
        return $this->act(
            fn () => $this->service->acceptCounter($this->findOrFail($id), $request->user()),
            fn () => 'Contre-proposition acceptée : la note de service a été émise et envoyée.',
        );
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $motif = $this->cleanText($request->validate(['motif' => ['required', 'string', 'max:1000']])['motif']);
        if (!$motif) {
            throw ValidationException::withMessages(['motif' => 'Le motif est obligatoire.']);
        }

        return $this->act(
            fn () => $this->service->reject($this->findOrFail($id), $motif, $request->user()),
            fn () => 'Demande non retenue. Le demandeur (et son binôme le cas échéant) a été informé avec le motif.',
        );
    }

    public function rectify(Request $request, string $id): JsonResponse
    {
        $terms = $this->validatedTerms($request);
        $motif = $this->cleanText($request->validate(['motif' => ['required', 'string', 'max:1000']])['motif']);
        if (!$motif) {
            throw ValidationException::withMessages(['motif' => 'Le motif est obligatoire.']);
        }

        return $this->act(
            fn () => $this->service->rectify($this->findOrFail($id), $terms, $motif, $request->user()),
            fn () => 'Note de service rectificative émise et envoyée au stagiaire.',
        );
    }

    /** Renvoi d'une note de service au stagiaire (responsable de division). */
    public function resendNote(Request $request, int $id, int $noteId): JsonResponse
    {
        if (!StageAccess::isLead($request->user())) {
            return $this->errorResponse('Seul le responsable de division peut renvoyer une note de service.', 403, 'STAGE_LEAD_ONLY');
        }
        $note = \App\Modules\Stages\Models\StageNote::where('stage_request_id', $id)->findOrFail($noteId);

        return $this->act(
            fn () => $this->service->resendNote($this->findOrFail((string) $id), $note),
            fn () => "Note de service n° {$note->number} renvoyée au stagiaire.",
        );
    }

    /**
     * Fin anticipée : désistement constaté ou révocation (superviseurs du
     * stagiaire et responsable de division ; les droits sont vérifiés par le service).
     */
    public function endStage(Request $request, int $id, StageEndService $end): JsonResponse
    {
        $data = $request->validate([
            'type'       => ['required', Rule::in(['desistement', 'revocation'])],
            'motif_type' => ['required_if:type,revocation', 'nullable', Rule::in(array_keys(StageEndService::REVOKE_MOTIFS))],
            'motif'      => ['required_if:type,revocation', 'nullable', 'string', 'max:1000'],
        ], [
            'motif_type.required_if' => 'Choisissez le motif de la révocation.',
            'motif.required_if'      => 'Précisez le motif de la révocation.',
        ]);
        $req   = $this->findOrFail((string) $id);
        $motif = isset($data['motif']) ? $this->cleanText($data['motif']) : null;

        try {
            $req = $data['type'] === 'revocation'
                ? $end->revoke($req, $request->user(), $data['motif_type'], (string) $motif)
                : $end->recordDesist($req, $request->user(), $motif);
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->getStatusCode(), $e->getErrorCode());
        }

        return $this->successResponse($this->detail($req->fresh()), $data['type'] === 'revocation'
            ? 'Stage révoqué. Le stagiaire a reçu la note de révocation.'
            : 'Désistement enregistré. Le stagiaire a reçu la note de désistement.');
    }

    /** Annulation d'une fin de stage (erreur), dans les 48 h. */
    public function undoEnd(Request $request, int $id, StageEndService $end): JsonResponse
    {
        try {
            $req = $end->undo($this->findOrFail((string) $id), $request->user());
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->getStatusCode(), $e->getErrorCode());
        }

        return $this->successResponse($this->detail($req->fresh()), 'Fin de stage annulée : le stage reprend et le stagiaire a été prévenu.');
    }

    /** Stage annulé faute de confirmation de présence, rétabli (nouveau lien envoyé). */
    public function reinstate(Request $request, int $id, InternActivationService $activation): JsonResponse
    {
        try {
            $req = $activation->reinstate($this->findOrFail((string) $id), $request->user());
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->getStatusCode(), $e->getErrorCode());
        }

        return $this->successResponse($this->detail($req->fresh()), 'Stage rétabli : un nouveau lien de confirmation a été envoyé au stagiaire.');
    }

    public function getSettings(): JsonResponse
    {
        return $this->successResponse($this->settingsPayload($this->settings->all()));
    }

    /** Image de la signature des notes de service (fond retiré, marges coupées). */
    public function uploadSignature(Request $request, NoteSignatureService $signature): JsonResponse
    {
        $request->validate([
            'image' => ['required', 'file', 'mimes:png,jpg,jpeg,webp', UploadLimit::rule(), 'dimensions:min_width=80,min_height=30,max_width=8000,max_height=8000'],
        ], [
            'image.mimes'      => 'Envoyez une image PNG, JPG ou WEBP.',
            'image.dimensions' => "L'image est trop petite pour une signature lisible.",
        ]);

        try {
            $signature->store($request->file('image'), $request->user()?->id);
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->getStatusCode(), $e->getErrorCode());
        }

        return $this->successResponse($this->settingsPayload($this->settings->all()), 'Signature enregistrée.');
    }

    public function deleteSignature(Request $request, NoteSignatureService $signature): JsonResponse
    {
        $signature->remove($request->user()?->id);

        return $this->successResponse($this->settingsPayload($this->settings->all()), 'Signature retirée.');
    }

    public function signatureImage(NoteSignatureService $signature): JsonResponse
    {
        $png = $signature->content();
        if ($png === null) {
            return $this->errorResponse('Aucune signature enregistrée.', 404, 'STAGE_SIGNATURE_NONE');
        }

        return response()->json(['mime' => 'image/png', 'content' => base64_encode($png)])
            ->header('Cache-Control', 'private, no-store');
    }

    /** PDF d'une note de service (initiale ou rectificative). */
    public function notePdf(int $id, int $noteId): JsonResponse
    {
        $note = \App\Modules\Stages\Models\StageNote::where('stage_request_id', $id)->findOrFail($noteId);
        $f = app(\App\Modules\Stages\Services\StagePdfService::class)->note($note);

        return response()->json(['name' => $f['name'], 'mime' => 'application/pdf', 'content' => base64_encode($f['content'])])
            ->header('Cache-Control', 'private, no-store');
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'requests_open'            => ['sometimes', 'boolean'],
            'closed_message'           => ['sometimes', 'string', 'min:5', 'max:500'],
            'default_rejection_reason' => ['sometimes', 'string', 'min:5', 'max:1000'],
            'default_service'          => ['sometimes', 'string', 'min:2', 'max:150'],
            'default_lieu'             => ['sometimes', 'string', 'min:2', 'max:150'],
            'default_horaires'         => ['sometimes', 'array'],
            'default_horaires.arrivee'     => ['required_with:default_horaires', 'date_format:H:i'],
            'default_horaires.pause_debut' => ['required_with:default_horaires', 'date_format:H:i'],
            'default_horaires.pause_fin'   => ['required_with:default_horaires', 'date_format:H:i'],
            'default_horaires.sortie'      => ['required_with:default_horaires', 'date_format:H:i'],
            'lieu_position'            => ['sometimes', 'nullable', 'array'],
            'lieu_position.lat'        => ['required_with:lieu_position', 'numeric', 'between:-90,90'],
            'lieu_position.lng'        => ['required_with:lieu_position', 'numeric', 'between:-180,180'],
            'lieu_rayon'               => ['sometimes', 'integer', 'min:20', 'max:500'],
            'reglement_text'           => ['sometimes', 'string', 'min:50', 'max:10000'],
            'permission_delay_days'    => ['sometimes', 'integer', 'min:0', 'max:15'],
            'report_frequency'         => ['sometimes', Rule::in(\App\Modules\Stages\Support\ReportPlan::FREQUENCIES)],
            'report_grace_days'        => ['sometimes', 'integer', 'min:0', 'max:10'],
            'final_correction_days'    => ['sometimes', 'integer', 'min:0', 'max:365'],
            'seuil_assiduite'          => ['sometimes', 'integer', 'min:50', 'max:100'],
            'wa_group_auto'            => ['sometimes', 'boolean'],
            'attestation_structure'    => ['sometimes', 'string', 'min:5', 'max:200'],
            'numero_suffixe'           => ['sometimes', 'string', 'min:2', 'max:40', 'regex:/^[A-Za-z0-9\/\-_. ]+$/'],
            'note_numero_suffixe'      => ['sometimes', 'string', 'min:2', 'max:40', 'regex:/^[A-Za-z0-9\/\-_. ]+$/'],
            'pdf_ville'                => ['sometimes', 'string', 'min:2', 'max:60'],
            'signataire_titre'         => ['sometimes', 'string', 'min:2', 'max:80'],
            'signataire_nom'           => ['sometimes', 'string', 'min:2', 'max:100'],
            'note_signataire_titre'    => ['sometimes', 'string', 'min:2', 'max:150'],
            'note_signataire_nom'      => ['sometimes', 'nullable', 'string', 'max:100'],
            'pdf_pied_de_page'         => ['sometimes', 'string', 'min:5', 'max:150'],
        ]);
        if (array_key_exists('lieu_position', $data) && $data['lieu_position'] !== null) {
            $data['lieu_position'] = ['lat' => round((float) $data['lieu_position']['lat'], 7), 'lng' => round((float) $data['lieu_position']['lng'], 7)];
        }
        if (isset($data['reglement_text'])) {
            $data['reglement_text'] = trim(strip_tags($data['reglement_text']));
        }

        foreach (['closed_message', 'default_rejection_reason', 'default_service', 'default_lieu',
            'attestation_structure', 'numero_suffixe', 'note_numero_suffixe', 'pdf_ville', 'signataire_titre', 'signataire_nom', 'pdf_pied_de_page',
            'note_signataire_titre'] as $k) {
            if (isset($data[$k])) {
                $data[$k] = $this->cleanText($data[$k]);
            }
        }
        if (array_key_exists('note_signataire_nom', $data)) {
            $data['note_signataire_nom'] = (string) $this->cleanText($data['note_signataire_nom']);
        }
        if (isset($data['default_horaires'])) {
            $data['default_horaires'] = $this->orderedHoraires($data['default_horaires'], 'default_horaires');
        }

        return $this->successResponse($this->settingsPayload($this->settings->update($data, $request->user()?->id)), 'Réglages enregistrés.');
    }

    /** Réglages pour le progiciel : la signature sans son emplacement sur le disque. */
    private function settingsPayload(array $all): array
    {
        $all['note_signature'] = app(NoteSignatureService::class)->publicMeta();

        return $all;
    }

    // ── Interne ─────────────────────────────────────────────────────────

    private function act(callable $action, callable $message): JsonResponse
    {
        try {
            $req = $action();
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->getStatusCode(), $e->getErrorCode());
        }

        $text = $message($req);

        // Action d'un superviseur : le responsable de division en est informé.
        $user = request()->user();
        if ($user && !StageAccess::isLead($user)) {
            $this->notifier->supervisorAction($user, 'a traité la demande de stage de ' . $req->fullName() . " ({$req->reference}) : " . rtrim($text, '.')
                . ' - statut : ' . mb_strtolower(StageStatus::label($req->status)), $req);
        }

        return $this->successResponse($this->detail($req->fresh()), $text);
    }

    private function validatedTerms(Request $request): array
    {
        $d = $request->validate([
            'service'              => ['required', 'string', 'min:2', 'max:150'],
            'lieu'                 => ['required', 'string', 'min:2', 'max:150'],
            'date_debut'           => ['required', 'date_format:Y-m-d'],
            'date_fin'             => ['required', 'date_format:Y-m-d'],
            'horaires'             => ['required', 'array'],
            'horaires.arrivee'     => ['required', 'date_format:H:i'],
            'horaires.pause_debut' => ['required', 'date_format:H:i'],
            'horaires.pause_fin'   => ['required', 'date_format:H:i'],
            'horaires.sortie'      => ['required', 'date_format:H:i'],
        ]);

        return [
            'service'    => $this->cleanText($d['service']),
            'lieu'       => $this->cleanText($d['lieu']),
            'date_debut' => $d['date_debut'],
            'date_fin'   => $d['date_fin'],
            'horaires'   => $this->orderedHoraires($d['horaires'], 'horaires'),
        ];
    }

    private function orderedHoraires(array $h, string $field): array
    {
        $h = [
            'arrivee' => $h['arrivee'], 'pause_debut' => $h['pause_debut'],
            'pause_fin' => $h['pause_fin'], 'sortie' => $h['sortie'],
        ];
        if (!($h['arrivee'] < $h['pause_debut'] && $h['pause_debut'] <= $h['pause_fin'] && $h['pause_fin'] < $h['sortie'])) {
            throw ValidationException::withMessages([$field => "Les horaires doivent se suivre : arrivée, début de pause, fin de pause, sortie."]);
        }

        return $h;
    }

    private function cleanText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim(strip_tags($value));

        return $value === '' ? null : $value;
    }

    private function findOrFail(string $id): StageRequest
    {
        return ctype_digit($id)
            ? StageRequest::findOrFail((int) $id)
            : StageRequest::where('reference', strtoupper($id))->firstOrFail();
    }

    private function listRow(StageRequest $r): array
    {
        return [
            'id'            => $r->id,
            'reference'     => $r->reference,
            'status'        => $r->status,
            'status_label'  => StageStatus::label($r->status),
            'nom_complet'   => trim($r->civilite . ' ' . $r->fullName()),
            'etablissement' => $r->etablissement_origine,
            'formation'     => $r->filiere_niveau,
            'date_debut_souhaitee' => $r->date_debut_souhaitee?->toDateString(),
            'duree_souhaitee' => $this->service->dureeLabel($r->duree_souhaitee),
            'date_debut'    => $r->date_debut?->toDateString(),
            'date_fin'      => $r->date_fin?->toDateString(),
            'created_at'    => $r->created_at?->toIso8601String(),
            'updated_at'    => $r->updated_at?->toIso8601String(),
        ];
    }

    private function detail(StageRequest $r): array
    {
        $r->load(['proposals', 'notes', 'history']);
        $userIds = $r->proposals->pluck('user_id')->merge($r->history->pluck('user_id'))
            ->merge($r->notes->pluck('issued_by'))->filter()->unique();
        $names = $userIds->isEmpty() ? collect() : DB::table('users')->whereIn('id', $userIds)
            ->get(['id', 'first_name', 'last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name . ' ' . $u->last_name)]);

        $files = [];
        foreach (StageRequestService::FILE_KEYS as $key => $label) {
            if ($this->service->filePath($r, $key)) {
                $files[] = ['key' => $key, 'label' => $label, 'ext' => strtolower(pathinfo($r->files[$key], PATHINFO_EXTENSION))];
            }
        }

        $open = in_array($r->status, StageStatus::OPEN_FOR_DECISION, true);

        return $this->listRow($r) + [
            'civilite'        => $r->civilite,
            'nom'             => $r->nom,
            'prenoms'         => $r->prenoms,
            'date_naissance'  => $r->date_naissance?->toDateString(),
            'lieu_naissance'  => $r->lieu_naissance,
            'nationalite'     => $r->nationalite,
            'theme_souhaite'  => $r->theme_souhaite,
            'email'           => $r->email,
            'whatsapp'        => $r->whatsapp,
            'npi'             => $r->npi,
            // Autres demandes ou stages de la même personne (historique et doublons).
            'autres_stages'   => app(StageIdentityService::class)->otherStays($r)->map(fn (array $m) => [
                'id' => $m['request']->id, 'reference' => $m['request']->reference,
                'status' => $m['request']->status, 'status_label' => StageStatus::label($m['request']->status),
                'date_debut' => $m['request']->date_debut?->toDateString(), 'date_fin' => $m['request']->date_fin?->toDateString(),
                'live' => StageIdentityService::isLive($m['request']), 'why' => $m['why'],
            ])->values(),
            'files'           => $files,
            'terms'           => $r->date_debut ? $this->service->currentTerms($r) : null,
            'date_debut_reelle' => $r->date_debut_reelle?->toDateString(),
            'activated_at'    => $r->activated_at?->toIso8601String(),
            'activation_sent_at' => $r->activation_sent_at?->toIso8601String(),
            'rejection_reason' => $r->rejection_reason,
            'proposal_sent_at' => $r->proposal_sent_at?->toIso8601String(),
            'proposal_expires_at' => $r->status === StageStatus::PROPOSAL_SENT
                ? $r->proposal_sent_at?->copy()->addDays((int) $this->settings->get('proposal_expiry_days'))->toIso8601String() : null,
            'exchanges'       => $r->proposals->map(fn ($p) => [
                'id' => $p->id, 'author' => $p->author, 'author_name' => $p->user_id ? ($names[$p->user_id] ?? null) : null,
                'kind' => $p->kind, 'service' => $p->service, 'lieu' => $p->lieu,
                'date_debut' => $p->date_debut?->toDateString(), 'date_fin' => $p->date_fin?->toDateString(),
                'horaires' => $p->horaires, 'message' => $p->message, 'at' => $p->created_at?->toIso8601String(),
            ])->values(),
            'notes'           => $r->notes->map(fn ($n) => [
                'id' => $n->id, 'number' => $n->number, 'kind' => $n->kind, 'version' => $n->version,
                'cancelled_at' => $n->snapshot['annulee_at'] ?? null,
                'motif' => $n->motif, 'issued_by' => $n->issued_by ? ($names[$n->issued_by] ?? null) : null,
                'issued_at' => $n->issued_at?->toIso8601String(), 'has_pdf' => (bool) $n->pdf_path,
            ])->values(),
            'history'         => $r->history->map(fn ($h) => [
                'id' => $h->id, 'action' => $h->action, 'from_status' => $h->from_status, 'to_status' => $h->to_status,
                'actor' => $h->actor, 'user_name' => $h->user_id ? ($names[$h->user_id] ?? null) : null,
                'comment' => $h->comment, 'meta' => $h->meta, 'at' => $h->created_at?->toIso8601String(),
            ])->values(),
            // Stagiaire : superviseurs, binôme, assiduité, rapports et codes d'attention.
            'suivi'           => $r->status === StageStatus::ACCEPTED
                ? app(\App\Modules\Stages\Services\DashboardService::class)->rows(collect([$r]), request()->user())->first()
                : null,
            'me'              => SupervisionController::me(request()->user()),
            'fin'             => app(StageEndService::class)->state($r, request()->user()),
            // Demande en binôme : décidée pour les deux à la fois.
            'pair'            => ($partner = app(\App\Modules\Stages\Services\BinomeService::class)->requestPartner($r)) ? [
                'team_id' => $r->team_id, 'reference' => $partner->reference,
                'nom_complet' => trim($partner->civilite . ' ' . $partner->fullName()),
                'status' => $partner->status, 'status_label' => StageStatus::LABELS[$partner->status] ?? $partner->status,
            ] : null,
            'suggested_terms' => $open ? $this->service->suggestedTerms($r) : null,
            'default_rejection_reason' => $this->settings->get('default_rejection_reason'),
            'can' => [
                'propose'        => $open,
                'reject'         => $open,
                'accept_counter' => $r->status === StageStatus::COUNTER_PROPOSED && !$r->team_id,
                'rectify'        => $r->status === StageStatus::ACCEPTED,
            ],
        ];
    }
}
