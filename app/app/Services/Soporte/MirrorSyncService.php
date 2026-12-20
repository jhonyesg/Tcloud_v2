<?php

namespace App\Services\Soporte;

use App\Models\Soporte\TkChat;
use App\Models\Soporte\TkClient;
use App\Models\Soporte\TkTicket;
use App\Models\Soporte\TkSyncState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Motor del espejo: replica el microservicio de tickets en PostgreSQL local.
 *
 * CONTRATO (spec `mirror-sync`):
 *  1. El request nunca llama al origen. Sólo este servicio lo hace, y sólo
 *     desde `soporte:sync` o desde el endpoint administrativo de estado.
 *  2. SOLO LECTURA hacia el origen. Ningún método emite POST/PATCH/DELETE.
 *  3. La huella (`/admin/sync/status`, ~20 ms) decide si vale la pena
 *     descargar. Sin cambios, la corrida termina sin tocar nada.
 *  4. Una falla del origen NO borra el espejo: se registra y el módulo sigue
 *     sirviendo el último estado bueno.
 *
 * Costo real medido (2026-11-26, espejo vacío):
 *   tickets 4 páginas / 1,3 s · mensajes 29 páginas / 1,3 s · bitácora 0,2 s
 *   → sync completo ~2,8 s. Con huella igual, 0 descargas.
 *
 * ORDEN DE SINCRONIZACIÓN (importa):
 *   clients → chats (necesita el mapa code/id) → tickets (necesita el mapa
 *   chat_id → client_code) → messages → ticket_messages (deriva de
 *   `source_message_ids` ya descargado) → changes → vocabulary.
 */
class MirrorSyncService
{
    public function __construct(
        private readonly TicketsApiClient $api,
        private readonly MediumLinkService $mediumLink
    ) {}

    // =================================================================
    // Huella
    // =================================================================

    /**
     * Huella barata del origen. Se compone de los totales globales MÁS el
     * estado por chat, porque un total igual puede esconder un chat que
     * cambió (p. ej. uno que pasó de `ok` a `truncado`).
     *
     * Devuelve `['hash' => string, 'raw' => array]`.
     */
    public function fingerprint(): array
    {
        $status = $this->api->syncStatus();

        $cobertura = $status['cobertura'] ?? [];
        $chats = $status['chats'] ?? [];
        $revision = $status['revision'] ?? [];

        // Orden estable por chat_id: si el origen devolviera el array en otro
        // orden, la huella no debe cambiar.
        usort($chats, fn ($a, $b) => strcmp((string) ($a['chat_id'] ?? ''), (string) ($b['chat_id'] ?? '')));

        $parts = [
            'desde' => $cobertura['desde'] ?? null,
            'hasta' => $cobertura['hasta'] ?? null,
            'mensajes' => $cobertura['mensajes'] ?? null,
            'tickets' => $cobertura['tickets'] ?? null,
            'consultas' => $cobertura['consultas'] ?? null,
            // Reclasificar un ticket o editar la taxonomía no cambia los
            // conteos; la revisión (max(updated_at) + versión de taxonomía)
            // hace visible ese cambio en sitio.
            'tickets_updated_at' => $revision['tickets_updated_at'] ?? null,
            'taxonomy_version' => $revision['taxonomy_version'] ?? null,
        ];

        foreach ($chats as $c) {
            $parts['chats'][] = [
                'chat_id' => $c['chat_id'] ?? null,
                'messages' => $c['message_count'] ?? null,
                'tickets' => $c['tickets'] ?? null,
                'status' => $c['last_sync_status'] ?? null,
            ];
        }

        return [
            'hash' => hash('sha256', json_encode($parts, JSON_UNESCAPED_UNICODE)),
            'raw' => $status,
        ];
    }

    // =================================================================
    // Orquestación
    // =================================================================

    /**
     * Ejecuta una corrida.
     *
     * @param  bool  $full     ignora la huella y descarga todo
     * @param  bool  $dryRun   reporta sin escribir
     * @param  array<string>|null  $only  limita a: clients, chats, tickets,
     *                                    messages, changes, vocabulary
     * @return array{status: string, fingerprint_changed: bool, counts: array, duration_ms: int, warnings: array}
     */
    public function run(bool $full = false, bool $dryRun = false, ?array $only = null): array
    {
        $startedAt = microtime(true);
        $warnings = [];
        $counts = [];

        // 1. Huella
        try {
            $fp = $this->fingerprint();
        } catch (Throwable $e) {
            return $this->fail($e, $startedAt, $dryRun);
        }

        $previous = TkSyncState::query()->find(1);
        $previousHash = $previous?->fingerprint;
        $changed = $full || $previousHash !== $fp['hash'];

        if (!$changed) {
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

            if (!$dryRun) {
                $this->recordState('unchanged', $fp['hash'], $durationMs, null, null);
            }

            return [
                'status' => 'unchanged',
                'fingerprint_changed' => false,
                'counts' => [],
                'duration_ms' => $durationMs,
                'warnings' => [],
            ];
        }

        if ($dryRun) {
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

            return [
                'status' => 'dry-run',
                'fingerprint_changed' => true,
                'counts' => $this->previewCounts($fp['raw']),
                'duration_ms' => $durationMs,
                'warnings' => [],
            ];
        }

        // 2. Descarga
        $pendingLinks = [];

        try {
            $want = fn (string $k) => $only === null || in_array($k, $only, true);

            if ($want('clients')) {
                $counts['clients'] = $this->syncClients();
            }

            if ($want('chats') || $want('tickets')) {
                $counts['chats'] = $this->syncChats();
            }

            if ($want('tickets')) {
                $counts['tickets'] = $this->syncTickets($warnings, $pendingLinks);
            }

            if ($want('messages')) {
                $counts['messages'] = $this->syncMessages($fp['raw'], $warnings);
            }

            // El vínculo ticket↔mensaje se materializa desde
            // `source_message_ids` ya descargado: sin endpoint ni descarga
            // adicional.
            if ($want('tickets') && $pendingLinks !== []) {
                $counts['ticket_messages'] = $this->syncTicketMessages($pendingLinks);
            }

            if ($want('changes')) {
                $counts['changes'] = $this->syncChanges();
            }

            if ($want('vocabulary')) {
                $counts['vocabulary'] = $this->syncVocabulary();
            }

            // Reintento de correcciones manuales que no llegaron al origen.
            // Va al final: si el sync trae datos nuevos y el operador corrigió
            // un tiempo, la corrección se empuja sin que él haga nada. Es la
            // razón por la que `sync_pending` existe: no perder trabajo manual
            // porque el microservicio estaba caído.
            if ($want('tickets')) {
                try {
                    $retry = app(\App\Services\Soporte\TicketCorrectionService::class)->retryPending();
                    if ($retry['attempted'] > 0) {
                        $counts['ack_retries'] = $retry;
                    }
                } catch (Throwable $e) {
                    // Un fallo del reintento no invalida el sync: los datos ya
                    // se descargaron y el espejo está bien.
                    $warnings[] = 'Reintento de correcciones falló: ' . $e->getMessage();
                    Log::warning('soporte.sync.ack_retry_failed', ['error' => $e->getMessage()]);
                }
            }
        } catch (Throwable $e) {
            return $this->fail($e, $startedAt, false, $fp['hash'], $counts, $warnings);
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
        $this->recordState('ok', $fp['hash'], $durationMs, null, $counts);

        return [
            'status' => 'ok',
            'fingerprint_changed' => true,
            'counts' => $counts,
            'duration_ms' => $durationMs,
            'warnings' => $warnings,
        ];
    }

    // =================================================================
    // Entidades
    // =================================================================

    /**
     * Clientes. Mapa `remote_id => code` que usan los chats.
     *
     * @return array{upserted: int, map: array<int,string>}
     */
    public function syncClients(): array
    {
        $items = $this->api->clients();

        if (empty($items)) {
            return ['upserted' => 0, 'map' => []];
        }

        $now = now();
        $rows = [];
        $map = [];

        foreach ($items as $c) {
            $code = (string) ($c['code'] ?? '');
            if ($code === '') {
                continue;
            }

            $remoteId = isset($c['id']) ? (int) $c['id'] : null;
            if ($remoteId !== null) {
                $map[$remoteId] = $code;
            }

            $rows[] = [
                'remote_id' => $remoteId,
                'code' => $code,
                'name' => (string) ($c['name'] ?? $code),
                'description' => $c['description'] ?? null,
                'color' => $c['color'] ?? null,
                'active' => (bool) ($c['active'] ?? true),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows) {
            DB::table('tk_clients')->upsert(
                $rows,
                ['code'],
                ['remote_id', 'name', 'description', 'color', 'active', 'updated_at']
            );
        }

        return ['upserted' => count($rows), 'map' => $map];
    }

    /**
     * Consultas/chats. `client_code` se resuelve con el mapa de clientes
     * porque el origen devuelve `client_id` numérico y el espejo guarda el
     * `code` estable.
     *
     * IMPORTANTE: se usa `/catalog.consultas`, NO `/admin/chats`. El segundo
     * NO devuelve `client_id` (verificado: 8 de 8 chats con `client_id = None`),
     * así que usarlo dejaría TODOS los tickets sin dueño. `/catalog.consultas`
     * sí trae `client_id` + `client_name` por chat.
     */
    public function syncChats(): int
    {
        $catalog = $this->api->catalog();
        $items = $catalog['consultas'] ?? [];

        if (empty($items)) {
            return 0;
        }

        // Mapa remote_id => code, leído del espejo (ya sincronizado o de una
        // corrida previa). No se depende del orden de llamadas.
        $clientMap = DB::table('tk_clients')
            ->whereNotNull('remote_id')
            ->pluck('code', 'remote_id')
            ->all();

        $now = now();
        $rows = [];

        foreach ($items as $c) {
            $chatId = (string) ($c['chat_id'] ?? '');
            if ($chatId === '') {
                continue;
            }

            $remoteClientId = isset($c['client_id']) ? (int) $c['client_id'] : null;
            $clientCode = $remoteClientId !== null ? ($clientMap[$remoteClientId] ?? null) : null;

            $rows[] = [
                'remote_id' => isset($c['id']) ? (int) $c['id'] : null,
                'chat_id' => $chatId,
                'name' => (string) ($c['name'] ?? $chatId),
                'description' => $c['description'] ?? null,
                'client_code' => $clientCode,
                'press_dominant' => (bool) ($c['press_dominant'] ?? false),
                'include_in_dashboard' => (bool) ($c['include_in_dashboard'] ?? true),
                'message_count' => (int) ($c['message_count'] ?? 0),
                'last_sync_status' => $c['last_sync_status'] ?? null,
                'last_message_at' => $c['last_message_at'] ?? null,
                'last_synced_at' => $c['last_synced_at'] ?? null,
                'last_error' => $c['last_error'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows) {
            DB::table('tk_chats')->upsert(
                $rows,
                ['chat_id'],
                [
                    'remote_id', 'name', 'description', 'client_code',
                    'press_dominant', 'include_in_dashboard', 'message_count',
                    'last_sync_status', 'last_message_at', 'last_synced_at',
                    'last_error', 'updated_at',
                ]
            );
        }

        // Los chats que el origen tiene configurados pero no expone en
        // `/catalog` se rellenan con `/admin/chats` (sin `client_id`), para
        // que el listado del panel los muestre igual.
        $this->fillChatsMissingClient($clientMap);

        return count($rows);
    }

    /**
     * Rellena con `/admin/chats` los chats que `/catalog` no trajo.
     *
     * `/admin/chats` NO expone `client_id`, así que estas filas quedan sin
     * `client_code` hasta que `/catalog` las incluya. Es preferible que un
     * chat exista sin dueño (y el panel lo señale) a que no exista.
     */
    private function fillChatsMissingClient(array $clientMap): void
    {
        $known = DB::table('tk_chats')->pluck('chat_id')->all();
        $items = $this->api->chats();

        if (empty($items)) {
            return;
        }

        $now = now();
        $rows = [];

        foreach ($items as $c) {
            $chatId = (string) ($c['chat_id'] ?? '');
            if ($chatId === '' || in_array($chatId, $known, true)) {
                continue;
            }

            $remoteClientId = isset($c['client_id']) ? (int) $c['client_id'] : null;
            $clientCode = $remoteClientId !== null ? ($clientMap[$remoteClientId] ?? null) : null;

            $rows[] = [
                'remote_id' => isset($c['id']) ? (int) $c['id'] : null,
                'chat_id' => $chatId,
                'name' => (string) ($c['name'] ?? $chatId),
                'description' => $c['description'] ?? null,
                'client_code' => $clientCode,
                'press_dominant' => (bool) ($c['press_dominant'] ?? false),
                'include_in_dashboard' => (bool) ($c['include_in_dashboard'] ?? true),
                'message_count' => (int) ($c['message_count'] ?? 0),
                'last_sync_status' => $c['last_sync_status'] ?? null,
                'last_message_at' => $c['last_message_at'] ?? null,
                'last_synced_at' => $c['last_synced_at'] ?? null,
                'last_error' => $c['last_error'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows) {
            DB::table('tk_chats')->insert($rows);

            Log::info('soporte.sync.chats_without_client_code', [
                'count' => count($rows),
                'chats' => array_column($rows, 'chat_id'),
            ]);
        }
    }

    /**
     * Tickets. `client_code` se DERIVA del chat; el `client_id` del ticket
     * remoto viene nulo en el 100% de las filas y no se usa.
     *
     * Además del upsert, acumula `ticket_id => source_message_ids` en
     * `$pendingLinks` para que `syncTicketMessages()` reconstruya el vínculo
     * con lo YA descargado (verificado: Σ|source_message_ids| = 12.900 =
     * filas de `ticket_messages` en el origen). No hay endpoint extra.
     */
    public function syncTickets(array &$warnings = [], array &$pendingLinks = []): int
    {
        $pageSize = (int) config('soporte.page_size', 500);
        $chatClient = DB::table('tk_chats')->pluck('client_code', 'chat_id')->all();

        $page = 1;
        $upserted = 0;
        $seenIds = [];
        $fetchedTotal = null;

        do {
            $payload = $this->api->tickets(['page' => $page, 'size' => $pageSize]);
            $items = $payload['items'];
            $total = $payload['total'];
            $fetchedTotal = $total;

            if (empty($items)) {
                break;
            }

            $now = now();
            $rows = [];

            foreach ($items as $t) {
                $id = isset($t['id']) ? (int) $t['id'] : null;
                if ($id === null) {
                    continue;
                }

                $seenIds[$id] = true;
                $chatId = $t['chat_id'] ?? null;
                $medium = $t['medium'] ?? null;

                // Cola del vínculo ticket↔mensaje: el orden del array ES el
                // orden del hilo en el origen, y se materializa como `ordinal`.
                $ids = $t['source_message_ids'] ?? null;
                if (is_array($ids) && $ids !== []) {
                    $pendingLinks[$id] = array_values(array_filter(
                        array_map(fn ($v) => is_string($v) ? $v : null, $ids)
                    ));
                }

                $rows[] = [
                    'id' => $id,
                    'code' => $t['code'] ?? null,
                    'chat_id' => $chatId,
                    'client_code' => $chatId ? ($chatClient[$chatId] ?? null) : null,
                    'fecha' => $this->ts($t['fecha'] ?? null),
                    'requester_name' => $t['requester_name'] ?? null,
                    'requester_phone' => $t['requester_phone'] ?? null,
                    'entity' => $t['entity'] ?? null,
                    'medium' => $medium,
                    'medium_norm' => $this->mediumLink->normalize($medium),
                    'channel' => $t['channel'] ?? null,
                    'time_slot' => $t['time_slot'] ?? null,
                    'requirement' => $t['requirement'] ?? null,
                    'response_time_text' => $t['response_time_text'] ?? null,
                    'first_response_seconds' => $t['first_response_seconds'] ?? null,
                    'resolution_seconds' => $t['resolution_seconds'] ?? null,
                    'state' => (string) ($t['state'] ?? 'desconocido'),
                    'state_detail' => $t['state_detail'] ?? null,
                    'status' => (string) ($t['status'] ?? 'desconocido'),
                    'source' => (string) ($t['source'] ?? 'desconocido'),
                    'ai_backend' => $t['ai_backend'] ?? null,
                    'ai_confidence' => $t['ai_confidence'] ?? null,
                    'flags' => $this->json($t['flags'] ?? null),
                    'validated_by' => $t['validated_by'] ?? null,
                    'validated_at' => $this->ts($t['validated_at'] ?? null),
                    'requirement_type' => $t['requirement_type'] ?? null,
                    'is_press_notice' => (bool) ($t['is_press_notice'] ?? false),
                    'reviewed' => (bool) ($t['reviewed'] ?? false),
                    'ticket_kind' => $t['ticket_kind'] ?? null,
                    'case_class' => $t['case_class'] ?? null,
                    'novelty' => $t['novelty'] ?? null,
                    'started_by' => $t['started_by'] ?? null,
                    'ended_by' => $t['ended_by'] ?? null,
                    'analyzed_at' => $this->ts($t['analyzed_at'] ?? null),
                    'closed_at' => $this->ts($t['closed_at'] ?? null),
                    'created_at' => $this->ts($t['created_at'] ?? null),
                    'updated_at' => $this->ts($t['updated_at'] ?? null),
                ];
            }

            if ($rows) {
                DB::table('tk_tickets')->upsert(
                    $rows,
                    ['id'],
                    [
                        'code', 'chat_id', 'client_code', 'fecha', 'requester_name',
                        'requester_phone', 'entity', 'medium', 'medium_norm',
                        'channel', 'time_slot', 'requirement', 'response_time_text',
                        'first_response_seconds', 'resolution_seconds', 'state',
                        'state_detail', 'status', 'source', 'ai_backend',
                        'ai_confidence', 'flags', 'validated_by', 'validated_at',
                        'requirement_type', 'is_press_notice', 'reviewed',
                        'ticket_kind', 'case_class', 'novelty', 'started_by',
                        'ended_by', 'analyzed_at', 'closed_at', 'created_at',
                        'updated_at',
                    ]
                );
                $upserted += count($rows);
            }

            $page++;
        } while (count($items) >= $pageSize && ($page - 1) * $pageSize < $total);

        // Poda: sólo si la paginación trajo TODOS los ids del origen. Un
        // fallo parcial jamás debe borrar filas buenas del espejo.
        if ($fetchedTotal !== null && count($seenIds) >= (int) $fetchedTotal) {
            $this->pruneMissingTickets(array_keys($seenIds));
        }

        return $upserted;
    }

    /**
     * Elimina los tickets que ya no existen en el origen junto con sus
     * derivados (relojes, vínculos ticket↔mensaje y bitácora). `tk_tickets`
     * no tiene FKs entre esas tablas, así que el borrado es explícito.
     *
     * @param  array<int, int>  $sourceIds
     */
    private function pruneMissingTickets(array $sourceIds): void
    {
        if ($sourceIds === []) {
            return;
        }

        $staleIds = DB::table('tk_tickets')
            ->whereNotIn('id', $sourceIds)
            ->pluck('id')
            ->all();

        if ($staleIds === []) {
            return;
        }

        foreach (array_chunk($staleIds, 500) as $chunk) {
            DB::transaction(function () use ($chunk) {
                DB::table('tk_ticket_clock')->whereIn('ticket_id', $chunk)->delete();
                DB::table('tk_ticket_messages')->whereIn('ticket_id', $chunk)->delete();
                DB::table('tk_changes')->whereIn('ticket_id', $chunk)->delete();
                DB::table('tk_tickets')->whereIn('id', $chunk)->delete();
            });
        }

        Log::info('soporte.sync.tickets_pruned', ['count' => count($staleIds), 'ids' => array_slice($staleIds, 0, 20)]);
    }

    /**
     * Mensajes. Se compara el total descargado contra la cobertura reportada
     * por el origen; una diferencia > 1 % se registra como advertencia pero
     * NO aborta (el origen pagina con `datetime DESC` y una fila sin fecha
     * puede quedar fuera del orden).
     */
    public function syncMessages(array $statusRaw, array &$warnings = []): int
    {
        $pageSize = (int) config('soporte.page_size', 500);
        $expected = (int) ($statusRaw['cobertura']['mensajes'] ?? 0);

        $page = 1;
        $upserted = 0;

        do {
            $payload = $this->api->messages(['page' => $page, 'size' => $pageSize]);
            $items = $payload['items'];
            $total = $payload['total'];

            if (empty($items)) {
                break;
            }

            $now = now();
            $rows = [];

            foreach ($items as $m) {
                $chatId = (string) ($m['chat_id'] ?? '');
                $messageId = (string) ($m['message_id'] ?? '');

                if ($chatId === '' || $messageId === '') {
                    continue;
                }

                $attachment = $m['attachment'] ?? null;

                $rows[] = [
                    'chat_id' => $chatId,
                    'message_id' => $messageId,
                    'direction' => $m['direction'] ?? null,
                    'datetime' => $this->ts($m['datetime'] ?? null),
                    'text' => $m['text'] ?? null,
                    'caption' => $m['caption'] ?? null,
                    'type' => $m['type'] ?? null,
                    'attachment' => is_array($attachment) ? json_encode($attachment, JSON_UNESCAPED_UNICODE) : null,
                    'sender' => $m['sender'] ?? null,
                    'raw' => isset($m['raw']) && is_array($m['raw'])
                        ? json_encode($m['raw'], JSON_UNESCAPED_UNICODE)
                        : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($rows) {
                DB::table('tk_messages')->upsert(
                    $rows,
                    ['chat_id', 'message_id'],
                    [
                        'direction', 'datetime', 'text', 'caption', 'type',
                        'attachment', 'sender', 'raw', 'updated_at',
                    ]
                );
                $upserted += count($rows);
            }

            $page++;
        } while (count($items) >= $pageSize && ($page - 1) * $pageSize < $total);

        if ($expected > 0) {
            $diff = abs($upserted - $expected);
            if ($diff > max(1, (int) ($expected * 0.01))) {
                $warnings[] = sprintf(
                    'Mensajes descargados (%d) difieren de la cobertura reportada (%d) en %d filas',
                    $upserted,
                    $expected,
                    $diff
                );

                Log::warning('soporte.sync.messages_mismatch', [
                    'downloaded' => $upserted,
                    'expected' => $expected,
                    'diff' => $diff,
                ]);
            }
        }

        return $upserted;
    }

    /**
     * Vínculo ticket↔mensaje, materializado desde la cola que produjo
     * `syncTickets()` con `source_message_ids`.
     *
     * Verificado al proponer el change: la suma de longitudes de
     * `source_message_ids` sobre los 1.685 tickets es exactamente 12.900, el
     * mismo número de filas de `ticket_messages` en el origen. No hace falta
     * un endpoint adicional.
     *
     * `ordinal` es la POSICIÓN en el array del origen: reconstruye el orden
     * del hilo tal como lo segmentó el microservicio, no el de llegada.
     *
     * Se borra e inserta por ticket dentro de una transacción: el origen
     * puede re-segmentar un ticket y cambiar sus vínculos.
     *
     * @param  array<int, array<int, string>>  $pendingLinks  ticket_id => [message_id, ...]
     */
    public function syncTicketMessages(array $pendingLinks): int
    {
        if ($pendingLinks === []) {
            return 0;
        }

        $total = 0;
        $chunks = array_chunk($pendingLinks, 200, true);

        foreach ($chunks as $chunk) {
            DB::transaction(function () use ($chunk, &$total) {
                $ticketIds = array_keys($chunk);

                DB::table('tk_ticket_messages')->whereIn('ticket_id', $ticketIds)->delete();

                $rows = [];

                foreach ($chunk as $ticketId => $messageIds) {
                    foreach ($messageIds as $ordinal => $messageId) {
                        $rows[] = [
                            'ticket_id' => (int) $ticketId,
                            'message_id' => $messageId,
                            'role' => 'message',
                            'ordinal' => $ordinal,
                        ];
                    }
                }

                if ($rows) {
                    DB::table('tk_ticket_messages')->insert($rows);
                    $total += count($rows);
                }
            });
        }

        return $total;
    }

    /**
     * Bitácora completa. Su endpoint pagina por `offset`/`limit`.
     */
    public function syncChanges(): int
    {
        $pageSize = (int) config('soporte.audit_page_size', 1000);

        $offset = 0;
        $upserted = 0;

        do {
            $payload = $this->api->audit($offset, $pageSize);
            $items = $payload['items'];
            $totalChanges = $payload['total_changes'];

            if (empty($items)) {
                break;
            }

            $rows = [];

            foreach ($items as $c) {
                $id = isset($c['ticket_id']) ? null : null; // el origen no expone id de cambio
                // El endpoint de auditoría NO devuelve el id del cambio; se
                // compone una clave determinista con (ticket_id, field,
                // created_at, new_value) para que el upsert sea idempotente.
                $ticketId = isset($c['ticket_id']) ? (int) $c['ticket_id'] : null;
                if ($ticketId === null) {
                    continue;
                }

                $createdAt = $c['created_at'] ?? null;
                $hash = substr(hash('sha256', json_encode([
                    $ticketId,
                    $c['field'] ?? '',
                    $createdAt,
                    $c['new_value'] ?? '',
                ], JSON_UNESCAPED_UNICODE)), 0, 15);

                // id sintético: 60 bits del hash (15 hex) caben en un
                // bigint con signo; 16 hex (64 bits) desborda a float y
                // PostgreSQL rechaza la representación científica.
                $syntheticId = hexdec($hash);

                $rows[] = [
                    'id' => $syntheticId,
                    'ticket_id' => $ticketId,
                    'field' => (string) ($c['field'] ?? ''),
                    'old_value' => $c['old_value'] ?? null,
                    'new_value' => $c['new_value'] ?? null,
                    'actor' => $c['actor'] ?? null,
                    'note' => $c['note'] ?? null,
                    'created_at' => $this->ts($createdAt),
                ];
            }

            if ($rows) {
                DB::table('tk_changes')->upsert(
                    $rows,
                    ['id'],
                    ['ticket_id', 'field', 'old_value', 'new_value', 'actor', 'note', 'created_at']
                );
                $upserted += count($rows);
            }

            $offset += $pageSize;
        } while ($offset < $totalChanges);

        return $upserted;
    }

    /**
     * Vocabulario completo, desde `/catalog`. No se inventan etiquetas ni
     * colores en PHP: una segunda copia se desactualizaría sola.
     */
    public function syncVocabulary(): int
    {
        $catalog = $this->api->catalog();

        $now = now();
        $rows = [];
        $sort = 0;

        // estados: value, label, label_gerencial, color
        foreach (($catalog['estados'] ?? []) as $e) {
            $rows[] = [
                'kind' => 'state',
                'value' => (string) ($e['value'] ?? ''),
                'label' => (string) ($e['label'] ?? ($e['value'] ?? '')),
                'label_management' => $e['label_gerencial'] ?? null,
                'color' => $e['color'] ?? null,
                'meta' => null,
                'sort_order' => $sort++,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $sort = 0;
        foreach (($catalog['estados_revision'] ?? []) as $e) {
            $rows[] = [
                'kind' => 'review_state',
                'value' => (string) ($e['value'] ?? ''),
                'label' => (string) ($e['label'] ?? ($e['value'] ?? '')),
                'label_management' => null,
                'color' => $e['color'] ?? null,
                'meta' => null,
                'sort_order' => $sort++,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $sort = 0;
        foreach (($catalog['tipos_requerimiento'] ?? []) as $e) {
            $rows[] = [
                'kind' => 'requirement_type',
                'value' => (string) ($e['value'] ?? ''),
                'label' => (string) ($e['label'] ?? ($e['value'] ?? '')),
                'label_management' => null,
                'color' => $e['color'] ?? null,
                'meta' => null,
                'sort_order' => $sort++,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $sort = 0;
        foreach (($catalog['fuentes'] ?? []) as $e) {
            $value = is_array($e) ? (string) ($e['value'] ?? '') : (string) $e;
            $label = is_array($e) ? (string) ($e['label'] ?? $value) : (string) $e;
            if ($value === '') {
                continue;
            }
            $rows[] = [
                'kind' => 'source',
                'value' => $value,
                'label' => $label,
                'label_management' => null,
                'color' => null,
                'meta' => null,
                'sort_order' => $sort++,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $sort = 0;
        foreach (($catalog['sla']['buckets'] ?? []) as $b) {
            $rows[] = [
                'kind' => 'sla_bucket',
                'value' => (string) ($b['key'] ?? ''),
                'label' => (string) ($b['label'] ?? ($b['key'] ?? '')),
                'label_management' => null,
                'color' => null,
                'meta' => json_encode([
                    'desde_segundos' => $b['desde_segundos'] ?? null,
                    'hasta_segundos' => $b['hasta_segundos'] ?? null,
                ], JSON_UNESCAPED_UNICODE),
                'sort_order' => $sort++,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $sort = 0;
        foreach (($catalog['naturaleza'] ?? []) as $kind) {
            $value = is_array($kind) ? (string) ($kind['value'] ?? '') : (string) $kind;
            if ($value === '') {
                continue;
            }
            $rows[] = [
                'kind' => 'ticket_kind',
                'value' => $value,
                'label' => is_array($kind) ? (string) ($kind['label'] ?? $value) : $value,
                'label_management' => null,
                'color' => null,
                'meta' => null,
                'sort_order' => $sort++,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        // Filtrar filas sin value (el origen puede devolver basura)
        $rows = array_values(array_filter($rows, fn ($r) => $r['value'] !== ''));

        if ($rows) {
            DB::table('tk_vocabulary')->upsert(
                $rows,
                ['kind', 'value'],
                ['label', 'label_management', 'color', 'meta', 'sort_order', 'updated_at']
            );
        }

        // Poda del vocabulario administrado por el origen: valores retirados
        // (p. ej. estados `parcial` y `fallido`) no deben quedar expuestos.
        $managedKinds = ['state', 'review_state', 'requirement_type', 'source', 'sla_bucket', 'ticket_kind'];
        $byKind = [];
        foreach ($rows as $r) {
            $byKind[$r['kind']][] = $r['value'];
        }
        foreach ($managedKinds as $kind) {
            $values = $byKind[$kind] ?? [];
            $query = DB::table('tk_vocabulary')->where('kind', $kind);
            if ($values === []) {
                $query->delete();
            } else {
                $query->whereNotIn('value', $values)->delete();
            }
        }

        return count($rows);
    }

    // =================================================================
    // Estado y errores
    // =================================================================

    public function recordState(
        string $status,
        ?string $fingerprint,
        int $durationMs,
        ?string $error,
        ?array $counts
    ): void {
        $now = now();

        $totals = [
            'tickets' => DB::table('tk_tickets')->count(),
            'messages' => DB::table('tk_messages')->count(),
            'changes' => DB::table('tk_changes')->count(),
            'chats' => DB::table('tk_chats')->count(),
            'clients' => DB::table('tk_clients')->count(),
        ];

        $row = TkSyncState::query()->find(1);

        $data = [
            'fingerprint' => $fingerprint,
            'last_run_at' => $now,
            'last_status' => $status,
            'last_error' => $error,
            'last_duration_ms' => $durationMs,
            'totals' => json_encode($totals, JSON_UNESCAPED_UNICODE),
            'updated_at' => $now,
        ];

        if ($status === 'ok' || $status === 'unchanged') {
            $data['last_ok_at'] = $now;
        }

        if ($row === null) {
            $data['id'] = 1;
            $data['created_at'] = $now;
            DB::table('tk_sync_state')->insert($data);

            return;
        }

        DB::table('tk_sync_state')->where('id', 1)->update($data);
    }

    /**
     * Estado de frescura que consume la UI. No llama al origen.
     *
     * @return array{last_ok_at: ?string, last_run_at: ?string, status: ?string,
     *               is_stale: bool, stale_after_minutes: int, totals: array,
     *               last_error: ?string, last_duration_ms: ?int}
     */
    public function freshness(): array
    {
        $row = TkSyncState::query()->find(1);
        $staleAfter = (int) config('soporte.stale_after_minutes', 90);

        $lastOk = $row?->last_ok_at;
        $isStale = true;

        if ($lastOk !== null) {
            $isStale = $lastOk->copy()->addMinutes($staleAfter)->isPast();
        }

        return [
            'last_ok_at' => $lastOk?->toIso8601String(),
            'last_run_at' => $row?->last_run_at?->toIso8601String(),
            'status' => $row?->last_status,
            'is_stale' => $isStale,
            'stale_after_minutes' => $staleAfter,
            'totals' => $row && $row->totals ? (json_decode($row->totals, true) ?: []) : [],
            'last_error' => $row?->last_error,
            'last_duration_ms' => $row?->last_duration_ms,
        ];
    }

    // =================================================================
    // Helpers
    // =================================================================

    private function previewCounts(array $statusRaw): array
    {
        $cobertura = $statusRaw['cobertura'] ?? [];

        return [
            'tickets' => (int) ($cobertura['tickets'] ?? 0),
            'messages' => (int) ($cobertura['mensajes'] ?? 0),
            'chats' => (int) ($cobertura['consultas'] ?? 0),
            'changes' => null, // la cobertura no lo reporta; se descubre al correr
        ];
    }

    private function fail(
        Throwable $e,
        float $startedAt,
        bool $dryRun,
        ?string $fingerprint = null,
        array $counts = [],
        array $warnings = []
    ): array {
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        Log::error('soporte.sync.failed', [
            'error' => $e->getMessage(),
            'class' => get_class($e),
            'duration_ms' => $durationMs,
        ]);

        if (!$dryRun) {
            // Nunca se borra el espejo en un fallo: se registra el estado y se
            // sale. El módulo sigue sirviendo el último estado bueno.
            $this->recordState('failed', $fingerprint, $durationMs, $e->getMessage(), $counts);
        }

        return [
            'status' => 'failed',
            'fingerprint_changed' => $fingerprint !== null,
            'counts' => $counts,
            'duration_ms' => $durationMs,
            'warnings' => array_merge($warnings, [$e->getMessage()]),
        ];
    }

    private function ts(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return \Carbon\CarbonImmutable::parse($value)
                ->setTimezone(config('app.timezone', 'America/Bogota'))
                ->format('Y-m-d H:i:sP');
        } catch (Throwable) {
            return null;
        }
    }

    private function json($value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
