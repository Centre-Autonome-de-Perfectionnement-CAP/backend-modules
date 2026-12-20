<?php

namespace App\Modules\WhatsApp\Http\Controllers;

use App\Modules\Core\Jobs\SendNotificationJob;
use App\Modules\WhatsApp\Models\WaMessageLog;
use App\Modules\WhatsApp\Services\WhatsAppBridgeClient;
use App\Modules\WhatsApp\Services\WhatsAppFlow;
use App\Modules\WhatsApp\Services\WhatsAppProcessManager;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Endpoints admin du module WhatsApp.
 *
 * Accès : rôle 'admin' STRICT uniquement (décision utilisateur du 15/08/2026 -
 * pas de 'responsable-division' ici, contrairement à AdminDb).
 *
 * Pattern d'autorisation aligné sur le reste du projet (voir AdminTableController) :
 * middleware auth:sanctum au niveau route, vérification du rôle via assertAdmin()
 * DANS le contrôleur. Il n'existe pas de middleware "role:admin" dans ce projet,
 * on ne l'invente pas ici.
 *
 * QR / statut temps réel : pas d'infrastructure de broadcast (Reverb/Echo/Pusher)
 * configurée dans ce projet. Le Node pousse QR et statut vers webhookReceive()
 * ci-dessous, on les met en cache, et le frontend admin les récupère par polling
 * sur GET /admin/status (recommandé : toutes les 2-3s tant que status != connected).
 */
class WhatsAppAdminController extends Controller
{
    private const ALLOWED_ROLES = ['admin', 'responsable-division'];

    private const CACHE_QR       = 'wa:qr';
    private const CACHE_STATUS   = 'wa:status';
    private const CACHE_QR_TTL   = 120; // secondes - un QR Baileys expire vite de toute façon
    private const CACHE_STATUS_TTL = 300;

    public function __construct(
        private readonly WhatsAppBridgeClient $bridge,
        private readonly WhatsAppProcessManager $processManager,
    ) {
    }

    private function assertAdmin(Request $request): void
    {
        $user = $request->user();
        $slug = $user?->roles->first()?->slug;

        if (!$user || !in_array($slug, self::ALLOWED_ROLES, true)) {
            abort(403, 'Accès réservé aux administrateurs.');
        }
    }

    // ─── Onglet Connexion + QR Code (polling) ─────────────────────────────────

    public function status(Request $request): JsonResponse
    {
        $this->assertAdmin($request);

        $nodeUp = $this->processManager->isRunning();

        // Statut "live" via cache alimenté par le webhook Node (rapide, pas
        // d'appel HTTP synchrone au Node à chaque poll admin). Fallback sur un
        // appel direct si le cache est vide (ex: juste après redémarrage).
        $cached = Cache::get(self::CACHE_STATUS);

        if ($cached === null && $nodeUp) {
            $cached = $this->bridge->getStatus();
            Cache::put(self::CACHE_STATUS, $cached, self::CACHE_STATUS_TTL);
        }

        return response()->json([
            'node_running' => $nodeUp,
            'status'       => $cached['status'] ?? 'disconnected',
            // Le Node retourne { status, user: { id, name } }.
            // Le webhook "ready" pousse { status, phone, displayName }.
            // On normalise ici pour que le frontend reçoive toujours phone + display_name.
            'phone'        => $cached['phone']
                              ?? (isset($cached['user']['id'])
                                    ? explode(':', $cached['user']['id'])[0]
                                    : null),
            'display_name' => $cached['displayName']
                              ?? $cached['display_name']
                              ?? $cached['user']['name']
                              ?? null,
            'connected_at' => $cached['connectedAt'] ?? $cached['connected_at'] ?? null,
            // QR fourni uniquement si on n'est pas déjà connecté
            'qr' => ($cached['status'] ?? null) !== 'connected' ? Cache::get(self::CACHE_QR) : null,
        ]);
    }

    // ─── Onglet Déconnexion ────────────────────────────────────────────────────

    public function destroySession(Request $request): JsonResponse
    {
        $this->assertAdmin($request);

        $ok = $this->bridge->logoutSession();

        if ($ok) {
            Cache::forget(self::CACHE_STATUS);
            Cache::forget(self::CACHE_QR);
        }

        return response()->json(['success' => $ok]);
    }

    // ─── Onglets Messages envoyés / échoués ───────────────────────────────────

    /** Relance groupée : nombre maximal de messages remis en file par appel. */
    private const RETRY_MAX = 2000;

    /** File d'attente : jobs lus au plus, et lignes renvoyées à l'écran. */
    private const QUEUE_SCAN_MAX = 5000;
    private const QUEUE_LIST_MAX = 300;

    /** Sauvegarde des lignes retirées du journal (créée par le nettoyage du 20/12/2026). */
    private const LOG_BACKUP = 'wa_message_log_doublons';

    /**
     * Filtrable par statut, module et période (du / au, dates incluses,
     * date de mise en file du message).
     */
    public function messages(Request $request): JsonResponse
    {
        $this->assertAdmin($request);

        $perPage = max(1, min((int) $request->query('per_page', 25), 100));

        return response()->json(
            $this->filtered($request->query())
                ->select('wa_message_log.*')
                ->selectRaw('DATE(COALESCE(queued_at, created_at)) as day')
                ->orderByDesc('id')
                ->paginate($perPage)
        );
    }

    /** Nombre de messages par jour, mêmes filtres : sélection d'une journée entière. */
    public function days(Request $request): JsonResponse
    {
        $this->assertAdmin($request);

        $rows = $this->filtered($request->query())
            ->selectRaw('DATE(COALESCE(queued_at, created_at)) as day, COUNT(*) as total')
            ->groupBy('day')
            ->orderByDesc('day')
            ->limit(400)
            ->get();

        return response()->json($rows->map(fn ($r) => ['date' => (string) $r->day, 'total' => (int) $r->total])->values());
    }

    /**
     * Liste des modules distincts déjà présents dans le journal, avec
     * compteur - alimente le filtre déroulant du frontend admin.
     */
    public function modules(Request $request): JsonResponse
    {
        $this->assertAdmin($request);

        $modules = WaMessageLog::query()
            ->selectRaw('COALESCE(module, "inconnu") as module, COUNT(*) as total')
            ->groupBy('module')
            ->orderByDesc('total')
            ->get();

        return response()->json($modules);
    }

    // ─── Relances ──────────────────────────────────────────────────────────────

    /** Relance d'un message en échec : il repart par la file, en priorité P1. */
    public function retryMessage(Request $request, int $id): JsonResponse
    {
        $this->assertAdmin($request);

        $log = WaMessageLog::query()->findOrFail($id);
        $error = $this->requeue($log, WhatsAppFlow::P1, false);

        return response()->json(['success' => $error === null, 'error' => $error, 'message' => $log->fresh()]);
    }

    /**
     * Relance groupée des messages en échec (voir failedSelection()). Chaque
     * message repart par la file, espacé au rythme de WhatsAppFlow (P2) :
     * jamais tous d'un coup.
     */
    public function retryMany(Request $request): JsonResponse
    {
        $this->assertAdmin($request);

        $query = $this->failedSelection($request);
        if ($query === null) {
            return response()->json(['success' => false, 'error' => 'Aucun message sélectionné.'], 422);
        }

        $total = (clone $query)->count();
        $queued = 0;
        $reasons = [];
        foreach ($query->orderBy('id')->limit(self::RETRY_MAX)->get() as $log) {
            $error = $this->requeue($log, WhatsAppFlow::P2, true);
            if ($error === null) {
                $queued++;
            } else {
                $reasons[$error] = ($reasons[$error] ?? 0) + 1;
            }
        }

        Log::info('[WhatsApp] Relance groupée', [
            'by' => $request->user()?->id, 'queued' => $queued, 'skipped' => array_sum($reasons),
        ]);

        return response()->json([
            'success'   => true,
            'queued'    => $queued,
            'skipped'   => array_sum($reasons),
            'reasons'   => collect($reasons)->map(fn ($n, $r) => ['reason' => $r, 'total' => $n])->values(),
            'remaining' => max(0, $total - self::RETRY_MAX),
        ]);
    }

    /**
     * Suppression des messages en échec : même sélection que la relance
     * groupée. Les lignes retirées sont d'abord copiées dans la table de
     * sauvegarde du journal quand elle existe.
     */
    public function deleteMany(Request $request): JsonResponse
    {
        $this->assertAdmin($request);

        $query = $this->failedSelection($request);
        if ($query === null) {
            return response()->json(['success' => false, 'error' => 'Aucun message sélectionné.'], 422);
        }

        $total = (clone $query)->count();
        $ids = $query->orderBy('id')->limit(self::RETRY_MAX)->pluck('id')->all();
        $deleted = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            DB::transaction(function () use ($chunk, &$deleted) {
                if (Schema::hasTable(self::LOG_BACKUP)) {
                    $list = implode(',', array_map('intval', $chunk));
                    DB::statement('INSERT IGNORE INTO ' . self::LOG_BACKUP . " SELECT * FROM wa_message_log WHERE id IN ({$list})");
                }
                $deleted += WaMessageLog::query()->whereIn('id', $chunk)->where('status', 'failed')->delete();
            });
        }

        Log::info('[WhatsApp] Messages en échec supprimés', ['by' => $request->user()?->id, 'deleted' => $deleted]);

        return response()->json([
            'success'   => true,
            'deleted'   => $deleted,
            'remaining' => max(0, $total - self::RETRY_MAX),
        ]);
    }

    /**
     * Messages en échec visés par une action groupée : sélection (ids),
     * journées entières (days) ou tout ce qui correspond aux filtres (all),
     * avec les mêmes filtres module / période que la liste. Null si rien
     * n'est sélectionné.
     */
    private function failedSelection(Request $request): ?\Illuminate\Database\Eloquent\Builder
    {
        $data = $request->validate([
            'ids'    => ['sometimes', 'array', 'max:' . self::RETRY_MAX],
            'ids.*'  => ['integer', 'min:1'],
            'days'   => ['sometimes', 'array', 'max:400'],
            'days.*' => ['date_format:Y-m-d'],
            'all'    => ['sometimes', 'boolean'],
            'module' => ['nullable', 'string', 'max:100'],
            'from'   => ['nullable', 'date_format:Y-m-d'],
            'to'     => ['nullable', 'date_format:Y-m-d'],
        ]);

        $ids  = array_values(array_unique($data['ids'] ?? []));
        $days = array_values(array_unique($data['days'] ?? []));
        $all  = (bool) ($data['all'] ?? false);
        if (!$all && !$ids && !$days) {
            return null;
        }

        $query = $this->filtered(['status' => 'failed'] + $data);
        if (!$all) {
            $query->where(function ($q) use ($ids, $days) {
                if ($ids) {
                    $q->orWhereIn('id', $ids);
                }
                if ($days) {
                    $q->orWhereRaw(
                        'DATE(COALESCE(queued_at, created_at)) IN (' . implode(',', array_fill(0, count($days), '?')) . ')',
                        $days,
                    );
                }
            });
        }

        return $query;
    }

    /**
     * Remet un message en échec dans la file d'envoi. Le job réutilise sa
     * ligne du journal (wa_log_id) : pas de doublon, et un message déjà parti
     * n'est jamais renvoyé. Renvoie null si remis en file, sinon le motif.
     */
    private function requeue(WaMessageLog $log, int $priority, bool $spaced): ?string
    {
        if ($log->status !== 'failed') {
            return "Ce message n'est plus en échec.";
        }

        $isFile = ($log->media_type ?? 'text') !== 'text';
        if ($isFile) {
            $missing = !$log->file_disk || !$log->file_path
                ? "Document non conservé : ce message ne peut pas être renvoyé d'ici."
                : (!Storage::disk($log->file_disk)->exists($log->file_path)
                    ? 'Document introuvable sur le serveur : ce message ne peut pas être renvoyé.'
                    : null);
            if ($missing !== null) {
                $log->update(['last_error' => $missing]);

                return $missing;
            }
        }

        // Réservation atomique : un double clic ne remet jamais le message deux fois en file.
        $taken = WaMessageLog::query()->whereKey($log->id)->where('status', 'failed')
            ->update(['status' => 'queued', 'last_error' => null, 'updated_at' => now()]);
        if ($taken === 0) {
            return 'Ce message est déjà en cours de renvoi.';
        }

        $payload = [
            'phone'     => $log->recipient,
            'context'   => $log->context ?? '',
            'module'    => $log->module,
            'priority'  => $priority,
            'wa_log_id' => $log->id,
        ];
        $payload += $isFile
            ? ['disk' => $log->file_disk, 'path' => $log->file_path,
               'file_name' => $log->file_name ?: basename($log->file_path), 'caption' => $this->captionOf($log->message)]
            : ['message' => $log->message];

        try {
            $job = new SendNotificationJob($isFile ? 'whatsapp_file' : 'whatsapp', $payload);
            if ($spaced) {
                $job->delay(now()->addMilliseconds(WhatsAppFlow::reserveMs($priority)));
            }
            app(Dispatcher::class)->dispatch($job);
        } catch (\Throwable $e) {
            $error = 'Remise en file impossible, réessayez plus tard.';
            $log->update(['status' => 'failed', 'last_error' => $error]);
            Log::error('[WhatsApp] Remise en file impossible', ['id' => $log->id, 'error' => $e->getMessage()]);

            return $error;
        }

        return null;
    }

    /** Légende d'origine : la mention du document joint est rajoutée à l'envoi. */
    private function captionOf(?string $message): string
    {
        $text = trim((string) $message);
        $note = SendNotificationJob::FILE_NOTE;

        return str_ends_with($text, $note) ? rtrim(mb_substr($text, 0, mb_strlen($text) - mb_strlen($note))) : $text;
    }

    /**
     * Requête du journal filtrée : statut, module (« inconnu » = non
     * renseigné) et période sur la date de mise en file.
     */
    private function filtered(array $f): \Illuminate\Database\Eloquent\Builder
    {
        $query = WaMessageLog::query();
        if (in_array($f['status'] ?? null, ['queued', 'sending', 'sent', 'failed'], true)) {
            $query->where('status', $f['status']);
        }
        $module = $f['module'] ?? null;
        if (is_string($module) && $module !== '') {
            $module === 'inconnu' ? $query->whereNull('module') : $query->where('module', $module);
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            $date = $f[$key] ?? null;
            if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $query->whereRaw("DATE(COALESCE(queued_at, created_at)) {$op} ?", [$date]);
            }
        }

        return $query;
    }

    // ─── File d'attente ────────────────────────────────────────────────────────

    /**
     * Messages WhatsApp réellement en attente dans la file Laravel, avec leur
     * priorité : P1 la personne vient d'agir, P2 action d'un agent ou du
     * système (et relances), P3 envoi de masse.
     */
    public function queue(Request $request): JsonResponse
    {
        $this->assertAdmin($request);

        $items = $this->pendingJobs();
        $counts = ['p1' => 0, 'p2' => 0, 'p3' => 0];
        foreach ($items as $item) {
            $counts['p' . $item['priority']]++;
        }
        $priority = (int) $request->query('priority', 0);
        if (in_array($priority, [1, 2, 3], true)) {
            $items = array_values(array_filter($items, fn ($i) => $i['priority'] === $priority));
        }

        return response()->json([
            'counts'    => $counts,
            'total'     => array_sum($counts),
            'items'     => array_slice($items, 0, self::QUEUE_LIST_MAX),
            'truncated' => count($items) > self::QUEUE_LIST_MAX,
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function pendingJobs(): array
    {
        $rows = DB::table(config('queue.connections.database.table', 'jobs'))
            ->where('payload', 'like', '%SendNotificationJob%')
            ->orderBy('available_at')
            ->orderBy('id')
            ->limit(self::QUEUE_SCAN_MAX)
            ->get(['id', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at']);

        $items = [];
        foreach ($rows as $row) {
            $job = SendNotificationJob::fromQueuePayload((string) $row->payload);
            if (!$job || !str_starts_with($job->channel, 'whatsapp')) {
                continue;
            }
            $p = $job->payload;
            $isFile = $job->channel === 'whatsapp_file';
            $priority = (int) ($p['priority'] ?? WhatsAppFlow::P1);
            $items[] = [
                'id'           => (int) $row->id,
                'priority'     => in_array($priority, [1, 2, 3], true) ? $priority : WhatsAppFlow::P1,
                'recipient'    => (string) ($p['phone'] ?? ''),
                'module'       => $p['module'] ?? null,
                'context'      => $p['context'] ?? null,
                'message'      => (string) ($isFile ? ($p['caption'] ?? '') : ($p['message'] ?? '')),
                'file_name'    => $isFile ? ($p['file_name'] ?? null) : null,
                'is_retry'     => !empty($p['wa_log_id']),
                'attempts'     => (int) $row->attempts,
                'sending'      => $row->reserved_at !== null,
                'available_at' => Carbon::createFromTimestamp((int) $row->available_at)->toIso8601String(),
                'created_at'   => Carbon::createFromTimestamp((int) $row->created_at)->toIso8601String(),
            ];
        }

        return $items;
    }

    // ─── Onglet Statistiques ───────────────────────────────────────────────────

    /**
     * Chiffres réels : un message = une ligne du journal (les nouveaux essais
     * mettent à jour la même ligne) ; « En file » = messages réellement en
     * attente dans la file Laravel.
     */
    public function stats(Request $request): JsonResponse
    {
        $this->assertAdmin($request);

        $byPriority = ['p1' => 0, 'p2' => 0, 'p3' => 0];
        foreach ($this->pendingJobs() as $item) {
            $byPriority['p' . $item['priority']]++;
        }
        $queued  = array_sum($byPriority);
        $sending = WaMessageLog::where('status', 'sending')->count();
        $sent    = WaMessageLog::where('status', 'sent')->count();
        $failed  = WaMessageLog::where('status', 'failed')->count();

        return response()->json([
            'queued'      => $queued,
            'sending'     => $sending,
            'sent'        => $sent,
            'failed'      => $failed,
            'total'       => $queued + $sending + $sent + $failed,
            'by_priority' => $byPriority,
            'by_module'   => WaMessageLog::query()
                ->whereIn('status', ['sent', 'failed'])
                ->selectRaw('COALESCE(module, "inconnu") as module')
                ->selectRaw('SUM(CASE WHEN status = "sent" THEN 1 ELSE 0 END) as sent')
                ->selectRaw('SUM(CASE WHEN status = "failed" THEN 1 ELSE 0 END) as failed')
                ->selectRaw('COUNT(*) as total')
                ->groupBy('module')
                ->orderByDesc('total')
                ->get(),
        ]);
    }

    // ─── Webhook interne (Node → Laravel) ─────────────────────────────────────

    /**
     * Reçu depuis le Node à chaque changement d'état (qr, ready, logged_out,
     * status_update). Pas de auth:sanctum ici (le Node n'est pas un utilisateur
     * Sanctum) : protégé par le même WHATSAPP_BRIDGE_API_KEY que le sens
     * Laravel → Node, réutilisé tel quel pour rester sur "un seul secret".
     *
     * Le Node n'appelle cette route qu'en loopback (127.0.0.1), jamais exposée
     * publiquement au-delà de ce que le reverse proxy autorise déjà pour /api.
     */
    public function webhookReceive(Request $request): JsonResponse
    {
        $expected = (string) config('services.whatsapp_bridge.api_key', '');
        $provided = (string) $request->header('X-Api-Key', '');

        if ($expected !== '' && !hash_equals($expected, $provided)) {
            Log::warning('[WhatsApp] Webhook interne rejeté - clé API invalide');
            abort(401);
        }

        $event   = $request->input('event');
        $payload = $request->input('payload', []);

        if ($event === 'ready') {
            // Reconnecté : les messages en attente repartent sans attendre la fin de la pause.
            WhatsAppFlow::resume();
        }

        match ($event) {
            'qr' => Cache::put(self::CACHE_QR, $payload['qr'] ?? null, self::CACHE_QR_TTL),

            'ready', 'status_update' => Cache::put(self::CACHE_STATUS, [
                'status'      => $payload['status'] ?? 'connected',
                'phone'       => $payload['phone'] ?? null,
                'displayName' => $payload['displayName'] ?? null,
                'connectedAt' => $payload['connectedAt'] ?? now()->toIso8601String(),
            ], self::CACHE_STATUS_TTL),

            'logged_out' => [
                Cache::forget(self::CACHE_QR),
                Cache::put(self::CACHE_STATUS, ['status' => 'disconnected'], self::CACHE_STATUS_TTL),
            ],

            default => Log::info("[WhatsApp] Événement webhook non géré : {$event}"),
        };

        return response()->json(['received' => true]);
    }

    // ─── Fichier interne (Node → Laravel, téléchargement) ──────────────────────

    /**
     * Le Node appelle cette route en loopback pour télécharger un fichier
     * avant de l'envoyer à WhatsApp. Protégée par un token opaque à usage
     * temporaire (10 min) généré par WhatsAppBridgeClient::sendFile() -
     * pas de auth:sanctum (le Node n'est pas un utilisateur), pas de
     * config supplémentaire nécessaire côté disque (fonctionne avec
     * n'importe quel disque Laravel : local, s3...).
     */
    public function serveInternalFile(Request $request, string $token): StreamedResponse
    {
        $entry = Cache::get("wa:file-token:{$token}");

        if (!$entry) {
            abort(404, 'Lien de fichier expiré ou invalide.');
        }

        [$disk, $path] = [$entry['disk'], $entry['path']];

        if (!Storage::disk($disk)->exists($path)) {
            abort(404, 'Fichier introuvable.');
        }

        return Storage::disk($disk)->response($path);
    }
}
