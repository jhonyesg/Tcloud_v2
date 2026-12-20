<?php

namespace App\Http\Controllers;

use App\Models\Soporte\TkTicketClock;
use App\Models\User;
use App\Services\Soporte\ChannelLensService;
use App\Services\Soporte\MirrorSyncService;
use App\Services\Soporte\TenantScopeService;
use App\Services\Soporte\SupportTicketScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

/**
 * Pantallas del módulo de soporte para el usuario autenticado.
 *
 * REGLAS QUE ESTE CONTROLLER SOSTIENE (specs `tenant-scope`, `dashboard`):
 *
 *  1. Todo dato sale del ESPEJO local. La única excepción es `syncStatus()`,
 *     que sólo un admin puede pedir y que sí consulta el origen.
 *  2. El alcance por cliente se aplica en el SERVIDOR, siempre. Un
 *     `?client_id=` ajeno devuelve 403, no una lista vacía.
 *  3. Cada cifra agregada declara su COBERTURA: cuántos tickets la componen y
 *     cuántos no tienen evidencia. Una mediana de 40 min sobre 99 de 1.686
 *     tickets no es "el tiempo de respuesta del cliente".
 *  4. `first_response_seconds` del origen NO se usa como reloj propio.
 */
class SoporteController extends Controller
{
    use \App\Http\Controllers\Concerns\RunsBackgroundCommands;

    public function __construct(
        private readonly TenantScopeService $scope,
        private readonly ChannelLensService $lens,
        private readonly MirrorSyncService $sync,
        private readonly \App\Services\Soporte\SoporteReportService $reports
    ) {}

    public function index(Request $request)
    {
        $user = $this->user($request);

        return view('soporte.index', [
            'syncState' => $this->sync->freshness(),
            'isAdmin' => $user->isAdmin(),
            'username' => $user->username,
        ]);
    }

    // =================================================================
    // Tablero
    // =================================================================

    /**
     * Agregados del reloj de entrega, por cliente y por canal.
     *
     * El período por defecto se DECLARA en la respuesta: una cifra sin el
     * rango que la produjo se lee como histórica total.
     */
    public function dashboard(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $codes = $this->scope->codesFor($user);

        if ($codes === []) {
            throw new \App\Services\Soporte\SoporteForbiddenException(
                'No tienes acceso al módulo de soporte.'
            );
        }

        // Un `?client=` ajeno es 403. Para el admin es la forma de segmentar
        // el tablero por cliente; el cliente sólo puede pedir el suyo.
        $this->scope->assertClientAccess($request->query('client'), $user);

        $effectiveCodes = $codes;
        if ($user->isAdmin() && !empty($request->query('client'))) {
            $effectiveCodes = [$request->query('client')];
        }

        [$from, $to, $periodMeta] = $this->resolvePeriod(
            $request->query('from'),
            $request->query('to'),
            $request->query('preset'),
            $effectiveCodes
        );
        $excludePress = (bool) config('soporte.exclude_press_from_times', true);

        $base = fn () => $this->ticketQuery($effectiveCodes, $excludePress)
            ->whereBetween('t.fecha', [$from, $to]);

        // Universo completo del período (incluye avisos de prensa), como el
        // tablero del origen: su KPI "Tickets de soporte" es len(tickets).
        $allBase = fn () => $this->ticketQuery($effectiveCodes, false)
            ->whereBetween('t.fecha', [$from, $to]);

        $totalTickets = (clone $allBase())->count();
        $supportTickets = (clone $base())->count();
        $pressNotices = (clone $allBase())->where('t.is_press_notice', true)->count();

        // Tiempos del sistema de origen tal cual los muestra su tablero:
        // 1ª respuesta y cierre sobre todos los tickets del alcance/período.
        $originStats = $this->reports->originResponseStats(
            $effectiveCodes,
            $from->toDateString(),
            $to->toDateString(),
            false
        );

        $effectiveness = $this->reports->effectivenessStats(
            $effectiveCodes,
            $from->toDateString(),
            $to->toDateString()
        );

        $solicitudes = (clone $allBase())->where('t.ticket_kind', 'solicitud')->count();
        $incidencias = (clone $allBase())->where('t.ticket_kind', 'incidente')->count();

        // Contadores del encabezado del origen ("1,689 confirmados · 1 por
        // revisar"): estado de la IA, no del soporte.
        $confirmed = (clone $allBase())->where('t.status', 'confirmed')->count();
        $pendingReview = (clone $allBase())
            ->where('t.status', 'ai_proposed')->where('t.reviewed', false)->count();

        // Series y gráficos del origen (combo mensual, mezcla y estados).
        $months = $this->reports->monthlySeries($effectiveCodes, $from->toDateString(), $to->toDateString());
        $categories = $this->reports->requirementCategories($months);
        $labels = DB::table('tk_vocabulary')->where('kind', 'requirement_type')->pluck('label', 'value')->all();
        $stateLabels = DB::table('tk_vocabulary')->where('kind', 'state')->whereNotNull('label_management')->pluck('label_management', 'value')->all();
        $charts = app(\App\Services\Soporte\Charts\SvgCharts::class);
        // El margen del tablero del origen usa el rango de los tickets de
        // soporte (no el universo con avisos antiguos): mismo cálculo al
        // comparar «todo el registro».
        $loss = $periodMeta['preset'] === 'all'
            ? $this->reports->recordingLoss($effectiveCodes)
            : $this->reports->recordingLoss($effectiveCodes, $from->toDateString(), $to->toDateString());

        // Reloj de entrega: mediana, p90 y cobertura.
        $delivery = (clone $base())
            ->join('tk_ticket_clock as c', 'c.ticket_id', '=', 't.id')
            ->whereNotNull('c.delivery_at')
            ->whereNotNull('t.fecha')
            ->whereColumn('c.delivery_at', '>=', 't.fecha')
            ->selectRaw('count(*) as n')
            ->selectRaw('percentile_cont(0.5) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (c.delivery_at - t.fecha))) as median_s')
            ->selectRaw('percentile_cont(0.9) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (c.delivery_at - t.fecha))) as p90_s')
            ->first();

        $deliveryCount = (int) ($delivery->n ?? 0);
        $coveragePct = $totalTickets > 0 ? round($deliveryCount * 100 / $totalTickets, 1) : 0.0;
        $minPct = (int) config('soporte.coverage_min_pct', 60);

        // Por cliente
        $byClient = (clone $base())
            ->selectRaw('t.client_code, count(*) as tickets')
            ->groupBy('t.client_code')
            ->orderByDesc('tickets')
            ->get()
            ->map(function ($row) use ($base, $from, $to) {
                $stats = (clone $base())
                    ->join('tk_ticket_clock as c', 'c.ticket_id', '=', 't.id')
                    ->where('t.client_code', $row->client_code)
                    ->whereNotNull('c.delivery_at')
                    ->whereNotNull('t.fecha')
                    ->whereColumn('c.delivery_at', '>=', 't.fecha')
                    ->selectRaw('count(*) as n')
                    ->selectRaw('percentile_cont(0.5) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (c.delivery_at - t.fecha))) as median_s')
                    ->first();

                $n = (int) ($stats->n ?? 0);

                return [
                    'client_code' => $row->client_code,
                    'label' => $this->clientLabel($row->client_code),
                    'tickets' => (int) $row->tickets,
                    'delivery_median_s' => $stats?->median_s !== null ? (int) round($stats->median_s) : null,
                    'delivery_samples' => $n,
                    'coverage_pct' => $row->tickets > 0 ? round($n * 100 / $row->tickets, 1) : 0.0,
                ];
            });

        // Por canal (lente, siempre informativa)
        $byChannel = (clone $base())
            ->whereNotNull('t.medium_norm')
            ->where('t.medium_norm', '<>', '')
            ->selectRaw('t.medium_norm, MIN(t.medium) as medium, count(*) as tickets')
            ->groupBy('t.medium_norm')
            ->orderByDesc('tickets')
            ->limit(25)
            ->get()
            ->map(function ($row) use ($base) {
                $stats = (clone $base())
                    ->join('tk_ticket_clock as c', 'c.ticket_id', '=', 't.id')
                    ->where('t.medium_norm', $row->medium_norm)
                    ->whereNotNull('c.delivery_at')
                    ->whereNotNull('t.fecha')
                    ->whereColumn('c.delivery_at', '>=', 't.fecha')
                    ->selectRaw('count(*) as n')
                    ->selectRaw('percentile_cont(0.5) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (c.delivery_at - t.fecha))) as median_s')
                    ->first();

                $n = (int) ($stats->n ?? 0);

                return [
                    'medium_norm' => $row->medium_norm,
                    'medium' => $row->medium,
                    'tickets' => (int) $row->tickets,
                    'delivery_median_s' => $stats?->median_s !== null ? (int) round($stats->median_s) : null,
                    'delivery_samples' => $n,
                    // Un canal con tickets y cero entregas se marca "sin
                    // evidencia": NUNCA se presenta como canal de 0 min.
                    'no_evidence' => $n === 0,
                ];
            });

        // Volumen por estado: el tablero del origen grafica TODOS los tickets.
        $byState = (clone $allBase())
            ->selectRaw('t.state, count(*) as tickets')
            ->groupBy('t.state')
            ->orderByDesc('tickets')
            ->get()
            ->map(fn ($r) => [
                'state' => $r->state,
                'label' => $this->stateLabel($r->state),
                'color' => $this->stateColor($r->state),
                'tickets' => (int) $r->tickets,
            ]);

        return response()->json([
            // ── Pulso del período (veredicto en una tarjeta) ────────────
            // Lo primero que ve el operador: semáforo + señales vs. el
            // período anterior de misma longitud + lectura en una frase.
            // Mismo alcance que el resto del tablero (sin avisos de prensa).
            'pulse' => app(\App\Services\Soporte\MonthPulseService::class)
                ->compute($from, $to, $effectiveCodes),

            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'declared_default' => !$request->filled('from') && !$request->filled('to'),
                // El preset activo y si hubo que ajustarlo a la cobertura.
                'preset' => $periodMeta['preset'],
                'label' => $periodMeta['label'],
                'kind' => $periodMeta['kind'],
                'clamped' => $periodMeta['clamped'],
                'client' => $user->isAdmin() ? ($request->query('client') ?: null) : null,
                // "Testigo": desde cuándo hay registro para este alcance.
                'coverage' => [
                    'first' => $periodMeta['coverage']['first'],
                    'last' => $periodMeta['coverage']['last'],
                    'days' => $periodMeta['coverage']['days'],
                    'tickets' => $periodMeta['coverage']['tickets'],
                    'months_available' => $periodMeta['coverage']['months_available'],
                ],
            ],
            'totals' => [
                // Mismos KPIs del tablero del origen.
                'tickets' => $totalTickets,
                'support_tickets' => $supportTickets,
                'press_notices' => $pressNotices,
                'entregados' => $effectiveness['entregados'],
                'base' => $effectiveness['total'],
                'tasa_efectividad' => $effectiveness['tasa_efectividad'],
                'efectividad' => round($effectiveness['tasa_efectividad'] * 100, 1),
                'solicitudes_material' => $solicitudes,
                'incidencias' => $incidencias,
                // Encabezado del origen: estado de la IA sobre el universo.
                'confirmed' => $confirmed,
                'pending_review' => $pendingReview,
                // Reloj propio de Tcloud (evidencia de enlaces), separado.
                'delivery_samples' => $deliveryCount,
                'coverage_pct' => $coveragePct,
                'coverage_sufficient' => $coveragePct >= $minPct,
                'delivery_median_s' => $delivery->median_s !== null ? (int) round($delivery->median_s) : null,
                'delivery_p90_s' => $delivery->p90_s !== null ? (int) round($delivery->p90_s) : null,
                // Valores del SISTEMA DE ORIGEN (comparables con la plataforma).
                'origin' => $originStats,
            ],
            'series' => $months,
            'categories' => $categories,
            'charts' => [
                'monthly' => $charts->monthlyCombo($months, $categories, $labels),
                'legend' => $charts->legend($categories, $labels),
                'mix' => $charts->hbars($this->reports->requirementMix($effectiveCodes, $from->toDateString(), $to->toDateString())),
                'states' => $charts->stateBars($this->reports->stateMix($effectiveCodes, $from->toDateString(), $to->toDateString()), $stateLabels),
            ],
            'loss' => $loss,
            'top_media' => $this->reports->topMedia($effectiveCodes),
            'by_client' => $byClient,
            'by_channel' => $byChannel,
            'by_state' => $byState,
            'sync' => $this->sync->freshness(),
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    // =================================================================
    // Bandeja
    // =================================================================

    public function tickets(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $codes = $this->scope->codesFor($user);

        if ($codes === []) {
            throw new \App\Services\Soporte\SoporteForbiddenException(
                'No tienes acceso al módulo de soporte.'
            );
        }

        // Un `client_id` ajeno es 403, no lista vacía.
        $this->scope->assertClientAccess($request->query('client'), $user);

        $validated = $request->validate([
            'state' => 'nullable|string|max:32',
            'requirement_type' => 'nullable|string|max:32',
            'kind' => 'nullable|string|max:32',
            'medium' => 'nullable|string|max:200',
            'chat_id' => 'nullable|string|max:128',
            'client' => 'nullable|string|max:80',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'preset' => 'nullable|string|max:16',
            'q' => 'nullable|string|max:160',
            'only_linked' => 'nullable|boolean',
            // ORDEN: `sort` es una CLAVE de la lista blanca, nunca un nombre de
            // columna libre. Aceptar el nombre de columna del cliente sería una
            // inyección SQL por otra vía.
            'sort' => 'nullable|string|in:code,fecha,medium,client,state,delivery',
            'dir' => 'nullable|string|in:asc,desc',
            'page' => 'nullable|integer|min:1',
            'size' => 'nullable|integer|min:1|max:' . (int) config('soporte.max_por_pagina', 100),
        ]);

        // VALIDACIÓN DE VOCABULARIO: un valor fuera del vocabulario del origen
        // se RECHAZA con 422, no se ignora en silencio.
        if (!empty($validated['state']) && !$this->vocabularyHas('state', $validated['state'])) {
            return response()->json([
                'error' => 'Estado no válido.',
                'allowed' => DB::table('tk_vocabulary')->where('kind', 'state')->pluck('value'),
            ], 422);
        }

        if (!empty($validated['requirement_type']) && !$this->vocabularyHas('requirement_type', $validated['requirement_type'])) {
            return response()->json([
                'error' => 'Tipo de requerimiento no válido.',
                'allowed' => DB::table('tk_vocabulary')->where('kind', 'requirement_type')->pluck('value'),
            ], 422);
        }

        $size = (int) ($validated['size'] ?? config('soporte.por_pagina', 25));
        $page = (int) ($validated['page'] ?? 1);

        // Clave y dirección del orden. El default reproduce el comportamiento
        // previo (fecha descendente = lo más reciente arriba).
        $sortKey = (string) ($validated['sort'] ?? 'fecha');
        $sortDir = (string) ($validated['dir'] ?? 'desc');

        $query = $this->ticketQuery($codes, false)
            ->leftJoin('tk_ticket_clock as c', 'c.ticket_id', '=', 't.id');

        // ── Corte de período (mismo contrato que tablero y reportes) ──
        //
        // Prioridad: fechas manuales > preset > sin corte. Sin parámetros de
        // período la bandeja NO filtra por fecha: el contrato previo del
        // endpoint se conserva (un GET sin parámetros sigue listando todo el
        // alcance del usuario).
        $hasPeriod = isset($validated['from']) || isset($validated['to']) || isset($validated['preset']);
        $fromDate = null;
        $toDate = null;
        $periodMeta = null;

        if ($hasPeriod) {
            // La cobertura (y el ajuste «se ajustó al inicio del registro»)
            // se calcula sobre el ALCANCE efectivo: si hay segmento de
            // cliente, es del cliente elegido, no del global.
            $effectiveCodes = !empty($validated['client']) ? [$validated['client']] : $codes;

            [$fromDate, $toDate, $periodMeta] = $this->resolvePeriod(
                $validated['from'] ?? null,
                $validated['to'] ?? null,
                $validated['preset'] ?? null,
                $effectiveCodes
            );
        }

        // Filtros
        if (!empty($validated['client'])) {
            $query->where('t.client_code', $validated['client']);
        }
        if (!empty($validated['state'])) {
            $query->where('t.state', $validated['state']);
        }
        if (!empty($validated['requirement_type'])) {
            $query->where('t.requirement_type', $validated['requirement_type']);
        }
        if (!empty($validated['kind'])) {
            $query->where('t.ticket_kind', $validated['kind']);
        }
        if (!empty($validated['medium'])) {
            $query->where('t.medium_norm', $validated['medium']);
        }
        if (!empty($validated['chat_id'])) {
            $query->where('t.chat_id', $validated['chat_id']);
        }
        // Corte de período ya resuelto: meses calendario + ajuste a la
        // cobertura, con el MISMO criterio que el tablero y los reportes.
        if ($periodMeta !== null) {
            $query->whereBetween('t.fecha', [$fromDate, $toDate]);
        }
        if (!empty($validated['q'])) {
            $term = '%' . $validated['q'] . '%';
            $query->where(function ($w) use ($term) {
                $w->where('t.requirement', 'ilike', $term)
                    ->orWhere('t.code', 'ilike', $term)
                    ->orWhere('t.requester_name', 'ilike', $term)
                    ->orWhere('t.medium', 'ilike', $term);
            });
        }

        // Lente opcional (nunca muro)
        if (!empty($validated['only_linked'])) {
            $query = $this->lens->applyTo($query, $user, true);
        }

        $total = (clone $query)->count();

        $rows = $query
            ->select([
                't.id', 't.code', 't.fecha', 't.client_code', 't.chat_id',
                't.medium', 't.medium_norm', 't.requirement_type', 't.state',
                't.state_detail', 't.ticket_kind', 't.requester_name',
                't.first_response_seconds',
                'c.delivery_at', 'c.delivery_confidence',
                'c.ack_at', 'c.closed_at', 'c.closed_is_batch',
            ])
            // ── Orden ────────────────────────────────────────────────
            // Se ordena EN EL SERVIDOR, no en el navegador: la lista está
            // paginada, así que ordenar sólo la página visible repetiría y
            // omitiría filas al pasar de página.
            //
            // `sort` viene de una lista blanca (validación de arriba) y se
            // mapea a una expresión SQL concreta. NUNCA se interpola el valor
            // que manda el cliente.
            ->tap(function ($q) use ($sortKey, $sortDir) {
                // Todas estas columnas pueden ser NULL: fecha (7 tickets sin
                // fecha), entrega (sin evidencia), medio, cliente. PostgreSQL
                // pone NULL PRIMERO en DESC, así que ordenar por fecha
                // descendente mostraría los tickets sin fecha ARRIBA, que es
                // justo lo contrario de "lo más reciente primero".
                //
                // NULLS LAST SIEMPRE: un valor ausente no es "el mayor" ni
                // "el menor", va al final en ambas direcciones.
                //
                // ── "Entrega" ordena por DURACIÓN, no por instante ────────
                //
                // La columna muestra "cuánto se demoró" (delivery_at - fecha),
                // así que el orden debe usar ESA diferencia, no la fecha
                // absoluta del enlace. Ordenar por `delivery_at` ponía arriba
                // los enlaces más RECIENTES (todos de hoy, ~2 h de demora) y
                // dejaba abajo los más LENTOS (140 h de un enlace creado hace
                // un mes). El operador buscaba justo lo contrario: los casos
                // que se demoraron más para revisarlos y corregirlos.
                //
                // ASC  = los más rápidos primero.
                // DESC = los más demorados primero (lo que el operador quiere
                //        para encontrar los casos a corregir).
                if ($sortKey === 'delivery') {
                    $direction = $sortDir === 'asc' ? 'asc' : 'desc';

                    // EXTRACT(EPOCH FROM (delivery_at - fecha)) = segundos de
                    // demora. Si alguna de las dos es NULL, la expresión es
                    // NULL y cae al final por NULLS LAST.
                    //
                    // Se exige delivery_at >= fecha: un "acuse anterior al
                    // ticket" no es una duración negativa, es un dato inválido
                    // y no debe colarse arriba en un orden ascendente.
                    $q->orderByRaw(
                        'CASE WHEN c.delivery_at IS NOT NULL AND t.fecha IS NOT NULL AND c.delivery_at >= t.fecha '
                        . 'THEN EXTRACT(EPOCH FROM (c.delivery_at - t.fecha)) END '
                        . $direction . ' NULLS LAST'
                    );

                    // Desempate obligatorio.
                    $q->orderBy('t.id', 'desc');

                    return;
                }

                $column = match ($sortKey) {
                    'code' => 't.code',
                    'medium' => 't.medium',
                    'client' => 't.client_code',
                    'state' => 't.state',
                    default => 't.fecha',
                };

                $direction = $sortDir === 'asc' ? 'asc' : 'desc';

                $q->orderByRaw($column . ' ' . $direction . ' NULLS LAST');

                // DESEMPATE OBLIGATORIO por id. Sin una clave única, dos filas
                // con la misma fecha pueden intercambiarse entre páginas y
                // aparecer duplicadas o faltantes.
                $q->orderBy('t.id', 'desc');
            })
            ->forPage($page, $size)
            ->get();

        $clientLabels = DB::table('tk_clients')->pluck('name', 'code')->all();

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'id' => (int) $r->id,
                'code' => $r->code,
                'fecha' => $r->fecha,
                'client_code' => $r->client_code,
                'client_label' => $r->client_code ? ($clientLabels[$r->client_code] ?? $r->client_code) : null,
                'chat_id' => $r->chat_id,
                'medium' => $r->medium,
                'requirement_type' => $r->requirement_type,
                'state' => $r->state,
                'state_label' => $this->stateLabel($r->state),
                'state_color' => $this->stateColor($r->state),
                'requirement_excerpt' => $this->excerpt($r->state_detail, 120),
                'requester_name' => $r->requester_name,
                'delivery_at' => $r->delivery_at,
                'delivery_seconds' => $this->secondsBetween($r->fecha, $r->delivery_at),
                'delivery_confidence' => $r->delivery_confidence,
                'ack_at' => $r->ack_at,
                'ack_confidence' => 'low',
                'closed_at' => $r->closed_at,
                'closed_is_batch' => (bool) $r->closed_is_batch,
                'origin_first_response_seconds' => $r->first_response_seconds,
            ]),
            'meta' => [
                'total' => $total,
                'page' => $page,
                'size' => $size,
                'pages' => $size > 0 ? (int) ceil($total / $size) : 0,
                // Corte aplicado. `null` = sin corte (todo el alcance).
                'period' => $periodMeta === null ? null : [
                    'from' => $fromDate->toDateString(),
                    'to' => $toDate->toDateString(),
                    'preset' => $periodMeta['preset'],
                    'label' => $periodMeta['label'],
                    'kind' => $periodMeta['kind'],
                    'clamped' => $periodMeta['clamped'],
                ],
            ],
            'sync' => $this->sync->freshness(),
        ]);
    }

    // =================================================================
    // Detalle
    // =================================================================

    public function ticket(Request $request, int $id): JsonResponse
    {
        $user = $this->user($request);

        // 403 si no es suyo; nunca 404 silencioso ni lista vacía.
        $this->scope->assertTicketAccess($id, $user);

        $ticket = DB::table('tk_tickets as t')
            ->leftJoin('tk_chats as ch', 'ch.chat_id', '=', 't.chat_id')
            ->leftJoin('tk_ticket_clock as c', 'c.ticket_id', '=', 't.id')
            ->where('t.id', $id)
            ->select([
                't.*',
                'ch.name as chat_name',
                'ch.press_dominant',
                'c.ack_at', 'c.ack_confidence', 'c.ack_source',
                'c.delivery_at', 'c.delivery_share_id', 'c.delivery_file_id',
                'c.delivery_storage_id', 'c.delivery_actor_user_id', 'c.delivery_confidence',
                'c.closed_at', 'c.closed_source', 'c.closed_is_batch', 'c.computed_at',
                'c.ack_manual_at', 'c.ack_manual_by', 'c.ack_manual_at_recorded',
                'c.ack_manual_note', 'c.ack_sync_status', 'c.ack_synced_at', 'c.ack_sync_error',
            ])
            ->first();

        if ($ticket === null) {
            throw new \App\Services\Soporte\SoporteForbiddenException('El ticket no existe.', 404);
        }

        // Hilo: mensajes en el ORDEN del origen (ordinal), no el de llegada.
        $thread = DB::table('tk_ticket_messages as tm')
            ->join('tk_messages as m', function ($join) use ($ticket) {
                $join->on('m.message_id', '=', 'tm.message_id')
                    ->where('m.chat_id', '=', $ticket->chat_id);
            })
            ->where('tm.ticket_id', $id)
            ->orderBy('tm.ordinal')
            ->select(['tm.ordinal', 'm.message_id', 'm.datetime', 'm.direction', 'm.text', 'm.caption', 'm.type'])
            ->get()
            ->map(fn ($m) => [
                'ordinal' => (int) $m->ordinal,
                'message_id' => $m->message_id,
                'datetime' => $m->datetime,
                'direction' => $m->direction,
                'text' => $m->text ?? $m->caption,
                'type' => $m->type,
                // `sender` es nulo en el 100% de las filas del origen: no se
                // inventa un autor, se declara la ausencia.
                'sender' => null,
            ]);

        // Evidencia de entrega: el enlace, quién lo creó y qué archivo es.
        $evidence = null;
        if ($ticket->delivery_share_id !== null) {
            $evidence = DB::table('shares as s')
                ->leftJoin('files as f', 'f.id', '=', 's.file_id')
                ->leftJoin('users as u', 'u.id', '=', 's.created_by')
                ->leftJoin('storage_providers as sp', 'sp.id', '=', 'f.storage_provider_id')
                ->where('s.id', $ticket->delivery_share_id)
                ->select([
                    's.id', 's.token', 's.created_at', 's.expires_at',
                    'u.username as actor_username',
                    'f.path', 'f.name',
                    'sp.name as storage_name',
                ])
                ->first();
        }

        // Bitácora
        $changes = DB::table('tk_changes')
            ->where('ticket_id', $id)
            ->orderBy('created_at')
            ->limit(200)
            ->get(['field', 'old_value', 'new_value', 'actor', 'note', 'created_at'])
            ->map(fn ($c) => [
                'field' => $c->field,
                'old' => $c->old_value,
                'new' => $c->new_value,
                'actor' => $c->actor,
                'note' => $c->note,
                'at' => $c->created_at,
            ]);

        $clientLabels = DB::table('tk_clients')->pluck('name', 'code')->all();

        return response()->json([
            'ticket' => [
                'id' => (int) $ticket->id,
                'code' => $ticket->code,
                'fecha' => $ticket->fecha,
                'client_code' => $ticket->client_code,
                'client_label' => $ticket->client_code ? ($clientLabels[$ticket->client_code] ?? $ticket->client_code) : null,
                'chat_id' => $ticket->chat_id,
                'chat_name' => $ticket->chat_name,
                'press_dominant' => (bool) $ticket->press_dominant,
                'medium' => $ticket->medium,
                'medium_norm' => $ticket->medium_norm,
                'channel' => $ticket->channel,
                'time_slot' => $ticket->time_slot,
                'requirement' => $ticket->requirement,
                'requirement_type' => $ticket->requirement_type,
                'ticket_kind' => $ticket->ticket_kind,
                'state' => $ticket->state,
                'state_label' => $this->stateLabel($ticket->state),
                'state_detail' => $ticket->state_detail,
                'requester_name' => $ticket->requester_name,
                'requester_phone' => $ticket->requester_phone,
                // Valor del SISTEMA DE ORIGEN: se muestra rotulado aparte,
                // nunca como reloj del módulo.
                'origin_first_response_seconds' => $ticket->first_response_seconds,
                'origin_response_time_text' => $ticket->response_time_text,
            ],
            'clocks' => [
                'ack' => [
                    'at' => $ticket->ack_at,
                    'seconds' => $this->secondsBetween($ticket->fecha, $ticket->ack_at),
                    'confidence' => $ticket->ack_confidence,
                    'source' => $ticket->ack_source,
                    'label' => 'Acuse (estimado)',
                ],
                'delivery' => [
                    'at' => $ticket->delivery_at,
                    'seconds' => $this->secondsBetween($ticket->fecha, $ticket->delivery_at),
                    'confidence' => $ticket->delivery_confidence,
                    'label' => 'Entrega (verificada)',
                ],
                'closed' => [
                    'at' => $ticket->closed_at,
                    'seconds' => $this->secondsBetween($ticket->fecha, $ticket->closed_at),
                    'is_batch' => (bool) $ticket->closed_is_batch,
                    'label' => 'Cierre',
                ],
                'computed_at' => $ticket->computed_at,
            ],
            'evidence' => $evidence ? [
                'share_id' => (int) $evidence->id,
                'created_at' => $evidence->created_at,
                'expires_at' => $evidence->expires_at,
                'actor_username' => $evidence->actor_username,
                'file_path' => $evidence->path,
                'file_name' => $evidence->name,
                'storage_name' => $evidence->storage_name,
            ] : null,
            'thread' => $thread,
            'changes' => $changes,
        ]);
    }

    // =================================================================
    // Filtros
    // =================================================================

    public function filters(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $codes = $this->scope->codesFor($user);

        if ($codes === []) {
            throw new \App\Services\Soporte\SoporteForbiddenException(
                'No tienes acceso al módulo de soporte.'
            );
        }

        $vocab = fn (string $kind) => DB::table('tk_vocabulary')
            ->where('kind', $kind)
            ->orderBy('sort_order')
            ->get(['value', 'label', 'label_management', 'color'])
            ->map(fn ($v) => [
                'value' => $v->value,
                'label' => $v->label,
                'label_management' => $v->label_management,
                'color' => $v->color,
            ]);

        // Los chats del alcance del usuario (no todos: un cliente no debe ver
        // los nombres de chats de otros clientes en el selector).
        $chatsQuery = DB::table('tk_chats')->orderBy('name');
        if ($codes !== ['*']) {
            $chatsQuery->whereIn('client_code', $codes);
        }
        $chats = $chatsQuery->get(['chat_id', 'name', 'client_code', 'press_dominant'])
            ->map(fn ($c) => [
                'chat_id' => $c->chat_id,
                'name' => $c->name,
                'client_code' => $c->client_code,
                'press_dominant' => (bool) $c->press_dominant,
            ]);

        // Clientes visibles
        $clientsQuery = DB::table('tk_clients')->orderBy('name');
        if ($codes !== ['*']) {
            $clientsQuery->whereIn('code', $codes);
        }
        $clients = $clientsQuery->get(['code', 'name'])->map(fn ($c) => [
            'code' => $c->code,
            'name' => $c->name,
        ]);

        return response()->json([
            'states' => $vocab('state'),
            'requirement_types' => $vocab('requirement_type'),
            'sla_buckets' => $vocab('sla_bucket'),
            'chats' => $chats,
            'clients' => $clients,
            'channels' => $this->lens->channelsFor($user, $codes),
        ]);
    }

    // =================================================================
    // Control por cliente (sólo admin)
    // =================================================================

    public function control(Request $request): JsonResponse
    {
        // Doble guarda: middleware `admin` + esta comprobación. Si alguien
        // mueve la ruta a otro grupo, el reporte no queda expuesto.
        $user = $this->user($request);
        if (!$user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        [$from, $to, $periodMeta] = $this->resolvePeriod(
            $request->query('from'),
            $request->query('to'),
            $request->query('preset'),
            ['*']
        );

        $controlQuery = DB::table('tk_tickets as t')
            ->leftJoin('tk_ticket_clock as c', 'c.ticket_id', '=', 't.id')
            ->whereBetween('t.fecha', [$from, $to]);

        SupportTicketScope::apply($controlQuery, 't');

        $rows = $controlQuery
            ->selectRaw('t.client_code, count(*) as tickets')
            ->selectRaw("count(*) FILTER (WHERE t.state IN ('positivo','resuelto')) as ok")
            ->selectRaw("count(*) FILTER (WHERE t.state IN ('negativo','fallido')) as failed")
            ->selectRaw("count(*) FILTER (WHERE t.state = 'informativo') as info")
            ->selectRaw('count(c.delivery_at) as delivery_n')
            ->selectRaw('percentile_cont(0.5) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (c.delivery_at - t.fecha))) FILTER (WHERE c.delivery_at IS NOT NULL AND c.delivery_at >= t.fecha) as median_s')
            ->groupBy('t.client_code')
            ->orderByDesc('tickets')
            ->get();

        $labels = DB::table('tk_clients')->pluck('name', 'code')->all();

        $data = $rows->map(fn ($r) => [
            'client_code' => $r->client_code,
            'label' => $r->client_code ? ($labels[$r->client_code] ?? $r->client_code) : '(sin cliente)',
            'tickets' => (int) $r->tickets,
            'ok' => (int) $r->ok,
            'failed' => (int) $r->failed,
            'informative' => (int) $r->info,
            'delivery_samples' => (int) $r->delivery_n,
            'coverage_pct' => $r->tickets > 0 ? round($r->delivery_n * 100 / $r->tickets, 1) : 0.0,
            'delivery_median_s' => $r->median_s !== null ? (int) round($r->median_s) : null,
        ]);

        // Demanda por canal: qué canales se piden y cuáles merecen un backup.
        $channelsQuery = DB::table('tk_tickets')
            ->whereBetween('fecha', [$from, $to])
            ->whereNotNull('medium_norm')
            ->where('medium_norm', '<>', '');
        SupportTicketScope::apply($channelsQuery, '');

        $channels = $channelsQuery
            ->selectRaw('medium_norm, MIN(medium) as medium, count(*) as tickets')
            ->groupBy('medium_norm')
            ->orderByDesc('tickets')
            ->limit(40)
            ->get()
            ->map(fn ($c) => [
                'medium_norm' => $c->medium_norm,
                'medium' => $c->medium,
                'tickets' => (int) $c->tickets,
            ]);

        return response()->json([
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'preset' => $periodMeta['preset'],
                'label' => $periodMeta['label'],
                'clamped' => $periodMeta['clamped'],
            ],
            'coverage' => $periodMeta['coverage'],
            'clients' => $data,
            'channels' => $channels,
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * Exportación en texto plano del control. Mismo formato que
     * `/admin/backups/control/exportar`.
     */
    public function export(Request $request)
    {
        $user = $this->user($request);
        if (!$user->isAdmin()) {
            abort(403, 'Forbidden');
        }

        $payload = $this->control($request)->getData(true);

        $lines = [];
        $lines[] = 'SOPORTE · REPORTE DE CONTROL POR CLIENTE';
        $lines[] = 'Período: ' . $payload['period']['from'] . ' a ' . $payload['period']['to'];
        $lines[] = 'Generado: ' . $payload['generated_at'];
        $lines[] = str_repeat('=', 96);
        $lines[] = sprintf(
            '%-28s %8s %8s %8s %10s %12s %8s',
            'CLIENTE', 'TICKETS', 'OK', 'FALLOS', 'ENTREGA n', 'MEDIANA', 'COB.'
        );
        $lines[] = str_repeat('-', 96);

        foreach ($payload['clients'] as $c) {
            $lines[] = sprintf(
                '%-28s %8d %8d %8d %10d %12s %7s%%',
                mb_substr($c['label'], 0, 28),
                $c['tickets'],
                $c['ok'],
                $c['failed'],
                $c['delivery_samples'],
                $c['delivery_median_s'] !== null ? $this->fmtSeconds($c['delivery_median_s']) : 'sin evid.',
                $c['coverage_pct']
            );
        }

        $lines[] = '';
        $lines[] = 'DEMANDA POR CANAL';
        $lines[] = str_repeat('-', 60);

        foreach ($payload['channels'] as $c) {
            $lines[] = sprintf('%-40s %8d', mb_substr($c['medium'] ?? $c['medium_norm'], 0, 40), $c['tickets']);
        }

        $lines[] = '';
        $lines[] = 'NOTA: la mediana de entrega se calcula sólo sobre tickets con';
        $lines[] = 'evidencia verificada (enlace creado en Tcloud después del ticket).';
        $lines[] = 'La columna COB. indica qué porcentaje del total tiene evidencia.';

        $filename = sprintf('soporte-control-%s.txt', now()->format('Ymd-His'));

        return response(implode(PHP_EOL, $lines), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    // =================================================================
    // Corrección manual del tiempo (solo admin)
    // =================================================================

    /**
     * Corrige el acuse de un ticket.
     *
     * Es la ÚNICA escritura del módulo, y la única que sale hacia el origen.
     * Doble guarda: middleware `admin` + comprobación en el servicio.
     *
     * El origen no valida nada (verificado: acepta estados inventados y
     * tiempos negativos con HTTP 200), así que toda la validación vive en
     * `TicketCorrectionService`. Si el origen falla, la corrección local se
     * guarda igual y queda `pending` para reintento.
     */
    public function correctTicket(Request $request, int $id): JsonResponse
    {
        $user = $this->user($request);

        if (!$user->isAdmin()) {
            return response()->json(['error' => 'Solo un administrador puede corregir el tiempo.'], 403);
        }

        $validated = $request->validate([
            'ack_minutes' => 'required|numeric|min:0.01|max:43200',
            'note' => 'required|string|min:5|max:500',
            'push_to_origin' => 'sometimes|boolean',
        ]);

        try {
            $result = app(\App\Services\Soporte\TicketCorrectionService::class)
                ->correctAck($id, $validated, $user);
        } catch (\App\Services\Soporte\SoporteForbiddenException $e) {
            return response()->json(['error' => $e->getMessage()], $e->status());
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $message = $result['sync_status'] === 'synced'
            ? 'Corrección guardada y replicada al origen.'
            : 'Corrección guardada. ' . ($result['sync_error'] ?? 'Se replicará en el próximo intento.');

        return response()->json([
            'ok' => true,
            'correction' => $result,
            'message' => $message,
        ]);
    }

    /**
     * Quita la corrección y vuelve al valor calculado por el sistema.
     */
    public function clearTicketCorrection(Request $request, int $id): JsonResponse
    {
        $user = $this->user($request);

        if (!$user->isAdmin()) {
            return response()->json(['error' => 'Solo un administrador puede quitar una corrección.'], 403);
        }

        app(\App\Services\Soporte\TicketCorrectionService::class)->clearAck($id, $user);

        return response()->json(['ok' => true, 'message' => 'Corrección eliminada: vuelve al valor calculado.']);
    }

    // =================================================================
    // Reportes (series y agregados para los gráficos)
    // =================================================================

    /**
     * Payload completo de los gráficos.
     *
     * Se calcula LOCALMENTE, no se proxya al origen. Medido: la misma
     * agregación mensual tarda 70 ms en Postgres contra 876-939 ms de los
     * endpoints `/metrics/*` del microservicio. Además, el origen agrega con
     * `first_response_seconds` (heurística de texto) y este módulo agrega con
     * el reloj de ENTREGA verificado por `shares`.
     */
    public function reports(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $codes = $this->scope->codesFor($user);

        if ($codes === []) {
            throw new \App\Services\Soporte\SoporteForbiddenException(
                'No tienes acceso al módulo de soporte.'
            );
        }

        // Un cliente ajeno en el filtro es 403, no una serie vacía.
        $this->scope->assertClientAccess($request->query('client'), $user);

        // El cliente nunca puede pedir la serie de otro: se fuerza el suyo.
        $effectiveCodes = $codes;
        if (!empty($request->query('client'))) {
            $effectiveCodes = [$request->query('client')];
        }

        // Reportes: el preset se traduce a rango con la MISMA regla que el
        // tablero, así las dos pestañas hablan del mismo período y el operador
        // puede comparar sin recalcular. El frontend manda el preset activo,
        // de modo que cambiar el corte en una pestaña cambia la otra.
        //
        // Sin preset explícito el default de reportes es 'all' (la serie
        // mensual es histórica por naturaleza), salvo que el frontend ya
        // tenga un corte elegido.
        [$fromDate, $toDate, $periodMeta] = $this->resolvePeriod(
            $request->query('from'),
            $request->query('to'),
            $request->query('preset') ?? 'all',
            $effectiveCodes
        );
        $from = $fromDate->toDateString();
        $to = $toDate->toDateString();

        $months = $this->reports->monthlySeries($effectiveCodes, $from, $to);
        $categories = $this->reports->requirementCategories($months);
        $labels = DB::table('tk_vocabulary')
            ->where('kind', 'requirement_type')
            ->pluck('label', 'value')
            ->all();

        $stateLabels = DB::table('tk_vocabulary')
            ->where('kind', 'state')
            ->whereNotNull('label_management')
            ->pluck('label_management', 'value')
            ->all();

        $charts = app(\App\Services\Soporte\Charts\SvgCharts::class);

        $monthlyHtml = $charts->monthlyCombo($months, $categories, $labels);
        $legendHtml = $charts->legend($categories, $labels);
        $trendHtml = $charts->trendChart($this->reports->trendSeries($effectiveCodes));
        $stateHtml = $charts->stateBars($this->reports->stateMix($effectiveCodes, $from, $to), $stateLabels);
        $mixHtml = $charts->hbars($this->reports->requirementMix($effectiveCodes, $from, $to));

        return response()->json([
            'period' => [
                'from' => $from,
                'to' => $to,
                'preset' => $periodMeta['preset'],
                'label' => $periodMeta['label'],
                'clamped' => $periodMeta['clamped'],
                // Segmento activo (sólo admin). Permite que la UI muestre de
                // qué cliente es la serie y que el harness lo verifique.
                'client' => $user->isAdmin() ? ($request->query('client') ?: null) : null,
            ],
            'series' => $months,
            'series_notes' => [
                // Los tickets sin fecha no entran en una serie mensual. Se
                // declaran para que el gráfico no parezca incompleto por error.
                'undated' => (int) DB::table('tk_tickets')
                    ->whereNull('fecha')
                    ->when($effectiveCodes !== ['*'], fn ($q) => $q->whereIn('client_code', $effectiveCodes))
                    ->count(),
            ],
            'categories' => $categories,
            'labels' => $labels,
            'charts' => [
                'monthly' => $monthlyHtml,
                'legend' => $legendHtml,
                'trend' => $trendHtml,
                'states' => $stateHtml,
                'mix' => $mixHtml,
            ],
            'totals' => (function () use ($effectiveCodes, $from, $to) {
                $e = $this->reports->effectivenessStats($effectiveCodes, $from, $to);

                return [
                    'base' => $e['total'],
                    'total' => $e['total'],
                    'entregados' => $e['entregados'],
                    'tasa_efectividad' => $e['tasa_efectividad'],
                    'efectividad' => round($e['tasa_efectividad'] * 100, 1),
                ];
            })(),
            'top_media' => $this->reports->topMedia($effectiveCodes),
            'loss' => $this->reports->recordingLoss($effectiveCodes, $from, $to),
            'sync' => $this->sync->freshness(),
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    // =================================================================
    // Estado del sync (sólo admin; ÚNICO endpoint que toca el origen)
    // =================================================================

    public function syncStatus(Request $request): JsonResponse
    {
        $user = $this->user($request);
        if (!$user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $freshness = $this->sync->freshness();

        // Huella en vivo: es barata (~20 ms) y sólo la pide un admin.
        $live = null;
        $liveError = null;
        try {
            $fp = $this->sync->fingerprint();
            $live = [
                'hash' => substr($fp['hash'], 0, 12),
                'matches_stored' => ($freshness['last_ok_at'] !== null)
                    && ($fp['hash'] === DB::table('tk_sync_state')->where('id', 1)->value('fingerprint')),
                'coverage' => $fp['raw']['cobertura'] ?? null,
            ];
        } catch (\Throwable $e) {
            $liveError = $e->getMessage();
        }

        return response()->json([
            'state' => $freshness,
            'live' => $live,
            'live_error' => $liveError,
            'counts' => [
                'tickets' => DB::table('tk_tickets')->count(),
                'messages' => DB::table('tk_messages')->count(),
                'ticket_messages' => DB::table('tk_ticket_messages')->count(),
                'changes' => DB::table('tk_changes')->count(),
                'chats' => DB::table('tk_chats')->count(),
                'clients' => DB::table('tk_clients')->count(),
            ],
            'clocks' => [
                'delivery' => DB::table('tk_ticket_clock')->whereNotNull('delivery_at')->count(),
                'ack' => DB::table('tk_ticket_clock')->whereNotNull('ack_at')->count(),
                'closed' => DB::table('tk_ticket_clock')->whereNotNull('closed_at')->count(),
                'batch_closed' => DB::table('tk_ticket_clock')->where('closed_is_batch', true)->count(),
            ],
            'pending_scan' => app(\App\Services\Soporte\ShareTokenScanner::class)->pendingCount(),
        ]);
    }

    // =================================================================
    // Recálculo manual de relojes (sólo admin)
    // =================================================================

    /**
     * Botón del tablero: refresca el espejo (`soporte:sync`, incremental por
     * huella) y recalcula los tres relojes (`soporte:recompute-clocks`),
     * EN EL SERVIDOR, en background.
     *
     * Por qué existe este botón y no sólo el cron:
     *  - `soporte:sync` (cada 15 min) replica el espejo pero NO calcula
     *    relojes (documentado en `SoporteRecomputeClocksCommand`).
     *  - `soporte:recompute-clocks` es manual (CLI). Este endpoint lo expone
     *    al operador para que, tras cambiar el regex de tokens o declarar un
     *    mapeo, vea el efecto sin entrar a la terminal.
     *  - La mediana de entrega se recalcula al instante: el tablero la lee de
     *    `tk_ticket_clock` en el request (no está cacheada), y los agregados
     *    de reportes se invalidan con `last_ok_at` del espejo, que el sync
     *    al inicio de esta corrida actualiza.
     *
     * Lanza la cadena por `RunsBackgroundCommands` (mismo patrón que
     * `POST /admin/soporte/sincronizar`) y devuelve un runId para el polling.
     *
     * Doble guarda: middleware `admin` + esta comprobación.
     */
    public function recompute(Request $request): JsonResponse
    {
        $user = $this->user($request);
        if (!$user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $runId = 'srk_' . bin2hex(random_bytes(6));
        $full = $request->boolean('full', false);

        $cacheKey = 'soporte:recompute_run:' . $runId;
        $cacheState = [
            'status' => 'running',
            'phase' => 'sync+recompute',
            'full' => $full,
            'started_at' => now()->toIso8601String(),
            'started_by' => $user->id,
        ];
        cache()->put($cacheKey, $cacheState, now()->addHours(2));

        // Misma CLI que el comando manual: el binario PHP se resuelve con
        // `resolvePhpCli()` porque bajo FPM `PHP_BINARY` es php-fpm.
        $phpCli = $this->resolvePhpCli();
        $artisan = escapeshellarg(base_path('artisan'));

        // Siempre encadena sync + recálculo:
        //  - `soporte:sync` incremental es barato (la huella corta la corrida
        //    si no cambió nada, ~20 ms), así que refrescar el espejo no cuesta.
        //  - `--full` sólo si el operador lo pide (descarga completa ~8 s).
        //  - El sync va con `;` y NO con `&&`: el recálculo trabaja sobre el
        //    espejo LOCAL, así que con el origen caído sigue siendo válido y
        //    un sync fallido no debe impedir recalcular. El estado del origen
        //    lo declara el badge de frescura.
        //  - El marcador `ok` sólo se escribe si `recompute-clocks` salió 0:
        //    es la señal que usa el polling para cerrar el run en `done`.
        //    Sin él (y con el `end` del wrapper ya puesto) el run es `error`.
        //
        // Prefix con `cd` + binario CLI: `execBackground` sólo arma el
        // wrapper de background, no resuelve cwd ni binario.
        $cmd = 'cd ' . escapeshellarg(base_path()) . ' && '
            . $phpCli . ' ' . $artisan . ' soporte:sync' . ($full ? ' --full' : '') . '; '
            . $phpCli . ' ' . $artisan . ' soporte:recompute-clocks'
            . ' && echo "' . '[soporte-recompute:' . $runId . '] ok' . '"';

        $ok = $this->execBackground(
            $cmd,
            'soporte-recompute:' . $runId,
            storage_path('logs/soporte-recompute.log'),
            $cacheKey
        );

        if (!$ok) {
            cache()->forget($cacheKey);

            return response()->json(['error' => 'No se pudo lanzar el recálculo.'], 500);
        }

        return response()->json(['runId' => $runId, 'full' => $full], 202);
    }

    /**
     * Polling del recálculo. Mira el cache del run; si el proceso ya no
     * existe (crash, expiración), declara `unknown` en vez de quedarse en
     * `running` para siempre.
     */
    public function recomputeStatus(Request $request, string $runId): JsonResponse
    {
        $user = $this->user($request);
        if (!$user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $state = cache()->get('soporte:recompute_run:' . $runId);

        if ($state === null) {
            return response()->json([
                'run' => ['status' => 'unknown'],
                'error' => 'Run no encontrado o expirado.',
            ], 404);
        }

        // Cierre del run leyendo los marcadores de log (el cache nace en
        // `running` y el trait sólo escribe `error` si el wrapper de bash
        // falla). El comando escribe `] ok` en su log si `recompute-clocks`
        // salió 0; el wrapper escribe `] end` al terminar la cadena. Con los
        // dos se distingue done / error / running sin proceso que monitorear.
        if ($state['status'] === 'running') {
            $detected = $this->recomputeRunState($runId);

            if ($detected !== 'running') {
                $state['status'] = $detected;
                $state['finished_at'] = now()->toIso8601String();
                cache()->put('soporte:recompute_run:' . $runId, $state, now()->addHours(2));
            }
        }

        return response()->json([
            'run' => $state,
            'sync' => $this->sync->freshness(),
            'clocks' => [
                'delivery' => DB::table('tk_ticket_clock')->whereNotNull('delivery_at')->count(),
                'ack' => DB::table('tk_ticket_clock')->whereNotNull('ack_at')->count(),
                'closed' => DB::table('tk_ticket_clock')->whereNotNull('closed_at')->count(),
            ],
        ]);
    }

    /**
     * Estado observado de un run a partir de sus marcadores de log.
     *
     *  - `done`: el comando escribió `[soporte-recompute:<runId>] ok` en
     *    `storage/logs/soporte-recompute.log` (sólo ocurre si
     *    `soporte:recompute-clocks` salió 0).
     *  - `error`: el wrapper ya escribió `] end ` en
     *    `/tmp/kilo_artisan_bg.log` (la cadena terminó) pero no hubo `ok`
     *    (el recálculo falló).
     *  - `running`: ninguno de los dos.
     *
     * Ambos needles llevan el runId, así que corridas concurrentes no se
     * confunden.
     *
     * @return 'running'|'done'|'error'
     */
    private function recomputeRunState(string $runId): string
    {
        $tag = '[soporte-recompute:' . $runId . ']';

        $cmdLog = storage_path('logs/soporte-recompute.log');
        if (is_readable($cmdLog)) {
            $out = (string) shell_exec(
                'grep -F -m1 ' . escapeshellarg($tag . ' ok') . ' '
                . escapeshellarg($cmdLog) . ' 2>/dev/null'
            );
            if (trim($out) !== '') {
                return 'done';
            }
        }

        $bgLog = '/tmp/kilo_artisan_bg.log';
        if (is_readable($bgLog)) {
            $out = (string) shell_exec(
                'grep -F -m1 ' . escapeshellarg($tag . ' end ') . ' '
                . escapeshellarg($bgLog) . ' 2>/dev/null'
            );
            if (trim($out) !== '') {
                return 'error';
            }
        }

        return 'running';
    }

    // =================================================================
    // Helpers
    // =================================================================

    private function user(Request $request): User
    {
        $user = User::find(Session::get('user_id'));

        if ($user === null) {
            abort(401, 'Sesión no válida.');
        }

        return $user;
    }

    /**
     * Query base de tickets con el muro de tenant aplicado.
     *
     * @param  array<int, string>  $codes  `['*']` = admin
     */
    private function ticketQuery(array $codes, bool $excludePress): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('tk_tickets as t');

        if ($codes !== ['*']) {
            $query->whereIn('t.client_code', $codes);
        }

        if ($excludePress) {
            // Se excluyen los TICKETS marcados como aviso de prensa, NO los
            // chats enteros.
            //
            // Por qué: `tk_chats.press_dominant` es una heurística gruesa del
            // origen y está mal medida. Verificado: el chat "Punto solicitudes"
            // tiene `press_dominant=true` pero sólo 3 de sus 526 tickets son
            // avisos de prensa. Excluir el chat completo borraba 523 tickets
            // legítimos del cliente.
            //
            // `tk_tickets.is_press_notice` es el dato por-ticket y es exacto.
            // Además se replica `support_ticket_filter()` del origen: el
            // ruido/informativo (`case_class`) tampoco es ticket de soporte.
            SupportTicketScope::apply($query, 't');
        }

        return $query;
    }

    /**
     * Traduce un período de la petición a un rango de fechas.
     *
     * Prioridad: `from`/`to` explícitos > `preset` > preset por defecto.
     *
     * Un preset son MESES CALENDARIO ("últimos 3 meses" = desde el día 1 del
     * mes de hace 3 hasta hoy), que es como lo lee un operador, no 90 días
     * móviles.
     *
     * El rango se AJUSTA a la cobertura real del alcance: si el cliente sólo
     * tiene 2 meses de datos, "último año" devuelve esos 2 meses. Nunca se
     * inventa un período vacío al principio.
     *
     * @param  array<int, string>|null  $codes  para acotar la cobertura
     * @return array{0: Carbon, 1: Carbon, 2: array}
     */
    private function resolvePeriod(?string $from, ?string $to, ?string $preset = null, ?array $codes = null): array
    {
        $coverage = $this->coverageFor($codes);
        $today = Carbon::now()->endOfDay();

        // 1. Rango explícito: manda sobre todo.
        if ($from !== null || $to !== null) {
            $toDate = $to !== null ? Carbon::parse($to)->endOfDay() : $today;
            $fromDate = $from !== null
                ? Carbon::parse($from)->startOfDay()
                : ($coverage['first'] !== null ? Carbon::parse($coverage['first'])->startOfDay() : $toDate->copy()->subDays(30)->startOfDay());

            return [
                $fromDate,
                $toDate,
                [
                    'kind' => 'custom',
                    'preset' => null,
                    'label' => 'Personalizado',
                    'clamped' => false,
                    'coverage' => $coverage,
                ],
            ];
        }

        // 2. Preset
        $presets = (array) config('soporte.period_presets', []);
        $key = $preset !== null && isset($presets[$preset])
            ? $preset
            : (string) config('soporte.default_period_preset', '3m');

        if (!isset($presets[$key])) {
            $key = '3m';
        }

        $months = $presets[$key]['months'] ?? null;
        $label = $presets[$key]['label'] ?? $key;

        // "Todo el registro": desde el primer ticket del alcance.
        if ($months === null) {
            $fromDate = $coverage['first'] !== null
                ? Carbon::parse($coverage['first'])->startOfDay()
                : $today->copy()->subDays((int) config('soporte.default_period_days', 30))->startOfDay();

            return [
                $fromDate,
                $today,
                [
                    'kind' => 'all',
                    'preset' => $key,
                    'label' => $label,
                    'clamped' => false,
                    'coverage' => $coverage,
                ],
            ];
        }

        // Mes calendario: el día 1 del mes de hace N meses.
        $fromDate = $today->copy()->startOfMonth()->subMonths($months - 1)->startOfDay();

        // Ajuste a la cobertura: nunca antes del primer registro.
        $clamped = false;
        if ($coverage['first'] !== null) {
            $firstData = Carbon::parse($coverage['first'])->startOfDay();
            if ($firstData->gt($fromDate)) {
                $fromDate = $firstData;
                $clamped = true;
            }
        }

        return [
            $fromDate,
            $today,
            [
                'kind' => 'preset',
                'preset' => $key,
                'label' => $label,
                // `clamped` = el botón pedía más historia de la que existe.
                'clamped' => $clamped,
                'coverage' => $coverage,
            ],
        ];
    }

    /**
     * Cobertura real de datos del alcance: desde cuándo hay registros y hasta
     * cuándo. Es el "testigo" que la interfaz muestra para que el operador
     * sepa qué está mirando.
     *
     * NO se calcula sobre el rango pedido: es el universo disponible. Un
     * cliente con 2 meses de datos y un botón "último año" debe mostrar
     * "registro desde 27/06/2026", no un año vacío.
     *
     * @param  array<int, string>|null  $codes
     * @return array{first: ?string, last: ?string, days: int, tickets: int, months_available: int, per_client: array}
     */
    private function coverageFor(?array $codes): array
    {
        // Cobertura del alcance sobre el universo completo (como el tablero
        // del origen, que no filtra por fecha): así el preset «todo» empieza
        // en el primer registro real y no recorta avisos antiguos.
        $query = DB::table('tk_tickets')
            ->whereNotNull('fecha');

        if ($codes !== null && $codes !== ['*']) {
            $query->whereIn('client_code', $codes);
        }

        $agg = (clone $query)
            ->selectRaw('min(fecha) as first, max(fecha) as last, count(*) as total')
            ->first();

        $first = $agg?->first ? Carbon::parse($agg->first) : null;
        $last = $agg?->last ? Carbon::parse($agg->last) : null;

        // Meses distintos con datos: la granularidad real de la serie.
        $monthsAvailable = (int) (clone $query)
            ->selectRaw("count(distinct to_char(fecha, 'YYYY-MM')) as n")
            ->value('n');

        $perClient = [];
        if ($codes === null || $codes === ['*']) {
            $perClientQuery = DB::table('tk_tickets')
                ->whereNotNull('fecha')
                ->whereNotNull('client_code');
            SupportTicketScope::apply($perClientQuery, '');

            $rows = $perClientQuery
                ->selectRaw('client_code, min(fecha) as first, max(fecha) as last, count(*) as total')
                ->groupBy('client_code')
                ->get();

            foreach ($rows as $r) {
                $perClient[$r->client_code] = [
                    'first' => Carbon::parse($r->first)->toDateString(),
                    'last' => Carbon::parse($r->last)->toDateString(),
                    'tickets' => (int) $r->total,
                ];
            }
        }

        return [
            'first' => $first?->toIso8601String(),
            'last' => $last?->toIso8601String(),
            'days' => ($first && $last) ? (int) $first->diffInDays($last) + 1 : 0,
            'tickets' => (int) ($agg?->total ?? 0),
            'months_available' => $monthsAvailable,
            'per_client' => $perClient,
        ];
    }

    private function vocabularyHas(string $kind, string $value): bool
    {
        return DB::table('tk_vocabulary')
            ->where('kind', $kind)
            ->where('value', $value)
            ->exists();
    }

    private function stateLabel(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        static $cache = [];
        if (isset($cache[$value])) {
            return $cache[$value];
        }

        $label = DB::table('tk_vocabulary')
            ->where('kind', 'state')
            ->where('value', $value)
            ->value('label');

        return $cache[$value] = ($label ?? $value);
    }

    private function stateColor(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        static $cache = [];
        if (array_key_exists($value, $cache)) {
            return $cache[$value];
        }

        $color = DB::table('tk_vocabulary')
            ->where('kind', 'state')
            ->where('value', $value)
            ->value('color');

        return $cache[$value] = $color;
    }

    private function clientLabel(?string $code): string
    {
        if ($code === null) {
            return '(sin cliente)';
        }

        static $cache = [];
        if (isset($cache[$code])) {
            return $cache[$code];
        }

        $name = DB::table('tk_clients')->where('code', $code)->value('name');

        return $cache[$code] = ($name ?? $code);
    }

    private function secondsBetween($from, $to): ?int
    {
        if ($from === null || $to === null) {
            return null;
        }

        $f = Carbon::parse($from);
        $t = Carbon::parse($to);

        if ($t->lt($f)) {
            return null;
        }

        return (int) $f->diffInSeconds($t);
    }

    private function excerpt(?string $text, int $len): ?string
    {
        if ($text === null) {
            return null;
        }

        return mb_strlen($text) <= $len ? $text : mb_substr($text, 0, $len) . '…';
    }

    private function fmtSeconds(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' s';
        }
        if ($seconds < 3600) {
            return round($seconds / 60) . ' min';
        }
        if ($seconds < 86400) {
            return round($seconds / 3600, 1) . ' h';
        }

        return round($seconds / 86400, 1) . ' d';
    }
}
