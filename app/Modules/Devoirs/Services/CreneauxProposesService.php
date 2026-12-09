<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Models\Fermeture;
use App\Modules\EmploiDuTemps\Models\Room;
use Carbon\Carbon;

/**
 * Proposition automatique des trois prochains créneaux compatibles
 * (classe, salle, enseignant) — REG-04.
 *
 * Heuristic : à partir de la date visée, balaye les jours ouvrés à
 * venir (max 30 jours), teste des heures standard (08:00, 10:00,
 * 14:00, 16:00), et retient les 3 premiers créneaux où classe,
 * salle et enseignant sont tous libres.
 */
class CreneauxProposesService
{
    private const HEURES = ['08:00', '10:00', '14:00', '16:00'];

    public function __construct(
        private readonly ConflitsService $conflits,
        private readonly QuotasService $quotas,
    ) {
    }

    /**
     * @return array<int, array{date: string, heure_debut: string, duree: int, salle_id: ?int, salle: ?string}>
     */
    public function proposer(Devoir $devoir, int $nb = 3): array
    {
        $duree     = $devoir->duree_minutes ?? 120;
        $debut     = $devoir->date ? Carbon::parse($devoir->date) : now();
        $heureFin  = fn (string $h) => Carbon::parse($h)->addMinutes($duree)->format('H:i');

        $classGroupIds = $devoir->classes->pluck('class_group_id')->all();
        $sallePreferee = $devoir->salles->first()?->room_id;
        $salles        = $sallePreferee ? [$sallePreferee] : $this->sallesTriees($devoir->effectifTotal());

        $retenus = [];
        $jour     = $debut->copy()->startOfDay();

        for ($d = 1; $d <= 30 && count($retenus) < $nb; $d++) {
            $jour = $jour->copy()->addDay();
            $iso  = $jour->toDateString();

            // Dimanche et fermetures exclus (Tableau 7).
            if ($jour->isSunday() || Fermeture::whereDate('date', $iso)->exists()) {
                continue;
            }
            // Quota journalier de chaque classe déjà atteint : on passe.
            if ($this->quotaJourAtteint($classGroupIds, $iso)) {
                continue;
            }

            foreach (self::HEURES as $h) {
                $fin = $heureFin($h);
                if ($fin > '19:00') {
                    continue;
                }

                // Classes libres ?
                $classeLibre = collect($classGroupIds)->every(
                    fn ($cg) => $this->conflits->classeOccupeePar($cg, $iso, $h, $fin, $devoir->id) === null
                );
                if (!$classeLibre) {
                    continue;
                }

                // Enseignant libre ? (alerte, mais on privilégie les créneaux libres)
                if ($devoir->enseignant_id
                    && $this->conflits->enseignantOccupe($devoir->enseignant_id, $iso, $h, $fin, $devoir->id)) {
                    continue;
                }

                // Une salle libre de capacité suffisante ?
                $salleId = null;
                $salleNom = null;
                foreach ($salles as $roomId) {
                    if ($this->conflits->salleOccupeePar($roomId, $iso, $h, $fin, $devoir->id) === null) {
                        $salleId = $roomId;
                        $salleNom = Room::find($roomId)?->name;
                        break;
                    }
                }

                if ($salleId !== null || $devoir->type === 'non_surveille' || empty($salles)) {
                    $retenus[] = [
                        'date'        => $iso,
                        'heure_debut' => $h,
                        'duree'       => $duree,
                        'salle_id'    => $salleId,
                        'salle'       => $salleNom,
                    ];
                    if (count($retenus) >= $nb) {
                        break;
                    }
                }
            }
        }

        return $retenus;
    }

    /** @return array<int, int> ids des salles par capacité décroissante (grandes d'abord pour les effectifs). */
    private function sallesTriees(int $effectif): array
    {
        try {
            return Room::where('is_available', true)
                ->where('capacity', '>=', max(1, $effectif))
                ->orderByDesc('capacity')
                ->pluck('id')
                ->all();
        } catch (\Throwable) {
            // Table rooms absente (module Emploi du Temps indisponible,
            // INT-04) : pas de proposition de salle, le créneau reste proposé.
            return [];
        }
    }

    private function quotaJourAtteint(array $classGroupIds, string $jour): bool
    {
        $quota = (int) app(RegleParametreeService::class)->entier('quota_journalier_classe');

        foreach ($classGroupIds as $cg) {
            if ($this->quotas->surveillesJour($cg, $jour) >= $quota) {
                return true;
            }
        }

        return false;
    }
}
