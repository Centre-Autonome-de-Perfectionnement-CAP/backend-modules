<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirSurveillance;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Indicateurs des tableaux de bord (§16, Tableau 10).
 * Tous les compteurs sont filtrés par division et période.
 */
class DashboardService
{
    public function indicateurs(?int $divisionId, string $du, string $au): array
    {
        $base = Devoir::whereBetween('date', [$du, $au])
            ->when($divisionId, fn ($q) => $q->where('division_id', $divisionId));

        $total = (clone $base)->count();

        // Axe devoirs (statuts)
        $parStatut = (clone $base)->selectRaw('statut, count(*) as nb')
            ->groupBy('statut')->pluck('nb', 'statut');

        // Axe charge : devoirs par semaine
        $parSemaine = (clone $base)->selectRaw("strftime('%Y-%W', date) as semaine, count(*) as nb")
            ->groupBy('semaine')->orderBy('semaine')->pluck('nb', 'semaine');

        // Axe surveillance
        $surveillances = DevoirSurveillance::query()
            ->join('devoirs', 'devoirs.id', '=', 'devoir_surveillances.devoir_id')
            ->whereBetween('devoirs.date', [$du, $au])
            ->when($divisionId, fn ($q) => $q->where('devoirs.division_id', $divisionId));

        $empechements  = (clone $surveillances)->where('devoir_surveillances.statut', 'empechement')->count();
        $remplacements = (clone $surveillances)->where('devoir_surveillances.statut', 'remplacee')->count();

        // Axe non surveillé : taux de dépôt
        $nonSurveilles = (clone $base)->where('type', 'non_surveille');
        $totalNsv      = (clone $nonSurveilles)->count();
        $avecDepots    = (clone $nonSurveilles)->has('depots')->count();

        // Axe qualité : incidents
        $incidents = DB::table('devoir_incidents')
            ->join('devoirs', 'devoirs.id', '=', 'devoir_incidents.devoir_id')
            ->whereBetween('devoirs.date', [$du, $au])
            ->when($divisionId, fn ($q) => $q->where('devoirs.division_id', $divisionId))
            ->selectRaw('type, count(*) as nb')
            ->groupBy('type')
            ->pluck('nb', 'type');

        // Axe délais : délai moyen soumission → validation
        $delaiMoyen = DB::table('devoir_statut_historiques as h2')
            ->join('devoir_statut_historiques as h1', 'h1.devoir_id', '=', 'h2.devoir_id')
            ->join('devoirs', 'devoirs.id', '=', 'h1.devoir_id')
            ->where('h1.statut_avant', 'brouillon')->where('h1.statut_apres', 'soumis')
            ->where('h2.statut_avant', 'soumis')->where('h2.statut_apres', 'valide')
            ->whereBetween('devoirs.date', [$du, $au])
            ->when($divisionId, fn ($q) => $q->where('devoirs.division_id', $divisionId))
            ->selectRaw("AVG((julianday(h2.created_at) - julianday(h1.created_at)) * 24) as heures")
            ->value('heures');

        return [
            'periode'       => ['du' => $du, 'au' => $au],
            'division_id'   => $divisionId,
            'total'         => $total,
            'par_statut'    => $parStatut,
            'par_semaine'   => $parSemaine,
            'surveillance'  => [
                'empechements'  => $empechements,
                'remplacements' => $remplacements,
            ],
            'non_surveille' => [
                'total'      => $totalNsv,
                'avec_depot' => $avecDepots,
                'taux_depot' => $totalNsv > 0 ? round($avecDepots / $totalNsv * 100, 1) : 0,
            ],
            'incidents'          => $incidents,
            'delai_moyen_heures' => $delaiMoyen ? round($delaiMoyen, 1) : null,
        ];
    }
}
