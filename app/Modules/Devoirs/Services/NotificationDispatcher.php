<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\ModeleMessage;
use App\Modules\Devoirs\Models\Notification as NotifLog;
use App\Modules\Devoirs\Models\PreferenceNotification;
use App\Modules\Core\Services\Notifier;
use App\Modules\WhatsApp\Services\WhatsAppFlow;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;

/**
 * Dispatcher de notifications multicanales (§13, NOT-01 à NOT-06).
 *
 * Flux :
 *   1. Lire le modèle de message (NOT-01)
 *   2. Résoudre les canaux selon les préférences (NOT-02),
 *      sauf messages critiques (NOT-06) → tous les canaux
 *   3. Envoyer et journaliser (NOT-03)
 *   4. Push non lu → repli WhatsApp planifié par RelancerPushNonLus (NOT-04)
 *   5. < 24 h → priorité maximale (NOT-06)
 */
class NotificationDispatcher
{
    public function __construct(
        private readonly RegleParametreeService $regles,
        private readonly Notifier $notifier,
    ) {
    }

    /**
     * Dispatcher un événement vers une liste de destinataires.
     *
     * @param  string  $evenement   ex. 'devoir_valide', 'surveillance_assignee'…
     * @param  array   $contexte    variables du template {{classe}}, {{date}}…
     * @param  array<int, array{id: int, type: string, phone?: string, email?: string}> $destinataires
     * @param  bool    $urgence     modification < 24 h → NOT-06
     */
    public function dispatch(string $evenement, array $contexte, array $destinataires, bool $urgence = false): void
    {
        $modele = ModeleMessage::where('evenement', $evenement)->first();

        if (!$modele) {
            Log::warning("NotificationDispatcher: modèle introuvable pour {$evenement}");
            return;
        }

        $corps  = $this->interpoler($modele->corps, $contexte);
        $objet  = $modele->objet ? $this->interpoler($modele->objet, $contexte) : null;
        $critique = $modele->critique || $urgence;

        foreach ($destinataires as $dest) {
            $canaux = $critique
                ? $this->tousCanaux($dest)
                : $this->canauxPreference($dest, $evenement);

            foreach ($canaux as $canal) {
                $this->envoyer($canal, $dest, $corps, $objet, $evenement, $urgence);
            }
        }
    }

    // ── Envoi par canal ───────────────────────────────────────────────────

    private function envoyer(string $canal, array $dest, string $corps, ?string $objet, string $evenement, bool $urgence): void
    {
        $etat = 'echoue';
        $messageId = null;

        try {
            match ($canal) {
                'whatsapp' => $this->envoyerWA($dest, $corps, $evenement),
                'email'    => $this->envoyerEmail($dest, $objet ?? $evenement, $corps),
                'push'     => $this->envoyerPush($dest, $corps, $objet),
                default    => null,
            };
            $etat = 'envoye';
        } catch (\Throwable $e) {
            Log::warning("Notification {$canal} échouée pour dest #{$dest['id']}: " . $e->getMessage());
        }

        // Journal (NOT-03)
        NotifLog::create([
            'evenement'        => $evenement,
            'destinataire_id'  => $dest['id'],
            'destinataire_type' => $dest['type'],
            'canal'            => $canal,
            'adresse'          => $dest['phone'] ?? $dest['email'] ?? null,
            'payload'          => ['corps' => $corps, 'objet' => $objet, 'urgence' => $urgence],
            'etat'             => $etat,
            'tentatives'       => 1,
            'devoir_id'        => null,
        ]);
    }

    private function envoyerWA(array $dest, string $corps, string $evenement): void
    {
        if (empty($dest['phone'])) {
            return;
        }
        // File WhatsApp commune : messages étalés (P2), jamais en rafale,
        // même pour une classe entière.
        $this->notifier->whatsapp(
            $dest['phone'], $corps, "devoirs:{$evenement}:{$dest['type']}:{$dest['id']}", 'Devoirs',
            priority: WhatsAppFlow::P2,
        );
    }

    private function envoyerEmail(array $dest, string $sujet, string $corps): void
    {
        if (empty($dest['email'])) {
            return;
        }
        Mail::raw($corps, function ($m) use ($dest, $sujet) {
            $m->to($dest['email'])->subject($sujet);
        });
    }

    private function envoyerPush(array $dest, string $corps, ?string $titre): void
    {
        // Web Push via PushService (tâche 15) ; ici stub journalisé
        // La livraison réelle est faite par le job EnvoyerNotifications
        Log::debug("Push prévu pour {$dest['id']} : {$corps}");
    }

    // ── Résolution des canaux ─────────────────────────────────────────────

    /**
     * Canaux selon la préférence (NOT-02) ; défaut : push + whatsapp.
     * @return string[]
     */
    private function canauxPreference(array $dest, string $evenement): array
    {
        $pref = PreferenceNotification::where('utilisateur_id', $dest['id'])
            ->where('utilisateur_type', $dest['type'])
            ->where('evenement', $evenement)
            ->first();

        return $pref?->canaux ?? ['push', 'whatsapp'];
    }

    /** Messages critiques (NOT-06) : tous les canaux disponibles. */
    private function tousCanaux(array $dest): array
    {
        $canaux = ['push'];
        if (!empty($dest['phone'])) {
            $canaux[] = 'whatsapp';
        }
        if (!empty($dest['email'])) {
            $canaux[] = 'email';
        }
        return $canaux;
    }

    // ── Interpolation des variables ───────────────────────────────────────

    private function interpoler(string $template, array $vars): string
    {
        foreach ($vars as $k => $v) {
            $template = str_replace("{{$k}}", (string) $v, $template);
        }
        return $template;
    }
}
