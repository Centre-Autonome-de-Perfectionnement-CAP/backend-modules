<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\AuditLog;
use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirSurveillance;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Affectation, empêchements, remplacements (§10.1, SUR-01 à SUR-06).
 * Tri par charge cumulée pour répartition équitable (SUR-02).
 */
class AffectationSurveillantService
{
    public function __construct(
        private readonly ConflitsService $conflits,
        private readonly QuotasService $quotas,
        private readonly RegleParametreeService $regles,
    ) {
    }

    // ── Disponibilités triées par charge (SUR-02) ─────────────────────────

    /**
     * Agents disponibles à ce créneau, triés par charge (moins chargé en premier).
     *
     * @return array<int, array{agent_id: int, agent_type: string, nom: string, nb_semaine: int}>
     */
    public function disponibles(Devoir $devoir): array
    {
        $date  = $devoir->date?->format('Y-m-d');
        $debut = $devoir->heure_debut?->format('H:i');
        $fin   = $debut ? Carbon::parse($debut)->addMinutes($devoir->duree_minutes ?? 60)->format('H:i') : null;

        if (!$date || !$debut || !$fin) {
            return [];
        }

        $charges = collect($this->quotas->chargeAgents(
            Carbon::parse($date)->startOfWeek(),
            Carbon::parse($date)->endOfWeek(),
        ))->keyBy(fn ($c) => $c['agent_type'] . ':' . $c['agent_id']);

        // Lister tous les professeurs (et agents users si désiré)
        $agents = $this->tousAgentsPossibles();

        $disponibles = [];
        foreach ($agents as $agent) {
            $key      = $agent['type'] . ':' . $agent['id'];
            $charge   = $charges->get($key, ['nb' => 0, 'minutes' => 0]);

            // SUR-03 : enseignant propriétaire interdit (sauf dérogation)
            if ($agent['type'] === 'professor'
                && (int) $devoir->enseignant_id === (int) $agent['id']
                && !$this->regles->booleen('enseignant_surveil_propre_devoir')) {
                continue;
            }

            // Dispo créneau + plafond
            if (!$this->conflits->agentDisponible($agent['id'], $agent['type'], $date, $debut, $fin, $devoir->id)) {
                continue;
            }
            if ($this->quotas->plafondSurveillantDepasse($agent['id'], $agent['type'], $date, $devoir->id)) {
                continue;
            }

            $disponibles[] = [
                'agent_id'   => $agent['id'],
                'agent_type' => $agent['type'],
                'nom'        => $agent['nom'],
                'nb_semaine' => (int) $charge['nb'],
                'minutes_semaine' => (int) $charge['minutes'],
            ];
        }

        // Tri par charge croissante (SUR-02 : répartition équitable)
        usort($disponibles, fn ($a, $b) => $a['nb_semaine'] <=> $b['nb_semaine']);

        return $disponibles;
    }

    // ── Affectation (SUR-01) ──────────────────────────────────────────────

    /**
     * Affecter un ou plusieurs surveillants.
     *
     * @param  array<int, array{agent_id: int, agent_type: string, role: string}> $surveillants
     */
    public function affecter(Devoir $devoir, array $surveillants, object $responsable, string $role): array
    {
        $this->verifierNombreRequis($devoir);

        $affectes = [];

        DB::transaction(function () use ($devoir, $surveillants, $responsable, $role, &$affectes) {
            foreach ($surveillants as $s) {
                $agentId   = (int) $s['agent_id'];
                $agentType = $s['agent_type'] ?? 'professor';
                $roleSurv  = $s['role'] ?? 'appui';

                // SUR-03
                if ($agentType === 'professor'
                    && (int) $devoir->enseignant_id === $agentId
                    && !$this->regles->booleen('enseignant_surveil_propre_devoir')
                ) {
                    throw ValidationException::withMessages([
                        'surveillant' => ["L'enseignant ne peut pas surveiller son propre devoir (SUR-03)."],
                    ]);
                }

                $surv = DevoirSurveillance::updateOrCreate(
                    ['devoir_id' => $devoir->id, 'agent_id' => $agentId],
                    ['agent_type' => $agentType, 'role_surveillance' => $roleSurv, 'statut' => 'assignee'],
                );

                AuditLog::ecrire($responsable, $role, 'affecter_surveillant', 'devoir_surveillance', $surv->id);
                $affectes[] = $surv->id;
            }
        });

        return $affectes;
    }

    // ── Empêchement (SUR-04) ──────────────────────────────────────────────

    public function signalerEmpêchement(Devoir $devoir, int $agentId, string $agentType, string $motif, object $auteur): DevoirSurveillance
    {
        $surv = DevoirSurveillance::where('devoir_id', $devoir->id)
            ->where('agent_id', $agentId)
            ->where('agent_type', $agentType)
            ->firstOrFail();

        $surv->update(['statut' => 'empechement', 'motif_empêchement' => $motif]);

        AuditLog::ecrire($auteur, 'surveillant', 'empechement', 'devoir_surveillance', $surv->id, $motif);

        return $surv;
    }

    /** Proposer des remplaçants après empêchement (SUR-04). */
    public function remplacantsDisponibles(Devoir $devoir): array
    {
        return array_slice($this->disponibles($devoir), 0, 5);
    }

    /** Remplacer un surveillant empêché. */
    public function remplacer(Devoir $devoir, int $ancienAgentId, string $ancienType, int $nouvelAgentId, string $nouvelType, object $responsable, string $role): void
    {
        $ancien = DevoirSurveillance::where('devoir_id', $devoir->id)
            ->where('agent_id', $ancienAgentId)->where('agent_type', $ancienType)->firstOrFail();

        DB::transaction(function () use ($devoir, $ancien, $nouvelAgentId, $nouvelType, $responsable, $role) {
            $nouveau = DevoirSurveillance::create([
                'devoir_id'       => $devoir->id,
                'agent_id'        => $nouvelAgentId,
                'agent_type'      => $nouvelType,
                'role_surveillance' => $ancien->role_surveillance,
                'statut'          => 'assignee',
                'remplacant_par'  => null,
            ]);

            $ancien->update(['statut' => 'remplacee', 'remplacant_par' => $nouveau->id]);

            AuditLog::ecrire($responsable, $role, 'remplacement_surveillant', 'devoir_surveillance', $nouveau->id);
        });
    }

    // ── État des surveillances (SUR-06) ───────────────────────────────────

    public function etatAgents(Carbon $debut, Carbon $fin): array
    {
        return $this->quotas->chargeAgents($debut, $fin);
    }

    // ── Internes ──────────────────────────────────────────────────────────

    private function verifierNombreRequis(Devoir $devoir): void
    {
        $requis = (int) ceil($devoir->effectifTotal() / max(1, $this->regles->entier('ratio_surveillants')));
        $actifs = $devoir->surveillances()->whereNotIn('statut', ['empechement', 'remplacee', 'liberee'])->count();

        // Simple avertissement ; le blocage dur est à la publication (SUR-01)
        if ($actifs < $requis) {
            // avertissement non bloquant ici, bloquant dans le moteur avant publication
        }
    }

    /** @return array<int, array{id: int, type: string, nom: string}> */
    private function tousAgentsPossibles(): array
    {
        $profs = \App\Modules\RH\Models\Professor::select('id', 'first_name', 'last_name')
            ->get()
            ->map(fn ($p) => [
                'id'   => $p->id,
                'type' => 'professor',
                'nom'  => trim("{$p->first_name} {$p->last_name}"),
            ])->all();

        return $profs; // point à confirmer 4 : agents users aussi ?
    }
}
