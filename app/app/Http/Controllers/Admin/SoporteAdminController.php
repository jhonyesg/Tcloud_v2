<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\RunsBackgroundCommands;
use App\Models\Soporte\TkClientUser;
use App\Models\User;
use App\Services\Soporte\MediumLinkService;
use App\Services\Soporte\MirrorSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;

/**
 * Administración del módulo de soporte (`/admin/soporte`).
 *
 * Es la superficie donde el operador DECLARA:
 *  - qué usuario de Tcloud ve el módulo (`tk_client_user`), y
 *  - qué medio de los tickets corresponde a qué `storage_providers`
 *    (`tk_medium_storage`).
 *
 * Ni el sync ni la UI de cliente escriben estas tablas. Y este controller no
 * escribe NUNCA en `tk_tickets`/`tk_messages`: esas son del espejo.
 *
 * La sugerencia por nombre existe, pero es TEXTO: el mapeo se crea con un
 * POST explícito. Precedente: `backup_folder_name` (`09 Redmas` ↔ `05_Redmas`
 * no se corresponden y sólo se declaran).
 */
class SoporteAdminController extends Controller
{
    use RunsBackgroundCommands;

    public function __construct(
        private readonly MediumLinkService $mediumLink,
        private readonly MirrorSyncService $sync
    ) {}

    public function index()
    {
        return view('admin.soporte', [
            'syncState' => $this->sync->freshness(),
        ]);
    }

    /**
     * Datos completos del panel: usuarios, mapeos, tickets alcanzables y
     * clientes remotos disponibles.
     */
    public function data(): JsonResponse
    {
        // ── Usuarios y su mapeo ────────────────────────────────────────
        $users = User::query()
            ->orderByRaw("CASE WHEN role = 'admin' THEN 1 ELSE 0 END")
            ->orderBy('username')
            ->get(['id', 'username', 'email', 'role', 'status']);

        $mappings = TkClientUser::query()
            ->get()
            ->groupBy('user_id');

        // Conteo de tickets por cliente, una sola query.
        $ticketsByClient = DB::table('tk_tickets')
            ->whereNotNull('client_code')
            ->selectRaw('client_code, count(*) as total')
            ->groupBy('client_code')
            ->pluck('total', 'client_code')
            ->all();

        // Estado de los chats por cliente, para explicar los ceros.
        $chatsByClient = DB::table('tk_chats')
            ->selectRaw('client_code, count(*) as chats, sum(message_count) as messages, min(last_sync_status) as status')
            ->groupBy('client_code')
            ->get()
            ->keyBy('client_code');

        // Solapamiento de catálogo físico: dos usuarios con acceso de lectura
        // al mismo storage. Informativo, no bloquea el mapeo (los tickets de
        // cada cliente son disjuntos).
        $storageOwners = DB::table('user_storages')
            ->whereIn('permissions', ['read', 'write', 'full'])
            ->selectRaw('storage_provider_id, array_agg(user_id) as users')
            ->groupBy('storage_provider_id')
            ->get()
            ->filter(fn ($r) => count($this->parsePgArray($r->users)) > 1);

        $overlapStorageIds = $storageOwners->pluck('storage_provider_id')->map(fn ($v) => (int) $v)->all();

        $rows = $users->map(function (User $u) use ($mappings, $ticketsByClient, $chatsByClient, $overlapStorageIds) {
            $rows = $mappings->get($u->id, collect());
            $codes = $rows->pluck('remote_code')->all();
            $enabled = $rows->where('enabled', true)->isNotEmpty();

            $tickets = 0;
            foreach ($codes as $code) {
                $tickets += (int) ($ticketsByClient[$code] ?? 0);
            }

            // Estado del chat del cliente mapeado: explica un cero.
            $chatStatus = [];
            foreach ($codes as $code) {
                $c = $chatsByClient->get($code);
                $chatStatus[] = [
                    'remote_code' => $code,
                    'chats' => (int) ($c->chats ?? 0),
                    'messages' => (int) ($c->messages ?? 0),
                    'status' => $c->status ?? null,
                ];
            }

            // Solapamiento: ¿algún storage de este usuario es compartido?
            $userStorages = DB::table('user_storages')
                ->where('user_id', $u->id)
                ->whereIn('permissions', ['read', 'write', 'full'])
                ->pluck('storage_provider_id')
                ->map(fn ($v) => (int) $v)
                ->all();

            $overlap = array_values(array_intersect($userStorages, $overlapStorageIds));

            return [
                'id' => $u->id,
                'username' => $u->username,
                'email' => $u->email,
                'role' => $u->role,
                'status' => $u->status,
                // El eje es el USUARIO; el código remoto es referencia técnica.
                'mappings' => $rows->map(fn ($m) => [
                    'id' => $m->id,
                    'remote_code' => $m->remote_code,
                    'enabled' => (bool) $m->enabled,
                    'note' => $m->note,
                    'updated_at' => $m->updated_at,
                ])->values(),
                'enabled' => $enabled,
                'tickets_reachable' => $tickets,
                'chat_status' => $chatStatus,
                'has_data' => $tickets > 0,
                'overlap_storages' => $overlap,
            ];
        });

        // ── Clientes remotos disponibles ───────────────────────────────
        $clients = DB::table('tk_clients')
            ->orderBy('name')
            ->get(['code', 'name', 'active'])
            ->map(fn ($c) => [
                'code' => $c->code,
                'name' => $c->name,
                'active' => (bool) $c->active,
                'tickets' => (int) ($ticketsByClient[$c->code] ?? 0),
            ]);

        return response()->json([
            'users' => $rows,
            'clients' => $clients,
            'unassigned_tickets' => (int) DB::table('tk_tickets')->whereNull('client_code')->count(),
            'sync' => $this->sync->freshness(),
        ]);
    }

    /**
     * Sugerencias de emparejamiento. SÓLO LECTURA: no crea ni modifica filas.
     *
     * Compara el `username` normalizado contra el `client.code` normalizado y
     * contra el `client.name`, y devuelve el motivo para que el operador
     * decida. Los dos casos que fallan por nombre (`siglo-data` para
     * `sigloprensa`) aparecen con su razón: el operador los declara a mano.
     */
    public function suggestions(): JsonResponse
    {
        $clients = DB::table('tk_clients')->get(['code', 'name']);
        $users = User::query()->where('role', 'user')->get(['id', 'username']);
        $mapped = TkClientUser::query()->pluck('remote_code', 'user_id')->all();

        $norm = fn (?string $s) => preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $s, 'UTF-8'));

        $out = [];

        foreach ($clients as $c) {
            $codeNorm = $norm($c->code);
            $nameNorm = $norm($c->name);

            $best = null;

            foreach ($users as $u) {
                $userNorm = $norm($u->username);

                $score = 0;
                $reason = null;

                if ($userNorm === $codeNorm) {
                    $score = 100;
                    $reason = 'nombre de usuario idéntico al código del cliente';
                } elseif ($userNorm === $nameNorm) {
                    $score = 95;
                    $reason = 'nombre de usuario idéntico al nombre del cliente';
                } elseif ($this->isNearMatch($userNorm, $codeNorm) || $this->isNearMatch($userNorm, $nameNorm)) {
                    $score = 60;
                    $reason = 'nombre muy parecido (sufijo o plural)';
                }

                if ($score > 0 && ($best === null || $score > $best['score'])) {
                    $best = [
                        'user_id' => $u->id,
                        'username' => $u->username,
                        'score' => $score,
                        'reason' => $reason,
                    ];
                }
            }

            $alreadyMappedTo = array_search($c->code, $mapped, true);

            $out[] = [
                'client_code' => $c->code,
                'client_name' => $c->name,
                'tickets' => (int) DB::table('tk_tickets')->where('client_code', $c->code)->count(),
                'suggested_user_id' => $best['user_id'] ?? null,
                'suggested_username' => $best['username'] ?? null,
                'reason' => $best['reason'] ?? 'sin coincidencia por nombre: declarar a mano',
                'score' => $best['score'] ?? 0,
                'already_mapped_to_user_id' => $alreadyMappedTo === false ? null : (int) $alreadyMappedTo,
            ];
        }

        // Orden de revisión: primero lo que ya está mapeado, después lo que
        // tiene sugerencia fuerte, y al final lo que necesita ojo humano.
        usort($out, function ($a, $b) {
            $am = $a['already_mapped_to_user_id'] !== null ? 1 : 0;
            $bm = $b['already_mapped_to_user_id'] !== null ? 1 : 0;
            if ($am !== $bm) {
                return $bm <=> $am;
            }

            return $b['score'] <=> $a['score'];
        });

        return response()->json([
            'suggestions' => $out,
            'note' => 'Las sugerencias son informativas. Ningún mapeo se escribe sin confirmación.',
        ]);
    }

    /**
     * Vínculos de medios declarados y pendientes.
     */
    public function media(): JsonResponse
    {
        return response()->json([
            'media' => $this->mediumLink->suggestions(),
            'storages' => DB::table('storage_providers')
                ->where('is_personal', false)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn ($s) => ['id' => (int) $s->id, 'name' => $s->name]),
        ]);
    }

    public function storeMediaLink(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'medium_norm' => 'required|string|max:200',
            'storage_provider_id' => 'required|integer|exists:storage_providers,id',
            'note' => 'nullable|string|max:255',
        ]);

        DB::table('tk_medium_storage')->upsert([
            [
                'medium_norm' => $validated['medium_norm'],
                'storage_provider_id' => (int) $validated['storage_provider_id'],
                'note' => $validated['note'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ], ['medium_norm'], ['storage_provider_id', 'note', 'updated_at']);

        $this->mediumLink->forget();

        Log::info('soporte.medium_link.saved', [
            'medium_norm' => $validated['medium_norm'],
            'storage_provider_id' => $validated['storage_provider_id'],
            'actor' => Session::get('user_id'),
        ]);

        return response()->json(['ok' => true]);
    }

    public function destroyMediaLink(string $mediumNorm): JsonResponse
    {
        DB::table('tk_medium_storage')->where('medium_norm', $mediumNorm)->delete();
        $this->mediumLink->forget();

        Log::info('soporte.medium_link.deleted', [
            'medium_norm' => $mediumNorm,
            'actor' => Session::get('user_id'),
        ]);

        return response()->json(['ok' => true]);
    }

    // =================================================================
    // Mapeos de usuario (la pieza central)
    // =================================================================

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'remote_code' => 'required|string|max:80',
            'enabled' => 'sometimes|boolean',
            // La nota es OBLIGATORIA al crear: un mapeo sin motivo es deuda
            // de auditoría. Los dos casos no obvios del sistema real
            // (`siglo-data` → `sigloprensa`) la necesitan.
            'note' => 'required|string|min:5|max:255',
        ]);

        if (!DB::table('tk_clients')->where('code', $validated['remote_code'])->exists()) {
            return response()->json([
                'error' => 'El cliente remoto no existe en el espejo.',
                'allowed' => DB::table('tk_clients')->pluck('code'),
            ], 422);
        }

        $mapping = TkClientUser::query()->updateOrCreate(
            [
                'user_id' => (int) $validated['user_id'],
                'remote_code' => $validated['remote_code'],
            ],
            [
                'enabled' => $request->boolean('enabled', true),
                'note' => $validated['note'],
                'created_by' => Session::get('user_id'),
            ]
        );

        Log::info('soporte.mapping.created', [
            'mapping_id' => $mapping->id,
            'user_id' => $mapping->user_id,
            'remote_code' => $mapping->remote_code,
            'note' => $mapping->note,
            'actor' => Session::get('user_id'),
        ]);

        return response()->json(['mapping' => $mapping], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $mapping = TkClientUser::query()->findOrFail($id);

        $validated = $request->validate([
            'enabled' => 'sometimes|boolean',
            'note' => 'sometimes|string|min:5|max:255',
        ]);

        $before = ['enabled' => $mapping->enabled, 'note' => $mapping->note];

        $mapping->fill(array_filter($validated, fn ($v) => $v !== null));
        $mapping->save();

        Log::info('soporte.mapping.updated', [
            'mapping_id' => $mapping->id,
            'user_id' => $mapping->user_id,
            'before' => $before,
            'after' => ['enabled' => $mapping->enabled, 'note' => $mapping->note],
            'actor' => Session::get('user_id'),
        ]);

        return response()->json(['mapping' => $mapping]);
    }

    public function destroy(int $id): JsonResponse
    {
        $mapping = TkClientUser::query()->findOrFail($id);

        Log::info('soporte.mapping.deleted', [
            'mapping_id' => $mapping->id,
            'user_id' => $mapping->user_id,
            'remote_code' => $mapping->remote_code,
            'actor' => Session::get('user_id'),
        ]);

        $mapping->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * Lanza `soporte:sync` en background y devuelve un runId para el polling.
     */
    public function sync(Request $request): JsonResponse
    {
        $runId = 'sop_' . bin2hex(random_bytes(6));
        $cacheKey = 'soporte:sync_run:' . $runId;

        cache()->put($cacheKey, [
            'status' => 'running',
            'started_at' => now()->toIso8601String(),
            'started_by' => Session::get('user_id'),
        ], now()->addHours(2));

        $full = $request->boolean('full', false);

        $cmd = 'php artisan soporte:sync' . ($full ? ' --full' : '');

        $ok = $this->execBackground(
            $cmd,
            'soporte-sync',
            storage_path('logs/soporte-sync.log'),
            $cacheKey
        );

        if (!$ok) {
            cache()->forget($cacheKey);

            return response()->json(['error' => 'No se pudo lanzar la sincronización.'], 500);
        }

        return response()->json(['runId' => $runId, 'full' => $full], 202);
    }

    public function syncStatus(string $runId): JsonResponse
    {
        $state = cache()->get('soporte:sync_run:' . $runId);

        if ($state === null) {
            return response()->json([
                'status' => 'unknown',
                'error' => 'Run no encontrado o expirado.',
            ], 404);
        }

        return response()->json([
            'run' => $state,
            'sync' => $this->sync->freshness(),
            'counts' => [
                'tickets' => DB::table('tk_tickets')->count(),
                'messages' => DB::table('tk_messages')->count(),
                'changes' => DB::table('tk_changes')->count(),
            ],
        ]);
    }

    // =================================================================
    // Helpers
    // =================================================================

    /**
     * Array de PostgreSQL (`{1,2,3}`) a PHP. `array_agg` devuelve texto, no
     * JSON, así que no se puede decodificar con json_decode.
     *
     * @return array<int, int>
     */
    private function parsePgArray(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        $trimmed = trim($raw, '{}');

        if ($trimmed === '') {
            return [];
        }

        return array_map('intval', explode(',', $trimmed));
    }

    private function isNearMatch(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }

        if (str_starts_with($a, $b) || str_starts_with($b, $a)) {
            return true;
        }

        // Plural/singular simple ("stakeholders" vs "stakeholder")
        $ra = rtrim($a, 's');
        $rb = rtrim($b, 's');

        return $ra !== '' && $ra === $rb;
    }
}
