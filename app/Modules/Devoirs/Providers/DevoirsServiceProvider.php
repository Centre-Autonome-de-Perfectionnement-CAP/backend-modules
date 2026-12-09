<?php

namespace App\Modules\Devoirs\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Module CAP Devoirs : planification, validation, surveillance et suivi
 * des devoirs (cahier des charges v1.0, 7 décembre 2026).
 *
 * Le module ne recrée aucune donnée de référence : il lit Inscription,
 * Cours, RH et Emploi du Temps, et n'écrit que dans ses propres tables
 * (principe directeur §3 du cahier des charges).
 */
class DevoirsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/../routes/api.php');
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        // Soumission et dépôts : cadencés pour absorber les pics des
        // périodes d'évaluation (SEC-05, PER-05).
        RateLimiter::for('devoirs-write', fn (Request $r) => [
            Limit::perMinute(30)->by($r->user()?->id ?? $r->ip()),
            Limit::perDay(200)->by($r->user()?->id ?? $r->ip()),
        ]);
    }
}
