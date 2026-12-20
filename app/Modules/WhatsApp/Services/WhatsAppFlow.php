<?php

namespace App\Modules\WhatsApp\Services;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * WhatsAppFlow - régulation commune de tous les envois WhatsApp de la file.
 *
 * - un seul envoi à la fois (verrou partagé entre workers et requêtes) ;
 * - écart minimal entre deux envois, avec une part aléatoire ;
 * - plafonds par minute, par heure et par jour : P2 et P3 n'utilisent que
 *   80 % des plafonds horaire et journalier, le reste est gardé pour P1 ;
 * - priorités : P1 la personne vient d'agir, P2 action d'un agent ou du
 *   système, P3 envoi de masse ;
 * - P3 ne part que dans le créneau du jour, recalculé automatiquement sur
 *   les heures où P1 est le plus faible (14 derniers jours) ;
 * - disjoncteur : un incident du pont suspend tout, puis la reprise se fait
 *   à 25 %, 50 % puis 100 % de la cadence. Un message en attente ne repart
 *   jamais plus vite pour rattraper le retard.
 *
 * Repères de prudence (communauté Baileys, WhatsApp ne publie aucune limite
 * pour ce cas) : 8 messages par minute, 200 par heure, 1 500 par jour.
 */
final class WhatsAppFlow
{
    public const P1 = 1;
    public const P2 = 2;
    public const P3 = 3;

    /** Attente minimale d'un message déclenché par un agent ou le système. */
    public const P2_DELAY_SECONDS = 900;

    private const MAX_PER_MINUTE = 8;
    private const MAX_PER_HOUR = 200;
    private const MAX_PER_DAY = 1500;
    private const LOW_PRIORITY_SHARE = 0.8;

    /** Écart entre deux envois en millisecondes, par priorité : [min, max]. */
    private const GAP_MS = [
        self::P1 => [6000, 9000],
        self::P2 => [8000, 12000],
        self::P3 => [12000, 18000],
    ];

    private const PAUSE_MIN_SECONDS = 120;
    private const PAUSE_MAX_SECONDS = 1800;
    private const RAMP_STEPS = [0.25, 0.5, 1.0];
    private const RAMP_UP_AFTER = 10;

    /** Créneau P3 : heures de début possibles, du lundi au samedi. */
    private const WINDOW_FIRST_HOUR = 8;
    private const WINDOW_LAST_HOUR = 17;
    private const WINDOW_SIZE = 6;
    private const WINDOW_DEFAULT = [9, 10, 11, 15, 16, 17];
    private const WINDOW_MIN_SAMPLE = 50;
    private const HISTORY_DAYS = 14;

    /** Fuseau des créneaux et des compteurs (heure du Bénin). */
    private const TZ = 'Africa/Porto-Novo';

    private const LOCK_KEY = 'wa-flow:send';
    private const LOCK_TTL = 150;

    /**
     * Demande le tour d'envoi.
     *
     * @return array{lock: ?Lock, wait: int} lock non nul : envoyer puis appeler
     *         finish() ; sinon attendre wait secondes avant de redemander.
     */
    public static function acquire(int $priority): array
    {
        $priority = self::normalize($priority);

        try {
            $lock = Cache::lock(self::LOCK_KEY, self::LOCK_TTL);
            if (!$lock->get()) {
                return ['lock' => null, 'wait' => random_int(2, 5)];
            }
        } catch (\Throwable $e) {
            Log::warning('[WhatsAppFlow] Verrou indisponible : envoi reporté', ['error' => $e->getMessage()]);
            return ['lock' => null, 'wait' => random_int(10, 30)];
        }

        try {
            $wait = self::waitFor($priority);
        } catch (\Throwable $e) {
            Log::warning('[WhatsAppFlow] Lecture du débit impossible : envoi reporté', ['error' => $e->getMessage()]);
            $wait = random_int(10, 30);
        }

        if ($wait > 0) {
            $lock->release();
            return ['lock' => null, 'wait' => $wait];
        }

        return ['lock' => $lock, 'wait' => 0];
    }

    /**
     * Fin du tour. $sent : messages réellement partis. $bridgeDown : incident
     * du pont (déconnexion, saturation) qui déclenche le disjoncteur.
     */
    public static function finish(Lock $lock, int $priority, int $sent, bool $bridgeDown): void
    {
        try {
            if ($sent > 0) {
                self::recordSent(self::normalize($priority), $sent);
            }
            if ($bridgeDown) {
                self::trip();
            }
        } catch (\Throwable $e) {
            Log::warning('[WhatsAppFlow] Suivi du débit non enregistré', ['error' => $e->getMessage()]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Envoi immédiat pour une action humaine qui attend le résultat (message
     * du secrétariat, par exemple). Attend son tour au plus $maxWaitSeconds en
     * respectant l'écart, les plafonds et le disjoncteur, puis envoie.
     * Renvoie null si le tour n'est pas venu à temps : l'appelant met alors
     * le message en file.
     *
     * @param  callable(): array{ok: bool, retryable: bool} $send
     * @return array{ok: bool, retryable: bool}|null
     */
    public static function sendNow(callable $send, int $maxWaitSeconds = 20): ?array
    {
        $deadline = time() + max(0, $maxWaitSeconds);

        while (true) {
            $turn = self::acquire(self::P1);
            if ($turn['lock'] !== null) {
                break;
            }
            if (time() + $turn['wait'] > $deadline) {
                return null;
            }
            sleep(max(1, $turn['wait']));
        }

        $res = ['ok' => false, 'retryable' => false];
        try {
            $res = $send();
        } finally {
            $ok = !empty($res['ok']);
            self::finish($turn['lock'], self::P1, $ok ? 1 : 0, !$ok && !empty($res['retryable']));
        }

        return $res;
    }

    /**
     * Réserve un créneau futur (message programmé ou remis en attente) : les
     * messages en attente restent étalés et ne reviennent jamais tous en même
     * temps. Renvoie le délai en millisecondes.
     */
    public static function reserveMs(int $priority, int $minDelayMs = 0): int
    {
        $priority = self::normalize($priority);
        [$min, $max] = self::GAP_MS[$priority];
        $key = "wa-flow:slot:{$priority}";

        try {
            return Cache::lock("{$key}:lock", 5)->block(3, function () use ($key, $min, $max, $minDelayMs) {
                $nowMs = self::nowMs();
                $slotMs = max($nowMs + $minDelayMs, (int) Cache::get($key, 0) + random_int($min, $max));
                Cache::put($key, $slotMs, now()->addDays(8));

                return max(0, $slotMs - $nowMs);
            });
        } catch (\Throwable $e) {
            return $minDelayMs + random_int(0, 60_000);
        }
    }

    /**
     * WhatsApp vient de se reconnecter : la pause du disjoncteur est levée
     * tout de suite ; la reprise reste progressive (25 %, 50 %, puis 100 %).
     */
    public static function resume(): void
    {
        try {
            Cache::forget('wa-flow:paused-until');
            Cache::put('wa-flow:ramp-step', 0, now()->addDay());
            Cache::put('wa-flow:streak', 0, now()->addDay());
        } catch (\Throwable $e) {
            Log::warning('[WhatsAppFlow] Reprise après reconnexion non enregistrée', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Heures de début du créneau des envois de masse : les heures où les
     * actions des personnes (P1) ont été les plus rares ces derniers jours.
     *
     * @return int[]
     */
    public static function window(): array
    {
        return Cache::remember('wa-flow:window', now()->addHours(6), function () {
            $hours = range(self::WINDOW_FIRST_HOUR, self::WINDOW_LAST_HOUR);
            $load = array_fill_keys($hours, 0);
            for ($d = 1; $d <= self::HISTORY_DAYS; $d++) {
                $day = now(self::TZ)->subDays($d)->format('Ymd');
                foreach ($hours as $h) {
                    $load[$h] += (int) Cache::get("wa-flow:p1:{$day}:{$h}", 0);
                }
            }

            if (array_sum($load) < self::WINDOW_MIN_SAMPLE) {
                return self::WINDOW_DEFAULT;
            }

            asort($load);
            $chosen = array_slice(array_keys($load), 0, self::WINDOW_SIZE);
            sort($chosen);

            return $chosen;
        });
    }

    // ── Interne ──────────────────────────────────────────────────────────────

    private static function waitFor(int $priority): int
    {
        $now = now(self::TZ);
        $ts = $now->getTimestamp();

        $pausedUntil = (int) Cache::get('wa-flow:paused-until', 0);
        if ($pausedUntil > $ts) {
            return $pausedUntil - $ts;
        }

        if ($priority === self::P3 && !self::inWindow($now)) {
            return self::secondsToWindow($now);
        }

        $share = $priority === self::P1 ? 1.0 : self::LOW_PRIORITY_SHARE;
        if (self::count('m', $now) >= self::MAX_PER_MINUTE) {
            return 61 - (int) $now->format('s');
        }
        if (self::count('h', $now) >= (int) floor(self::MAX_PER_HOUR * $share)) {
            return 3601 - ((int) $now->format('i') * 60 + (int) $now->format('s'));
        }
        if (self::count('d', $now) >= (int) floor(self::MAX_PER_DAY * $share)) {
            return $now->copy()->addDay()->startOfDay()->getTimestamp() - $ts + 1;
        }

        [$min, $max] = self::GAP_MS[$priority];
        $readyAtMs = (int) Cache::get('wa-flow:last-sent-ms', 0) + (int) (random_int($min, $max) / self::ramp());
        $nowMs = self::nowMs();

        return $readyAtMs > $nowMs ? (int) ceil(($readyAtMs - $nowMs) / 1000) : 0;
    }

    private static function recordSent(int $priority, int $sent): void
    {
        $now = now(self::TZ);
        Cache::put('wa-flow:last-sent-ms', self::nowMs(), now()->addDay());
        self::bump(self::bucketKey('m', $now), $sent, 180);
        self::bump(self::bucketKey('h', $now), $sent, 7200);
        self::bump(self::bucketKey('d', $now), $sent, 172800);
        if ($priority === self::P1) {
            self::bump('wa-flow:p1:' . $now->format('Ymd') . ':' . $now->format('G'), $sent, (self::HISTORY_DAYS + 1) * 86400);
        }

        // Reprise progressive après un incident.
        $last = count(self::RAMP_STEPS) - 1;
        $step = (int) Cache::get('wa-flow:ramp-step', $last);
        $streak = (int) Cache::get('wa-flow:streak', 0) + 1;
        if ($step < $last && $streak >= self::RAMP_UP_AFTER) {
            Cache::put('wa-flow:ramp-step', $step + 1, now()->addDay());
            $streak = 0;
        } elseif ($step >= $last && $streak >= self::RAMP_UP_AFTER * 3) {
            Cache::forget('wa-flow:pause-seconds');
            $streak = 0;
        }
        Cache::put('wa-flow:streak', $streak, now()->addDay());
    }

    private static function trip(): void
    {
        $pause = (int) min(self::PAUSE_MAX_SECONDS, max(self::PAUSE_MIN_SECONDS, (int) Cache::get('wa-flow:pause-seconds', 0) * 2));
        Cache::put('wa-flow:pause-seconds', $pause, now()->addDay());
        Cache::put('wa-flow:paused-until', now()->getTimestamp() + $pause, now()->addDay());
        Cache::put('wa-flow:ramp-step', 0, now()->addDay());
        Cache::put('wa-flow:streak', 0, now()->addDay());

        Log::warning("[WhatsAppFlow] Pont WhatsApp indisponible : envois suspendus {$pause} s, puis reprise progressive");
    }

    private static function ramp(): float
    {
        $last = count(self::RAMP_STEPS) - 1;
        $step = (int) Cache::get('wa-flow:ramp-step', $last);

        return self::RAMP_STEPS[max(0, min($step, $last))];
    }

    private static function inWindow(CarbonInterface $at): bool
    {
        return !$at->isSunday() && in_array((int) $at->format('G'), self::window(), true);
    }

    private static function secondsToWindow(CarbonInterface $now): int
    {
        $start = $now->copy()->startOfHour();
        for ($i = 1; $i <= 24 * 8; $i++) {
            $candidate = $start->copy()->addHours($i);
            if (self::inWindow($candidate)) {
                return $candidate->getTimestamp() - $now->getTimestamp() + random_int(0, 600);
            }
        }

        return 3600;
    }

    private static function bucketKey(string $unit, CarbonInterface $at): string
    {
        return "wa-flow:n:{$unit}:" . $at->format(match ($unit) {
            'm' => 'YmdHi',
            'h' => 'YmdH',
            default => 'Ymd',
        });
    }

    private static function count(string $unit, CarbonInterface $at): int
    {
        return (int) Cache::get(self::bucketKey($unit, $at), 0);
    }

    private static function bump(string $key, int $by, int $ttlSeconds): void
    {
        Cache::add($key, 0, $ttlSeconds);
        Cache::increment($key, $by);
    }

    private static function normalize(int $priority): int
    {
        return in_array($priority, [self::P1, self::P2, self::P3], true) ? $priority : self::P1;
    }

    private static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
