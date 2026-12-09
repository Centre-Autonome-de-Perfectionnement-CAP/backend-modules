<?php

use App\Modules\Devoirs\Http\Controllers\DevoirController;
use App\Modules\Devoirs\Http\Controllers\DevoirPropositionController;
use App\Modules\Devoirs\Http\Controllers\SurveillantController;
use App\Modules\Devoirs\Http\Controllers\ValidationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| CAP Devoirs — routes du module
|--------------------------------------------------------------------------
| Préfixe /api/devoirs, toutes derrière auth:sanctum (§5.1 : contrôles
| de périmètre côté serveur). Le rôle actif passe dans l'en-tête
| X-Role-Actif (AUT-07 : il n'élargit jamais les droits).
*/

Route::prefix('api/devoirs')->middleware(['api', 'auth:sanctum'])->group(function () {

    // ── Rôles et listes sources (INT-01, PRO-01) ──────────────────────────
    Route::get('mes-roles',   [DevoirController::class, 'mesRoles']);
    Route::get('mes-classes', [DevoirController::class, 'mesClasses']);

    // ── CRUD devoir (tâche 01) ────────────────────────────────────────────
    Route::get('/',        [DevoirController::class, 'index']);
    Route::post('/',       [DevoirController::class, 'store'])->middleware('throttle:devoirs-write');
    Route::post('/draft',  [DevoirController::class, 'storeDraft'])->middleware('throttle:devoirs-write');
    Route::get('/{id}',  [DevoirController::class, 'show'])->whereNumber('id');
    Route::match(['put', 'patch'], '/{id}', [DevoirController::class, 'update'])->whereNumber('id');
    Route::post('/{id}/soumettre', [DevoirController::class, 'soumettre'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post('/{id}/controler', [DevoirController::class, 'controler'])->whereNumber('id');
    Route::post('/{id}/dupliquer', [DevoirController::class, 'dupliquer'])->whereNumber('id')->middleware('throttle:devoirs-write');

    // ── Tâche 03 : Proposition multi-blocs, sujets, modèles, récurrence ──
    Route::get ('/{id}/blocs',              [DevoirPropositionController::class, 'blocs'])->whereNumber('id');
    Route::patch('/{id}/blocs/{bloc}',      [DevoirPropositionController::class, 'sauvegarderBloc'])->whereNumber('id');
    Route::post ('/{id}/sujets',            [DevoirPropositionController::class, 'deposerSujet'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::get  ('/{id}/sujets',            [DevoirPropositionController::class, 'accederSujet'])->whereNumber('id');
    Route::post ('/{id}/modeles',           [DevoirPropositionController::class, 'sauvegarderModele'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post ('/{id}/recurrence',        [DevoirPropositionController::class, 'recurrence'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post ('/depuis-modele',          [DevoirPropositionController::class, 'depuisModele'])->middleware('throttle:devoirs-write');
    Route::post ('/session-commune',        [DevoirPropositionController::class, 'sessionCommune'])->middleware('throttle:devoirs-write');

    // ── Tâche 04 : Validation, dérogations, intérims ──────────────────────
    Route::get  ('/validation/file',                [ValidationController::class, 'fileAValider']);
    Route::get  ('/validation/calendrier',          [ValidationController::class, 'calendrier']);
    Route::post ('/validation/lot',                 [ValidationController::class, 'validerLot'])->middleware('throttle:devoirs-write');
    Route::get  ('/interims/{divisionId}',          [ValidationController::class, 'interimActif'])->whereNumber('divisionId');
    Route::post ('/interims',                       [ValidationController::class, 'creerInterim'])->middleware('throttle:devoirs-write');
    Route::post ('/{id}/validation/accepter',       [ValidationController::class, 'accepter'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post ('/{id}/validation/refuser',        [ValidationController::class, 'refuser'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post ('/{id}/validation/contre-proposition', [ValidationController::class, 'contreProposer'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post ('/{id}/validation/deplacer',       [ValidationController::class, 'deplacer'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post ('/{id}/validation/reporter',       [ValidationController::class, 'reporter'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post ('/{id}/validation/annuler',        [ValidationController::class, 'annuler'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post ('/{id}/validation/derogation',     [ValidationController::class, 'derogation'])->whereNumber('id')->middleware('throttle:devoirs-write');

    // ── Tâche 05 : Affectation des surveillants ───────────────────────────
    Route::get  ('/{id}/surveillants/disponibles',  [SurveillantController::class, 'disponibles'])->whereNumber('id');
    Route::post ('/{id}/surveillants',              [SurveillantController::class, 'affecter'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post ('/{id}/surveillants/empechement',  [SurveillantController::class, 'empechement'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post ('/{id}/surveillants/remplacer',    [SurveillantController::class, 'remplacer'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::get  ('/surveillance/etat-agents',       [SurveillantController::class, 'etatAgents']);
});

Route::prefix('api/devoirs')->middleware(['api', 'auth:sanctum'])->group(function () {

    // ── Tâche 06 : Jour J, PV, sync offline ──────────────────────────────
    Route::post('/{id}/ouvrir',               [\App\Modules\Devoirs\Http\Controllers\JourJController::class, 'ouvrir'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::get ('/{id}/apprenants',           [\App\Modules\Devoirs\Http\Controllers\JourJController::class, 'apprenants'])->whereNumber('id');
    Route::post('/{id}/emargement',           [\App\Modules\Devoirs\Http\Controllers\JourJController::class, 'emarger'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post('/{id}/incidents',            [\App\Modules\Devoirs\Http\Controllers\JourJController::class, 'incident'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post('/{id}/cloturer',             [\App\Modules\Devoirs\Http\Controllers\JourJController::class, 'cloturer'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::get ('/{id}/pv',                   [\App\Modules\Devoirs\Http\Controllers\JourJController::class, 'pv'])->whereNumber('id');
    Route::post('/{id}/pv/valider',           [\App\Modules\Devoirs\Http\Controllers\JourJController::class, 'validerPV'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::post('/{id}/pv/confirmations',     [\App\Modules\Devoirs\Http\Controllers\JourJController::class, 'confirmerAppui'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::get ('/{id}/pv/pdf',               [\App\Modules\Devoirs\Http\Controllers\JourJController::class, 'exporterPdf'])->whereNumber('id');
    Route::post('/sync-offline',              [\App\Modules\Devoirs\Http\Controllers\JourJController::class, 'syncOffline'])->middleware('throttle:devoirs-write');

    // ── Tâche 07 : Dépôts non surveillés ─────────────────────────────────
    Route::post('/{id}/depots',               [\App\Modules\Devoirs\Http\Controllers\DepotController::class, 'deposer'])->whereNumber('id')->middleware('throttle:devoirs-write');
    Route::get ('/{id}/depots/moi',           [\App\Modules\Devoirs\Http\Controllers\DepotController::class, 'monAccuse'])->whereNumber('id');
    Route::get ('/{id}/depots/rapport',       [\App\Modules\Devoirs\Http\Controllers\DepotController::class, 'rapport'])->whereNumber('id');
});

// Route publique de vérification QR (DOC-04) — hors auth:sanctum
Route::get('api/devoirs/pv/verifier/{token}', [\App\Modules\Devoirs\Http\Controllers\JourJController::class, 'verifierQR'])
    ->middleware(['api', 'throttle:30,1']);

Route::prefix('api/devoirs')->middleware(['api', 'auth:sanctum'])->group(function () {

    // ── Tâche 09 : Calendriers, dashboards, exports, audit, Notes ─────────
    Route::get('/calendrier',                 [\App\Modules\Devoirs\Http\Controllers\CalendrierController::class, 'calendrier']);
    Route::get('/calendrier/ics',             [\App\Modules\Devoirs\Http\Controllers\CalendrierController::class, 'ics']);
    Route::get('/calendrier/classe/{id}',     [\App\Modules\Devoirs\Http\Controllers\CalendrierController::class, 'calendrierClasse'])->whereNumber('id');
    Route::get('/dashboard',                  [\App\Modules\Devoirs\Http\Controllers\CalendrierController::class, 'dashboard']);
    Route::get('/surveillance/{id}/convocation.pdf', [\App\Modules\Devoirs\Http\Controllers\CalendrierController::class, 'convocationPdf'])->whereNumber('id');
    Route::post('/{id}/notes/preparer',       [\App\Modules\Devoirs\Http\Controllers\CalendrierController::class, 'preparerNotes'])->whereNumber('id');
    Route::get('/audit',                      [\App\Modules\Devoirs\Http\Controllers\CalendrierController::class, 'audit']);
});
