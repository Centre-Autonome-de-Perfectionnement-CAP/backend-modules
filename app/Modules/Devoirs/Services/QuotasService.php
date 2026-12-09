<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirSurveillance;
use Carbon\Carbon;

/**
 * Quotas et plafonds (Tableau 7) : quota journalier/hebdomadaire par
 * classe, plafond hebdomadaire par surveillant, charge de travaux
 * non surveillés. Les seuils sont lus par l'appelant via
 * RegleParametreeService (REG-01).
 */
class QuotasService
{
    /** Devoirs surveillés déjà posés ce jour-là pour la classe. */
    public function surveillesJour(int $classGroupId, string $jour, ?int $exclureDevoirId = null): int
    {
        return Devoir::query()
            ->join('devoir_classes', 'devoir_classes.devoir_id', '=', 'devoirs.id')
            ->where('devoir_classes.class_group_id', $classGroupId)
            ->where('devoirs.type', 'surveille')
            ->whereIn('devoirs.statut', ['valide', 'planifie', 'en_cours'])
            ->when($exclureDevoirId, fn ($q) => $q->where('devoirs.id', '!=', $exclureDevoirId))
            ->whereDate('devoirs.date', $jour)
            ->count();
    }

    /** Devoirs surveillés déjà posés cette semaine pour la classe. */
    public function surveillesSemaine(int $classGroupId, Carbon $lundi, ?int $exclureDevoirId = null): int
    {
        return Devoir::query()
            ->join('devoir_classes', 'devoir_classes.devoir_id', '=', 'devoirs.id')
            ->where('devoir_classes.class_group_id', $classGroupId)
            ->where('devoirs.type', 'surveille')
            ->whereIn('devoirs.statut', ['valide', 'planifie', 'en_cours'])
            ->when($exclureDevoirId, fn ($q) => $q->where('devoirs.id', '!=', $exclureDevoirId))
            ->whereBetween('devoirs.date', [$lundi->toDateString(), $lundi->copy()->addDays(6)->toDateString()])
            ->count();
    }

    /** Le plafond hebdomadaire de surveillances serait-il dépassé pour l'agent ? */
    public function plafondSurveillantDepasse(int $agentId, string $agentType, string $date, ?int $exclureDevoirId = null): bool
    {
        $lundi = Carbon::parse($date)->startOfWeek();

        $decompte = DevoirSurveillance::query()
            ->join('devoirs', 'devoirs.id', '=', 'devoir_surveillances.devoir_id')
            ->where('devoir_surveillances.agent_id', $agentId)
            ->where('devoir_surveillances.agent_type', $agentType)
            ->whereNotIn('devoir_surveillances.statut', ['empechement', 'remplacee', 'liberee'])
            ->whereIn('devoirs.statut', ['valide', 'planifie', 'en_cours'])
            ->when($exclureDevoirId, fn ($q) => $q->where('devoirs.id', '!=', $exclureDevoirId))
            ->whereBetween('devoirs.date', [$lundi->toDateString(), $lundi->copy()->addDays(6)->toDateString()])
            ->count();

        // +1 : la surveillance qu'on est en train d'évaluer.
        return ($decompte + 1) > (int) app(\App\Modules\Devoirs\Services\RegleParametreeService::class)->entier('plafond_surveillant_semaine');
    }

    /** Charge cumulée de devoirs non surveillés dus cette semaine (NSV-07). */
    public function nonSurveillesSemaine(int $classGroupId, Carbon $lundi, ?int $exclureDevoirId = null): int
    {
        return Devoir::query()
            ->join('devoir_classes', 'devoir_classes.devoir_id', '=', 'devoirs.id')
            ->where('devoir_classes.class_group_id', $classGroupId)
            ->where('devoirs.type', 'non_surveille')
            ->whereIn('devoirs.statut', ['valide', 'planifie', 'en_cours'])
            ->when($exclureDevoirId, fn ($q) => $q->where('devoirs.id', '!=', $exclureDevoirId))
            ->whereBetween('devoirs.date_limite', [$lundi, $lundi->copy()->addDays(6)->endOfDay()])
            ->count();
    }

    /**
     * Charge cumulée de surveillances d'un agent (nombre, durée) —
     * état pour la gestion et CAP RH (SUR-06), tri de répartition
     * équitable (SUR-02).
     *
     * @return array<int, array{agent_id: int, agent_type: string, nb: int, minutes: int}>
     */
    public function chargeAgents(Carbon $debut, Carbon $fin): array
    {
        return DevoirSurveillance::query()
            ->join('devoirs', 'devoirs.id', '=', 'devoir_surveillances.devoir_id')
            ->whereNotIn('devoir_surveillances.statut', ['empechement', 'remplacee', 'liberee'])
            ->whereIn('devoirs.statut', ['valide', 'planifie', 'en_cours'])
            ->whereBetween('devoirs.date', [$debut->toDateString(), $fin->toDateString()])
            ->selectRaw('devoir_surveillances.agent_id, devoir_surveillances.agent_type, COUNT(*) as nb, SUM(devoirs.duree_minutes) as minutes')
            ->groupBy('devoir_surveillances.agent_id', 'devoir_surveillances.agent_type')
            ->orderBy('nb') // moins chargé d'abord (SUR-02)
            ->get()
            ->map(fn ($r) => [
                'agent_id'    => (int) $r->agent_id,
                'agent_type'  => $r->agent_type,
                'nb'          => (int) $r->nb,
                'minutes'     => (int) $r->minutes,
            ])
            ->all();
    }
}
