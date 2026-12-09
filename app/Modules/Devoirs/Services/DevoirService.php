<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\AuditLog;
use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirClasse;
use App\Modules\Devoirs\Models\DevoirStatutHistorique;
use App\Modules\Inscription\Models\ClassGroup;
use App\Modules\Inscription\Models\StudentGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Service central du devoir : création/modification, transitions de
 * statut avec historique (DEV-01), snapshot figé à la validation
 * (INT-03), verrouillage des éléments essentiels (DEV-02), et
 * arbitrage des actions simultanées par transaction (REG-06).
 */
class DevoirService
{
    public function __construct(
        private readonly RoleResolver $roles,
        private readonly MoteurReglesService $moteur,
    ) {
    }

    /**
     * Créer un brouillon. Les listes (matières, classes) ont déjà été
     * filtrées côté contrôleur selon le rôle (PRO-01) ; on revalide
     * serveur que l'enseignant n'atteint que ses affectations (§5.1).
     */
    public function creerBrouillon(object $auteur, string $role, array $donnees): Devoir
    {
        $this->verifierAffectations($auteur, $role, $donnees);

        return DB::transaction(function () use ($auteur, $role, $donnees) {
            $devoir = Devoir::create([
                'uuid'              => (string) \Illuminate\Support\Str::uuid(),
                'annee_academique_id' => $donnees['annee_academique_id'] ?? null,
                'semestre'          => $donnees['semestre'] ?? null,
                'matiere_id'        => $donnees['matiere_id'] ?? null,
                'enseignant_id'     => $donnees['enseignant_id'] ?? null,
                'division_id'       => $donnees['division_id'] ?? null,
                'intitule'          => $donnees['intitule'],
                'type'              => $donnees['type'] ?? 'surveille',
                'nature'            => $donnees['nature'] ?? 'devoir',
                'ponderation'       => $donnees['ponderation'] ?? null,
                'date'              => $donnees['date'] ?? null,
                'heure_debut'       => $donnees['heure_debut'] ?? null,
                'duree_minutes'     => $donnees['duree_minutes'] ?? null,
                'date_ouverture'    => $donnees['date_ouverture'] ?? null,
                'date_limite'       => $donnees['date_limite'] ?? null,
                'statut'            => 'brouillon',
                'created_by'        => $auteur->id,
                'created_by_type'   => $this->typeAuteur($auteur),
                'session_commune'   => (bool) ($donnees['session_commune'] ?? false),
            ]);

            if (!empty($donnees['classes'])) {
                $this->synchroniserClasses($devoir, $donnees['classes']);
            }

            AuditLog::ecrire($auteur, $role, 'creer', 'devoir', $devoir->id);

            return $devoir->fresh(['classes']);
        });
    }

    /** Modification avant validation, ou d'un devoir non verrouillé (DEV-02). */
    public function modifier(Devoir $devoir, object $auteur, string $role, array $donnees): Devoir
    {
        if ($devoir->estVerrouille()) {
            // DEV-02 : éléments essentiels modifiables uniquement par déplacement formel.
            $essentiels = array_intersect(
                array_keys($donnees),
                ['date', 'heure_debut', 'duree_minutes', 'date_ouverture', 'date_limite', 'classes']
            );
            if ($essentiels !== []) {
                throw ValidationException::withMessages([
                    'devoir' => ['Un devoir validé ne peut être modifié que par un déplacement formel (DEV-02).'],
                ]);
            }
        }

        return DB::transaction(function () use ($devoir, $auteur, $role, $donnees) {
            $devoir->update(collect($donnees)->except(['classes'])->all());

            if (array_key_exists('classes', $donnees)) {
                $this->synchroniserClasses($devoir, $donnees['classes']);
            }

            AuditLog::ecrire($auteur, $role, 'modifier', 'devoir', $devoir->id);

            return $devoir->fresh(['classes', 'salles']);
        });
    }

    /**
     * Soumission : rejeu complet des contrôles, dans une transaction
     * verrouillée pour départager les actions simultanées (REG-05, REG-06).
     * Retourne le résultat du moteur pour affichage des blocages.
     */
    public function soumettre(Devoir $devoir, object $auteur, string $role): ResultatControle
    {
        if ($devoir->statut !== 'brouillon') {
            throw ValidationException::withMessages([
                'statut' => ['Seul un brouillon peut être soumis.'],
            ]);
        }

        return DB::transaction(function () use ($devoir, $auteur, $role) {
            // Verrou pessimiste sur le devoir et ses classes : deux
            // soumissions concurrentes visant le même créneau ne
            // peuvent pas passer toutes les deux (REG-06).
            $devoir = Devoir::whereKey($devoir->id)->lockForUpdate()->firstOrFail();

            $resultat = $this->moteur->verifier($devoir->fresh(['classes', 'salles', 'surveillances']));

            if (!$resultat->estValide()) {
                return $resultat; // le contrôleur répond 422 avec blocages + créneaux
            }

            $this->changerStatut($devoir, 'soumis', $auteur, $role, null, $resultat);

            return $resultat;
        });
    }

    /**
     * Transition de statut avec historique (DEV-01). Vérifie le graphe
     * des transitions autorisées (Tableau 5).
     */
    public function changerStatut(
        Devoir $devoir,
        string $nouveauStatut,
        object $auteur,
        string $role,
        ?string $motif = null,
        ?ResultatControle $controles = null,
    ): Devoir {
        if (!in_array($nouveauStatut, Devoir::STATUTS, true)) {
            throw ValidationException::withMessages(['statut' => ["Statut inconnu : {$nouveauStatut}"]]);
        }

        if (!$devoir->transitionPossible($nouveauStatut)) {
            throw ValidationException::withMessages([
                'statut' => ["Transition {$devoir->statut} → {$nouveauStatut} non autorisée."],
            ]);
        }

        $avant = $devoir->statut;
        $devoir->update(['statut' => $nouveauStatut]);

        DevoirStatutHistorique::create([
            'devoir_id'    => $devoir->id,
            'statut_avant' => $avant,
            'statut_apres' => $nouveauStatut,
            'auteur_id'    => $auteur->id,
            'auteur_type'  => $this->typeAuteur($auteur),
            'role_utilise' => $role,
            'motif'        => $motif,
        ]);

        // À la validation : figer le snapshot (INT-03).
        if ($nouveauStatut === 'valide') {
            $this->figerSnapshot($devoir);
        }

        AuditLog::ecrire($auteur, $role, "statut:{$nouveauStatut}", 'devoir', $devoir->id, $motif);

        return $devoir->fresh();
    }

    /**
     * Liste filtrée par rôle et périmètre (§5.1) — les contrôles de
     * périmètre sont faits côté serveur, jamais dans l'interface.
     */
    public function listePourRole(object $user, string $role): Builder
    {
        $query = Devoir::query()->with(['classes']);

        switch ($role) {
            case 'enseignant':
                $query->where('enseignant_id', $user->id);
                break;

            case 'responsable_division':
                $query->where('division_id', $user->chef_division_type ?? 0)
                    ->orWhereNull('division_id');
                break;

            case 'responsable_classe':
            case 'apprenant':
                $classes = $this->classesDeUtilisateur($user);
                $query->whereHas('classes', fn ($q) => $q->whereIn('class_group_id', $classes))
                    ->whereIn('statut', ['planifie', 'en_cours', 'termine', 'cloture']);
                break;

            case 'surveillant':
                $query->whereHas(
                    'surveillances',
                    fn ($q) => $q->where('agent_id', $user->id)
                        ->where('agent_type', $this->typeAuteur($user))
                );
                break;

            case 'admin_service':
            default:
                // tout
        }

        return $query->orderByDesc('date');
    }

    // ── Internes ──────────────────────────────────────────────────────────

    /** Un enseignant ne propose que pour ses matières/classes (§5.1, PRO-01). */
    private function verifierAffectations(object $auteur, string $role, array $donnees): void
    {
        if ($role !== 'enseignant' || !($auteur instanceof \App\Modules\RH\Models\Professor)) {
            return; // Resp. Division (session commune PRO-04) et admin : non concernés
        }

        $matiere = $donnees['matiere_id'] ?? null;
        $classes = $donnees['classes'] ?? [];

        foreach ($classes as $classGroupId) {
            if ($matiere && !$this->roles->enseignantPeutProgrammer($auteur, (int) $matiere, (int) $classGroupId)) {
                throw ValidationException::withMessages([
                    'classes' => ["Vous n'êtes pas affecté à cette matière pour la classe " .
                        (ClassGroup::find($classGroupId)?->group_name ?? "#{$classGroupId}") . '.'],
                ]);
            }
        }
    }

    private function synchroniserClasses(Devoir $devoir, array $classGroupIds): void
    {
        $devoir->classes()->delete();

        foreach (array_unique($classGroupIds) as $cg) {
            $devoir->classes()->create([
                'class_group_id' => (int) $cg,
                'effectif'       => StudentGroup::where('class_group_id', $cg)->count(),
            ]);
        }
    }

    /** Snapshot figé à la validation (INT-03). */
    private function figerSnapshot(Devoir $devoir): void
    {
        $matiere = $devoir->matiere_id
            ? \App\Modules\Cours\Models\CourseElement::find($devoir->matiere_id)
            : null;
        $enseignant = $devoir->enseignant_id
            ? \App\Modules\RH\Models\Professor::find($devoir->enseignant_id)
            : null;
        $salle = $devoir->salles->first()
            ? \App\Modules\EmploiDuTemps\Models\Room::find($devoir->salles->first()->room_id)
            : null;

        $devoir->update([
            'matiere_libelle' => $matiere?->name ?? $matiere?->label,
            'enseignant_nom'  => $enseignant ? trim("{$enseignant->first_name} {$enseignant->last_name}") : null,
            'salle_libelle'   => $salle?->name,
            'snapshot_at'     => now()->toDateString(),
        ]);
    }

    /** Classes de l'utilisateur (resp. classe ou apprenant). */
    private function classesDeUtilisateur(object $user): array
    {
        // Même cheminement que AuthService::getResponsableClasses, en plat.
        $pendingIds = \App\Modules\Inscription\Models\PendingStudent::where('personal_information_id', $user->id)->pluck('id');
        if ($pendingIds->isEmpty()) {
            return [];
        }

        $studentIds = DB::table('student_pending_student')->whereIn('pending_student_id', $pendingIds)->pluck('student_id')->unique();

        return StudentGroup::whereIn('student_id', $studentIds)->pluck('class_group_id')->unique()->values()->all();
    }

    private function typeAuteur(object $auteur): string
    {
        return match (true) {
            $auteur instanceof \App\Models\User => 'user',
            $auteur instanceof \App\Modules\RH\Models\Professor => 'professor',
            default => 'personal_information',
        };
    }
}
