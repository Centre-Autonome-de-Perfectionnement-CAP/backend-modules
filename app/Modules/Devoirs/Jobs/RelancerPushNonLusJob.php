<?php

namespace App\Modules\Devoirs\Jobs;

use App\Modules\Devoirs\Models\Notification as NotifLog;
use App\Modules\Devoirs\Services\NotificationDispatcher;
use App\Modules\Devoirs\Services\RegleParametreeService;
use App\Modules\RH\Models\Professor;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Push non lu après le délai paramétré → envoi WhatsApp (NOT-04).
 * À planifier toutes les heures via le scheduler.
 */
class RelancerPushNonLusJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function handle(RegleParametreeService $regles, NotificationDispatcher $dispatcher): void
    {
        $delaiH = $regles->entier('relance_push_heures', 12);
        $limite = now()->subHours($delaiH);

        // Pushs envoyés mais non lus (état 'envoye' sans 'lu') avant la limite
        $pushs = NotifLog::where('canal', 'push')
            ->where('etat', 'envoye')
            ->where('created_at', '<=', $limite)
            ->get();

        foreach ($pushs as $notif) {
            $destinataire = $this->resoudreDestinataire($notif);
            if (!$destinataire || empty($destinataire['phone'])) {
                continue;
            }

            $payload = $notif->payload ?? [];
            $corps   = $payload['corps'] ?? 'Notification CAP Devoirs (non lue).';

            try {
                $dispatcher->dispatch($notif->evenement, ['corps' => $corps], [$destinataire]);
                // Marquer comme relancé (NOT-04)
                $notif->update(['etat' => 'remis']);
            } catch (\Throwable) {
            }
        }
    }

    private function resoudreDestinataire(NotifLog $notif): ?array
    {
        if ($notif->destinataire_type === 'professor') {
            $p = Professor::find($notif->destinataire_id);
            return $p ? ['id' => $p->id, 'type' => 'professor', 'phone' => $p->phone] : null;
        }
        return null;
    }
}
