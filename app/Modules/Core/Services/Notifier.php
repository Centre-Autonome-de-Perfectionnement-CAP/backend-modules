<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Jobs\SendNotificationJob;
use App\Modules\WhatsApp\Services\WhatsAppBridgeClient;
use App\Modules\WhatsApp\Services\WhatsAppFlow;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Notifier - point d'entrée unique des notifications email + WhatsApp.
 *
 * Règles (identiques au module Demandes) :
 *   - tout part en file (queue) : la requête HTTP ne fait que publier des
 *     jobs, elle n'attend jamais le SMTP ni le bridge ;
 *   - un job par canal et par destinataire : les deux canaux ne se
 *     marchent jamais dessus, un échec n'en bloque aucun autre ;
 *   - un dispatch qui échoue (table jobs indisponible…) est journalisé et
 *     n'interrompt jamais le traitement métier appelant ;
 *   - transactionnel (bulk = false) : file `default`, sans délai - perçu
 *     instantané par le destinataire ;
 *   - diffusion de masse (bulk = true) : file `emails` (traitée après
 *     `default`, ne retarde jamais le transactionnel) et envois cadencés
 *     (voir WhatsAppFlow et reserveSlot()) pour ne jamais saturer le SMTP ni faire
 *     suspendre le numéro WhatsApp.
 */
class Notifier
{
    public const QUEUE_BULK = 'emails';

    private const BULK_GAP_EMAIL_MS = 1000;

    public function __construct(private WhatsAppBridgeClient $bridge) {}

    /** Email depuis une vue Blade. */
    public function email(
        ?string $to,
        string $subject,
        string $view,
        array $vars = [],
        array $attachments = [],
        ?string $toName = null,
        array $cc = [],
        bool $bulk = false,
    ): void {
        if (!$this->isEmail($to)) {
            return;
        }

        $this->dispatch('email', [
            'to' => trim($to), 'to_name' => $toName, 'cc' => $cc, 'subject' => $subject,
            'view' => $view, 'vars' => $vars, 'attachments' => $attachments,
        ], $bulk);
    }

    /** Email depuis une classe Mailable. */
    public function mailable(?string $to, Mailable $mailable, array $cc = [], bool $bulk = false): void
    {
        if (!$this->isEmail($to)) {
            return;
        }

        $this->dispatch('mailable', ['to' => trim($to), 'cc' => $cc, 'mailable' => $mailable], $bulk);
    }

    /**
     * Email (Mailable) puis, SEULEMENT si le serveur SMTP l'a accepté, des
     * WhatsApp d'alerte (ex. « un message vous attend dans la boîte mail »).
     * Si l'email échoue définitivement, aucun WhatsApp n'est envoyé.
     *
     * @param array<int, array{phone: ?string, message: string, context: string, module: string}> $whatsAppAfterSent
     */
    public function mailableThenWhatsApp(?string $to, Mailable $mailable, array $whatsAppAfterSent, array $cc = []): void
    {
        if (!$this->isEmail($to)) {
            Log::warning('[Notifier] Email non envoyé (adresse invalide) : alertes WhatsApp annulées', ['to' => $to]);
            return;
        }

        $followUps = [];
        foreach ($whatsAppAfterSent as $wa) {
            if ($this->hasPhone($wa['phone'] ?? null)) {
                $followUps[] = ['channel' => 'whatsapp', 'payload' => [
                    'phone' => $wa['phone'], 'message' => $wa['message'],
                    'context' => $wa['context'], 'module' => $wa['module'],
                ]];
            }
        }

        $this->dispatch('mailable', [
            'to' => trim($to), 'cc' => $cc, 'mailable' => $mailable, 'after_sent' => $followUps,
        ], false);
    }

    /**
     * Message WhatsApp texte.
     *
     * @param array $fallbackEmail email de secours (champs du canal 'email') : envoyé à la
     *                             place si le numéro manque ou si le WhatsApp échoue
     * @param \DateTimeInterface|null $at envoi différé (ex. pas de message la nuit)
     * @param int|null $priority priorité WhatsAppFlow (P1 à P3), sinon déduite de l'appel
     */
    public function whatsapp(
        ?string $phone, string $message, string $context, string $module, bool $bulk = false,
        array $fallbackEmail = [], ?\DateTimeInterface $at = null, ?int $priority = null,
    ): void {
        $fallback = $this->isEmail($fallbackEmail['to'] ?? null)
            ? ['channel' => 'email', 'payload' => ['to' => trim($fallbackEmail['to'])] + $fallbackEmail]
            : null;

        if (!$this->hasPhone($phone)) {
            if ($fallback) {
                $this->dispatch('email', $fallback['payload'], $bulk, $at);
            }
            return;
        }

        $this->dispatch('whatsapp', [
            'phone' => $phone, 'message' => $message, 'context' => $context, 'module' => $module,
        ] + ($fallback ? ['fallback' => $fallback] : []), $bulk, $at, $priority);
    }

    /** Fichier WhatsApp (le fichier doit rester sur le disque jusqu'à l'envoi) : $caption est le message, envoyé en légende du fichier. */
    public function whatsappFile(
        ?string $phone,
        string $disk,
        string $path,
        string $fileName,
        string $caption,
        string $context,
        string $module,
        bool $bulk = false, ?\DateTimeInterface $at = null, ?int $priority = null,
    ): void {
        if (!$this->hasPhone($phone)) {
            return;
        }

        $this->dispatch('whatsapp_file', [
            'phone' => $phone, 'disk' => $disk, 'path' => $path, 'file_name' => $fileName,
            'caption' => $caption, 'context' => $context, 'module' => $module,
        ], $bulk, $at, $priority);
    }

    /**
     * Extrait le premier numéro exploitable d'un champ "contacts" quelle que
     * soit sa forme : liste de numéros, objet {phone|telephone|whatsapp},
     * liste d'objets, ou JSON (éventuellement doublement encodé).
     */
    public function phoneFromContacts(mixed $contacts): ?string
    {
        foreach ($this->phoneCandidates($contacts, 0) as $candidate) {
            if ($this->bridge->normalizePhone($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    // ── Interne ──────────────────────────────────────────────────────────────

    private function dispatch(string $channel, array $payload, bool $bulk, ?\DateTimeInterface $at = null, ?int $priority = null): void
    {
        try {
            $delayMs = $at !== null ? max(0, ($at->getTimestamp() - time()) * 1000) : 0;

            if (str_starts_with($channel, 'whatsapp')) {
                // Priorité : masse → P3 ; programmé, tâche planifiée ou action
                // d'un membre du personnel → P2 ; la personne vient d'agir → P1.
                $byStaff = $priority === null && !$bulk && $at === null && $this->staffActing($payload['phone'] ?? null);
                $priority ??= $bulk ? WhatsAppFlow::P3
                    : (($at !== null || $byStaff || app()->runningInConsole()) ? WhatsAppFlow::P2 : WhatsAppFlow::P1);
                $payload['priority'] = $priority;
                if ($byStaff) {
                    // Action d'un agent : attente minimale avant l'envoi.
                    $delayMs = max($delayMs, WhatsAppFlow::P2_DELAY_SECONDS * 1000);
                }
                if ($priority !== WhatsAppFlow::P1) {
                    // Créneau réservé : les messages en attente restent étalés,
                    // y compris ceux reportés au matin.
                    $delayMs = WhatsAppFlow::reserveMs($priority, $delayMs);
                }
            } elseif ($bulk) {
                $delayMs = max($delayMs, $this->reserveSlot());
            }

            if (!$bulk && $delayMs === 0) {
                // Transactionnel : part juste après la réponse, sans worker ;
                // le tour d'envoi WhatsApp est vérifié au moment de partir.
                SendNotificationJob::send($channel, $payload);
                return;
            }

            $pending = SendNotificationJob::dispatch($channel, $payload);
            if ($bulk) {
                $pending->onQueue(self::QUEUE_BULK);
            }
            if ($delayMs > 0) {
                $pending->delay(now()->addMilliseconds($delayMs));
            }
        } catch (\Throwable $e) {
            Log::error('[Notifier] Mise en file impossible', [
                'channel' => $channel,
                'to' => $payload['to'] ?? ($payload['phone'] ?? null),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Un membre du personnel connecté vient d'agir (requête HTTP authentifiée). */
    private function staffActing(?string $phone = null): bool
    {
        if (app()->runningInConsole()) {
            return false;
        }

        try {
            // Agents : personnel et enseignants. Les stagiaires (jeton propre),
            // étudiants et visiteurs ne le sont pas : leurs messages sont P1.
            $user = auth()->user();
            if (!($user instanceof \App\Models\User || $user instanceof \App\Modules\RH\Models\Professor)) {
                return false;
            }

            // Message à l'agent lui-même (suite de sa propre action) : immédiat.
            $raw = $user->getAttributes();
            $own = $this->bridge->normalizePhone((string) ($raw['phone'] ?? $raw['whatsapp'] ?? $raw['telephone'] ?? ''));

            return !($own && $phone && $own === $this->bridge->normalizePhone($phone));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Cadence des emails de masse : un message par seconde (évite le refus du
     * serveur SMTP). Horloge partagée entre toutes les requêtes et tous les
     * workers ; renvoie le délai en millisecondes. Le WhatsApp est régulé par
     * WhatsAppFlow.
     */
    private function reserveSlot(): int
    {
        $key = 'notifier:bulk-slot:email';

        try {
            return Cache::lock("{$key}:lock", 5)->block(3, function () use ($key) {
                $nowMs = (int) floor(microtime(true) * 1000);
                $slotMs = max($nowMs, (int) Cache::get($key, 0) + self::BULK_GAP_EMAIL_MS);
                Cache::put($key, $slotMs, now()->addDay());

                return max(0, $slotMs - $nowMs);
            });
        } catch (\Throwable $e) {
            // Verrou indisponible : on étale quand même de façon aléatoire.
            return random_int(0, 60_000);
        }
    }

    private function isEmail(?string $to): bool
    {
        return is_string($to) && filter_var(trim($to), FILTER_VALIDATE_EMAIL) !== false;
    }

    private function hasPhone(?string $phone): bool
    {
        return is_string($phone) && trim($phone) !== '';
    }

    /** @return string[] */
    private function phoneCandidates(mixed $value, int $depth): array
    {
        if ($depth > 3 || $value === null || $value === '') {
            return [];
        }

        if (is_int($value) || is_float($value)) {
            return [(string) $value];
        }

        if (is_string($value)) {
            $trim = trim($value);
            if ($trim !== '' && ($trim[0] === '[' || $trim[0] === '{' || $trim[0] === '"')) {
                $decoded = json_decode($trim, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    return $this->phoneCandidates($decoded, $depth + 1);
                }
            }
            return [$trim];
        }

        if (is_array($value)) {
            $out = [];
            // Clés explicites d'abord (WhatsApp en priorité).
            foreach (['whatsapp', 'phone', 'telephone', 'tel', 'numero', 'number', 'contact', 'value'] as $key) {
                if (isset($value[$key])) {
                    array_push($out, ...$this->phoneCandidates($value[$key], $depth + 1));
                }
            }
            foreach ($value as $key => $item) {
                if (is_int($key)) {
                    array_push($out, ...$this->phoneCandidates($item, $depth + 1));
                }
            }
            return $out;
        }

        return [];
    }
}
