<?php

namespace App\Modules\Stages\Services;

use App\Models\User;
use App\Modules\Core\Jobs\SendNotificationJob;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Support\WhatsAppText;
use App\Modules\Stages\Models\StageRequest;
use App\Modules\Stages\Support\BusinessHours;
use App\Modules\Stages\Support\StageAccess;
use App\Modules\Stages\Support\StageStatus;
use App\Modules\WhatsApp\Services\WhatsAppFlow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Notifications du module Stages (email + WhatsApp).
 *
 *  - demandeur / stagiaire : envoi immédiat, à toute heure ;
 *  - personnel (responsable de division…) : jamais la nuit ni le week-end,
 *    la notification est reportée au prochain créneau ouvré (07h30).
 */
class StageNotifier
{
    private const MODULE = 'Stages';

    /** Récapitulatif du personnel : stage_digest_items.kind = « s: » + id de l'utilisateur. */
    private const STAFF_KIND = 's:';

    private const DIGEST_LINE_MAX = 200;

    private const DIGEST_MAX_LINES = 15;

    public function __construct(private readonly Notifier $notifier) {}

    /**
     * @param string[]             $paragraphs
     * @param array<string,mixed>  $fields
     */
    /**
     * Message à un demandeur ou stagiaire : WhatsApp seul (l'email part à la
     * place si le numéro manque ou si le WhatsApp échoue), jamais la nuit.
     * Document joint ou message officiel ($official : révocation, fin de
     * stage…) : WhatsApp et email.
     */
    public function toDemandeur(
        StageRequest $req,
        string $title,
        array $paragraphs,
        array $fields = [],
        ?string $highlight = null,
        ?string $highlightTitle = null,
        ?string $ctaLabel = null,
        ?string $ctaUrl = null,
        string $context = 'stage',
        ?array $file = null,
        bool $official = false,
    ): void {
        $this->toPerson(
            ['civilite' => $req->civilite, 'name' => $req->fullName(), 'phone' => $req->whatsapp, 'email' => $req->email, 'reference' => $req->reference],
            $title, $paragraphs, $fields, $highlight, $highlightTitle, $ctaLabel, $ctaUrl, $context, $file, $official,
        );
    }

    /**
     * Même message à une personne hors dossier de stage (attestation de
     * travail…) : $who = civilité, nom, téléphone, email, référence.
     *
     * @param array{civilite: ?string, name: string, phone: ?string, email: ?string, reference: string} $who
     */
    public function toPerson(
        array $who,
        string $title,
        array $paragraphs,
        array $fields = [],
        ?string $highlight = null,
        ?string $highlightTitle = null,
        ?string $ctaLabel = null,
        ?string $ctaUrl = null,
        string $context = 'stage',
        ?array $file = null,
        bool $official = false,
    ): void {
        $greeting = 'Bonjour ' . trim(($who['civilite'] ?? '') . ' ' . $who['name']) . ',';
        $at = BusinessHours::nextInternSlot();
        $email = [
            'to'      => $who['email'],
            'to_name' => $who['name'],
            'subject' => "{$title} - {$who['reference']}",
            'view'    => 'stages::emails.message',
            'vars'    => [
                'title'          => $title,
                'greeting'       => $greeting,
                'paragraphs'     => $paragraphs,
                'fields'         => $fields,
                'highlight'      => $highlight,
                'highlightTitle' => $highlightTitle,
                'ctaLabel'       => $ctaLabel,
                'ctaUrl'         => $ctaUrl,
            ],
            'attachments' => $file ? [['disk' => $file['disk'], 'path' => $file['path'], 'name' => $file['name']]] : [],
        ];
        $both = $official || $file !== null;

        $message = WhatsAppText::compose($title, [
                $greeting,
                implode("\n\n", $paragraphs),
                WhatsAppText::fields($fields),
                $highlight ? ($highlightTitle ? "*{$highlightTitle} :*\n{$highlight}" : $highlight) : '',
                $ctaUrl ? (($ctaLabel ? "{$ctaLabel} :\n" : '') . $ctaUrl) : '',
            ]);

        if ($file) {
            // Document joint : un seul envoi, le message en légende du fichier
            // (ou juste avant s'il est trop long), jamais la nuit.
            $this->notifier->whatsappFile(
                $who['phone'], $file['disk'], $file['path'], $file['name'], $message,
                "{$context}-pdf:{$who['reference']}", self::MODULE, at: $at,
            );
        } else {
            $this->notifier->whatsapp(
                $who['phone'], $message, "{$context}:{$who['reference']}", self::MODULE,
                fallbackEmail: $both ? [] : $email, at: $at,
            );
        }

        if ($both) {
            $this->notifier->email(
                $email['to'], $email['subject'], $email['view'], $email['vars'],
                attachments: $email['attachments'], toName: $email['to_name'],
            );
        }
    }

    /**
     * Notifie les responsables de division concernés, en respectant les
     * heures ouvrées.
     *
     * @param string[]            $paragraphs
     * @param array<string,mixed> $fields
     */
    public function toManagers(StageRequest $req, string $title, array $paragraphs, array $fields = [], string $context = 'stage-staff', bool $urgent = false): void
    {
        $this->toManagersGeneric($title, $paragraphs, $fields, "{$context}:{$req->reference}", $this->staffUrl($req), $req->reference, $urgent);
    }

    /**
     * Action d'un stagiaire (demande, rapport, arrivée…) : ses superviseurs et
     * les responsables de division sont prévenus, heures ouvrées respectées.
     *
     * @param StageRequest|StageRequest[] $reqs   un stagiaire, ou les deux d'un binôme
     * @param \Illuminate\Support\Collection|null $also autres membres du personnel à prévenir (invités…)
     * @param bool $urgent envoi immédiat au lieu du récapitulatif
     * @param string[]                    $paragraphs
     * @param array<string,mixed>         $fields
     */
    public function toFollowers(
        StageRequest|array $reqs, string $title, array $paragraphs, array $fields = [],
        string $context = 'stage-staff', ?string $url = null, ?\Illuminate\Support\Collection $also = null, bool $urgent = false,
    ): void {
        $reqs  = is_array($reqs) ? array_values($reqs) : [$reqs];
        $first = $reqs[0];
        // Stage terminé (date de fin enregistrée) : ses superviseurs ne sont plus prévenus.
        $this->toStaff(
            collect($reqs)->filter(fn (StageRequest $r) => $this->isOngoing($r))->flatMap(fn (StageRequest $r) => $this->supervisorsOf($r))->concat(StageAccess::managers())->concat($also ?? []),
            $title, $paragraphs, $fields, "{$context}:{$first->reference}", $url ?? $this->staffUrl($first), $first->reference,
            $urgent,
        );
    }

    /** Superviseurs attribués au stagiaire (comptes actifs). */
    public function supervisorsOf(StageRequest $req): \Illuminate\Support\Collection
    {
        return DB::table('stage_supervisions as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.stage_request_id', $req->id)->whereNull('u.deleted_at')
            ->get(['u.id', 'u.email', 'u.phone', 'u.first_name', 'u.last_name']);
    }

    /**
     * Notification aux responsables sans dossier précis (ex. action d'un
     * superviseur sur plusieurs stagiaires), heures ouvrées respectées.
     *
     * @param string[]            $paragraphs
     * @param array<string,mixed> $fields
     */
    public function toManagersGeneric(
        string $title, array $paragraphs, array $fields = [], string $context = 'stage-staff',
        ?string $url = null, ?string $reference = null, bool $urgent = false,
    ): void {
        $managers = StageAccess::managers();
        if ($managers->isEmpty()) {
            Log::warning('[Stages] Aucun responsable de division (formation continue) à notifier', ['context' => $context]);
            return;
        }

        $this->toStaff($managers, $title, $paragraphs, $fields, $context, $url, $reference, $urgent);
    }

    /**
     * Notification à des membres du personnel (responsables, superviseurs),
     * jamais la nuit ni le week-end.
     *
     * @param \Illuminate\Support\Collection<int, object{email: ?string, phone: ?string, first_name: ?string, last_name: ?string}> $recipients
     */
    public function toStaff(
        \Illuminate\Support\Collection $recipients, string $title, array $paragraphs, array $fields = [],
        string $context = 'stage-staff', ?string $url = null, ?string $reference = null, bool $urgent = false,
    ): void {
        $managers = $recipients->unique(fn ($m) => $m->email ?? $m->phone);
        $url ??= rtrim((string) config('app.url'), '/') . '/services/stages';
        $slot = BusinessHours::nextStaffSlot();
        $subject = $reference ? "{$title} - {$reference}" : $title;
        $digest = !$urgent && $this->digestReady();
        $line = $digest ? $this->digestLine($title, $paragraphs, $reference) : '';

        foreach ($managers as $m) {
            // Récapitulatif (10h, 13h, 17h45) : mis de côté, un seul message par personne.
            if ($digest && !empty($m->id) && $this->putInDigest((int) $m->id, $line)) {
                continue;
            }
            $greeting = 'Bonjour ' . trim(($m->first_name ?? '') . ' ' . ($m->last_name ?? '')) . ',';

            // WhatsApp seul ; l'email part à la place si le numéro manque ou si le WhatsApp échoue.
            $email = !empty($m->email) && filter_var($m->email, FILTER_VALIDATE_EMAIL) ? [
                'to'      => $m->email,
                'to_name' => trim(($m->first_name ?? '') . ' ' . ($m->last_name ?? '')),
                'subject' => $subject,
                'view'    => 'stages::emails.message',
                'vars'    => [
                    'title' => $title, 'greeting' => $greeting, 'paragraphs' => $paragraphs,
                    'fields' => $fields, 'highlight' => null, 'highlightTitle' => null,
                    'ctaLabel' => 'Ouvrir', 'ctaUrl' => $url,
                ],
            ] : null;

            if (!empty($m->phone)) {
                $this->send('whatsapp', [
                    'phone'   => $m->phone,
                    'message' => WhatsAppText::compose($title, [
                        $greeting,
                        implode("\n\n", $paragraphs),
                        WhatsAppText::fields($fields),
                        "Ouvrir :\n{$url}",
                    ]),
                    'context' => $context,
                    'module'  => self::MODULE, 'priority' => WhatsAppFlow::P2,
                ] + ($email ? ['fallback' => ['channel' => 'email', 'payload' => $email]] : []), $slot);
            } elseif ($email) {
                $this->send('email', $email, $slot);
            }
        }
    }

    // ── Récapitulatifs et annonces ───────────────────────────────────────

    /** Tables des notifications regroupées présentes (migration passée) ? */
    public function digestReady(): bool
    {
        if (Cache::get('stage-digest-ready')) {
            return true;
        }
        $ok = Schema::hasTable('stage_digest_items') && Schema::hasTable('stage_report_broadcasts');
        if ($ok) {
            Cache::put('stage-digest-ready', true, 3600);
        }

        return $ok;
    }

    /**
     * Action d'un superviseur (« a validé le rapport de … ») : mise de côté
     * pour le récapitulatif de 17h45 aux responsables, qui peuvent revenir
     * sur chaque décision depuis la plateforme.
     */
    public function supervisorAction(User $by, string $what, ?StageRequest $req = null): void
    {
        $line = trim(($by->first_name ?? '') . ' ' . ($by->last_name ?? '')) . ' ' . $what;
        if ($this->digestReady()) {
            try {
                DB::table('stage_digest_items')->insert(['kind' => 'superviseur', 'line' => mb_substr($line, 0, 500), 'created_at' => now()]);

                return;
            } catch (\Throwable $e) {
                Log::warning('[Stages] Action de superviseur non mise de côté : envoi direct', ['error' => $e->getMessage()]);
            }
        }
        $this->toManagersGeneric('Action d\'un superviseur', [$line . '. Vous pouvez confirmer ou revenir sur cette décision.'], [],
            'stage-superviseur' . ($req ? ":{$req->reference}" : ''), $req ? $this->staffUrl($req) : null, $req?->reference);
    }

    /** Récapitulatif des actions des superviseurs (17h45, jours ouvrés). */
    public function sendSupervisorDigest(): int
    {
        if (!$this->digestReady()) {
            return 0;
        }
        $items = DB::table('stage_digest_items')->where('kind', 'superviseur')->orderBy('id')->get(['id', 'line']);
        if ($items->isEmpty()) {
            return 0;
        }
        $n = $items->count();
        $this->toManagersGeneric(
            "Actions des superviseurs aujourd'hui ({$n})",
            [$items->map(fn ($i) => '- ' . $i->line)->implode("\n"), 'Vous pouvez revenir sur chacune de ces décisions depuis la plateforme.'],
            [], 'stage-superviseur-recap', rtrim((string) config('app.url'), '/') . '/services/stages',
            null,
            true,
        );
        DB::table('stage_digest_items')->whereIn('id', $items->pluck('id'))->delete();

        return $n;
    }

    /**
     * Annonce à tous les stagiaires en cours et à tout le personnel du
     * module (WhatsApp cadencé ; email de secours ; jamais la nuit pour les
     * stagiaires, heures ouvrées pour le personnel).
     *
     * @param int[] $exceptInterns stagiaires déjà prévenus autrement
     */
    public function toEveryone(string $title, array $paragraphs, string $internUrl, string $staffUrl, string $context, array $exceptInterns = []): int
    {
        $today = BusinessHours::today()->toDateString();
        $interns = StageRequest::where('status', StageStatus::ACCEPTED)->whereNotNull('activated_at')
            ->where('date_fin', '>=', $today)->whereNotIn('id', $exceptInterns)->get();
        $at = BusinessHours::nextInternSlot();
        foreach ($interns as $r) {
            $greeting = 'Bonjour ' . trim($r->civilite . ' ' . $r->fullName()) . ',';
            $this->notifier->whatsapp(
                $r->whatsapp,
                WhatsAppText::compose($title, [$greeting, implode("\n\n", $paragraphs), "Ouvrir :\n{$internUrl}"]),
                "{$context}:{$r->reference}", self::MODULE, true,
                fallbackEmail: [
                    'to' => $r->email, 'to_name' => $r->fullName(), 'subject' => $title, 'view' => 'stages::emails.message',
                    'vars' => ['title' => $title, 'greeting' => $greeting, 'paragraphs' => $paragraphs, 'fields' => [],
                        'highlight' => null, 'highlightTitle' => null, 'ctaLabel' => 'Ouvrir', 'ctaUrl' => $internUrl],
                ],
                at: $at,
            );
        }
        $this->toStaff(StageAccess::managers()->concat(StageAccess::supervisors()), $title, $paragraphs, [], $context, $staffUrl, null, true);

        return $interns->count();
    }

    /**
     * Récapitulatif du personnel (10h, 13h, 17h45, jours ouvrés) : un seul
     * WhatsApp par personne, avec les notifications mises de côté depuis le
     * précédent. Les urgences n'y passent pas (toStaff avec $urgent).
     */
    public function sendStaffDigest(): int
    {
        if (!$this->digestReady()) {
            return 0;
        }

        $items = DB::table('stage_digest_items')->where('kind', 'like', self::STAFF_KIND . '%')
            ->orderBy('id')->get(['id', 'kind', 'line']);
        if ($items->isEmpty()) {
            return 0;
        }

        $ids = $items->map(fn ($i) => (int) substr($i->kind, strlen(self::STAFF_KIND)))->unique()->values();
        $users = DB::table('users')->whereIn('id', $ids)->whereNull('deleted_at')
            ->get(['id', 'email', 'phone', 'first_name', 'last_name'])->keyBy('id');
        $url = rtrim((string) config('app.url'), '/') . '/services/stages';

        $sent = 0;
        foreach ($items->groupBy('kind') as $kind => $group) {
            $user = $users->get((int) substr((string) $kind, strlen(self::STAFF_KIND)));
            if ($user) {
                $n = $group->count();
                $lines = $group->take(self::DIGEST_MAX_LINES)->map(fn ($i) => '- ' . $i->line)->implode("\n");
                if ($n > self::DIGEST_MAX_LINES) {
                    $lines .= "\n- et " . ($n - self::DIGEST_MAX_LINES) . ' autre(s) sur la plateforme';
                }
                $this->toStaff(collect([$user]), "Récapitulatif des stages ({$n})", [$lines], [], 'stage-recap', $url, null, true);
                $sent++;
            }
            DB::table('stage_digest_items')->whereIn('id', $group->pluck('id'))->delete();
        }

        return $sent;
    }

    /** Stage en cours d'après la date de fin enregistrée (sans date : en cours). */
    private function isOngoing(StageRequest $req): bool
    {
        if (empty($req->date_fin)) {
            return true;
        }

        return Carbon::parse($req->date_fin)->toDateString() >= BusinessHours::today()->toDateString();
    }

    /** Ligne du récapitulatif : titre, référence et début du message. */
    private function digestLine(string $title, array $paragraphs, ?string $reference): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', str_replace('*', '', (string) ($paragraphs[0] ?? ''))));
        $line = $title . ($reference ? " ({$reference})" : '') . ($text !== '' ? " : {$text}" : '');

        return mb_strlen($line) > self::DIGEST_LINE_MAX ? mb_substr($line, 0, self::DIGEST_LINE_MAX - 3) . '...' : $line;
    }

    /** Met une notification de côté pour le récapitulatif ; faux si impossible (envoi direct). */
    private function putInDigest(int $userId, string $line): bool
    {
        try {
            DB::table('stage_digest_items')->insert(['kind' => self::STAFF_KIND . $userId, 'line' => $line, 'created_at' => now()]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('[Stages] Notification non mise de côté : envoi direct', ['error' => $e->getMessage()]);

            return false;
        }
    }

    public function suiviUrl(StageRequest $req): string
    {
        return rtrim((string) config('app.frontend_url', config('app.url')), '/')
            . '/stage/suivi?ref=' . urlencode($req->reference);
    }

    /** Adresse d'une page de l'espace stagiaire (« /rapports », « /stage »…). */
    public function spaceUrl(string $path = ''): string
    {
        return rtrim((string) config('app.frontend_url', config('app.url')), '/') . '/espace-stagiaire' . $path;
    }

    public function staffUrl(StageRequest $req): string
    {
        return rtrim((string) config('app.url'), '/') . '/services/stages?ref=' . urlencode($req->reference);
    }

    /** Envoi immédiat, ou différé au prochain créneau ouvré. */
    private function send(string $channel, array $payload, ?\DateTimeInterface $slot): void
    {
        try {
            if ($slot === null) {
                SendNotificationJob::send($channel, $payload);
                return;
            }
            SendNotificationJob::dispatch($channel, $payload)->delay($slot);
        } catch (\Throwable $e) {
            Log::error('[Stages] Notification non programmée', ['channel' => $channel, 'error' => $e->getMessage()]);
        }
    }
}
