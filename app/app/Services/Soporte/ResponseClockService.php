<?php

namespace App\Services\Soporte;

use App\Models\Soporte\TkTicketClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Calcula los tres relojes de cada ticket.
 *
 * ┌───────────────────────────────────────────────────────────────────┐
 * │   reporte        acuse          entrega              cierre       │
 * │   (chat)        (débil)      (VERIFICADO)          (curación)    │
 * │     ●────────────●──────────────●───────────────────●            │
 * │     │◀─ T1 ─────▶│◀──── T2 ────▶│◀──── T3 ─────────▶│            │
 * │     chat        chat         shares.created_at     tk_changes    │
 * │     └─ sin remitente: `messages.sender` nulo en el 100% ─┘       │
 * └───────────────────────────────────────────────────────────────────┘
 *
 * T2 (entrega) es el INDICADOR PRINCIPAL: es el único con evidencia dura y
 * atribución a un usuario de Tcloud. Se mide contra `shares.created_at`, no
 * contra el texto del chat.
 *
 * T1 (acuse) SIEMPRE es de confianza baja: sin remitente no se puede afirmar
 * quién respondió. Se muestra rotulado como estimado y no entra en promedios
 * principales.
 *
 * T3 (cierre) mide el proceso de CURACIÓN (consolidaciones por lote), no la
 * atención al cliente. `closed_is_batch` lo señala.
 *
 * REGLA DE ORO: `null` significa "sin evidencia", NUNCA cero. Un ticket sin
 * enlace no tiene `delivery_at = 0`: no tiene `delivery_at`.
 */
class ResponseClockService
{
    public function __construct(
        private readonly ShareTokenScanner $scanner
    ) {}

    // =================================================================
    // Orquestación
    // =================================================================

    /**
     * Recalcula los relojes.
     *
     * @param  string|null  $clientCode  limita a un cliente
     * @param  string|null  $from  YYYY-MM-DD
     * @param  string|null  $to    YYYY-MM-DD
     * @param  bool  $dryRun  cuenta sin escribir
     * @return array{delivery: int, ack: int, closed: int, batches: int}
     */
    public function recompute(?string $clientCode = null, ?string $from = null, ?string $to = null, bool $dryRun = false): array
    {
        $stats = ['delivery' => 0, 'ack' => 0, 'closed' => 0, 'batches' => 0];

        $query = DB::table('tk_tickets')->select(['id', 'fecha', 'chat_id', 'client_code', 'state']);

        if ($clientCode !== null && $clientCode !== '') {
            $query->where('client_code', $clientCode);
        }
        if ($from !== null) {
            $query->where('fecha', '>=', $from . ' 00:00:00');
        }
        if ($to !== null) {
            $query->where('fecha', '<=', $to . ' 23:59:59');
        }

        $total = (clone $query)->count();
        $this->line($dryRun, sprintf('recompute: %d tickets en el alcance', $total));

        $query->orderBy('id')->chunk(500, function ($tickets) use (&$stats, $dryRun) {
            $ids = $tickets->pluck('id')->all();

            $delivery = $this->computeDeliveryFor($ids);
            $ack = $this->computeAckFor($tickets);
            $closed = $this->computeCloseFor($ids);

            if (!$dryRun) {
                $this->persist($ids, $delivery, $ack, $closed);
            }

            $stats['delivery'] += count($delivery);
            $stats['ack'] += count($ack);
            $stats['closed'] += count($closed);
        });

        $this->detectBatchCloses($dryRun);

        return $stats;
    }

    // =================================================================
    // T2 · Entrega (evidencia de Tcloud)
    // =================================================================

    /**
     * Calcula la entrega para un lote de tickets.
     *
     * Dos pasos, ambos en bloque:
     *  1. Tokens citados por ticket (de `tk_share_token_scan`).
     *  2. Un solo `whereIn` contra `shares` + `files` + `storage_providers`.
     *
     * NUNCA hace un join contra `files` completo (1,24 M filas) ni N+1 por
     * ticket.
     *
     * Reglas:
     *  - Sólo cuenta un enlace creado DESPUÉS del ticket (`delivery_at >= fecha`).
     *  - Sólo dentro de `config('soporte.delivery_max_window_days')` (30 días):
     *    un enlace citado de pasada meses después no es "la respuesta".
     *  - De varios enlaces válidos, gana el PRIMERO; todos quedan en
     *    `tk_share_token_scan` para auditoría.
     *
     * @param  array<int, int>  $ticketIds
     * @return array<int, array{delivery_at: string, share_id: int, file_id: ?int, storage_id: ?int, actor_user_id: ?int}>
     */
    public function computeDeliveryFor(array $ticketIds): array
    {
        if ($ticketIds === []) {
            return [];
        }

        // 1. Tokens por ticket
        $tokensByTicket = [];
        $allTokens = [];

        $rows = DB::table('tk_ticket_messages as tm')
            ->join('tk_tickets as t', 't.id', '=', 'tm.ticket_id')
            ->join('tk_share_token_scan as s', function ($join) {
                $join->on('s.chat_id', '=', 't.chat_id')
                    ->on('s.message_id', '=', 'tm.message_id');
            })
            ->whereIn('tm.ticket_id', $ticketIds)
            ->where('s.token', '<>', '')
            ->select(['tm.ticket_id', 's.token'])
            ->distinct()
            ->get();

        foreach ($rows as $r) {
            $tokensByTicket[(int) $r->ticket_id][] = (string) $r->token;
            $allTokens[(string) $r->token] = true;
        }

        if ($tokensByTicket === []) {
            return [];
        }

        // 2. Resolución en bloque
        $shares = DB::table('shares')
            ->leftJoin('files', 'files.id', '=', 'shares.file_id')
            ->whereIn('shares.token', array_keys($allTokens))
            ->select([
                'shares.id as share_id',
                'shares.token',
                'shares.created_at as share_created_at',
                'shares.created_by',
                'files.id as file_id',
                'files.storage_provider_id',
            ])
            ->get()
            ->keyBy('token');

        $ticketDates = DB::table('tk_tickets')
            ->whereIn('id', $ticketIds)
            ->pluck('fecha', 'id')
            ->all();

        $maxWindowDays = (int) config('soporte.delivery_max_window_days', 30);
        $out = [];

        foreach ($tokensByTicket as $ticketId => $tokens) {
            $fechaRaw = $ticketDates[$ticketId] ?? null;
            if ($fechaRaw === null) {
                continue;
            }

            $fecha = Carbon::parse($fechaRaw);
            $limit = $fecha->copy()->addDays($maxWindowDays);

            $best = null;

            foreach ($tokens as $token) {
                $share = $shares->get($token);
                if ($share === null || $share->share_created_at === null) {
                    continue;
                }

                $createdAt = Carbon::parse($share->share_created_at);

                if ($createdAt->lt($fecha) || $createdAt->gt($limit)) {
                    continue;
                }

                if ($best === null || $createdAt->lt($best['delivery_at'])) {
                    $best = [
                        'delivery_at' => $createdAt,
                        'share_id' => (int) $share->share_id,
                        'file_id' => $share->file_id !== null ? (int) $share->file_id : null,
                        'storage_id' => $share->storage_provider_id !== null ? (int) $share->storage_provider_id : null,
                        'actor_user_id' => $share->created_by !== null ? (int) $share->created_by : null,
                    ];
                }
            }

            if ($best !== null) {
                $out[$ticketId] = [
                    'delivery_at' => $best['delivery_at']->format('Y-m-d H:i:sP'),
                    'share_id' => $best['share_id'],
                    'file_id' => $best['file_id'],
                    'storage_id' => $best['storage_id'],
                    'actor_user_id' => $best['actor_user_id'],
                ];
            }
        }

        return $out;
    }

    // =================================================================
    // T1 · Acuse (chat, confianza baja)
    // =================================================================

    /**
     * Acuse = primer mensaje del hilo posterior al primero del ticket.
     *
     * Limitaciones que OBLIGAN a marcarlo como confianza baja y que están
     * documentadas en `response-clocks`:
     *  - `messages.sender` es nulo: no se sabe quién habló.
     *  - `direction` no es confiable: 439 de 1.854 "outbound" son eco del
     *    inbound y en prensa "outbound" = aviso de PDF.
     *  - En chats de prensa NO se calcula: no hay "respuesta a un
     *    requerimiento" que medir.
     *
     * Implementación en UNA query por lote (no N+1 por ticket): se traen las
     * dos primeras marcas de tiempo del hilo de cada ticket y se resuelve en
     * PHP.
     *
     * @param  \Illuminate\Support\Collection  $tickets  filas con id, chat_id, fecha
     * @return array<int, array{ack_at: string}>
     */
    public function computeAckFor($tickets): array
    {
        if ($tickets->isEmpty()) {
            return [];
        }

        $ticketIds = $tickets->pluck('id')->all();

        $pressChats = DB::table('tk_chats')
            ->where('press_dominant', true)
            ->pluck('chat_id')
            ->all();
        $pressLookup = array_flip($pressChats);

        // Las dos primeras marcas de tiempo de cada hilo, en orden ordinal.
        // Un solo query: join directo ticket_messages → tickets (para el
        // chat_id) → messages.
        $rows = DB::table('tk_ticket_messages as tm')
            ->join('tk_tickets as t', 't.id', '=', 'tm.ticket_id')
            ->join('tk_messages as m', function ($join) {
                $join->on('m.chat_id', '=', 't.chat_id')
                    ->on('m.message_id', '=', 'tm.message_id');
            })
            ->whereIn('tm.ticket_id', $ticketIds)
            ->whereNotNull('m.datetime')
            ->orderBy('tm.ticket_id')
            ->orderBy('tm.ordinal')
            ->select(['tm.ticket_id', 'tm.ordinal', 'm.datetime'])
            ->get();

        // Quedarse con las dos primeras por ticket.
        $byTicket = [];
        foreach ($rows as $r) {
            $id = (int) $r->ticket_id;
            if (!isset($byTicket[$id])) {
                $byTicket[$id] = [];
            }
            if (count($byTicket[$id]) < 2) {
                $byTicket[$id][] = $r->datetime;
            }
        }

        $out = [];

        foreach ($tickets as $t) {
            $id = (int) $t->id;

            if ($t->fecha === null) {
                continue;
            }

            // Prensa: no aplica.
            if (isset($pressLookup[$t->chat_id])) {
                continue;
            }

            $marks = $byTicket[$id] ?? [];
            if (count($marks) < 2) {
                continue;
            }

            $fecha = Carbon::parse($t->fecha);
            $second = Carbon::parse($marks[1]);

            if ($second->lt($fecha)) {
                continue;
            }

            $out[$id] = ['ack_at' => $second->format('Y-m-d H:i:sP')];
        }

        return $out;
    }

    // =================================================================
    // T3 · Cierre (curación)
    // =================================================================

    /**
     * Cierre = primer cambio de `state` a un valor terminal.
     *
     * Los valores terminales se leen del vocabulario del origen (no se
     * hardcodean): cualquier estado cuyo `label_management` hable de cierre o
     * cuyo `value` esté en la lista conocida.
     *
     * @param  array<int, int>  $ticketIds
     * @return array<int, array{closed_at: string}>
     */
    public function computeCloseFor(array $ticketIds): array
    {
        if ($ticketIds === []) {
            return [];
        }

        // Estados terminales: positivo, resuelto, negativo, fallido, informativo,
        // parcial. En el origen son los que cierran el ciclo de curación; los
        // intermedios son `pendiente`/`en_revision`.
        $terminal = $this->terminalStates();

        $rows = DB::table('tk_changes')
            ->whereIn('ticket_id', $ticketIds)
            ->where('field', 'state')
            ->whereIn('new_value', $terminal)
            ->whereNotNull('created_at')
            ->orderBy('ticket_id')
            ->orderBy('created_at')
            ->get(['ticket_id', 'created_at']);

        $out = [];

        foreach ($rows as $r) {
            $id = (int) $r->ticket_id;
            if (isset($out[$id])) {
                continue; // ya tiene el primero
            }

            $out[$id] = ['closed_at' => Carbon::parse($r->created_at)->format('Y-m-d H:i:sP')];
        }

        return $out;
    }

    /**
     * Estados terminales, desde `tk_vocabulary` (`kind='state'`). Excluye los
     * que el origen marca como intermedios de revisión.
     *
     * @return array<int, string>
     */
    private function terminalStates(): array
    {
        $all = DB::table('tk_vocabulary')
            ->where('kind', 'state')
            ->pluck('value')
            ->all();

        if ($all === []) {
            // Fallback si el vocabulario aún no se sincronizó: los estados
            // observados en el origen.
            return ['positivo', 'resuelto', 'negativo', 'fallido', 'informativo', 'parcial'];
        }

        // Los estados de trabajo (no terminales) del origen.
        $nonTerminal = ['pendiente', 'en_revision', 'en revisión', 'abierto'];

        $terminal = array_values(array_filter(
            $all,
            fn ($s) => !in_array(mb_strtolower((string) $s), $nonTerminal, true)
        ));

        return $terminal === [] ? $all : $terminal;
    }

    /**
     * Marca `closed_is_batch` en los cierres que ocurrieron junto con muchos
     * otros en el mismo segundo: esos miden la consolidación de curación, no
     * la atención al cliente.
     */
    public function detectBatchCloses(bool $dryRun = false): int
    {
        $threshold = (int) config('soporte.batch_close_threshold', 10);

        $batches = DB::table('tk_ticket_clock')
            ->whereNotNull('closed_at')
            ->selectRaw('closed_at, COUNT(*) AS total')
            ->groupBy('closed_at')
            ->havingRaw('COUNT(*) >= ?', [$threshold])
            ->get();

        if ($batches->isEmpty()) {
            return 0;
        }

        $affected = 0;

        foreach ($batches as $b) {
            $query = DB::table('tk_ticket_clock')->where('closed_at', $b->closed_at);

            if ($dryRun) {
                $affected += (int) $query->count();
                continue;
            }

            $affected += $query->update(['closed_is_batch' => true]);
        }

        return $affected;
    }

    // =================================================================
    // Persistencia
    // =================================================================

    /**
     * Upsert de los tres relojes por lote.
     *
     * `computed_at` permite saber cuándo se calculó cada fila. Los valores no
     * calculados se escriben como `null` EXPLÍCITO (no se conserva un valor
     * viejo): si un ticket dejó de tener evidencia, el reloj debe desaparecer,
     * no quedar congelado.
     */
    private function persist(array $ticketIds, array $delivery, array $ack, array $closed): void
    {
        $now = now();

        // Correcciones manuales del acuse: si existen, MANDAN sobre el cálculo.
        // Se leen en bloque para no hacer una query por ticket.
        //
        // Por qué manda: el segmentador del origen agrupa el ticket con la
        // mención que lo originó. Cuando la mención es anterior a la solicitud
        // real, el primer mensaje del hilo cae ANTES de la fecha del ticket y
        // el acuse calculado sale inflado (caso real TKT-0748: 48 h cuando
        // fueron 2 min). El operador revisa el chat y corrige; ese valor no se
        // debe pisar en el siguiente `soporte:recompute-clocks`.
        $manual = DB::table('tk_ticket_clock')
            ->whereIn('ticket_id', $ticketIds)
            ->whereNotNull('ack_manual_at')
            ->pluck('ack_manual_at', 'ticket_id')
            ->all();

        $rows = [];

        foreach ($ticketIds as $id) {
            $id = (int) $id;

            $hasManual = isset($manual[$id]);
            $manualAt = $hasManual ? Carbon::parse($manual[$id])->format('Y-m-d H:i:sP') : null;

            $rows[] = [
                'ticket_id' => $id,

                // La corrección manual gana sobre el valor del chat.
                'ack_at' => $hasManual ? $manualAt : ($ack[$id]['ack_at'] ?? null),
                'ack_confidence' => $hasManual ? 'manual' : (isset($ack[$id]) ? 'low' : 'none'),
                'ack_source' => $hasManual ? 'manual_correction' : (isset($ack[$id]) ? 'chat_inference' : null),

                'delivery_at' => $delivery[$id]['delivery_at'] ?? null,
                'delivery_share_id' => $delivery[$id]['share_id'] ?? null,
                'delivery_file_id' => $delivery[$id]['file_id'] ?? null,
                'delivery_storage_id' => $delivery[$id]['storage_id'] ?? null,
                'delivery_actor_user_id' => $delivery[$id]['actor_user_id'] ?? null,
                'delivery_confidence' => isset($delivery[$id]) ? 'verified' : 'none',

                'closed_at' => $closed[$id]['closed_at'] ?? null,
                'closed_source' => isset($closed[$id]) ? 'ticket_changes' : null,
                'closed_is_batch' => false,

                'computed_at' => $now,
            ];
        }

        DB::table('tk_ticket_clock')->upsert(
            $rows,
            ['ticket_id'],
            [
                // NOTA: `ack_manual_at` y sus columnas acompañantes NO se
                // actualizan acá a propósito. Son la corrección del operador y
                // sobreviven a cada recálculo. El `ack_at` que se escribe es
                // el manual cuando existe, para que las consultas que leen
                // `ack_at` sigan funcionando sin joins.
                'ack_at', 'ack_confidence', 'ack_source',
                'delivery_at', 'delivery_share_id', 'delivery_file_id',
                'delivery_storage_id', 'delivery_actor_user_id',
                'delivery_confidence',
                'closed_at', 'closed_source', 'closed_is_batch',
                'computed_at',
            ]
        );
    }

    private function line(bool $dryRun, string $message): void
    {
        if (!$dryRun) {
            return;
        }

        // Sólo en dry-run imprime progreso a stdout (el comando lo captura).
        echo $message . PHP_EOL;
    }
}
