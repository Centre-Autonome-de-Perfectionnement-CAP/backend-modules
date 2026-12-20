<?php

namespace App\Modules\Core\Jobs;

use App\Modules\WhatsApp\Services\WhatsAppBridgeClient;
use App\Modules\WhatsApp\Models\WaMessageLog;
use App\Modules\WhatsApp\Services\WhatsAppFlow;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * SendNotificationJob - job unique d'envoi asynchrone (tous modules).
 *
 * UN job = UN canal = UN destinataire : un échec email n'a aucun effet sur
 * le WhatsApp correspondant (et inversement), et un destinataire en échec
 * ne bloque jamais les autres.
 *
 * Canaux :
 *   'email'          → { to, to_name?, cc?: [], subject, view, vars, attachments?: [{disk, path, name}] }
 *   'mailable'       → { to, cc?: [], mailable: Mailable, after_sent?: [{channel, payload}] }
 *                      (after_sent : publiés UNIQUEMENT si l'email est accepté par le SMTP)
 *   'whatsapp'       → { phone, message, context, module?, fallback?: {channel, payload} }
 *                      (fallback : envoi de secours, ex. un email, si le WhatsApp
 *                      échoue définitivement ou après FALLBACK_AFTER essais ratés)
 *   'whatsapp_file'  → { phone, disk, path, file_name, caption?, context, module? }
 *                      (caption : le message, en légende du fichier ; juste avant s'il est trop long)
 *
 * Politique de retry :
 *   - retryUntil() = 24 h pour les incidents transitoires (bridge
 *     déconnecté / saturé, SMTP indisponible) avec backoff progressif ;
 *   - maxExceptions = 6 : une exception répétée ne boucle pas 24 h ;
 *   - les échecs définitifs (numéro invalide / absent de WhatsApp, fichier
 *     introuvable, adresse email invalide) sont journalisés, jamais retentés.
 *
 * Envoi immédiat (send()) : depuis une requête HTTP, le message part
 * juste APRÈS la réponse (l'utilisateur n'attend pas) sans dépendre d'un
 * worker. Seuls les nouveaux essais (bridge déconnecté, SMTP indisponible)
 * passent par la file - traitée par les workers ou, à défaut, par le
 * scheduler chaque minute.
 *
 * Historique : ce job vivait dans App\Modules\Demandes\Jobs. La classe
 * Demandes l'étend désormais (compatibilité des jobs déjà en file).
 */
class SendNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Nombre maximal d'exceptions avant échec définitif (failed_jobs). */
    public int $maxExceptions = 6;

    /**
     * Timeout d'une exécution (s) : > timeout fichier du bridge (60 s) + ping
     * /status (5 s), et < retry_after de la connexion queue (90 s).
     */
    public int $timeout = 80;

    /** Backoff progressif entre deux tentatives (secondes). */
    private const BACKOFF = [15, 30, 60, 120, 300, 600];

    /** WhatsApp avec envoi de secours : essais ratés avant de basculer (~2 min). */
    private const FALLBACK_AFTER = 3;

    /** Légende d'un fichier : WhatsApp la coupe à 1 024 caractères (marge gardée). */
    private const CAPTION_MAX = 1000;

    public const FILE_NOTE = 'Le document est joint à ce message.';

    private const FILE_FOLLOWS = 'Le document vous est envoyé juste après ce message.';

    /** Vrai quand une partie de l'envoi est déjà faite (voir handleWhatsAppFile). */
    private bool $payloadChanged = false;

    public function __construct(
        public string $channel,
        public array  $payload,
    ) {
        // Dispatch dans une transaction → publié seulement après le COMMIT.
        $this->afterCommit();
    }

    /**
     * Point d'entrée transactionnel : envoi juste après la réponse HTTP (et
     * après le COMMIT éventuel), sinon mise en file classique (console,
     * worker, tests). Ne lève jamais d'exception.
     */
    public static function send(string $channel, array $payload): void
    {
        if (app()->runningInConsole()) {
            static::dispatch($channel, $payload);
            return;
        }

        try {
            // Annulé si la transaction englobante est annulée (rollback).
            \Illuminate\Support\Facades\DB::afterCommit(
                fn () => app()->terminating(fn () => static::sendNow($channel, $payload))
            );
        } catch (\Throwable $e) {
            static::queueRetry($channel, $payload, 0);
        }
    }

    /**
     * Exécute l'envoi tout de suite, dans le processus courant. Tout échec
     * (exception ou échec transitoire) est remis en file pour un nouvel
     * essai : rien n'est perdu.
     */
    public static function sendNow(string $channel, array $payload): void
    {
        try {
            app(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatchNow(new static($channel, $payload));
        } catch (\Throwable $e) {
            Log::warning('[SendNotificationJob] Envoi immédiat en échec - remis en file', [
                'channel' => $channel,
                'to'      => $payload['phone'] ?? ($payload['to'] ?? null),
                'error'   => $e->getMessage(),
            ]);
            static::queueRetry($channel, $payload, self::BACKOFF[0]);
        }
    }

    /** Exécution hors file (sendNow / dispatchNow) : pas de release() possible. */
    private function isImmediate(): bool
    {
        return $this->job === null || $this->job instanceof \Illuminate\Queue\Jobs\SyncJob;
    }

    private static function queueRetry(string $channel, array $payload, int $delaySeconds): void
    {
        // Sans vraie file (QUEUE_CONNECTION=sync), un nouvel essai
        // s'exécuterait tout de suite, en boucle : on journalise seulement.
        if (config('queue.default') === 'sync') {
            Log::error('[SendNotificationJob] Notification non envoyée (aucune file configurée pour réessayer)', [
                'channel' => $channel,
                'to'      => $payload['phone'] ?? ($payload['to'] ?? null),
            ]);
            return;
        }

        try {
            // Nouvel essai : indépendant de toute transaction en cours.
            static::dispatch($channel, $payload)->beforeCommit()->delay(now()->addSeconds($delaySeconds));
        } catch (\Throwable $e) {
            Log::error('[SendNotificationJob] Mise en file impossible - notification perdue', [
                'channel' => $channel,
                'to'      => $payload['phone'] ?? ($payload['to'] ?? null),
                'error'   => $e->getMessage(),
            ]);
        }
    }

    public function retryUntil(): \DateTimeInterface
    {
        // Envoi de masse (P3) : il peut attendre plusieurs créneaux journaliers.
        return now()->addHours($this->priority() === WhatsAppFlow::P3 ? 168 : 24);
    }

    /** @return int[] */
    public function backoff(): array
    {
        return self::BACKOFF;
    }

    public function handle(WhatsAppBridgeClient $bridge): void
    {
        match ($this->channel) {
            'email'         => $this->handleEmail(),
            'mailable'      => $this->handleMailable(),
            'whatsapp'      => $this->handleWhatsApp($bridge),
            'whatsapp_file' => $this->handleWhatsAppFile($bridge),
            default         => Log::warning("[SendNotificationJob] Canal inconnu : {$this->channel}"),
        };
    }

    // ── Email (vue Blade) ──────────────────────────────────────────────────────

    private function handleEmail(): void
    {
        $p = $this->payload;

        if (!$this->validEmail($p['to'] ?? null)) {
            Log::warning('[SendNotificationJob] Email ignoré : adresse invalide', [
                'to' => $p['to'] ?? null, 'sub' => $p['subject'] ?? null,
            ]);
            return;
        }

        // Pas de catch : SMTP indisponible → retry avec backoff.
        Mail::send($p['view'], $p['vars'] ?? [], function ($m) use ($p) {
            $m->to($p['to'], $p['to_name'] ?? null)->subject($p['subject']);

            foreach ($this->validCc($p['cc'] ?? []) as $cc) {
                $m->cc($cc);
            }

            foreach ($p['attachments'] ?? [] as $att) {
                $disk = $att['disk'] ?? 'public';
                if (!empty($att['path']) && Storage::disk($disk)->exists($att['path'])) {
                    $m->attachFromStorageDisk($disk, $att['path'], $att['name'] ?? basename($att['path']));
                } else {
                    Log::warning('[SendNotificationJob] Pièce jointe email introuvable - ignorée', [
                        'to' => $p['to'], 'path' => $att['path'] ?? null,
                    ]);
                }
            }
        });

        Log::info('[SendNotificationJob] Email envoyé', ['to' => $p['to'], 'sub' => $p['subject']]);
    }

    // ── Email (classe Mailable) ────────────────────────────────────────────────

    private function handleMailable(): void
    {
        $p = $this->payload;
        $mailable = $p['mailable'] ?? null;

        if (!$mailable instanceof Mailable || !$this->validEmail($p['to'] ?? null)) {
            Log::warning('[SendNotificationJob] Mailable ignoré : destinataire ou contenu invalide', [
                'to' => $p['to'] ?? null, 'class' => is_object($mailable) ? get_class($mailable) : null,
            ]);
            return;
        }

        $pending = Mail::to($p['to']);
        $cc = $this->validCc($p['cc'] ?? []);
        if ($cc) {
            $pending->cc($cc);
        }

        // send() (et non queue()) : on est déjà dans le worker.
        $pending->send($mailable);

        Log::info('[SendNotificationJob] Mailable envoyé', ['to' => $p['to'], 'class' => get_class($mailable)]);

        $this->dispatchAfterSent($p['after_sent'] ?? []);
    }

    /**
     * Notifications conditionnées à la réussite de l'email (ex. WhatsApp
     * « consultez votre boîte mail »). Une erreur ici est journalisée sans
     * relancer le job : l'email est déjà parti, il ne doit pas être renvoyé.
     */
    private function dispatchAfterSent(array $followUps): void
    {
        foreach ($followUps as $followUp) {
            try {
                // Envoi immédiat → suivi immédiat ; depuis la file → en file.
                $this->isImmediate()
                    ? static::sendNow($followUp['channel'], $followUp['payload'])
                    : static::dispatch($followUp['channel'], $followUp['payload']);
            } catch (\Throwable $e) {
                Log::error('[SendNotificationJob] Notification de suivi non publiée', [
                    'channel' => $followUp['channel'] ?? null,
                    'error'   => $e->getMessage(),
                ]);
            }
        }
    }

    // ── WhatsApp ───────────────────────────────────────────────────────────────

    private function handleWhatsApp(WhatsAppBridgeClient $bridge): void
    {
        $p = $this->payload;

        // Un seul envoi à la fois, au rythme de WhatsAppFlow (voir waitTurn()).
        $turn = WhatsAppFlow::acquire($this->priority());
        if (!$turn['lock']) {
            $this->waitTurn($turn['wait']);
            return;
        }

        if (!$bridge->isConnected()) {
            WhatsAppFlow::finish($turn['lock'], $this->priority(), 0, true);
            if (!$this->fallbackDue()) {
                $this->retryLater('Bridge WhatsApp déconnecté');
            }
            return;
        }

        $res = $bridge->sendDetailed($p['phone'], $p['message'], $p['context'] ?? '', $p['module'] ?? 'Demandes', $this->logId());
        $this->rememberLog($res);
        WhatsAppFlow::finish($turn['lock'], $this->priority(), $res['ok'] ? 1 : 0, $this->bridgeDown($res));
        $this->handleResult($res, 'WhatsApp');
    }

    private function handleWhatsAppFile(WhatsAppBridgeClient $bridge): void
    {
        $p = $this->payload;

        $turn = WhatsAppFlow::acquire($this->priority());
        if (!$turn['lock']) {
            $this->waitTurn($turn['wait']);
            return;
        }

        if (!$bridge->isConnected()) {
            WhatsAppFlow::finish($turn['lock'], $this->priority(), 0, true);
            $this->retryLater('Bridge WhatsApp déconnecté (fichier)');
            return;
        }

        // Un seul envoi : le message sert de légende au fichier, suivi d'une
        // ligne qui signale clairement le document. Trop long pour une légende,
        // il part juste avant, en message à part, puis le fichier.
        $message = trim((string) ($p['caption'] ?? ''));
        $caption = '';
        $sent = 0;
        if ($message !== '') {
            $withNote = $message . "\n\n" . self::FILE_NOTE;
            if (mb_strlen($withNote) <= self::CAPTION_MAX) {
                $caption = $withNote;
            } else {
                $res = $bridge->sendDetailed($p['phone'], $message . "\n\n" . self::FILE_FOLLOWS, $p['context'] ?? '', $p['module'] ?? 'Demandes');
                if (!$res['ok']) {
                    WhatsAppFlow::finish($turn['lock'], $this->priority(), 0, $this->bridgeDown($res));
                    $this->handleResult($res, 'WhatsApp (message du fichier)');
                    return;
                }
                $sent = 1;
                Log::info('[SendNotificationJob] WhatsApp (message du fichier) envoyé', ['to' => $p['phone'], 'ctx' => $p['context'] ?? '']);

                // Message parti : un nouvel essai ne concerne plus que le
                // fichier (jamais de message en double).
                unset($p['caption']);
                $this->payload = $p;
                $this->payloadChanged = true;
            }
        }

        $res = $bridge->sendFileDetailed(
            $p['phone'],
            $p['disk'] ?? 'public',
            $p['path'],
            $p['file_name'] ?? basename($p['path']),
            $caption,
            $p['context'] ?? '',
            $p['module'] ?? 'Demandes',
            $this->logId(),
        );
        $this->rememberLog($res);
        WhatsAppFlow::finish($turn['lock'], $this->priority(), $sent + ($res['ok'] ? 1 : 0), $this->bridgeDown($res));
        $this->handleResult($res, 'WhatsApp (fichier)');
    }

    // ── Helpers ────────────────────────────────────────────────────────────────

    /**
     * Job lu depuis la file (tables jobs / failed_jobs) sans l'exécuter :
     * affichage de la file d'attente et reprise des messages abandonnés.
     */
    public static function fromQueuePayload(string $payload): ?self
    {
        $command = json_decode($payload, true)['data']['command'] ?? null;
        if (!is_string($command) || !str_contains($command, 'SendNotificationJob')) {
            return null;
        }
        try {
            $job = unserialize($command, ['allowed_classes' => [
                self::class,
                \App\Modules\Demandes\Jobs\SendNotificationJob::class,
            ]]);
        } catch (\Throwable) {
            return null;
        }

        return $job instanceof self ? $job : null;
    }

    /** Ligne du journal WhatsApp du message (une seule, même après plusieurs essais). */
    private function logId(): ?int
    {
        $id = $this->payload['wa_log_id'] ?? null;

        return is_int($id) && $id > 0 ? $id : null;
    }

    /** Retient la ligne créée au premier essai : les essais suivants la mettent à jour. */
    private function rememberLog(array $res): void
    {
        if ($this->logId() === null && !empty($res['log_id'])) {
            $this->payload['wa_log_id'] = (int) $res['log_id'];
            $this->payloadChanged = true;
        }
    }

    /**
     * WhatsApp non parti (échec définitif ou délai dépassé) : le message
     * figure dans « Messages échoués », même si le pont n'a jamais été
     * joint, pour pouvoir être relancé.
     */
    private function recordFailure(string $error): void
    {
        if (!str_starts_with($this->channel, 'whatsapp')) {
            return;
        }
        try {
            $values = ['status' => 'failed', 'last_error' => mb_substr($error, 0, 2000)];
            $log = $this->logId() ? WaMessageLog::query()->find($this->logId()) : null;
            if ($log) {
                if ($log->status !== 'sent') {
                    $log->update($values);
                }
                return;
            }
            $p = $this->payload;
            $isFile = $this->channel === 'whatsapp_file';
            $phone = (string) ($p['phone'] ?? '');
            $normalized = app(WhatsAppBridgeClient::class)->normalizePhone($phone);
            $log = WaMessageLog::query()->create($values + [
                'recipient'  => $normalized ? ltrim($normalized, '+') : $phone,
                'message'    => (string) ($isFile ? ($p['caption'] ?? '') : ($p['message'] ?? '')),
                'context'    => $p['context'] ?? null,
                'module'     => $p['module'] ?? null,
                'file_name'  => $isFile ? ($p['file_name'] ?? basename((string) ($p['path'] ?? ''))) : null,
                'media_type' => $isFile ? 'document' : 'text',
                'file_disk'  => $isFile ? ($p['disk'] ?? 'public') : null,
                'file_path'  => $isFile ? ($p['path'] ?? null) : null,
                'attempts'   => max(1, (int) $this->attempts()),
                'queued_at'  => now(),
            ]);
            $this->payload['wa_log_id'] = $log->id;
        } catch (\Throwable $e) {
            Log::warning('[SendNotificationJob] Échec WhatsApp non journalisé', ['error' => $e->getMessage()]);
        }
    }

    /** Nouvel essai prévu : le message reste « en file », pas « échoué ». */
    private function markPending(): void
    {
        if (!str_starts_with($this->channel, 'whatsapp') || $this->logId() === null) {
            return;
        }
        try {
            WaMessageLog::query()->whereKey($this->logId())->where('status', 'failed')->update(['status' => 'queued']);
        } catch (\Throwable $e) {
            Log::warning('[SendNotificationJob] Statut WhatsApp non mis à jour', ['error' => $e->getMessage()]);
        }
    }

    /** Priorité WhatsApp du message (P1 par défaut, y compris les jobs déjà en file). */
    private function priority(): int
    {
        return (int) ($this->payload['priority'] ?? WhatsAppFlow::P1);
    }

    /**
     * Pas encore son tour (autre envoi en cours, cadence, plafond, pause ou
     * créneau) : le message reprend sa place sur un créneau réservé, sans que
     * cela compte comme un échec.
     */
    private function waitTurn(int $seconds): void
    {
        $delay = (int) ceil(WhatsAppFlow::reserveMs($this->priority(), max(1, $seconds) * 1000) / 1000);

        if ($this->isImmediate() || $this->payloadChanged) {
            static::queueRetry($this->channel, $this->payload, $delay);
            return;
        }

        $this->release($delay);
    }

    /** @param array{ok: bool, retryable: bool, http: int, error: ?string, log_id: ?int} $res */
    private function bridgeDown(array $res): bool
    {
        return !$res['ok'] && $res['retryable'];
    }

    private function validEmail(mixed $email): bool
    {
        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return string[] */
    private function validCc(array $cc): array
    {
        return array_values(array_filter($cc, fn ($e) => $this->validEmail($e)));
    }

    /** @param array{ok: bool, retryable: bool, http: int, error: ?string, log_id: ?int} $res */
    private function handleResult(array $res, string $label): void
    {
        $p = $this->payload;

        if ($res['ok']) {
            Log::info("[SendNotificationJob] {$label} envoyé", ['to' => $p['phone'] ?? null, 'ctx' => $p['context'] ?? '']);
            return;
        }

        if ($res['retryable']) {
            if (!$this->fallbackDue()) {
                $this->retryLater("{$label} : échec transitoire ({$res['error']})");
            }
            return;
        }

        Log::warning("[SendNotificationJob] {$label} non envoyé - échec définitif", [
            'to' => $p['phone'] ?? null, 'ctx' => $p['context'] ?? '',
            'http' => $res['http'], 'error' => $res['error'],
        ]);
        $this->recordFailure((string) $res['error']);
        $this->sendFallback();
    }

    /**
     * WhatsApp avec envoi de secours : compte l'essai raté et, au-delà de
     * FALLBACK_AFTER, envoie le secours à la place (vrai = WhatsApp abandonné).
     * Sans secours : faux, les nouveaux essais suivent leur cours.
     */
    private function fallbackDue(): bool
    {
        if (empty($this->payload['fallback'])) {
            return false;
        }
        $tries = (int) ($this->payload['wa_tries'] ?? 0) + 1;
        if ($tries >= self::FALLBACK_AFTER) {
            $this->recordFailure('WhatsApp non parti après plusieurs essais : envoi de secours effectué');
            $this->sendFallback();

            return true;
        }
        // Le compteur voyage avec le nouvel essai.
        $this->payload['wa_tries'] = $tries;
        $this->payloadChanged = true;

        return false;
    }

    /** Publie l'envoi de secours une seule fois. */
    private function sendFallback(): void
    {
        $fallback = $this->payload['fallback'] ?? null;
        if (empty($fallback['channel']) || empty($fallback['payload'])) {
            return;
        }
        unset($this->payload['fallback']);
        Log::info('[SendNotificationJob] WhatsApp en échec : envoi de secours', [
            'to' => $this->payload['phone'] ?? null, 'ctx' => $this->payload['context'] ?? '', 'channel' => $fallback['channel'],
        ]);
        try {
            $this->isImmediate()
                ? static::sendNow($fallback['channel'], $fallback['payload'])
                : static::dispatch($fallback['channel'], $fallback['payload']);
        } catch (\Throwable $e) {
            Log::error('[SendNotificationJob] Envoi de secours non publié', ['error' => $e->getMessage()]);
        }
    }

    private function retryLater(string $reason): void
    {
        $this->markPending();
        $attempt = max(1, $this->attempts());
        $delay   = self::BACKOFF[min($attempt - 1, count(self::BACKOFF) - 1)];

        // Envoi immédiat (hors file) ou contenu à renvoyer modifié (message
        // déjà parti) : le nouvel essai est un nouveau job, release()
        // rejouerait le job d'origine tel quel.
        if ($this->isImmediate() || $this->payloadChanged) {
            Log::warning("[SendNotificationJob] {$reason} - remis en file (nouvel essai dans {$delay}s)", [
                'to'  => $this->payload['phone'] ?? ($this->payload['to'] ?? null),
                'ctx' => $this->payload['context'] ?? '',
            ]);
            static::queueRetry($this->channel, $this->payload, $delay);
            return;
        }

        Log::warning("[SendNotificationJob] {$reason} - nouvelle tentative dans {$delay}s", [
            'to' => $this->payload['phone'] ?? ($this->payload['to'] ?? null),
            'ctx' => $this->payload['context'] ?? '',
            'attempt' => $attempt,
        ]);

        $this->release($delay);
    }

    public function failed(?\Throwable $e): void
    {
        $this->recordFailure("Abandonné : WhatsApp indisponible pendant tout le délai d'envoi");
        $this->sendFallback();

        Log::error('[SendNotificationJob] Notification abandonnée', [
            'channel' => $this->channel,
            'to'      => $this->payload['phone'] ?? ($this->payload['to'] ?? null),
            'ctx'     => $this->payload['context'] ?? ($this->payload['subject'] ?? ''),
            'error'   => $e?->getMessage(),
        ]);
    }
}
