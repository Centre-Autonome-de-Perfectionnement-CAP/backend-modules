<?php

namespace App\Modules\Devoirs\Jobs;

use App\Modules\Devoirs\Models\Devoir;
use App\Modules\Devoirs\Services\NotificationDispatcher;
use App\Modules\RH\Models\Professor;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Rappels J-3, J-1 et Jour J pour les surveillants et enseignants (SUR-05).
 * Dispatché par le scheduler Laravel (command RappelSurveillanceCommand).
 */
class RappelSurveillanceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        private readonly int $devoirId,
        private readonly string $quand,  // 'j3' | 'j1' | 'j0'
    ) {
    }

    public function handle(NotificationDispatcher $dispatcher): void
    {
        $devoir = Devoir::with(['surveillances', 'classes'])->find($this->devoirId);
        if (!$devoir) {
            return;
        }

        $libelle = match ($this->quand) {
            'j3'    => 'dans 3 jours',
            'j1'    => 'demain',
            default => "aujourd'hui",
        };

        $contexte = [
            'matiere'  => $devoir->matiere_libelle ?? $devoir->intitule,
            'date'     => $devoir->date?->format('d/m/Y') ?? '',
            'heure'    => $devoir->heure_debut?->format('H:i') ?? '',
            'salle'    => $devoir->salle_libelle ?? '',
            'quand'    => $libelle,
            'classe'   => $devoir->classes->pluck('class_group_id')->implode(', '),
        ];

        $destinataires = [];

        // Surveillants (SUR-05)
        foreach ($devoir->surveillances->whereNotIn('statut', ['empechement', 'remplacee', 'liberee']) as $s) {
            $prof = Professor::find($s->agent_id);
            if ($prof) {
                $destinataires[] = [
                    'id'    => $prof->id,
                    'type'  => 'professor',
                    'phone' => $prof->phone ?? null,
                    'email' => $prof->email ?? null,
                ];
            }
        }

        if (!empty($destinataires)) {
            $dispatcher->dispatch('rappel_surveillance', $contexte, $destinataires);
        }
    }
}
