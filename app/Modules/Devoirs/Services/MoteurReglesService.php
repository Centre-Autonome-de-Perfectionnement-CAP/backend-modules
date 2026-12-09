<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirClasse;
use App\Modules\Devoirs\Models\DevoirSalle;
use App\Modules\Devoirs\Models\DevoirSurveillance;
use App\Modules\Devoirs\Models\Fermeture;
use App\Modules\Devoirs\Models\PeriodeEvaluation;
use App\Modules\EmploiDuTemps\Models\ScheduledCourse;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Moteur de règles et de conflits (§8 du cahier des charges).
 *
 * Les contrôles sont rejoués à la soumission, à chaque modification
 * et à chaque déplacement (REG-05), y compris avant publication.
 * Chaque valeur de seuil vient de RegleParametreeService (REG-01).
 */
class MoteurReglesService
{
    public function __construct(
        private readonly RegleParametreeService $regles,
        private readonly ConflitsService $conflits,
        private readonly QuotasService $quotas,
        private readonly CreneauxProposesService $creneaux,
    ) {
    }

    /**
     * Vérifie un devoir contre tous les contrôles du Tableau 7.
     * Le devoir n'est pas modifié : contrôle en lecture, transaction
     * gérée par l'appelant pour la concurrence (REG-06).
     */
    public function verifier(Devoir $devoir): ResultatControle
    {
        $resultat = new ResultatControle($this->regles);

        if ($devoir->estSurveille()) {
            $this->verifierSurveille($devoir, $resultat);
        } else {
            $this->verifierNonSurveille($devoir, $resultat);
        }

        // Contrôles communs aux deux types (§6, Tableau 4).
        $this->verifierDelaiMinimal($devoir, $resultat);
        $this->verifierPeriodeEvaluation($devoir, $resultat);
        $this->verifierJoursFeries($devoir, $resultat);
        $this->verifierQuotas($devoir, $resultat);

        // REG-04 : proposer 3 créneaux compatibles dès qu'il y a un blocage.
        if (!$resultat->estValide()) {
            $resultat->creneaux(
                $this->creneaux->proposer($devoir)
            );
        }

        return $resultat;
    }

    // ── Devoir surveillé ──────────────────────────────────────────────────

    private function verifierSurveille(Devoir $devoir, ResultatControle $r): void
    {
        $date  = $devoir->date?->format('Y-m-d');
        $debut = $devoir->heure_debut?->format('H:i');
        $fin   = $debut ? Carbon::parse($debut)->addMinutes($devoir->duree_minutes ?? 60)->format('H:i') : null;

        if (!$date || !$debut || !$devoir->duree_minutes) {
            $r->blocage('champs_calendrier_manquants', 'La date, l\'heure de début et la durée sont obligatoires pour un devoir surveillé.');
            return;
        }

        // Durée autorisée
        $duree = $devoir->duree_minutes;
        if ($duree < $this->regles->entier('duree_min_minutes')) {
            $r->blocage('duree_trop_courte', "La durée minimale est de {$this->regles->entier('duree_min_minutes')} minutes.");
        }
        if ($duree > $this->regles->entier('duree_max_minutes')) {
            $r->blocage('duree_trop_longue', "La durée maximale est de {$this->regles->entier('duree_max_minutes')} minutes.");
        }

        // Disponibilité de la classe : cours planifiés + autres devoirs (Blocage)
        foreach ($devoir->classes as $dc) {
            $occupant = $this->conflits->classeOccupeePar($dc->class_group_id, $date, $debut, $fin, $devoir->id);
            if ($occupant) {
                $r->blocage('classe_occupee', sprintf(
                    'La classe %s a déjà %s le %s à %s.',
                    $this->nomClasse($dc->class_group_id),
                    $occupant['nature'],
                    Carbon::parse($date)->format('j F'),
                    $occupant['heure']
                ));
            }
        }

        // Disponibilité de la salle + capacité (Blocage)
        foreach ($devoir->salles as $salleRes) {
            $occupant = $this->conflits->salleOccupeePar($salleRes->room_id, $date, $debut, $fin, $devoir->id);
            if ($occupant) {
                $r->blocage('salle_occupee', sprintf(
                    'La salle est déjà réservée par %s le %s à %s.',
                    $occupant['nature'],
                    Carbon::parse($date)->format('j F'),
                    $occupant['heure']
                ));
            }

            $capacite = $this->capaciteSalle($salleRes->room_id);
            $effectif = $devoir->effectifTotal();
            if ($capacite !== null && $effectif > $capacite) {
                $r->blocage(
                    'capacite_insuffisante',
                    "L'effectif total ({$effectif}) dépasse la capacité de la salle ({$capacite})."
                );
            }
        }

        // Disponibilité de l'enseignant : cours ou surveillance (Alerte forte)
        if ($devoir->enseignant_id) {
            $occupe = $this->conflits->enseignantOccupe($devoir->enseignant_id, $date, $debut, $fin, $devoir->id);
            if ($occupe) {
                $r->alerte('enseignant_occupe', "L'enseignant a un cours ou une surveillance à ce créneau ({$occupe}).");
            }
        }

        // Surveillants : disponibilité + plafond (blocage à l'affectation — §10.1)
        foreach ($devoir->surveillances()->whereNotIn('statut', ['empechement', 'remplacee', 'liberee'])->get() as $surv) {
            if (!$this->conflits->agentDisponible($surv->agent_id, $surv->agent_type, $date, $debut, $fin, $devoir->id)) {
                $r->blocage('surveillant_indisponible', 'Un surveillant affecté n\'est pas disponible à ce créneau.');
            }
            if ($this->quotas->plafondSurveillantDepasse($surv->agent_id, $surv->agent_type, $date)) {
                $r->blocage('plafond_surveillant', "Le plafond hebdomadaire de surveillances ({$this->regles->entier('plafond_surveillant_semaine')}) serait dépassé pour un surveillant.");
            }
        }

        // Nombre requis de surveillants (SUR-01) — alerte si insuffisant à la publication
        $requis = (int) ceil($devoir->effectifTotal() / max(1, $this->regles->entier('ratio_surveillants')));
        $actifs = $devoir->surveillances()->whereNotIn('statut', ['empechement', 'remplacee', 'liberee'])->count();
        if ($actifs < $requis) {
            $r->alerte('surveillants_insuffisants', "Nombre requis : {$requis} (1 pour {$this->regles->entier('ratio_surveillants')} apprenants) ; affectés : {$actifs}.");
        }
    }

    // ── Devoir non surveillé ──────────────────────────────────────────────

    private function verifierNonSurveille(Devoir $devoir, ResultatControle $r): void
    {
        if (!$devoir->date_ouverture || !$devoir->date_limite) {
            $r->blocage('dates_non_surveille', 'La date d\'ouverture et la date limite de dépôt sont obligatoires pour un devoir non surveillé.');
            return;
        }
        if ($devoir->date_limite->lt($devoir->date_ouverture)) {
            $r->blocage('date_limite_avant_ouverture', 'La date limite de dépôt doit être postérieure à la date d\'ouverture.');
        }

        // Charge de travail : plafond de travaux dus la même semaine (Alerte, NSV-07)
        $semaine = Carbon::parse($devoir->date_limite)->startOfWeek();
        foreach ($devoir->classes as $dc) {
            $cumul = $this->quotas->nonSurveillesSemaine($dc->class_group_id, $semaine, $devoir->id);
            if ($cumul >= $this->regles->entier('plafond_non_surveille_semaine')) {
                $r->alerte('charge_travail', sprintf(
                    'La classe %s aurait %d travaux non surveillés à rendre cette semaine (plafond %d).',
                    $this->nomClasse($dc->class_group_id),
                    $cumul + 1,
                    $this->regles->entier('plafond_non_surveille_semaine')
                ));
            }
        }
    }

    // ── Contrôles communs ─────────────────────────────────────────────────

    private function verifierDelaiMinimal(Devoir $devoir, ResultatControle $r): void
    {
        $delai = $this->regles->entier('delai_min_jours');
        $ref = $devoir->estSurveille() ? $devoir->date : Carbon::parse($devoir->date_ouverture?->format('Y-m-d'));
        if (!$ref) {
            return;
        }

        $jours = now()->startOfDay()->diffInDays(Carbon::parse($ref->format('Y-m-d'))->startOfDay(), false);
        if ($jours < $delai) {
            $r->blocage(
                'delai_minimal',
                "Un dévoir doit être programmé au moins {$delai} jours à l'avance (il reste {$jours} jour(s)).",
                true // dérogation possible (REG-03)
            );
        }
    }

    private function verifierPeriodeEvaluation(Devoir $devoir, ResultatControle $r): void
    {
        $ref = $devoir->estSurveille() ? $devoir->date : Carbon::parse($devoir->date_ouverture?->format('Y-m-d'));
        if (!$ref) {
            return;
        }

        $fenetreOuverte = PeriodeEvaluation::where('active', true)
            ->whereDate('date_debut', '<=', $ref->format('Y-m-d'))
            ->whereDate('date_fin', '>=', $ref->format('Y-m-d'))
            ->where(fn ($q) => $q->whereNull('division_id')->orWhere('division_id', $devoir->division_id))
            ->exists();

        // Si des fenêtres existent au moins une, la date doit tomber dedans.
        $fenetresActives = PeriodeEvaluation::where('active', true)->exists();
        if ($fenetresActives && !$fenetreOuverte) {
            $r->blocage('hors_periode_evaluation', 'La date ne tombe dans aucune fenêtre d\'évaluation ouverte.');
        }
    }

    private function verifierJoursFeries(Devoir $devoir, ResultatControle $r): void
    {
        $ref = $devoir->estSurveille() ? $devoir->date?->format('Y-m-d') : $devoir->date_ouverture?->format('Y-m-d');
        if ($ref && Fermeture::whereDate('date', $ref)->exists()) {
            $ferie = Fermeture::whereDate('date', $ref)->first();
            $r->blocage('jour_ferie', "Aucun devoir un jour non ouvré ({$ferie->libelle}).");
        }
    }

    private function verifierQuotas(Devoir $devoir, ResultatControle $r): void
    {
        if (!$devoir->estSurveille() || !$devoir->date) {
            return;
        }

        $jour   = $devoir->date->format('Y-m-d');
        $semaine = $devoir->date->copy()->startOfWeek();

        foreach ($devoir->classes as $dc) {
            $duJour = $this->quotas->surveillesJour($dc->class_group_id, $jour, $devoir->id);
            if ($duJour >= $this->regles->entier('quota_journalier_classe')) {
                $r->blocage(
                    'quota_journalier',
                    sprintf(
                        'La classe %s a déjà %d devoir(s) surveillé(s) ce jour (quota %d).',
                        $this->nomClasse($dc->class_group_id),
                        $duJour,
                        $this->regles->entier('quota_journalier_classe')
                    ),
                    true // dérogation
                );
            }

            $deSema = $this->quotas->surveillesSemaine($dc->class_group_id, $semaine, $devoir->id);
            if ($deSema >= $this->regles->entier('quota_hebdo_classe')) {
                $r->blocage(
                    'quota_hebdo',
                    sprintf(
                        'La classe %s aurait %d devoir(s) surveillé(s) cette semaine (quota %d).',
                        $this->nomClasse($dc->class_group_id),
                        $deSema + 1,
                        $this->regles->entier('quota_hebdo_classe')
                    ),
                    true // dérogation
                );
            }
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function nomClasse(int $classGroupId): string
    {
        return \App\Modules\Inscription\Models\ClassGroup::find($classGroupId)?->group_name ?? "classe #{$classGroupId}";
    }

    private function capaciteSalle(int $roomId): ?int
    {
        $room = \App\Modules\EmploiDuTemps\Models\Room::find($roomId);
        return $room?->capacity;
    }
}
