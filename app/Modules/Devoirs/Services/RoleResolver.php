<?php

namespace App\Modules\Devoirs\Services;

use App\Models\User;
use App\Modules\Cours\Models\CourseElementProfessor;
use App\Modules\Inscription\Models\ClassGroup;
use App\Modules\Inscription\Models\PersonalInformation;
use App\Modules\Inscription\Models\StudentGroup;
use App\Modules\RH\Models\Professor;

/**
 * Reconnaissance automatique des rôles depuis les modules sources
 * (INT-01, ACT-01, ACT-02) : aucune saisie manuelle de rôle.
 *
 * Un même utilisateur peut cumuler plusieurs rôles (§4) ; le résolveur
 * retourne la liste complète, l'interface proposant un sélecteur de
 * rôle actif qui n'élargit jamais les droits (AUT-07).
 */
class RoleResolver
{
    public const ROLES = [
        'admin_service', 'responsable_division', 'enseignant',
        'surveillant', 'responsable_classe', 'apprenant',
    ];

    /**
     * Rôles actifs d'un utilisateur authentifié Sanctum (multi-tables :
     * User | Professor | PersonalInformation).
     *
     * @return array<int, string>
     */
    public function roles(object $user): array
    {
        $roles = [];

        if ($user instanceof User) {
            $slug = $user->roles->first()?->slug ?? null;

            if (in_array($slug, ['admin', 'responsable-division', 'chef-division', 'chef-cap'], true)) {
                $roles[] = 'admin_service';
            }
            if (in_array($slug, ['responsable-division', 'chef-division'], true)) {
                $roles[] = 'responsable_division';
            }
            // Un agent staff peut aussi être surveillant (point à confirmer 4).
            $roles[] = 'surveillant';

            return array_values(array_unique($roles));
        }

        if ($user instanceof Professor) {
            $roles[] = 'enseignant';
            // Les deux : enseignant ET surveillant, plafond hebdo
            // paramétrable (point à confirmer 4).
            $roles[] = 'surveillant';

            return $roles;
        }

        if ($user instanceof PersonalInformation) {
            if ($user->role_id == 9 || $this->aClassesResponsables($user)) {
                $roles[] = 'responsable_classe';   // ACT-01 : désigné dans Inscription
            }
            $roles[] = 'apprenant';

            return $roles;
        }

        return [];
    }

    /** Rôle principal affiché par défaut. */
    public function rolePrincipal(object $user): ?string
    {
        return $this->roles($user)[0] ?? null;
    }

    /**
     * Matières et classes d'un enseignant : uniquement celles qui lui
     * sont affectées dans le module Cours (§5.1, PRO-01).
     *
     * @return array{matieres: array<int, array{id: int, libelle: string}>, classes: array<int, array{id: int, nom: string}>}
     */
    public function affectationsEnseignant(Professor $professor, ?int $anneeAcademiqueId = null): array
    {
        $query = CourseElementProfessor::with(['courseElement', 'classGroup'])
            ->where('professor_id', $professor->id);

        if ($anneeAcademiqueId) {
            $query->where('academic_year_id', $anneeAcademiqueId);
        }

        $matieres = [];
        $classes  = [];

        foreach ($query->get() as $affectation) {
            $ec = $affectation->courseElement;
            if ($ec) {
                $matieres[$ec->id] = ['id' => $ec->id, 'libelle' => $ec->name ?? $ec->label ?? "EC #{$ec->id}"];
            }
            $cg = $affectation->classGroup;
            if ($cg) {
                $classes[$cg->id] = ['id' => $cg->id, 'nom' => $cg->group_name];
            }
        }

        return [
            'matieres' => array_values($matieres),
            'classes'  => array_values($classes),
        ];
    }

    /** L'enseignant a-t-il cette matière + classe affectées ? (contrôle serveur §5.1) */
    public function enseignantPeutProgrammer(Professor $professor, int $matiereId, int $classGroupId): bool
    {
        return CourseElementProfessor::where('professor_id', $professor->id)
            ->where('course_element_id', $matiereId)
            ->where('class_group_id', $classGroupId)
            ->exists();
    }

    /** Le Resp. Division gère-t-il cette division ? (périmètre serveur) */
    public function responsableDivisionCouvre(User $user, ?int $divisionId): bool
    {
        // Admin du service : périmètre total.
        $slug = $user->roles->first()?->slug ?? null;
        if ($slug === 'admin' || $slug === 'chef-cap') {
            return true;
        }

        // chef_division_type porté par le user (cf. AuthService).
        return $divisionId !== null
            && (int) ($user->chef_division_type ?? 0) === $divisionId;
    }

    private function aClassesResponsables(PersonalInformation $person): bool
    {
        $pendingIds = \App\Modules\Inscription\Models\PendingStudent::where('personal_information_id', $person->id)->pluck('id');
        if ($pendingIds->isEmpty()) {
            return false;
        }

        $studentIds = \Illuminate\Support\Facades\DB::table('student_pending_student')
            ->whereIn('pending_student_id', $pendingIds)->pluck('student_id')->unique();

        return $studentIds->isNotEmpty()
            && StudentGroup::whereIn('student_id', $studentIds)->exists();
    }
}
