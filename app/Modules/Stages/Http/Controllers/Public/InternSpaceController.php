<?php

namespace App\Modules\Stages\Http\Controllers\Public;

use App\Exceptions\BusinessException;
use App\Modules\Stages\Exceptions\DeviceConfirmationRequired;
use App\Http\Controllers\Controller;
use App\Modules\Bibliotheque\Services\LibraryService;
use App\Modules\Stages\Models\StageHistory;
use App\Modules\Stages\Models\StageInternAccount;
use App\Modules\Stages\Models\StageInternRequest;
use App\Modules\Stages\Services\BinomeService;
use App\Modules\Stages\Services\AttendanceService;
use App\Modules\Stages\Services\InternActivationService;
use App\Modules\Stages\Services\InternAuthService;
use App\Modules\Stages\Services\InternCodeService;
use App\Modules\Stages\Services\InternInvitationService;
use App\Modules\Stages\Services\InternRequestService;
use App\Modules\Stages\Services\InternWebAuthnService;
use App\Modules\Stages\Services\ReportService;
use App\Modules\Stages\Services\AttestationService;
use App\Modules\Stages\Models\StageReport;
use Illuminate\Support\Facades\Storage;
use App\Modules\Stages\Services\StageEndService;
use App\Modules\Stages\Services\StageIdentityService;
use App\Modules\Stages\Services\StageRequestService;
use App\Modules\Stages\Services\StageSettingsService;
use App\Modules\Stages\Support\BusinessHours;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use App\Support\UploadLimit;

/**
 * Espace stagiaire (site vitrine) : activation, connexion, règlement,
 * empreinte, pointage, assiduité, demandes.
 */
class InternSpaceController extends Controller
{
    use ApiResponse;

    private const CODE_RULE = ['string', 'regex:/^\d{6}$/'];
    private const CODE_MESSAGES = [
        'code.required_without' => 'Saisissez le code reçu.',
        'code.regex'            => 'Le code compte 6 chiffres.',
    ];

    private const POSITION_RULES = [
        'position'          => ['required', 'array'],
        'position.lat'      => ['required', 'numeric', 'between:-90,90'],
        'position.lng'      => ['required', 'numeric', 'between:-180,180'],
        'position.accuracy' => ['required', 'numeric', 'min:0', 'max:100000'],
    ];

    public function __construct(
        private readonly InternAuthService $auth,
        private readonly InternActivationService $activation,
        private readonly InternWebAuthnService $webauthn,
        private readonly AttendanceService $attendance,
        private readonly InternRequestService $requests,
        private readonly StageRequestService $stages,
        private readonly StageSettingsService $settings,
        private readonly ReportService $reports,
        private readonly AttestationService $attestations,
        private readonly BinomeService $binomes,
        private readonly LibraryService $library,
        private readonly InternCodeService $codes,
    ) {}

    // ── Activation (lien du premier jour) ───────────────────────────────

    public function activationInfo(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => \App\Modules\Core\Support\LinkToken::RULE]);
        $req  = $this->activation->findByToken($data['token']);
        if (!$req) {
            return $this->errorResponse("Ce lien n'est plus valable. Si votre compte est déjà activé, connectez-vous.", 410, 'STAGE_ACTIVATION_INVALID');
        }

        return $this->successResponse([
            'reference'   => $req->reference,
            // NPI demandé une seule fois, à la prochaine connexion (stage non terminé seulement).
            'npi_requis'  => !$req->npi && $this->reglementApplies($req),
            'nom_complet' => trim($req->civilite . ' ' . $req->fullName()),
            'lieu'        => $req->lieu,
            'checks_position' => (bool) $this->settings->get('lieu_position'),
            'reglement'   => ['version' => (int) $this->settings->get('reglement_version'), 'text' => $this->settings->reglementFor($req)],
        ]);
    }

    /** Défi d'enregistrement du téléphone de stage (avant de confirmer sa présence). */
    public function activationDevice(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => \App\Modules\Core\Support\LinkToken::RULE]);

        return $this->guard(fn () => $this->successResponse(
            $this->activation->deviceOptions($data['token'], InternAuthService::deviceHash($request)),
        ));
    }

    /** Mode code (téléphone sans empreinte) : code de confirmation envoyé au stagiaire. */
    public function activationCode(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => \App\Modules\Core\Support\LinkToken::RULE]);

        return $this->guard(fn () => $this->codeSent(
            $this->activation->sendCode($data['token'], InternAuthService::deviceHash($request)),
        ));
    }

    public function activate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token'    => \App\Modules\Core\Support\LinkToken::RULE,
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
            'reglement_version'          => ['required', 'integer'],
            'webauthn'                   => ['required_without:code', 'array'],
            'webauthn.clientDataJSON'    => ['required_with:webauthn', 'string', 'max:20000'],
            'webauthn.attestationObject' => ['required_with:webauthn', 'string', 'max:20000'],
            'code'                       => ['required_without:webauthn', 'prohibits:webauthn', ...self::CODE_RULE],
            'label'                      => ['nullable', 'string', 'max:120'],
        ] + self::POSITION_RULES, [
            'password.confirmed' => 'Les deux mots de passe ne correspondent pas.',
            'webauthn.required_without' => 'Enregistrez votre téléphone de stage (empreinte ou code) pour confirmer votre présence.',
        ] + self::CODE_MESSAGES);

        return $this->guard(function () use ($data, $request) {
            $account = $this->activation->activate(
                $data['token'], $data['position'], $data['password'], (int) $data['reglement_version'],
                $data['webauthn'] ?? null, $data['label'] ?? null, InternAuthService::deviceHash($request), $data['code'] ?? null,
            );

            return $this->successResponse(['token' => $this->auth->open($account, $request)], 'Présence confirmée. Bienvenue !', 201);
        });
    }

    // ── Connexion ───────────────────────────────────────────────────────

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['identifiant' => ['required', 'string', 'max:254'], 'password' => ['required', 'string', 'max:200']]);

        return $this->guard(function () use ($data, $request) {
            $account = $this->auth->login($data['identifiant'], $data['password']);

            return $this->successResponse(['token' => $this->auth->open($account, $request)]);
        });
    }

    /** Autre application du téléphone de stage, confirmée par l'empreinte. */
    public function confirmDevice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'confirmation'               => ['required', 'string', 'size:48'],
            'webauthn'                   => ['required', 'array'],
            'webauthn.id'                => ['required', 'string', 'max:1024'],
            'webauthn.clientDataJSON'    => ['required', 'string', 'max:20000'],
            'webauthn.authenticatorData' => ['required', 'string', 'max:20000'],
            'webauthn.signature'         => ['required', 'string', 'max:20000'],
        ]);

        return $this->guard(fn () => $this->successResponse(
            ['token' => $this->auth->confirmDevice($data['confirmation'], $data['webauthn'], $request)],
            'Téléphone de stage confirmé.',
        ));
    }

    public function logout(Request $request): JsonResponse
    {
        $this->auth->close($request->header(InternAuthService::HEADER));

        return $this->successResponse(null, 'Déconnecté.');
    }

    /**
     * Le stagiaire met fin à son stage (immédiat ; annulable 48 h par son
     * superviseur ou le responsable). Mot de passe redemandé : action lourde.
     */
    public function endStage(Request $request, StageEndService $end): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'max:255'],
            'motif'    => ['nullable', 'string', 'max:1000'],
        ], ['password.required' => 'Saisissez votre mot de passe pour confirmer.']);
        $account = $this->account($request);
        if (!Hash::check($data['password'], $account->password)) {
            return $this->errorResponse('Mot de passe incorrect.', 422, 'STAGE_END_PASSWORD');
        }

        try {
            $end->desist($account->stage, isset($data['motif']) ? strip_tags($data['motif']) : null);
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->getStatusCode(), $e->getErrorCode());
        }
        $this->auth->close($request->header(InternAuthService::HEADER));

        return $this->successResponse(null, 'Votre stage est clos. Vous avez reçu la note de désistement sur WhatsApp et par email.');
    }

    public function resetCode(Request $request): JsonResponse
    {
        $data = $request->validate(['identifiant' => ['required', 'string', 'max:254']]);
        $this->auth->sendResetCode($data['identifiant']);

        return $this->successResponse(null, 'Si un compte correspond, un code a été envoyé sur votre WhatsApp et par email.');
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifiant' => ['required', 'string', 'max:254'],
            'code'        => ['required', 'string', 'regex:/^\d{6}$/'],
            'password'    => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ], ['password.confirmed' => 'Les deux mots de passe ne correspondent pas.']);

        return $this->guard(function () use ($data, $request) {
            $account = $this->auth->resetPassword($data['identifiant'], $data['code'], $data['password'], InternAuthService::deviceHash($request));

            return $this->successResponse(['token' => $this->auth->open($account, $request)], 'Mot de passe modifié.');
        });
    }

    // ── Espace (session stagiaire) ──────────────────────────────────────

    public function me(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $req     = $account->stage;
        $version = (int) $this->settings->get('reglement_version');
        $device  = $this->webauthn->device($account->id);
        $sup = DB::table('stage_supervisions as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.stage_request_id', $req->id)->get(['u.first_name', 'u.last_name', 'u.phone']);

        return $this->successResponse([
            'reference'   => $req->reference,
            // Stage terminé : espace en lecture seule (voir AuthenticateIntern).
            'stage_termine' => !\App\Modules\Stages\Services\StageIdentityService::isLive($req),
            'npi_requis'  => !$req->npi && $req->activated_at,
            'nom_complet' => trim($req->civilite . ' ' . $req->fullName()),
            'terms'       => $this->stages->currentTerms($req) + [
                'date_debut_reelle' => $req->date_debut_reelle?->toDateString(),
                'duree' => $req->date_debut && $req->date_fin ? $this->stages->durationLabel($req->date_debut->toDateString(), $req->date_fin->toDateString()) : null,
            ],
            'notes'       => $req->notes()->get()->map(fn ($n) => ['id' => $n->id, 'number' => $n->number, 'kind' => $n->kind, 'issued_at' => $n->issued_at?->toIso8601String()]),
            'supervisors' => $sup->map(fn ($u) => ['name' => trim($u->first_name . ' ' . $u->last_name), 'phone' => $u->phone]),
            // Stage terminé : le règlement n'est plus affiché ni demandé.
            'reglement'   => $this->reglementApplies($req) ? [
                'version'  => $version,
                'text'     => $this->settings->reglementFor($req),
                'accepted' => (int) $account->reglement_version === $version,
            ] : null,
            'webauthn'    => ['enrolled' => (bool) $device, 'rp_id' => $this->webauthn->rpId(),
                'mode' => $device ? (InternWebAuthnService::isCode($device) ? 'code' : 'empreinte') : null],
            'device'      => $device ? ['label' => $device->device_label, 'since' => \Carbon\Carbon::parse($device->created_at)->toIso8601String()] : null,
            'today'       => $this->attendance->today($req),
            'summary'     => $this->attendance->report($req, null, false)['summary'],
            'position_checked' => (bool) $this->settings->get('lieu_position'),
        ]);
    }

    public function acceptReglement(Request $request): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer']]);
        $account = $this->account($request);
        $version = (int) $this->settings->get('reglement_version');
        if ((int) $data['version'] !== $version) {
            return $this->errorResponse('Le règlement a été mis à jour. Relisez-le puis acceptez-le.', 409, 'STAGE_REGLEMENT_OUTDATED');
        }
        $account->forceFill(['reglement_version' => $version, 'reglement_accepted_at' => now()])->save();
        DB::table('stage_request_history')->insert([
            'stage_request_id' => $account->stage_request_id, 'action' => 'reglement_accepted',
            'from_status' => $account->stage->status, 'to_status' => $account->stage->status,
            'actor' => 'demandeur', 'comment' => "Règlement intérieur accepté (version {$version})", 'created_at' => now(),
        ]);

        return $this->successResponse(null, 'Règlement accepté.');
    }

    /** Le stagiaire déjà inscrit renseigne son NPI (une seule fois ; correction par le responsable). */
    public function saveNpi(Request $request): JsonResponse
    {
        $request->merge(['npi' => StageIdentityService::cleanNpi($request->input('npi'))]);
        $data = $request->validate(['npi' => ['required', 'digits:' . StageIdentityService::NPI_LENGTH]], [
            'npi.required' => 'Indiquez votre NPI.',
            'npi.digits'   => 'Le NPI comporte ' . StageIdentityService::NPI_LENGTH . ' chiffres.',
        ]);
        $req = $this->account($request)->stage;
        if ($req->npi) {
            return $this->errorResponse('Votre NPI est déjà enregistré. Pour le corriger, contactez le responsable de division.', 409, 'STAGE_NPI_ALREADY_SET');
        }

        return $this->guard(function () use ($req, $data) {
            app(StageIdentityService::class)->assertFree([
                'npi' => $data['npi'], 'whatsapp' => $req->whatsapp, 'email' => $req->email,
                'nom' => $req->nom, 'prenoms' => $req->prenoms, 'date_naissance' => $req->date_naissance?->toDateString(),
            ], $req->id);
            $req->forceFill(['npi' => $data['npi']])->save();
            StageHistory::create([
                'stage_request_id' => $req->id, 'action' => 'npi_updated', 'from_status' => $req->status, 'to_status' => $req->status,
                'actor' => 'demandeur', 'comment' => 'NPI renseigné par le stagiaire',
            ]);

            return $this->successResponse(null, 'NPI enregistré. Merci.');
        });
    }

    public function webauthnRegisterOptions(Request $request): JsonResponse
    {
        return $this->guard(fn () => $this->successResponse(
            $this->webauthn->registrationOptions($this->ready($request), InternAuthService::deviceHash($request)),
        ));
    }

    public function webauthnRegister(Request $request): JsonResponse
    {
        $data = $request->validate([
            'clientDataJSON'    => ['required', 'string', 'max:20000'],
            'attestationObject' => ['required', 'string', 'max:20000'],
            'label'             => ['nullable', 'string', 'max:120'],
        ]);

        return $this->guard(function () use ($data, $request) {
            $this->webauthn->register($this->ready($request), $data, $data['label'] ?? null, InternAuthService::deviceHash($request));

            return $this->successResponse(null, 'Téléphone de stage enregistré. Vous pouvez maintenant pointer.');
        });
    }

    /**
     * Mode code : un nouveau code à chaque demande, pour enregistrer le
     * téléphone (aucun téléphone de stage) ou pour pointer (téléphone en mode code).
     */
    public function code(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $account = $this->ready($request);
            $device  = $this->webauthn->device($account->id);
            $hash    = InternAuthService::deviceHash($request);
            if ($device && !InternWebAuthnService::isCode($device)) {
                throw new BusinessException('Votre téléphone de stage pointe avec l\'empreinte.', 'STAGE_CODE_NOT_ALLOWED', 422);
            }
            $device ? $this->webauthn->verifyCodeDevice($account, $hash) : $this->webauthn->assertDeviceFree($hash, $account->id);

            return $this->codeSent($this->codes->send($this->codeScope($account), $account->stage, $hash,
                $device ? 'pointer' : 'enregistrer votre téléphone de stage'));
        });
    }

    /** Enregistrement du téléphone de stage en mode code (après une réinitialisation). */
    public function codeRegister(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', ...self::CODE_RULE], 'label' => ['nullable', 'string', 'max:120']], self::CODE_MESSAGES);

        return $this->guard(function () use ($data, $request) {
            $account = $this->ready($request);
            $hash = InternAuthService::deviceHash($request);
            if ($this->webauthn->hasCredential($account)) {
                throw new BusinessException('Un téléphone de stage est déjà enregistré pour votre compte. Pour en changer, demandez la réinitialisation à votre superviseur.', 'STAGE_WEBAUTHN_EXISTS', 409);
            }
            $this->codes->check($this->codeScope($account), $data['code'], $hash);
            $this->webauthn->storeCode($account->id, $data['label'] ?? null, $hash);
            $this->codes->forget($this->codeScope($account));

            return $this->successResponse(null, 'Téléphone de stage enregistré. Pour pointer, vous demanderez un code à chaque fois.');
        });
    }

    public function punchOptions(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            $account = $this->ready($request);

            return $this->successResponse(InternWebAuthnService::isCode($this->webauthn->device($account->id))
                ? ['mode' => 'code']
                : $this->webauthn->assertionOptions($account, $this->sessionKey($request)));
        });
    }

    public function punch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind'                       => ['required', Rule::in(AttendanceService::KINDS)],
            'confirm_early'              => ['sometimes', 'boolean'],
            'webauthn'                   => ['required_without:code', 'array'],
            'webauthn.id'                => ['required_with:webauthn', 'string', 'max:1024'],
            'webauthn.clientDataJSON'    => ['required_with:webauthn', 'string', 'max:20000'],
            'webauthn.authenticatorData' => ['required_with:webauthn', 'string', 'max:20000'],
            'webauthn.signature'         => ['required_with:webauthn', 'string', 'max:20000'],
            'code'                       => ['required_without:webauthn', 'prohibits:webauthn', ...self::CODE_RULE],
        ] + self::POSITION_RULES, self::CODE_MESSAGES);

        return $this->guard(function () use ($data, $request) {
            $account = $this->ready($request);
            $hash = InternAuthService::deviceHash($request);
            $byCode = isset($data['code']);
            try {
                if ($byCode) {
                    $this->webauthn->verifyCodeDevice($account, $hash);
                    $this->codes->check($this->codeScope($account), $data['code'], $hash);
                } else {
                    $this->webauthn->verify($account, $this->sessionKey($request), $data['webauthn'], $hash);
                }
            } catch (BusinessException $e) {
                $this->attendance->fail($account->stage, $byCode ? 'code' : 'webauthn');
                throw $e;
            }
            $p = $this->attendance->punch($account->stage, $data['kind'], $data['position'], $byCode ? 'code' : 'pointage',
                earlyConfirmed: (bool) ($data['confirm_early'] ?? false));
            if ($byCode) {
                $this->codes->forget($this->codeScope($account)); // présence confirmée : le code ne vaut plus
            }
            $msg = 'Pointage « ' . AttendanceService::LABELS[$p->kind] . ' » enregistré à ' . $p->at->setTimezone(BusinessHours::TZ)->format('H\hi')
                . ($p->late_minutes ? " (retard de {$p->late_minutes} min)" : '')
                . ($p->early ? ' (sortie anticipée)' : '') . '.';

            return $this->successResponse(['today' => $this->attendance->today($account->stage->fresh())], $msg, 201);
        });
    }

    public function attendance(Request $request): JsonResponse
    {
        return $this->successResponse($this->attendance->report($this->account($request)->stage));
    }

    public function requestsIndex(Request $request): JsonResponse
    {
        $req = $this->account($request)->stage;

        return $this->successResponse([
            'items' => StageInternRequest::where('stage_request_id', $req->id)->orderByDesc('id')->limit(100)->get()
                ->map(fn ($i) => $this->requests->present($i))->values(),
            'types' => InternRequestService::TYPES,
            'delay_days' => (int) $this->settings->get('permission_delay_days'),
        ]);
    }

    public function requestsStore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind'         => ['required', Rule::in(['permission', 'prolongation', 'raccourcissement'])],
            'type'         => ['required_if:kind,permission', 'nullable', Rule::in(array_keys(InternRequestService::TYPES))],
            'date_from'    => ['required_if:kind,permission', 'nullable', 'date_format:Y-m-d'],
            'date_to'      => ['nullable', 'date_format:Y-m-d'],
            'time_from'    => ['nullable', 'date_format:H:i'],
            'time_to'      => ['nullable', 'date_format:H:i'],
            'new_date_fin' => ['required_unless:kind,permission', 'nullable', 'date_format:Y-m-d'],
            'motif'        => ['required', 'string', 'min:3', 'max:1000'],
            'piece'        => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', UploadLimit::rule()],
        ]);
        $data['motif'] = trim(strip_tags($data['motif']));

        return $this->guard(function () use ($data, $request) {
            $item = $this->requests->create($this->ready($request)->stage, $data, $request->file('piece'));

            return $this->successResponse($this->requests->present($item), 'Demande envoyée. Vous serez informé(e) de la réponse.', 201);
        });
    }

    public function requestsCancel(Request $request, int $id): JsonResponse
    {
        return $this->guard(function () use ($request, $id) {
            $this->requests->cancel($this->ready($request)->stage, $id);

            return $this->successResponse(null, 'Demande annulée.');
        });
    }

    // ── Notes de service ────────────────────────────────────────────────

    public function notePdf(Request $request, int $id): JsonResponse
    {
        $req  = $this->account($request)->stage;
        $note = \App\Modules\Stages\Models\StageNote::where('stage_request_id', $req->id)->findOrFail($id);
        $f = app(\App\Modules\Stages\Services\StagePdfService::class)->note($note);

        return response()->json(['name' => $f['name'], 'mime' => 'application/pdf', 'content' => base64_encode($f['content'])])
            ->header('Cache-Control', 'private, no-store');
    }

    // ── Attestation ─────────────────────────────────────────────────────

    public function attestation(Request $request): JsonResponse
    {
        return $this->successResponse($this->attestations->forIntern($this->account($request)->stage));
    }

    public function attestationRequest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'motif_type' => ['required', Rule::in(array_keys(AttestationService::MOTIF_TYPES))],
            'motif'      => ['nullable', 'string', 'max:1000'],
        ]);
        $motif = isset($data['motif']) ? (trim(strip_tags($data['motif'])) ?: null) : null;
        if ($data['motif_type'] === 'autre' && (!$motif || mb_strlen($motif) < 5)) {
            return $this->errorResponse('Précisez votre motif.', 422, 'STAGE_ATT_MOTIF');
        }

        return $this->guard(function () use ($request, $data, $motif) {
            $req = $this->ready($request)->stage;
            $this->attestations->internRequest($req, $data['motif_type'], $motif);

            return $this->successResponse($this->attestations->forIntern($req->fresh()),
                'Demande envoyée. Vous serez prévenu(e) dès que votre attestation sera prête.', 201);
        });
    }

    // ── Binôme ──────────────────────────────────────────────────────────

    public function binome(Request $request, InternInvitationService $invitations): JsonResponse
    {
        $stage = $this->ready($request)->stage;

        // Invité en binôme : l'autre n'a pas encore enregistré son stage.
        return $this->successResponse($this->binomes->overview($stage) + ['awaiting' => $invitations->awaitingPartner($stage)]);
    }

    /** Proposer un binôme à un autre stagiaire, avec sa référence de stage. */
    public function binomeInvite(Request $request): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:30']]);

        return $this->guard(function () use ($request, $data) {
            $req = $this->ready($request)->stage;
            $this->binomes->invite($req, $data['reference']);
            $now = $this->binomes->overview($req->fresh());

            return $this->successResponse($now, $now['team']
                ? 'Binôme formé : vous étiez tous les deux d\'accord.'
                : 'Proposition envoyée. Le stagiaire est prévenu et peut accepter depuis son espace.', 201);
        });
    }

    public function binomeCancel(Request $request): JsonResponse
    {
        $req = $this->ready($request)->stage;
        $this->binomes->cancel($req);

        return $this->successResponse($this->binomes->overview($req), 'Proposition annulée.');
    }

    public function binomeRespond(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['accept' => ['required', 'boolean']]);

        return $this->guard(function () use ($request, $id, $data) {
            $req = $this->ready($request)->stage;
            $this->binomes->respond($req, $id, (bool) $data['accept']);

            return $this->successResponse($this->binomes->overview($req->fresh()),
                $data['accept'] ? 'Binôme formé. Vos superviseurs et le responsable sont prévenus.' : 'Proposition refusée.');
        });
    }

    // ── Rapports ────────────────────────────────────────────────────────

    public function reportsIndex(Request $request): JsonResponse
    {
        $stage = $this->account($request)->stage;
        $final = StageReport::where('stage_request_id', $stage->id)->where('kind', 'final')->first();

        return $this->successResponse($this->reports->overview($stage) + [
            'bibliotheque' => $final ? $this->library->proposalFor($final) : null,
        ]);
    }

    public function reportsStore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period_key' => ['required', 'string', 'max:20', 'regex:/^(FINAL|J\d{4}-\d{2}-\d{2}|S\d{4}-W\d{2}|M\d{4}-\d{2})$/'],
            'fichier'    => ['required', 'file', 'mimes:pdf', UploadLimit::rule(UploadLimit::REPORT_KB)],
            'note'       => ['nullable', 'string', 'max:1000'],
            'pour_binome' => ['nullable', 'boolean'],
            // Rapport final présenté comme rapport de fin de formation (bibliothèque)
            'fin_formation'            => ['nullable', 'boolean'],
            'theme'                    => ['exclude_unless:fin_formation,1', 'required', 'string', 'min:5', 'max:300'],
            'resume'                   => ['exclude_unless:fin_formation,1', 'required', 'string', 'min:30', 'max:3000'],
            'mots_cles'                => ['exclude_unless:fin_formation,1', 'nullable', 'string', 'max:400'],
            'maitre_nom'               => ['exclude_unless:fin_formation,1', 'nullable', 'string', 'max:150'],
            'maitre_fonction'          => ['exclude_unless:fin_formation,1', 'nullable', 'string', 'max:150'],
            'maitre_email'             => ['exclude_unless:fin_formation,1', 'nullable', 'email', 'max:254'],
            'maitre_telephone'         => ['exclude_unless:fin_formation,1', 'nullable', 'string', 'max:30', 'regex:/^\+?[0-9\s\-.]{8,30}$/'],
            'consentement_publication' => ['exclude_unless:fin_formation,1', 'accepted'],
        ], [
            'fichier.mimes' => 'Le rapport doit être un fichier PDF.', 'fichier.max' => UploadLimit::message(UploadLimit::REPORT_KB),
            'theme.required' => 'Indiquez le thème de votre travail.', 'resume.required' => 'Ajoutez un résumé de votre travail.',
            'resume.min' => 'Le résumé est trop court (30 caractères au moins).',
            'maitre_telephone.regex' => 'Numéro du maître de mémoire invalide.',
            'consentement_publication.accepted' => 'Acceptez que le CAP puisse publier votre travail après validation, ou décochez « rapport de fin de formation ».',
        ]);
        $note = isset($data['note']) ? (trim(strip_tags($data['note'])) ?: null) : null;

        return $this->guard(function () use ($data, $note, $request) {
            $r = $this->reports->submit($this->ready($request)->stage, $data['period_key'], $request->file('fichier'), $note,
                (bool) ($data['pour_binome'] ?? false));
            if (!empty($data['fin_formation'])) {
                $this->library->proposeFromReport($r->load('stage'), array_map(fn ($v) => is_string($v) ? (trim(strip_tags($v)) ?: null) : $v, $data));
            }

            $pair = $r->pair_report_id ? $this->reports->twinOf($r->load('stage')) : null;

            return $this->successResponse($this->reports->detail($r->load('stage'), false),
                ($r->late ? 'Rapport déposé (hors délai).' : 'Rapport déposé. Votre superviseur en est informé.')
                . ($pair ? ' Il vaut aussi pour ' . $pair->stage->fullName() . '.' : ''), 201);
        });
    }

    /** Rapports de tous (une puce par stagiaire en cours). */
    public function reportsBoard(Request $request): JsonResponse
    {
        $data = $request->validate(['stagiaire' => ['nullable', 'integer', 'min:1']]);
        $this->ready($request);

        return $this->successResponse($this->reports->board(isset($data['stagiaire']) ? (int) $data['stagiaire'] : null));
    }

    public function reportShow(Request $request, int $id): JsonResponse
    {
        return $this->successResponse($this->reports->detail($this->anyReport($request, $id), false, $this->account($request)->stage));
    }

    public function reportComment(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        $report = $this->anyReport($request, $id);
        $me = $this->account($request)->stage;

        return $this->guard(function () use ($report, $data, $me) {
            $this->reports->comment($report, $data['body'], null, $me);

            return $this->successResponse($this->reports->detail($report->fresh('stage'), false, $me), 'Message envoyé.');
        });
    }

    public function reportCommentDelete(Request $request, int $id, int $comment): JsonResponse
    {
        $report = $this->anyReport($request, $id);
        $me = $this->account($request)->stage;

        return $this->guard(function () use ($report, $comment, $me) {
            $this->reports->deleteComment($report, $comment, null, $me);

            return $this->successResponse($this->reports->detail($report->fresh('stage'), false, $me), 'Commentaire supprimé.');
        });
    }

    public function reportFile(Request $request, int $id, int $version): JsonResponse
    {
        $report = $this->anyReport($request, $id);
        $path = $this->reports->filePath($report, $version);
        if (!$path) {
            return $this->errorResponse('Fichier introuvable.', 404, 'STAGE_FILE_NOT_FOUND');
        }

        return response()->json([
            'name' => $this->reports->labelFor($report) . " - v{$version}.pdf", 'mime' => 'application/pdf',
            'content' => base64_encode(Storage::disk(StageRequestService::DISK)->get($path)),
        ])->header('Cache-Control', 'private, no-store');
    }

    // ── Interne ─────────────────────────────────────────────────────────

    /** Les rapports sont ouverts à tous les stagiaires (lecture et commentaires). */
    private function anyReport(Request $request, int $id): StageReport
    {
        $report = StageReport::with('stage')->find($id);
        if (!$report || !$report->stage) {
            abort(404);
        }
        if ($report->stage_request_id !== $this->account($request)->stage_request_id) {
            $this->ready($request);
        }

        return $report;
    }

    // ── Historique et nouvelle demande ─────────────────────────────────

    /** Stages précédents de la même personne (même NPI), pour les cartes d'historique. */
    public function history(Request $request): JsonResponse
    {
        $req = $this->account($request)->stage;
        $rows = $req->npi
            ? \App\Modules\Stages\Models\StageRequest::where('npi', $req->npi)->whereKeyNot($req->id)
                ->orderByDesc('date_debut')->limit(20)->get(['id', 'reference', 'status', 'date_debut', 'date_fin', 'theme_souhaite', 'etablissement_origine'])
            : collect();

        return $this->successResponse($rows->map(fn ($r) => [
            'reference' => $r->reference,
            'statut'    => \App\Modules\Stages\Support\StageStatus::PUBLIC_LABELS[$r->status] ?? $r->status,
            'date_debut' => $r->date_debut?->toDateString(),
            'date_fin'   => $r->date_fin?->toDateString(),
            'theme'      => $r->theme_souhaite,
            'etablissement' => $r->etablissement_origine,
        ])->values());
    }

    /**
     * Pièces d'une nouvelle demande : ce qui est repris tel quel, ce qui est à confirmer,
     * et ce qui est demandé à chaque fois.
     */
    public function newRequestInfo(Request $request): JsonResponse
    {
        $req = $this->account($request)->stage;

        return $this->successResponse([
            'ouvert'      => (bool) $this->settings->get('requests_open'),
            'en_cours'    => StageIdentityService::isLive($req),
            'repris'      => [
                'civilite' => $req->civilite, 'nom' => $req->nom, 'prenoms' => $req->prenoms, 'npi' => $req->npi,
                'date_naissance' => ($req->date_naissance ? substr((string) $req->date_naissance, 0, 10) : null), 'lieu_naissance' => $req->lieu_naissance,
                'nationalite' => $req->nationalite, 'acte_naissance' => $this->previousFile($req, 'acte_naissance') !== null,
            ],
            'a_confirmer' => [
                'email' => $req->email, 'telephone' => $req->whatsapp, 'etablissement_origine' => $req->etablissement_origine,
                'filiere' => $req->filiere, 'cycle' => $req->cycle, 'annee_etude' => $req->annee_etude,
            ],
            'a_fournir'   => ['cv', 'lettre_motivation', 'date_debut_souhaitee', 'duree_stage', 'theme_souhaite', 'binome_reference', 'consentement'],
        ]);
    }

    /** Nouvelle demande de stage par un ancien stagiaire : son identité est reprise, pas ressaisie. */
    public function newRequest(Request $request): JsonResponse
    {
        $prev = $this->account($request)->stage;
        $file = ['file', 'mimes:pdf,jpg,jpeg,png', 'max:' . UploadLimit::DEFAULT_KB];
        $acte = $this->previousFile($prev, 'acte_naissance');
        if (!$prev->npi) {
            $request->merge(['npi' => StageIdentityService::cleanNpi($request->input('npi'))]);
        }

        $data = $request->validate([
            'npi'                   => $prev->npi ? ['prohibited'] : ['required', 'digits:' . StageIdentityService::NPI_LENGTH],
            'etablissement_origine' => ['required', 'string', 'max:150'],
            'date_debut_souhaitee'  => ['nullable', 'date_format:Y-m-d', 'after_or_equal:' . BusinessHours::today()->toDateString()],
            'theme_souhaite'        => ['nullable', 'string', 'max:200'],
            'email'                 => ['required', 'email', 'max:254'],
            'telephone'             => ['required', 'string', 'max:20', 'regex:/^\+?[0-9\s\-.]{8,20}$/'],
            'duree_stage'           => ['required', 'string', 'max:60'],
            'consentement'          => ['accepted'],
            'binome_reference'      => ['nullable', 'string', 'max:20', 'regex:/^STG-[A-Z0-9]{6}$/i'],
            'cv'                    => ['required', ...$file],
            'lettre_motivation'     => ['required', ...$file],
            'acte_naissance'        => [$acte ? 'nullable' : 'required', ...$file],
        ] + \App\Modules\Stages\Support\StudyLevel::rules($request->all()), \App\Modules\Stages\Support\StudyLevel::MESSAGES + [
            'consentement.accepted' => 'Vous devez accepter le traitement de vos données.',
            'npi.required'          => 'Indiquez votre NPI.',
            'telephone.regex'       => 'Numéro de téléphone invalide.',
            'date_debut_souhaitee.after_or_equal' => 'La date de début ne peut pas être passée.',
            '*.mimes'               => 'Format accepté : PDF, JPG ou PNG.',
            '*.max'                 => 'Ce champ est trop long, ou ce fichier dépasse ' . UploadLimit::label() . '.',
        ]);
        foreach (['etablissement_origine', 'filiere', 'theme_souhaite', 'duree_stage'] as $k) {
            if (isset($data[$k])) {
                $data[$k] = trim(strip_tags((string) $data[$k]));
            }
        }

        return $this->guard(function () use ($request, $prev, $data, $acte) {
            $new = $this->stages->submit($data + [
                'civilite' => $prev->civilite, 'nom' => $prev->nom, 'prenoms' => $prev->prenoms, 'npi' => $prev->npi,
                'date_naissance' => ($prev->date_naissance ? substr((string) $prev->date_naissance, 0, 10) : null), 'lieu_naissance' => $prev->lieu_naissance,
                'nationalite' => $prev->nationalite,
            ], [
                'cv'                => $request->file('cv'),
                'lettre_motivation' => $request->file('lettre_motivation'),
                'acte_naissance'    => $request->file('acte_naissance') ?? $acte,
            ]);

            return $this->successResponse(['reference' => $new->reference],
                'Votre nouvelle demande de stage a bien été envoyée. Vous recevrez la réponse par WhatsApp et par email.', 201);
        });
    }

    /** Pièce d'une demande précédente encore présente sur le disque (chemin), sinon null. */
    private function previousFile(\App\Modules\Stages\Models\StageRequest $req, string $key): ?string
    {
        $path = $req->files[$key] ?? null;

        return $path && Storage::disk(StageRequestService::DISK)->exists($path) ? $path : null;
    }

    private function account(Request $request): StageInternAccount
    {
        return $request->attributes->get('intern');
    }

    /** Compte dont le règlement en vigueur est accepté (stage en cours). */
    private function ready(Request $request): StageInternAccount
    {
        $account = $this->account($request);
        if ($this->reglementApplies($account->stage)
            && (int) $account->reglement_version !== (int) $this->settings->get('reglement_version')) {
            throw new BusinessException('Lisez et acceptez d\'abord le règlement intérieur.', 'STAGE_REGLEMENT_REQUIRED', 403);
        }

        return $account;
    }

    /** Le règlement ne concerne que le stage en cours (jusqu'au dernier jour inclus). */
    private function reglementApplies(\App\Modules\Stages\Models\StageRequest $req): bool
    {
        return !$req->date_fin || $req->date_fin->toDateString() >= BusinessHours::today()->toDateString();
    }

    private function codeScope(StageInternAccount $account): string
    {
        return 'acct:' . $account->id;
    }

    /** @param array{expires_minutes: int, retry_in: int, to: string} $sent */
    private function codeSent(array $sent): JsonResponse
    {
        return $this->successResponse($sent, "Code envoyé sur {$sent['to']}. Valable {$sent['expires_minutes']} minutes.");
    }

    private function sessionKey(Request $request): string
    {
        return hash('sha256', (string) $request->header(InternAuthService::HEADER));
    }

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (DeviceConfirmationRequired $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'error_code' => $e->getErrorCode(), 'data' => $e->data], $e->getStatusCode());
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->getStatusCode(), $e->getErrorCode());
        }
    }
}
