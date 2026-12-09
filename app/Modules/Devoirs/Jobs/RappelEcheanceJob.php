<?php

namespace App\Modules\Devoirs\Jobs;

use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Services\DepotService;
use App\Modules\Devoirs\Services\NotificationDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Rappel d'échéance pour les devoirs non surveillés (NSV-05).
 * Envoyé J-3 et J-1 aux apprenants + responsable de classe.
 * À l'échéance, génère le rapport de dépôt (NSV-04).
 */
class RappelEcheanceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        private readonly int $devoirId,
        private readonly string $type, // 'rappel' | 'rapport'
    ) {
    }

    public function handle(NotificationDispatcher $dispatcher, DepotService $depotService): void
    {
        $devoir = Devoir::with(['classes', 'depots'])->find($this->devoirId);
        if (!$devoir || $devoir->type !== 'non_surveille') {
            return;
        }

        if ($this->type === 'rappel') {
            $this->envoyerRappel($devoir, $dispatcher);
        } else {
            $this->genererRapport($devoir, $depotService, $dispatcher);
        }
    }

    private function envoyerRappel(Devoir $devoir, NotificationDispatcher $dispatcher): void
    {
        $contexte = [
            'matiere'     => $devoir->matiere_libelle ?? $devoir->intitule,
            'date_limite' => $devoir->date_limite?->format('d/m/Y H:i') ?? '',
        ];

        // Apprenants des classes (NSV-05)
        $destinataires = [];
        foreach ($devoir->classes as $dc) {
            $etudiants = \App\Modules\Inscription\Models\StudentGroup::with('student')
                ->where('class_group_id', $dc->class_group_id)->get();

            foreach ($etudiants as $sg) {
                if ($sg->student) {
                    $destinataires[] = ['id' => $sg->student_id, 'type' => 'student', 'phone' => null, 'email' => null];
                }
            }
        }

        if (!empty($destinataires)) {
            $dispatcher->dispatch('echeance_non_surveille', $contexte, $destinataires);
        }
    }

    private function genererRapport(Devoir $devoir, DepotService $depotService, NotificationDispatcher $dispatcher): void
    {
        $rapport = $depotService->rapport($devoir);

        // Notifier l'enseignant du rapport (NOT, Tableau 9)
        if ($devoir->enseignant_id) {
            $dispatcher->dispatch('pv_disponible', [
                'matiere' => $devoir->matiere_libelle ?? $devoir->intitule,
                'date'    => $devoir->date_limite?->format('d/m/Y') ?? '',
                'classe'  => '',
            ], [['id' => $devoir->enseignant_id, 'type' => 'professor', 'phone' => null, 'email' => null]]);
        }
    }
}
