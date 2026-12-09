<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\Devoir;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Calendriers filtrés par rôle (§15, DOC-02).
 * Chaque résultat est formaté pour FullCalendar (frontend) et ICS (export).
 */
class CalendrierService
{
    /**
     * Événements calendrier pour un utilisateur / rôle donné.
     *
     * @return array<int, array{id:int, title:string, start:string, end:string, statut:string, type:string, classes:array, salle:string|null}>
     */
    public function evenements(object $user, string $role, string $du, string $au): array
    {
        $query = Devoir::with(['classes', 'salles'])
            ->whereDate('date', '>=', $du)
            ->whereDate('date', '<=', $au);

        $this->appliquerFiltre($query, $user, $role);

        return $query->orderBy('date')->orderBy('heure_debut')
            ->get()
            ->map(fn ($d) => $this->formater($d))
            ->values()
            ->all();
    }

    /**
     * Calendrier d'une classe spécifique (apprenant, responsable de classe).
     */
    public function evenementsClasse(int $classGroupId, string $du, string $au): array
    {
        return Devoir::with(['classes', 'salles'])
            ->whereHas('classes', fn ($q) => $q->where('class_group_id', $classGroupId))
            ->whereIn('statut', ['planifie', 'en_cours', 'termine', 'cloture'])
            ->whereDate('date', '>=', $du)
            ->whereDate('date', '<=', $au)
            ->orderBy('date')
            ->get()
            ->map(fn ($d) => $this->formater($d))
            ->values()
            ->all();
    }

    // ── Filtres par rôle ──────────────────────────────────────────────────

    private function appliquerFiltre($query, object $user, string $role): void
    {
        match ($role) {
            'enseignant' => $query->where('enseignant_id', $user->id),
            'responsable_division' => $query->where(function ($q) use ($user) {
                $q->where('division_id', $user->chef_division_type ?? 0)
                  ->orWhereNull('division_id');
            }),
            'surveillant' => $query->whereHas(
                'surveillances',
                fn ($q) => $q->where('agent_id', $user->id)
                             ->whereNotIn('statut', ['empechement', 'remplacee', 'liberee'])
            ),
            'responsable_classe', 'apprenant' => $query
                ->whereHas('classes', fn ($q) => $q->whereIn('class_group_id', $this->classesUser($user)))
                ->whereIn('statut', ['planifie', 'en_cours', 'termine', 'cloture']),
            default => null, // admin_service : tout
        };
    }

    private function formater(Devoir $d): array
    {
        $heureDebut = $d->heure_debut ? $d->heure_debut->format('H:i') : '00:00';
        $heureFin   = $d->duree_minutes
            ? Carbon::parse($heureDebut)->addMinutes($d->duree_minutes)->format('H:i')
            : $heureDebut;

        return [
            'id'          => $d->id,
            'title'       => $d->intitule . ' — ' . ($d->matiere_libelle ?? ''),
            'start'       => $d->date?->format('Y-m-d') . 'T' . $heureDebut,
            'end'         => $d->date?->format('Y-m-d') . 'T' . $heureFin,
            'statut'      => $d->statut,
            'type'        => $d->type,
            'classes'     => $d->classes->pluck('class_group_id')->all(),
            'salle'       => $d->salle_libelle,
            'enseignant'  => $d->enseignant_nom,
            'matiere'     => $d->matiere_libelle,
        ];
    }

    private function classesUser(object $user): array
    {
        try {
            $pendingIds = \App\Modules\Inscription\Models\PendingStudent::where('personal_information_id', $user->id)->pluck('id');
            if ($pendingIds->isEmpty()) {
                return [];
            }
            $studentIds = \Illuminate\Support\Facades\DB::table('student_pending_student')
                ->whereIn('pending_student_id', $pendingIds)->pluck('student_id')->unique();
            return \App\Modules\Inscription\Models\StudentGroup::whereIn('student_id', $studentIds)->pluck('class_group_id')->unique()->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
