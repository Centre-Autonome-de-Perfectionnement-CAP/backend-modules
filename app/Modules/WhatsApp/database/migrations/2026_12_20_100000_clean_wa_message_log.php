<?php

use App\Modules\Core\Jobs\SendNotificationJob;
use App\Modules\WhatsApp\Services\WhatsAppBridgeClient;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Nettoyage ponctuel du journal WhatsApp : une ligne par message.
 *
 * Jusqu'ici, chaque essai créait une ligne (6 échecs puis un envoi = 7
 * lignes) et une relance manuelle en ajoutait une autre : les statistiques
 * et la liste des échecs étaient faussées. Les lignes d'un même message
 * (même destinataire, même texte, même référence, même fichier, moins de
 * 24 h d'écart) sont regroupées :
 *  - message parti : on garde la première ligne « envoyé » ;
 *  - jamais parti : on garde la dernière ligne, avec sa vraie erreur.
 * Les autres lignes sont copiées dans wa_message_log_doublons avant d'être
 * retirées du journal (rien n'est perdu).
 *
 * Avant le regroupement : les envois « en cours » figés depuis plus d'une
 * heure passent en échec, et les WhatsApp abandonnés par la file (table
 * failed_jobs, sans aucune ligne au journal) y sont ajoutés en échec pour
 * pouvoir être relancés.
 *
 * MySQL uniquement (données de test et de production).
 */
return new class extends Migration
{
    private const BACKUP = 'wa_message_log_doublons';
    private const SAME_MESSAGE_SECONDS = 86400;
    private const STALE_SENDING_MINUTES = 60;
    private const FAILED_JOBS_MAX = 5000;

    public function up(): void
    {
        if (!Schema::hasTable('wa_message_log') || DB::getDriverName() !== 'mysql') {
            return;
        }
        if (!Schema::hasTable(self::BACKUP)) {
            DB::statement('CREATE TABLE ' . self::BACKUP . ' LIKE wa_message_log');
        }

        $stale = DB::table('wa_message_log')
            ->where('status', 'sending')
            ->where('updated_at', '<', now()->subMinutes(self::STALE_SENDING_MINUTES))
            ->update(['status' => 'failed', 'last_error' => 'Envoi interrompu', 'updated_at' => now()]);

        $imported = $this->importAbandoned();
        [$removed, $kept] = $this->mergeDuplicates();

        $summary = "Journal WhatsApp : {$stale} envoi(s) figé(s) passé(s) en échec, {$imported} message(s) abandonné(s) ajouté(s), "
            . "{$removed} ligne(s) en double retirée(s) (copiées dans " . self::BACKUP . "), {$kept} message(s) regroupé(s).";
        Log::info('[WhatsApp] ' . $summary);
        echo $summary . PHP_EOL;
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::BACKUP)) {
            return;
        }
        DB::statement('INSERT IGNORE INTO wa_message_log SELECT * FROM ' . self::BACKUP);
        Schema::drop(self::BACKUP);
    }

    /** WhatsApp abandonnés par la file sans trace au journal : ajoutés en échec. */
    private function importAbandoned(): int
    {
        if (!Schema::hasTable('failed_jobs')) {
            return 0;
        }
        $rows = DB::table('failed_jobs')
            ->where('payload', 'like', '%SendNotificationJob%')
            ->orderBy('id')
            ->limit(self::FAILED_JOBS_MAX)
            ->get(['payload', 'failed_at']);

        $bridge = app(WhatsAppBridgeClient::class);
        $count = 0;
        foreach ($rows as $row) {
            $job = SendNotificationJob::fromQueuePayload((string) $row->payload);
            if (!$job || !str_starts_with($job->channel, 'whatsapp') || !empty($job->payload['wa_log_id'])) {
                continue;
            }
            $p = $job->payload;
            $isFile = $job->channel === 'whatsapp_file';
            $raw = (string) ($p['phone'] ?? '');
            $normalized = $raw !== '' ? $bridge->normalizePhone($raw) : null;
            $phone = $normalized ? ltrim($normalized, '+') : preg_replace('/\D/', '', $raw);
            if ($phone === '') {
                continue;
            }
            $at = $row->failed_at ? Carbon::parse($row->failed_at) : now();
            DB::table('wa_message_log')->insert([
                'recipient'  => $phone,
                'message'    => (string) ($isFile ? ($p['caption'] ?? '') : ($p['message'] ?? '')),
                'context'    => $p['context'] ?? null,
                'module'     => $p['module'] ?? null,
                'file_name'  => $isFile ? ($p['file_name'] ?? basename((string) ($p['path'] ?? ''))) : null,
                'media_type' => $isFile ? 'document' : 'text',
                'file_disk'  => $isFile ? ($p['disk'] ?? 'public') : null,
                'file_path'  => $isFile ? ($p['path'] ?? null) : null,
                'status'     => 'failed',
                'attempts'   => 0,
                'last_error' => "Abandonné : WhatsApp indisponible pendant tout le délai d'envoi",
                'queued_at'  => $at,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            $count++;
        }

        return $count;
    }

    /** @return array{0: int, 1: int} lignes retirées, messages regroupés */
    private function mergeDuplicates(): array
    {
        $groups = [];
        DB::table('wa_message_log')
            ->select(['id', 'recipient', 'context', 'file_name', 'message', 'status', 'attempts', 'queued_at', 'created_at'])
            ->orderBy('id')
            ->chunk(1000, function ($rows) use (&$groups) {
                foreach ($rows as $r) {
                    $key = implode('|', [$r->recipient, (string) $r->context, (string) $r->file_name, md5((string) $r->message)]);
                    $groups[$key][] = [
                        'id'       => (int) $r->id,
                        'status'   => (string) $r->status,
                        'attempts' => (int) $r->attempts,
                        'at'       => strtotime((string) ($r->queued_at ?? $r->created_at)) ?: 0,
                    ];
                }
            });

        $remove = [];
        $kept = 0;
        foreach ($groups as $rows) {
            if (count($rows) < 2) {
                continue;
            }
            foreach ($this->clusters($rows) as $cluster) {
                if (count($cluster) < 2) {
                    continue;
                }
                $keep = $this->pick($cluster);
                foreach ($cluster as $row) {
                    if ($row['id'] !== $keep['id']) {
                        $remove[] = $row['id'];
                    }
                }
                DB::table('wa_message_log')->where('id', $keep['id'])->update([
                    'attempts'  => max($keep['attempts'], count($cluster)),
                    'queued_at' => Carbon::createFromTimestamp(min(array_column($cluster, 'at'))),
                ]);
                $kept++;
            }
        }

        foreach (array_chunk($remove, 500) as $ids) {
            DB::transaction(function () use ($ids) {
                $list = implode(',', array_map('intval', $ids));
                DB::statement('INSERT IGNORE INTO ' . self::BACKUP . " SELECT * FROM wa_message_log WHERE id IN ({$list})");
                DB::table('wa_message_log')->whereIn('id', $ids)->delete();
            });
        }

        return [count($remove), $kept];
    }

    /** Lignes d'un même message : moins de 24 h depuis la première. */
    private function clusters(array $rows): array
    {
        usort($rows, fn ($a, $b) => [$a['at'], $a['id']] <=> [$b['at'], $b['id']]);
        $clusters = [];
        $current = [];
        $start = 0;
        foreach ($rows as $row) {
            if ($current && $row['at'] - $start > self::SAME_MESSAGE_SECONDS) {
                $clusters[] = $current;
                $current = [];
            }
            if (!$current) {
                $start = $row['at'];
            }
            $current[] = $row;
        }
        if ($current) {
            $clusters[] = $current;
        }

        return $clusters;
    }

    /** Ligne gardée : le premier envoi réussi, sinon un envoi en cours, sinon le dernier échec. */
    private function pick(array $cluster): array
    {
        foreach ($cluster as $row) {
            if ($row['status'] === 'sent') {
                return $row;
            }
        }
        foreach (array_reverse($cluster) as $row) {
            if (in_array($row['status'], ['queued', 'sending'], true)) {
                return $row;
            }
        }

        return end($cluster);
    }
};
