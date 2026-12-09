<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\AuditLog;
use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\DevoirEmargement;
use App\Modules\Devoirs\Models\DevoirStatutHistorique;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Émargement du jour J : ouverture horodatée (SUR-07), pointage
 * présents/absents/retards (SUR-08), clôture (SUR-10).
 * Alimente CAP Présence après chaque émargement (§3).
 */
class EmargementService
{
    // ── Ouverture (SUR-07) ────────────────────────────────────────────────

    /**
     * Le surveillant ouvre le devoir ; l'heure réelle de début est
     * enregistrée. Transition planifié → en_cours.
     */
    public function ouvrir(Devoir $devoir, object $surveillant, string $role): Devoir
    {
        abort_unless(
            in_array($devoir->statut, ['planifie', 'valide'], true),
            422,
            'Le devoir doit être planifié pour être ouvert.'
        );

        return DB::transaction(function () use ($devoir, $surveillant, $role) {
            $devoir = Devoir::whereKey($devoir->id)->lockForUpdate()->firstOrFail();

            $devoir->update(['statut' => 'en_cours']);

            DevoirStatutHistorique::create([
                'devoir_id'    => $devoir->id,
                'statut_avant' => 'planifie',
                'statut_apres' => 'en_cours',
                'auteur_id'    => $surveillant->id,
                'auteur_type'  => $this->typeAuteur($surveillant),
                'role_utilise' => $role,
                'motif'        => 'Ouverture réelle à ' . now()->format('H:i'),
            ]);

            AuditLog::ecrire($surveillant, $role, 'ouvrir_devoir', 'devoir', $devoir->id);

            return $devoir->fresh();
        });
    }

    // ── Émargement (SUR-08) ───────────────────────────────────────────────

    /**
     * Pointage en lot : tableau [{apprenant_id, statut, methode?}].
     * Idempotent : updateOrCreate par devoir + apprenant.
     * Synchronise vers CAP Présence après chaque appel.
     */
    public function emarger(Devoir $devoir, array $pointages, object $surveillant, string $role): array
    {
        $enregistres = [];

        DB::transaction(function () use ($devoir, $pointages, $surveillant, $role, &$enregistres) {
            foreach ($pointages as $p) {
                $statut = in_array($p['statut'], ['present', 'absent', 'retard'], true)
                    ? $p['statut'] : 'present';

                $em = DevoirEmargement::updateOrCreate(
                    ['devoir_id' => $devoir->id, 'apprenant_id' => $p['apprenant_id']],
                    [
                        'statut'        => $statut,
                        'pointe_le'     => now(),
                        'methode'       => $p['methode'] ?? 'manuel',
                        'surveillant_id' => $surveillant->id,
                    ]
                );
                $enregistres[] = $em->id;
            }
        });

        // Alimentation CAP Présence (§3) — tolerant si le module est absent
        $this->syncPresence($devoir, $pointages);

        return $enregistres;
    }

    // ── Clôture (SUR-10) ──────────────────────────────────────────────────

    /**
     * Clôture du devoir : heure réelle de fin, nombre de copies,
     * observations. Transition en_cours → terminé.
     */
    public function cloturer(Devoir $devoir, array $donnees, object $surveillant, string $role): Devoir
    {
        abort_unless($devoir->statut === 'en_cours', 422, 'Le devoir doit être en cours pour être clôturé.');

        return DB::transaction(function () use ($devoir, $donnees, $surveillant, $role) {
            $devoir = Devoir::whereKey($devoir->id)->lockForUpdate()->firstOrFail();
            $devoir->update(['statut' => 'termine']);

            DevoirStatutHistorique::create([
                'devoir_id'    => $devoir->id,
                'statut_avant' => 'en_cours',
                'statut_apres' => 'termine',
                'auteur_id'    => $surveillant->id,
                'auteur_type'  => $this->typeAuteur($surveillant),
                'role_utilise' => $role,
                'motif'        => 'Clôture réelle à ' . now()->format('H:i')
                    . ' — ' . ($donnees['copies_ramassees'] ?? 0) . ' copie(s).',
            ]);

            // Les données de clôture sont stockées dans le PV (créé par PVService)
            AuditLog::ecrire($surveillant, $role, 'cloturer_devoir', 'devoir', $devoir->id,
                'copies=' . ($donnees['copies_ramassees'] ?? 0));

            return $devoir->fresh();
        });
    }

    // ── Sync CAP Présence (§3) ────────────────────────────────────────────

    /**
     * Écrit dans la table attendances du module Attendance (écriture
     * contrôlée, tolérante aux erreurs INT-04).
     */
    private function syncPresence(Devoir $devoir, array $pointages): void
    {
        try {
            if (!class_exists(\App\Modules\Attendance\Models\Attendance::class)) {
                return;
            }

            foreach ($pointages as $p) {
                \App\Modules\Attendance\Models\Attendance::updateOrCreate(
                    [
                        'student_id' => $p['apprenant_id'],
                        'course_id'  => $devoir->matiere_id ?? 0,
                        'date'       => $devoir->date?->format('Y-m-d') ?? now()->toDateString(),
                    ],
                    [
                        'status'  => match ($p['statut'] ?? 'present') {
                            'present' => 'present',
                            'absent'  => 'absent',
                            'retard'  => 'retard',
                            default   => 'present',
                        },
                        'source'  => 'devoir',
                        'note'    => 'Devoir #' . $devoir->id,
                    ]
                );
            }
        } catch (\Throwable $e) {
            // INT-04 : l'indisponibilité de CAP Présence ne bloque pas
            \Illuminate\Support\Facades\Log::warning('EmargementService: sync Présence échoué', [
                'devoir_id' => $devoir->id,
                'erreur'    => $e->getMessage(),
            ]);
        }
    }

    private function typeAuteur(object $a): string
    {
        return match (true) {
            $a instanceof \App\Models\User                           => 'user',
            $a instanceof \App\Modules\RH\Models\Professor           => 'professor',
            default                                                   => 'personal_information',
        };
    }
}
