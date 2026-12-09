<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\AuditLog;
use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirDerogation;
use App\Modules\Devoirs\Models\Interim;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Circuit de validation : file, décisions, lot, déplacement, report,
 * annulation, dérogations, intérims, rappels (§9, VAL-01 à VAL-07).
 */
class ValidationService
{
    public function __construct(
        private readonly DevoirService $devoirService,
        private readonly MoteurReglesService $moteur,
        private readonly RegleParametreeService $regles,
    ) {
    }

    // ── File "À valider" (VAL-01) ─────────────────────────────────────────

    /**
     * Devoirs soumis du périmètre du Resp. Division, avec résultat des
     * contrôles, triés par date (VAL-01).
     */
    public function fileAValider(object $responsable, int $divisionId): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        return Devoir::with(['classes', 'salles'])
            ->where('statut', 'soumis')
            ->where(fn (Builder $q) => $q->where('division_id', $divisionId)->orWhereNull('division_id'))
            ->orderBy('date')
            ->paginate(25);
    }

    // ── Décisions individuelles ───────────────────────────────────────────

    /** Accepter (VAL-02). */
    public function accepter(Devoir $devoir, object $responsable, string $role): Devoir
    {
        $this->verifierPérimètre($devoir, $responsable);

        return DB::transaction(function () use ($devoir, $responsable, $role) {
            $devoir = Devoir::whereKey($devoir->id)->lockForUpdate()->firstOrFail();
            $this->devoirService->changerStatut($devoir, 'valide', $responsable, $role);
            return $devoir->fresh();
        });
    }

    /** Refuser avec motif obligatoire (VAL-02). */
    public function refuser(Devoir $devoir, object $responsable, string $role, string $motif): Devoir
    {
        if (empty(trim($motif))) {
            throw ValidationException::withMessages(['motif' => ['Le motif de refus est obligatoire (VAL-02).']]);
        }

        $this->verifierPérimètre($devoir, $responsable);

        return DB::transaction(function () use ($devoir, $responsable, $role, $motif) {
            $devoir = Devoir::whereKey($devoir->id)->lockForUpdate()->firstOrFail();
            $this->devoirService->changerStatut($devoir, 'rejete', $responsable, $role, $motif);
            return $devoir->fresh();
        });
    }

    /** Contre-proposition de créneau (VAL-02). */
    public function contreProposer(Devoir $devoir, object $responsable, string $role, array $creneau): Devoir
    {
        $this->verifierPérimètre($devoir, $responsable);

        $devoir->update([
            'contre_proposition' => $creneau,
            'motif_refus'        => 'Créneau contre-proposé par le Responsable Division.',
        ]);
        $this->devoirService->changerStatut($devoir, 'rejete', $responsable, $role, 'Contre-proposition de créneau.');

        return $devoir->fresh();
    }

    // ── Validation en lot (VAL-03) ────────────────────────────────────────

    /**
     * Valide uniquement les devoirs sans blocage.
     * Retourne les IDs validés et ceux ignorés avec leur motif.
     */
    public function validerLot(array $devoirIds, object $responsable, string $role): array
    {
        $valides = [];
        $ignores = [];

        foreach ($devoirIds as $id) {
            $devoir = Devoir::with(['classes', 'salles', 'surveillances'])->find($id);

            if (!$devoir || $devoir->statut !== 'soumis') {
                $ignores[] = ['id' => $id, 'raison' => 'Non trouvé ou statut incorrect.'];
                continue;
            }

            try {
                $this->verifierPérimètre($devoir, $responsable);
            } catch (\Exception $e) {
                $ignores[] = ['id' => $id, 'raison' => 'Hors périmètre.'];
                continue;
            }

            $controles = $this->moteur->verifier($devoir);
            if (!$controles->estValide()) {
                $ignores[] = [
                    'id'      => $id,
                    'raison'  => 'Blocages non résolus.',
                    'details' => $controles->blocages(),
                ];
                continue;
            }

            DB::transaction(function () use ($devoir, $responsable, $role) {
                $devoir = Devoir::whereKey($devoir->id)->lockForUpdate()->firstOrFail();
                $this->devoirService->changerStatut($devoir, 'valide', $responsable, $role);
            });

            $valides[] = $id;
        }

        return ['valides' => $valides, 'ignores' => $ignores];
    }

    // ── Déplacement (DEV-02) ──────────────────────────────────────────────

    /**
     * Déplacement formel d'un devoir validé/planifié : relance les
     * contrôles, notifie tous les acteurs (DEV-02, VAL-05 bis).
     */
    public function deplacer(Devoir $devoir, object $responsable, string $role, array $nouveauCreneau, string $motif): Devoir
    {
        if (empty(trim($motif))) {
            throw ValidationException::withMessages(['motif' => ['Le motif est obligatoire pour un déplacement.']]);
        }

        $this->verifierPérimètre($devoir, $responsable);

        return DB::transaction(function () use ($devoir, $responsable, $role, $nouveauCreneau, $motif) {
            $devoir = Devoir::whereKey($devoir->id)->lockForUpdate()->firstOrFail();

            // Mise à jour des éléments essentiels
            $devoir->update(array_filter([
                'date'        => $nouveauCreneau['date'] ?? null,
                'heure_debut' => $nouveauCreneau['heure_debut'] ?? null,
            ]));

            // Rejouer contrôles (REG-05)
            $controles = $this->moteur->verifier($devoir->fresh(['classes', 'salles', 'surveillances']));
            if (!$controles->estValide() && !$controles->aDerogations()) {
                throw ValidationException::withMessages([
                    'creneau' => ['Le nouveau créneau est en conflit.'],
                    'controles' => [$controles->toArray()],
                ]);
            }

            // Revalider
            $this->devoirService->changerStatut($devoir, 'valide', $responsable, $role, "Déplacement : {$motif}");

            AuditLog::ecrire($responsable, $role, 'deplacement', 'devoir', $devoir->id, $motif);

            return $devoir->fresh();
        });
    }

    /** Reporter (statut reporte) avec motif et notification. */
    public function reporter(Devoir $devoir, object $responsable, string $role, string $motif): Devoir
    {
        if (empty(trim($motif))) {
            throw ValidationException::withMessages(['motif' => ['Le motif est obligatoire pour un report.']]);
        }
        $this->verifierPérimètre($devoir, $responsable);
        $this->devoirService->changerStatut($devoir, 'reporte', $responsable, $role, $motif);

        return $devoir->fresh();
    }

    /** Annuler avec motif. */
    public function annuler(Devoir $devoir, object $responsable, string $role, string $motif): Devoir
    {
        if (empty(trim($motif))) {
            throw ValidationException::withMessages(['motif' => ['Le motif est obligatoire pour une annulation.']]);
        }
        $this->verifierPérimètre($devoir, $responsable);
        $this->devoirService->changerStatut($devoir, 'annule', $responsable, $role, $motif);

        return $devoir->fresh();
    }

    // ── Dérogations (REG-03) ──────────────────────────────────────────────

    public function accorderDerogation(Devoir $devoir, object $responsable, string $role, string $regleCle, string $motif): DevoirDerogation
    {
        if (empty(trim($motif))) {
            throw ValidationException::withMessages(['motif' => ['Le motif est obligatoire pour une dérogation (REG-03).']]);
        }
        $this->verifierPérimètre($devoir, $responsable);

        $derogation = DevoirDerogation::create([
            'devoir_id'   => $devoir->id,
            'regle_cle'   => $regleCle,
            'motif'       => $motif,
            'accordee_par' => $responsable->id,
        ]);

        AuditLog::ecrire($responsable, $role, 'derogation', 'devoir_derogation', $derogation->id, "{$regleCle} : {$motif}");

        return $derogation;
    }

    // ── Intérims (ACT-03, VAL-06) ─────────────────────────────────────────

    public function creerInterim(array $donnees, object $admin): Interim
    {
        $interim = Interim::create([
            'division_id'   => $donnees['division_id'],
            'titulaire_id'  => $donnees['titulaire_id'],
            'interimaire_id' => $donnees['interimaire_id'],
            'date_debut'    => $donnees['date_debut'],
            'date_fin'      => $donnees['date_fin'],
            'motif'         => $donnees['motif'] ?? null,
            'cree_par'      => $admin->id,
        ]);

        AuditLog::ecrire($admin, 'admin_service', 'creer_interim', 'interim', $interim->id, $donnees['motif'] ?? null);

        return $interim;
    }

    /**
     * L'intérimaire actif pour une division (si la date est dans la période).
     */
    public function interimActif(int $divisionId): ?Interim
    {
        return Interim::where('division_id', $divisionId)
            ->whereDate('date_debut', '<=', now())
            ->whereDate('date_fin', '>=', now())
            ->latest('date_debut')
            ->first();
    }

    // ── Calendrier de la division (VAL-04) ───────────────────────────────

    public function calendrierDivision(int $divisionId, string $du, string $au): array
    {
        return Devoir::with(['classes', 'salles'])
            ->where(fn ($q) => $q->where('division_id', $divisionId)->orWhereNull('division_id'))
            ->whereIn('statut', ['valide', 'planifie', 'en_cours', 'termine', 'cloture'])
            ->whereDate('date', '>=', $du)
            ->whereDate('date', '<=', $au)
            ->orderBy('date')
            ->get()
            ->map(fn ($d) => [
                'id'          => $d->id,
                'intitule'    => $d->intitule,
                'statut'      => $d->statut,
                'date'        => $d->date?->format('Y-m-d'),
                'heure_debut' => $d->heure_debut?->format('H:i'),
                'duree'       => $d->duree_minutes,
                'classes'     => $d->classes->pluck('class_group_id'),
                'salles'      => $d->salles->pluck('room_id'),
            ])
            ->all();
    }

    // ── Internes ──────────────────────────────────────────────────────────

    private function verifierPérimètre(Devoir $devoir, object $responsable): void
    {
        // Admin du service : périmètre total
        if (method_exists($responsable, 'roles')) {
            $slug = $responsable->roles->first()?->slug ?? null;
            if (in_array($slug, ['admin', 'chef-cap'], true)) {
                return;
            }
        }

        $divisionResp = (int) ($responsable->chef_division_type ?? 0);

        if ($devoir->division_id !== null && (int) $devoir->division_id !== $divisionResp) {
            throw ValidationException::withMessages([
                'devoir' => ['Ce devoir ne fait pas partie de votre division (§5.1).'],
            ]);
        }
    }
}
