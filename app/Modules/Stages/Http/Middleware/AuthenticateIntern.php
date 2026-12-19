<?php

namespace App\Modules\Stages\Http\Middleware;

use App\Modules\Stages\Services\InternAuthService;
use App\Modules\Stages\Services\StageIdentityService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Routes de l'espace stagiaire : jeton de session stagiaire obligatoire.
 *
 * Stage terminé (date de fin passée) : l'espace est en lecture seule. Restent
 * possibles les démarches personnelles : demande particulière, attestation,
 * avis de fin de stage et déconnexion.
 */
class AuthenticateIntern
{
    private const OPEN_AFTER_END = [
        'api/stagiaire/deconnexion',
        'api/stagiaire/demandes',
        'api/stagiaire/demandes/*', 'api/stagiaire/nouvelle-demande',
        'api/stagiaire/attestation',
        'api/stagiaire/avis',
        'api/stagiaire/notation',
    ];

    public function __construct(private readonly InternAuthService $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        $account = $this->auth->resolve($request->header(InternAuthService::HEADER), $request->header(InternAuthService::DEVICE_HEADER));
        if (!$account) {
            return response()->json([
                'success' => false,
                'message' => 'Votre session a expiré. Reconnectez-vous.',
                'error_code' => 'STAGE_INTERN_SESSION',
            ], 401);
        }
        $request->attributes->set('intern', $account);

        if (!$request->isMethodSafe() && !StageIdentityService::isLive($account->stage) && !$request->is(...self::OPEN_AFTER_END)) {
            return response()->json([
                'success'    => false,
                'message'    => 'Votre stage est terminé : votre espace est en lecture seule. Vous pouvez encore faire une demande particulière ou demander votre attestation.',
                'error_code' => 'STAGE_INTERN_ENDED',
            ], 403);
        }

        return $next($request);
    }
}
