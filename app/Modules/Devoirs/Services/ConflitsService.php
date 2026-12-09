<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirSalle;
use App\Modules\Devoirs\Models\DevoirSurveillance;
use App\Modules\EmploiDuTemps\Models\ScheduledCourse;
use App\Modules\EmploiDuTemps\Models\TimeSlot;
use Carbon\Carbon;

/**
 * Détection des conflits de créneaux : classe, salle, enseignant,
 * surveillant. Croise les cours planifiés (CAP Emploi du Temps) et
 * les devoirs déjà validés/planifiés (§8, Tableau 7).
 *
 * Toutes les lectures se font hors écriture : le module lit les
 * modules sources sans y toucher (principe §3).
 */
class ConflitsService
{
    /**
     * La classe a-t-elle un cours ou un autre devoir sur ce créneau ?
     *
     * @return array{nature: string, heure: string}|null
     */
    public function classeOccupeePar(int $classGroupId, string $date, string $heureDebut, string $heureFin, ?int $exclureDevoirId = null): ?array
    {
        // 1) Cours planifiés ce jour-là pour cette classe (TimeSlot borne le créneau).
        $jour = strtolower(Carbon::parse($date)->locale('en')->dayName); // monday…sunday
        $cours = ScheduledCourse::query()
            ->join('programs', 'programs.id', '=', 'scheduled_courses.program_id')
            ->join('time_slots', 'time_slots.id', '=', 'scheduled_courses.time_slot_id')
            ->where('programs.class_group_id', $classGroupId)
            ->where('scheduled_courses.is_cancelled', false)
            ->where('scheduled_courses.is_recurring', true)
            ->where('scheduled_courses.start_date', '<=', $date)
            ->where(fn ($q) => $q->whereNull('scheduled_courses.recurrence_end_date')
                ->orWhere('scheduled_courses.recurrence_end_date', '>=', $date))
            ->where('time_slots.day_of_week', $jour)
            ->where('time_slots.start_time', '<', $heureFin)
            ->where('time_slots.end_time', '>', $heureDebut)
            ->first();

        if ($cours) {
            $ts = TimeSlot::find($cours->time_slot_id);
            return ['nature' => 'un cours', 'heure' => substr((string) $ts?->start_time, 0, 5) . ' h'];
        }

        // 2) Devoirs surveillés validés/planifiés/en cours pour cette classe.
        $devoir = Devoir::query()
            ->join('devoir_classes', 'devoir_classes.devoir_id', '=', 'devoirs.id')
            ->join('devoir_salles', 'devoir_salles.devoir_id', '=', 'devoirs.id')
            ->where('devoir_classes.class_group_id', $classGroupId)
            ->whereIn('devoirs.statut', ['valide', 'planifie', 'en_cours'])
            ->where('devoirs.type', 'surveille')
            ->when($exclureDevoirId, fn ($q) => $q->where('devoirs.id', '!=', $exclureDevoirId))
            ->whereDate('devoir_salles.date', $date)
            ->where('devoir_salles.heure_debut', '<', $heureFin)
            ->where('devoir_salles.heure_fin', '>', $heureDebut)
            ->first();

        if ($devoir) {
            return ['nature' => 'un devoir', 'heure' => substr((string) $devoir->heure_debut, 0, 5) . ' h'];
        }

        return null;
    }

    /**
     * Salle occupée (cours planifié ou réservation de devoir) ?
     *
     * @return array{nature: string, heure: string}|null
     */
    public function salleOccupeePar(int $roomId, string $date, string $heureDebut, string $heureFin, ?int $exclureDevoirId = null): ?array
    {
        $jour = strtolower(Carbon::parse($date)->locale('en')->dayName);

        $cours = ScheduledCourse::query()
            ->join('time_slots', 'time_slots.id', '=', 'scheduled_courses.time_slot_id')
            ->where('scheduled_courses.room_id', $roomId)
            ->where('scheduled_courses.is_cancelled', false)
            ->where('scheduled_courses.is_recurring', true)
            ->where('scheduled_courses.start_date', '<=', $date)
            ->where(fn ($q) => $q->whereNull('scheduled_courses.recurrence_end_date')
                ->orWhere('scheduled_courses.recurrence_end_date', '>=', $date))
            ->where('time_slots.day_of_week', $jour)
            ->where('time_slots.start_time', '<', $heureFin)
            ->where('time_slots.end_time', '>', $heureDebut)
            ->first();

        if ($cours) {
            $ts = TimeSlot::find($cours->time_slot_id);
            return ['nature' => 'un cours', 'heure' => substr((string) $ts?->start_time, 0, 5) . ' h'];
        }

        $res = DevoirSalle::query()
            ->join('devoirs', 'devoirs.id', '=', 'devoir_salles.devoir_id')
            ->where('devoir_salles.room_id', $roomId)
            ->whereDate('devoir_salles.date', $date)
            ->whereIn('devoir_salles.statut', ['souhaitee', 'reservee'])
            ->whereIn('devoirs.statut', ['valide', 'planifie', 'en_cours'])
            ->when($exclureDevoirId, fn ($q) => $q->where('devoir_salles.devoir_id', '!=', $exclureDevoirId))
            ->where('devoir_salles.heure_debut', '<', $heureFin)
            ->where('devoir_salles.heure_fin', '>', $heureDebut)
            ->first();

        return $res ? ['nature' => 'un devoir', 'heure' => substr((string) $res->heure_debut, 0, 5) . ' h'] : null;
    }

    /**
     * Enseignant occupé (cours ou surveillance simultanée) ? — Alerte forte.
     */
    public function enseignantOccupe(int $professorId, string $date, string $heureDebut, string $heureFin, ?int $exclureDevoirId = null): ?string
    {
        $jour = strtolower(Carbon::parse($date)->locale('en')->dayName);

        $cours = ScheduledCourse::query()
            ->join('programs', 'programs.id', '=', 'scheduled_courses.program_id')
            ->join('course_element_professor', 'course_element_professor.id', '=', 'programs.course_element_professor_id')
            ->join('time_slots', 'time_slots.id', '=', 'scheduled_courses.time_slot_id')
            ->where('course_element_professor.professor_id', $professorId)
            ->where('scheduled_courses.is_cancelled', false)
            ->where('scheduled_courses.is_recurring', true)
            ->where('scheduled_courses.start_date', '<=', $date)
            ->where(fn ($q) => $q->whereNull('scheduled_courses.recurrence_end_date')
                ->orWhere('scheduled_courses.recurrence_end_date', '>=', $date))
            ->where('time_slots.day_of_week', $jour)
            ->where('time_slots.start_time', '<', $heureFin)
            ->where('time_slots.end_time', '>', $heureDebut)
            ->first();

        if ($cours) {
            return 'cours planifié à l\'emploi du temps';
        }

        $surv = DevoirSurveillance::query()
            ->join('devoirs', 'devoirs.id', '=', 'devoir_surveillances.devoir_id')
            ->join('devoir_salles', 'devoir_salles.devoir_id', '=', 'devoirs.id')
            ->where('devoir_surveillances.agent_id', $professorId)
            ->where('devoir_surveillances.agent_type', 'professor')
            ->whereNotIn('devoir_surveillances.statut', ['empechement', 'remplacee', 'liberee'])
            ->whereIn('devoirs.statut', ['planifie', 'en_cours'])
            ->when($exclureDevoirId, fn ($q) => $q->where('devoirs.id', '!=', $exclureDevoirId))
            ->whereDate('devoir_salles.date', $date)
            ->where('devoir_salles.heure_debut', '<', $heureFin)
            ->where('devoir_salles.heure_fin', '>', $heureDebut)
            ->first();

        return $surv ? 'surveillance assignée' : null;
    }

    /**
     * Agent (surveillant) disponible à ce créneau ?
     * Vérifie : cours s'il est professeur, autre surveillance, plafond.
     */
    public function agentDisponible(int $agentId, string $agentType, string $date, string $heureDebut, string $heureFin, ?int $exclureDevoirId = null): bool
    {
        if ($agentType === 'professor') {
            if ($this->enseignantOccupe($agentId, $date, $heureDebut, $heureFin, $exclureDevoirId)) {
                return false;
            }
        }

        $conflit = DevoirSurveillance::query()
            ->join('devoirs', 'devoirs.id', '=', 'devoir_surveillances.devoir_id')
            ->join('devoir_salles', 'devoir_salles.devoir_id', '=', 'devoirs.id')
            ->where('devoir_surveillances.agent_id', $agentId)
            ->where('devoir_surveillances.agent_type', $agentType)
            ->whereNotIn('devoir_surveillances.statut', ['empechement', 'remplacee', 'liberee'])
            ->whereIn('devoirs.statut', ['valide', 'planifie', 'en_cours'])
            ->when($exclureDevoirId, fn ($q) => $q->where('devoirs.id', '!=', $exclureDevoirId))
            ->whereDate('devoir_salles.date', $date)
            ->where('devoir_salles.heure_debut', '<', $heureFin)
            ->where('devoir_salles.heure_fin', '>', $heureDebut)
            ->exists();

        return !$conflit;
    }
}
