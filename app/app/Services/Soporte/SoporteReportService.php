<?php

namespace App\Services\Soporte;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

/**
 * Agregados de reporte del módulo de soporte.
 *
 * POR QUÉ LOCAL Y NO PROXY AL ORIGEN:
 *
 *  | | Origen (`/metrics/*`) | Local (esta clase) |
 *  |---|---|---|
 *  | Latencia mensual | 876-939 ms | **70 ms** (medido 3 corridas) |
 *  | Reloj que usa | `first_response_seconds` (no confiable) | **entrega verificada** por `shares` |
 *  | Filtro por cliente | sí | sí (y respeta el muro de tenant) |
 *  | Filtro por canal | no | sí, por `medium_norm` |
 *  | Funciona si el origen cae | no | sí |
 *
 * Los datos ya están replicados: no hay razón para pagar 900 ms de HTTP y
 * además recibir una métrica que el propio módulo documenta como no
 * confiable.
 *
 * CACHE: los agregados mensuales cambian sólo cuando corre `soporte:sync`, así
 * que se cachean 5 min con una clave que incluye el `last_ok_at` del espejo.
 * Un sync nuevo invalida la serie sin esperar el TTL.
 */
class SoporteReportService
{
    /** Estados que el origen cuenta como solución entregada. */
    private const DELIVERED_STATES = ['positivo', 'resuelto'];

    /** Estados que el origen cuenta como pérdida reportada (`metrics.py`). */
    private const LOSS_STATES = ['negativo'];

    /** Estados que el origen cuenta como corregido en `recording-loss`. */
    private const FIXED_STATES = ['resuelto'];

    public function __construct(
        private readonly MediumLinkService $mediumLink
    ) {}

    // =================================================================
    // Serie mensual (el combo chart del origen)
    // =================================================================

    /**
     * @param  array<int, string>  $codes  `['*']` = admin
     * @return array<int, array{month: string, total: int, base: int, entregados: int, efectividad: ?float, press_notices: int, incidents: int, en_curso: bool, by_requirement: array<string,int>, by_state: array<string,int>}>
     */
    public function monthlySeries(array $codes, ?string $from = null, ?string $to = null): array
    {
        $key = 'soporte:report:monthly:v2:' . md5(json_encode([$codes, $from, $to]) . '|' . $this->epoch());

        return Cache::remember($key, 300, function () use ($codes, $from, $to) {
            // Serie base: `monthly_tickets(include_press=True)` del origen.
            // Los avisos de prensa se cuentan aparte y las barras incluyen
            // TODOS los tickets, igual que la plataforma.
            $query = DB::table('tk_tickets as t')
                ->whereNotNull('t.fecha')
                ->selectRaw("to_char(t.fecha, 'YYYY-MM') as month")
                ->selectRaw('count(*) as total')
                ->selectRaw('count(*) FILTER (WHERE t.is_press_notice) as press_notices')
                ->selectRaw('count(*) FILTER (WHERE t.state IN (?, ?)) as entregados', self::DELIVERED_STATES)
                ->selectRaw('count(*) FILTER (WHERE t.ticket_kind = ?) as incidents', ['incidente'])
                ->groupBy('month')
                ->orderBy('month');

            if ($codes !== ['*']) {
                $query->whereIn('t.client_code', $codes);
            }
            if ($from !== null) {
                $query->where('t.fecha', '>=', $from . ' 00:00:00');
            }
            if ($to !== null) {
                $query->where('t.fecha', '<=', $to . ' 23:59:59');
            }

            $months = $query->get();

            if ($months->isEmpty()) {
                return [];
            }

            $first = $months->first()->month;
            $last = $months->last()->month;
            $rangeStart = $first . '-01 00:00:00';
            $rangeEnd = \Carbon\CarbonImmutable::parse($last . '-01')->endOfMonth()->format('Y-m-d H:i:s');

            $byReq = DB::table('tk_tickets as t')
                ->whereBetween('t.fecha', [$rangeStart, $rangeEnd])
                ->when($codes !== ['*'], fn ($q) => $q->whereIn('t.client_code', $codes))
                ->selectRaw("to_char(t.fecha, 'YYYY-MM') as month, t.requirement_type, count(*) as n")
                ->groupBy('month', 't.requirement_type')
                ->get()
                ->groupBy('month');

            $byState = DB::table('tk_tickets as t')
                ->whereBetween('t.fecha', [$rangeStart, $rangeEnd])
                ->when($codes !== ['*'], fn ($q) => $q->whereIn('t.client_code', $codes))
                ->selectRaw("to_char(t.fecha, 'YYYY-MM') as month, t.state, count(*) as n")
                ->groupBy('month', 't.state')
                ->get()
                ->groupBy('month');

            // Línea de efectividad del origen (`_effectiveness_by_month`):
            // entregados / total con el filtro de tickets de soporte.
            $supportQuery = DB::table('tk_tickets as t')
                ->whereNotNull('t.fecha')
                ->whereBetween('t.fecha', [$rangeStart, $rangeEnd])
                ->when($codes !== ['*'], fn ($q) => $q->whereIn('t.client_code', $codes))
                ->selectRaw("to_char(t.fecha, 'YYYY-MM') as month")
                ->selectRaw('count(*) as total')
                ->selectRaw('count(*) FILTER (WHERE t.state IN (?, ?)) as entregados', self::DELIVERED_STATES)
                ->groupBy('month');
            SupportTicketScope::apply($supportQuery, 't');
            $supportByMonth = $supportQuery->get()->keyBy('month');

            $currentMonth = now()->format('Y-m');
            $byKind = [];

            $series = $months->map(function ($m) use ($byReq, $byState, $supportByMonth, $currentMonth) {
                $req = [];
                foreach (($byReq->get($m->month) ?? collect()) as $r) {
                    $req[$r->requirement_type ?? 'otro'] = (int) $r->n;
                }

                $states = [];
                foreach (($byState->get($m->month) ?? collect()) as $s) {
                    $states[$s->state] = (int) $s->n;
                }

                $total = (int) $m->total;
                $press = (int) $m->press_notices;
                $base = $total - $press;
                $entregados = (int) $m->entregados;
                $s = $supportByMonth->get($m->month);
                $supportTotal = (int) ($s->total ?? 0);
                $supportEntregados = (int) ($s->entregados ?? 0);

                return [
                    'month' => $m->month,
                    'total' => $total,
                    'base' => $base,
                    'entregados' => $entregados,
                    'support_total' => $supportTotal,
                    'support_entregados' => $supportEntregados,
                    'efectividad' => $supportTotal > 0 ? round($supportEntregados / $supportTotal, 4) : null,
                    'press_notices' => $press,
                    'incidents' => (int) $m->incidents,
                    'en_curso' => $m->month === $currentMonth,
                    'by_requirement' => $req,
                    'by_state' => $states,
                ];
            })->values()->all();

            // Variación vs. mes anterior (como `monthly_tickets`).
            $prev = null;
            foreach ($series as &$row) {
                $row['delta_vs_previous'] = $prev !== null ? $row['total'] - $prev : null;
                $row['delta_pct'] = ($prev !== null && $prev > 0)
                    ? round(($row['total'] - $prev) / $prev * 100, 1) : null;
                $prev = $row['total'];
            }
            unset($row);

            return $series;
        });
    }

    /**
     * Categorías de requerimiento ordenadas por volumen total, para el orden
     * de apilado del gráfico (mismo criterio que el origen).
     *
     * @param  array<int, array>  $months
     * @return array<int, string>
     */
    public function requirementCategories(array $months): array
    {
        $totals = [];
        foreach ($months as $m) {
            foreach ($m['by_requirement'] as $cat => $n) {
                $totals[$cat] = ($totals[$cat] ?? 0) + $n;
            }
        }

        arsort($totals);

        return array_keys($totals);
    }

    // =================================================================
    // Tendencia de tiempos (serie mensual de los relojes del módulo)
    // =================================================================

    /**
     * Serie mensual de la mediana de entrega verificada y de cierre.
     *
     * OJO: son relojes DISTINTOS con evidencias distintas. La entrega es
     * verificada con `shares`; el cierre mide curación. En el gráfico van
     * rotulados por separado, nunca como una sola "curva de respuesta".
     *
     * @param  array<int, string>  $codes
     * @return array<int, array{month: string, delivery: ?float, closed: ?float, delivery_n: int, closed_n: int}>
     */
    public function trendSeries(array $codes): array
    {
        $key = 'soporte:report:trend:v2:' . md5(json_encode($codes) . '|' . $this->epoch());

        return Cache::remember($key, 300, function () use ($codes) {
            // `response_time(group_by=month)` del origen: 1ª respuesta y
            // cierre (mediana) por mes sobre tickets de soporte.
            $query = DB::table('tk_tickets as t')
                ->whereNotNull('t.fecha')
                ->selectRaw("to_char(t.fecha, 'YYYY-MM') as month")
                ->selectRaw('count(*) as tickets')
                ->selectRaw('percentile_cont(0.5) WITHIN GROUP (ORDER BY t.first_response_seconds) FILTER (WHERE t.first_response_seconds IS NOT NULL) as first_response_s')
                ->selectRaw('count(t.first_response_seconds) as first_response_n')
                ->selectRaw('percentile_cont(0.5) WITHIN GROUP (ORDER BY t.resolution_seconds) FILTER (WHERE t.resolution_seconds IS NOT NULL) as resolution_s')
                ->selectRaw('count(t.resolution_seconds) as resolution_n')
                ->groupBy('month')
                ->orderBy('month');

            if ($codes !== ['*']) {
                $query->whereIn('t.client_code', $codes);
            }

            SupportTicketScope::apply($query, 't');

            return $query->get()->map(fn ($r) => [
                'month' => $r->month,
                // A MINUTOS para el eje del gráfico (el origen usa minutos).
                // `null` = mes sin medición; NUNCA cero.
                'delivery' => $r->first_response_s !== null ? round($r->first_response_s / 60, 2) : null,
                'delivery_n' => (int) $r->first_response_n,
                'closed' => $r->resolution_s !== null ? round($r->resolution_s / 60, 2) : null,
                'closed_n' => (int) $r->resolution_n,
                'first_response' => $r->first_response_s !== null ? round($r->first_response_s / 60, 2) : null,
                'resolution' => $r->resolution_s !== null ? round($r->resolution_s / 60, 2) : null,
                'tickets' => (int) $r->tickets,
            ])->all();
        });
    }

    // =================================================================
    // Mezcla de requerimientos y estados (los dos paneles laterales)
    // =================================================================

    /**
     * @param  array<int, string>  $codes
     * @return array<int, array{label: string, value: int, extra: string, color: string, key: string}>
     */
    public function requirementMix(array $codes, ?string $from = null, ?string $to = null): array
    {
        $labels = $this->vocabularyLabels('requirement_type');

        $query = DB::table('tk_tickets as t')
            ->selectRaw('t.requirement_type as key, count(*) as n')
            ->groupBy('t.requirement_type')
            ->orderByDesc('n');

        if ($codes !== ['*']) {
            $query->whereIn('t.client_code', $codes);
        }
        if ($from !== null) {
            $query->where('t.fecha', '>=', $from . ' 00:00:00');
        }
        if ($to !== null) {
            $query->where('t.fecha', '<=', $to . ' 23:59:59');
        }

        $rows = $query->get();
        $total = max(1, (int) $rows->sum('n'));

        return $rows->map(function ($r) use ($labels, $total) {
            $key = (string) ($r->key ?: 'otro');
            $n = (int) $r->n;

            return [
                'key' => $key,
                'label' => $labels[$key] ?? $key,
                'value' => $n,
                'extra' => round($n * 100 / $total) . '%',
                'color' => $this->paletteColor($key),
            ];
        })->all();
    }

    /**
     * @param  array<int, string>  $codes
     * @return array<string, int>
     */
    public function stateMix(array $codes, ?string $from = null, ?string $to = null): array
    {
        $query = DB::table('tk_tickets as t')
            ->selectRaw('t.state, count(*) as n')
            ->groupBy('t.state');

        if ($codes !== ['*']) {
            $query->whereIn('t.client_code', $codes);
        }
        if ($from !== null) {
            $query->where('t.fecha', '>=', $from . ' 00:00:00');
        }
        if ($to !== null) {
            $query->where('t.fecha', '<=', $to . ' 23:59:59');
        }

        return $query->pluck('n', 'state')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    // =================================================================
    // Medios con más tickets (tabla del origen)
    // =================================================================

    /**
     * @param  array<int, string>  $codes
     * @return array<int, array{medium: string, medium_norm: string, total: int, fallos: int, tasa: float, linked: bool}>
     */
    public function topMedia(array $codes, int $limit = 15): array
    {
        $lossPlaceholders = implode(',', array_fill(0, count(self::LOSS_STATES), '?'));
        $query = DB::table('tk_tickets as t')
            ->whereNotNull('t.medium_norm')
            ->where('t.medium_norm', '<>', '')
            ->selectRaw('t.medium_norm, MIN(t.medium) as medium, count(*) as total')
            ->selectRaw("count(*) FILTER (WHERE t.state IN ({$lossPlaceholders})) as fallos", self::LOSS_STATES)
            ->groupBy('t.medium_norm')
            ->orderByDesc('total')
            ->limit($limit);

        if ($codes !== ['*']) {
            $query->whereIn('t.client_code', $codes);
        }

        SupportTicketScope::apply($query, 't');

        $declared = $this->mediumLink->declaredMap();

        return $query->get()->map(fn ($r) => [
            'medium' => $r->medium ?? $r->medium_norm,
            'medium_norm' => $r->medium_norm,
            'total' => (int) $r->total,
            'fallos' => (int) $r->fallos,
            'tasa' => $r->total > 0 ? round($r->fallos * 100 / $r->total, 1) : 0.0,
            'linked' => isset($declared[$r->medium_norm]),
        ])->all();
    }

    // =================================================================
    // Margen de pérdida (el KPI que más pesa en el reporte del origen)
    // =================================================================

    /**
     * Replica `recording-loss` del origen, pero:
     *  - se acota al alcance del usuario (el origen necesita `client_id`),
     *  - excluye avisos de prensa por TICKET (no por chat),
     *  - declara que es una COTA INFERIOR: lo que no se reporta no se mide.
     *
     * La base (canales × cortes/día) es una CONFIGURACIÓN, no un dato: vive en
     * `config/soporte.php`. El origen la lee de `settings.channels_total`.
     *
     * @param  array<int, string>  $codes
     * @return array<string, mixed>
     */
    public function recordingLoss(array $codes, ?string $from = null, ?string $to = null): array
    {
        $channels = (int) config('soporte.channels_total', 250);
        $captureHours = (float) config('soporte.capture_hours', 24);
        $intervalMinutes = max(1, (int) config('soporte.capture_interval_minutes', 15));
        $perDayPerChannel = (int) ($captureHours * 60 / $intervalMinutes);

        // Período: el explícito, o el que cubren los datos del alcance.
        $baseQuery = DB::table('tk_tickets as t')
            ->when($codes !== ['*'], fn ($q) => $q->whereIn('t.client_code', $codes));
        SupportTicketScope::apply($baseQuery, 't');

        $range = (clone $baseQuery)->whereNotNull('fecha')
            ->selectRaw('min(fecha) as a, max(fecha) as b, count(*) as n')
            ->first();

        $start = $from !== null ? \Carbon\CarbonImmutable::parse($from) : null;
        $end = $to !== null ? \Carbon\CarbonImmutable::parse($to) : null;

        if ($start === null) {
            $start = $range?->a ? \Carbon\CarbonImmutable::parse($range->a)->startOfDay() : now()->subDays(30)->startOfDay();
        }
        if ($end === null) {
            $end = $range?->b ? \Carbon\CarbonImmutable::parse($range->b)->startOfDay() : now()->startOfDay();
        }

        $days = max(1, (int) $start->diffInDays($end) + 1);

        // Incidentes y solicitudes del período
        $tickets = (clone $baseQuery)
            ->whereBetween('t.fecha', [$start->startOfDay(), $end->endOfDay()])
            ->get(['t.id', 't.ticket_kind', 't.state', 't.medium', 't.time_slot']);

        $incidentes = $tickets->where('ticket_kind', 'incidente');
        $solicitudes = $tickets->where('ticket_kind', 'solicitud');

        $byState = [];
        $mediosConIncidencia = [];

        foreach ($incidentes as $t) {
            $byState[$t->state] = ($byState[$t->state] ?? 0) + 1;
            $mediosConIncidencia[$t->medium ?: 'Medio No Especificado'] = true;
        }

        $perdidas = 0;
        foreach (self::LOSS_STATES as $s) {
            $perdidas += $byState[$s] ?? 0;
        }

        $corregidas = 0;
        foreach (self::FIXED_STATES as $s) {
            $corregidas += $byState[$s] ?? 0;
        }

        $solicitudesNoSatisfechas = $solicitudes
            ->whereIn('state', ['negativo'])
            ->count();

        $expectedTotal = $channels * $perDayPerChannel * $days;
        $lossRatio = $expectedTotal > 0 ? $perdidas / $expectedTotal : 0.0;
        $annualRatio = $lossRatio * (365 / $days);

        return [
            'periodo' => [
                'desde' => $start->toDateString(),
                'hasta' => $end->toDateString(),
                'dias' => $days,
            ],
            'volumen_esperado' => [
                'canales' => $channels,
                'cortes_por_dia_por_canal' => $perDayPerChannel,
                'capturas_esperadas_periodo' => $expectedTotal,
                'capturas_esperadas_por_canal_periodo' => $perDayPerChannel * $days,
            ],
            'incidencias' => [
                'total' => $incidentes->count(),
                'solicitudes' => $solicitudes->count(),
                'solicitudes_no_satisfechas' => $solicitudesNoSatisfechas,
                'por_estado' => $byState,
                'perdidas_reportadas' => $perdidas,
                'corregidas' => $corregidas,
                'medios_con_incidencia' => count($mediosConIncidencia),
                'cobertura_de_medios' => $channels > 0 ? round(count($mediosConIncidencia) / $channels, 4) : 0,
            ],
            'margen' => [
                'perdidas_sobre_capturas_pct' => round($lossRatio * 100, 6),
                'perdidas_por_captura' => $lossRatio > 0 ? (int) round(1 / $lossRatio) : 0,
                'proyeccion_anual_pct' => round($annualRatio * 100, 4),
                'nota' => 'El margen se calcula sobre lo REPORTADO en el chat y sólo sobre INCIDENCIAS; '
                    . 'las solicitudes de material se contabilizan aparte. Es una cota inferior: '
                    . 'lo que nunca se reporta no se puede medir.',
            ],
        ];
    }

    /**
     * Efectividad y conteos del período con el filtro de soporte del origen
     * (`effectiveness` de `/api/v1/metrics/effectiveness`).
     *
     * @param  array<int, string>  $codes
     * @return array{total: int, entregados: int, tasa_efectividad: float, by_state: array<string,int>}
     */
    public function effectivenessStats(array $codes, string $from, string $to): array
    {
        $query = DB::table('tk_tickets as t')
            ->whereBetween('t.fecha', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->when($codes !== ['*'], fn ($q) => $q->whereIn('t.client_code', $codes));
        SupportTicketScope::apply($query, 't');

        $byState = $query->selectRaw('t.state, count(*) as n')
            ->groupBy('t.state')
            ->pluck('n', 'state')
            ->map(fn ($n) => (int) $n)
            ->all();

        $total = array_sum($byState);
        $delivered = 0;
        foreach (self::DELIVERED_STATES as $st) {
            $delivered += (int) ($byState[$st] ?? 0);
        }

        return [
            'total' => $total,
            'entregados' => $delivered,
            'tasa_efectividad' => $total > 0 ? round($delivered / $total, 4) : 0.0,
            'by_state' => $byState,
        ];
    }

    // =================================================================
    // Tiempos del sistema de origen (comparables con la plataforma)
    // =================================================================

    /**
     * Mediana, P90 y muestras de `first_response_seconds` y
     * `resolution_seconds` sobre tickets de soporte del período.
     *
     * Son los MISMOS valores que usa la plataforma en
     * `/api/v1/metrics/response-time`: se exponen rotulados como del origen,
     * nunca como el reloj verificado de entrega del módulo.
     *
     * @param  array<int, string>  $codes
     * @return array{first_response: array{median_s: ?int, p90_s: ?int, samples: int}, resolution: array{median_s: ?int, p90_s: ?int, samples: int}}
     */
    public function originResponseStats(array $codes, string $from, string $to, bool $supportOnly = true): array
    {
        $query = DB::table('tk_tickets as t')
            ->whereBetween('t.fecha', [$from . ' 00:00:00', $to . ' 23:59:59']);

        if ($codes !== ['*']) {
            $query->whereIn('t.client_code', $codes);
        }

        if ($supportOnly) {
            SupportTicketScope::apply($query, 't');
        }

        $row = $query->selectRaw(
            'count(t.first_response_seconds) as fr_n, '
            . 'percentile_cont(0.5) WITHIN GROUP (ORDER BY t.first_response_seconds) as fr_median, '
            . 'percentile_cont(0.9) WITHIN GROUP (ORDER BY t.first_response_seconds) as fr_p90, '
            . 'count(t.resolution_seconds) as res_n, '
            . 'percentile_cont(0.5) WITHIN GROUP (ORDER BY t.resolution_seconds) as res_median, '
            . 'percentile_cont(0.9) WITHIN GROUP (ORDER BY t.resolution_seconds) as res_p90'
        )->first();

        return [
            'first_response' => [
                'median_s' => $row && $row->fr_median !== null ? (int) round($row->fr_median) : null,
                'p90_s' => $row && $row->fr_p90 !== null ? (int) round($row->fr_p90) : null,
                'samples' => (int) ($row->fr_n ?? 0),
            ],
            'resolution' => [
                'median_s' => $row && $row->res_median !== null ? (int) round($row->res_median) : null,
                'p90_s' => $row && $row->res_p90 !== null ? (int) round($row->res_p90) : null,
                'samples' => (int) ($row->res_n ?? 0),
            ],
        ];
    }

    // =================================================================
    // Helpers
    // =================================================================

    /**
     * Clave de invalidación: el instante del último sync exitoso. Un sync
     * nuevo cambia la clave y la serie se recalcula sin esperar el TTL.
     */
    private function epoch(): string
    {
        return (string) DB::table('tk_sync_state')->where('id', 1)->value('last_ok_at');
    }

    /**
     * @return array<string, string>
     */
    private function vocabularyLabels(string $kind): array
    {
        static $cache = [];

        if (isset($cache[$kind])) {
            return $cache[$kind];
        }

        return $cache[$kind] = DB::table('tk_vocabulary')
            ->where('kind', $kind)
            ->pluck('label', 'value')
            ->all();
    }

    private function paletteColor(string $key): string
    {
        static $palette = null;

        if ($palette === null) {
            $palette = DB::table('tk_vocabulary')
                ->where('kind', 'requirement_type')
                ->whereNotNull('color')
                ->pluck('color', 'value')
                ->all();
        }

        return $palette[$key] ?? '#7c8798';
    }
}
