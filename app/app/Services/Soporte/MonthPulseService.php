<?php

namespace App\Services\Soporte;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Pulso del período: el veredicto de un mes (o del corte activo) en una
 * sola tarjeta del tablero.
 *
 * POR QUÉ EXISTE:
 *
 * El tablero declara cifras y coberturas (correcto: una mediana sin su base
 * miente), pero el operador no siempre quiere leer la minucia para saber
 * cómo estuvo el mes. Este servicio comprime el período en UNA tarjeta con
 * semáforo + una fila de señales con su variación vs. el período anterior
 * inmediato + una lectura en una frase.
 *
 * REGLAS QUE SOSTIENE:
 *
 *  1. Avisos de prensa FUERA siempre (`is_press_notice = false`): son otra
 *     clase de evento, no soporte. La tarjeta lo rotula.
 *  2. «Sin solución» y «en revisión» son EXCLuyentes de la efectividad
 *     (denominador = tickets de soporte), igual que `SoporteReportService`.
 *  3. Toda mediana que muestre declara su cobertura junto al número
 *     (spec `dashboard`: ninguna cifra sin su base).
 *  4. La comparación es contra la VENTANA INMEDIATA DE MISMA LONGITUD
 *     (días): sirve igual para presets de 1/3/6/12 meses y para rangos
 *     manuales. Sin datos previos, la señal lo dice en vez de inventar.
 *  5. `null` = sin medición. Nunca cero.
 *
 * CACHE: misma estrategia que los agregados de reporte: la clave incluye
 * `last_ok_at` del espejo, así que un sync (o el botón «Actualizar datos»)
 * invalida sin esperar el TTL.
 */
class MonthPulseService
{
    /** Estados que cuentan como solución entregada. */
    private const FIXED = ['positivo', 'resuelto'];

    /** Estados que cuentan como pérdida reportada (sin solución). */
    private const LOSS = ['negativo', 'fallido'];

    /** Estados de trabajo abierto (sin cerrar). */
    private const OPEN = ['en_revision', 'en_proceso'];

    /**
     * @param  Carbon             $from   inicio del corte (startOfDay)
     * @param  Carbon             $to     fin del corte (endOfDay)
     * @param  array<int, string> $codes  `['*']` = admin
     * @return array<string, mixed>
     */
    public function compute(Carbon $from, Carbon $to, array $codes): array
    {
        $key = 'soporte:pulse:v2:' . md5(json_encode([
            $from->toDateString(),
            $to->toDateString(),
            $codes,
        ]) . '|' . $this->epoch());

        return Cache::remember($key, 300, function () use ($from, $to, $codes) {
            $current = $this->window($from, $to, $codes);

            // Ventana inmediata anterior de MISMA LONGITUD en días.
            $days = max(1, (int) $from->diffInDays($to) + 1);
            $prevTo = $from->copy()->subDay()->endOfDay();
            $prevFrom = $prevTo->copy()->subDays($days - 1)->startOfDay();

            // La ventana anterior SÓLO cuenta como comparable si cabe
            // entera en la cobertura registrada del alcance: comparar
            // contra una ventana que empieza antes del primer dato
            // declararía mejoras/retrocesos sobre datos que no existen.
            $coverageFirst = $this->coverageFirst($codes);
            $prevComparable = $coverageFirst !== ''
                && $prevFrom->toDateString() >= $coverageFirst;

            $previous = ($prevComparable && $prevTo->gte($from->copy()->subYears(2)))
                ? $this->window($prevFrom, $prevTo, $codes)
                : null;

            $total = $current['total'];

            if ($total === 0) {
                return [
                    'tone' => 'none',
                    'total' => 0,
                    'base' => 0,
                    'signals' => [],
                    'read' => 'Sin tickets de soporte en este período (los avisos de prensa no cuentan).',
                    'period' => [
                        'from' => $from->toDateString(),
                        'to' => $to->toDateString(),
                        'days' => $days,
                        'prev_from' => $previous !== null ? $prevFrom->toDateString() : null,
                        'prev_to' => $previous !== null ? $prevTo->toDateString() : null,
                        'prev_available' => $previous !== null && $previous['total'] > 0,
                    ],
                    'medians' => [
                        'first_response_median_s' => null,
                        'first_response_p90_s' => null,
                        'first_response_samples' => 0,
                        'delivery_median_s' => null,
                        'delivery_samples' => 0,
                        'coverage_pct' => 0.0,
                        'prev_delivery_median_s' => null,
                    ],
                ];
            }

            $base = $current['base'];
            $entregados = $current['entregados'];
            $sinSolucion = $current['sin_solucion'];
            $enRevision = $current['en_revision'];
            $parciales = $current['parciales'];

            $efectividad = $base > 0 ? round($entregados * 100 / $base, 1) : null;
            $prevEfectividad = ($previous !== null && $previous['base'] > 0)
                ? round($previous['entregados'] * 100 / $previous['base'], 1)
                : null;

            $tasaSinSolucion = $base > 0 ? $sinSolucion * 100 / $base : 0.0;
            $tasaRevision = $base > 0 ? $enRevision * 100 / $base : 0.0;

            $hasPrev = $previous !== null && $previous['total'] > 0;

            // ── Semáforo ────────────────────────────────────────────────
            // Rojo: lo rojo manda (sin solución o bloqueo por encima de lo
            // razonable, o efectividad degradada). Verde: todo limpio.
            // Ámbar: lo demás (incluye cualquier periodo con "en revisión").
            if (($efectividad !== null && $efectividad < 70)
                || $tasaSinSolucion > 15
                || $tasaRevision > 10) {
                $tone = 'bad';
            } elseif (($efectividad !== null && $efectividad >= 90)
                && $enRevision === 0
                && $tasaSinSolucion <= 5) {
                $tone = 'good';
            } else {
                $tone = 'warn';
            }

            // ── Señales (valor + variación vs. ventana anterior) ───────
            //
            // `good` es lo que hace que SUBIR sea bueno: 'good' = subir es
            // bueno (efectividad), 'bad' = bajar es bueno (sin solución,
            // mediana: más minutos es peor), 'flat' = el volumen no es ni
            // bueno ni malo, sólo contexto.
            $signals = [
                $this->signal('Tickets', (string) $total,
                    $hasPrev ? $total - $previous['total'] : null,
                    'n', 'flat', 'auto'),

                $this->signal('Entregados', (string) $entregados,
                    $hasPrev ? $entregados - $previous['entregados'] : null,
                    'n', 'good', 'auto'),

                $this->signal('Efectividad',
                    $efectividad !== null ? $efectividad . '%' : null,
                    ($efectividad !== null && $prevEfectividad !== null)
                        ? round($efectividad - $prevEfectividad, 1) : null,
                    'pp', 'good', 'auto'),

                $this->signal('Sin solución', (string) $sinSolucion,
                    $hasPrev ? $sinSolucion - $previous['sin_solucion'] : null,
                    'n', 'bad', 'auto'),

                $this->signal('En revisión', (string) $enRevision,
                    $hasPrev ? $enRevision - $previous['en_revision'] : null,
                    'n', 'bad', 'auto'),

                $this->signal('1ª respuesta (mediana)',
                    $current['first_response_median_s'] !== null
                        ? $this->fmtSeconds($current['first_response_median_s']) : null,
                    ($current['first_response_median_s'] !== null && $previous !== null
                        && $previous['first_response_median_s'] !== null)
                        ? round(($current['first_response_median_s'] - $previous['first_response_median_s']) / 60, 1)
                        : null,
                    'min', 'bad', 'auto'),
            ];

            // ── Lectura en una frase ────────────────────────────────────
            $parts = [];
            $parts[] = sprintf(
                '%d tickets de soporte%s',
                $total,
                $parciales > 0 ? sprintf(' (%d parciales)', $parciales) : ''
            );
            if ($efectividad !== null) {
                $parts[] = sprintf(
                    '%d con solución entregada · %s%% de efectividad sobre %d de soporte',
                    $entregados,
                    $efectividad,
                    $base
                );
            }
            $parts[] = $sinSolucion > 0
                ? sprintf('%d sin solución', $sinSolucion)
                : 'ninguno sin solución';
            if ($enRevision > 0) {
                $parts[] = sprintf('%d aún en revisión', $enRevision);
            }
            $read = ucfirst(implode('; ', $parts)) . '.';

            $medianLine = $current['first_response_median_s'] !== null
                ? sprintf(
                    ' 1ª respuesta (mediana) %s medida en %d tickets del período.',
                    $this->fmtSeconds($current['first_response_median_s']),
                    $current['first_response_samples']
                )
                : ' Sin 1ª respuesta medida en el período.';

            return [
                'tone' => $tone,
                'total' => $total,
                'base' => $base,
                'fuera' => $current['fuera'],
                'entregados' => $entregados,
                'sin_solucion' => $sinSolucion,
                'en_revision' => $enRevision,
                'parciales' => $parciales,
                'efectividad' => $efectividad,
                'tasa_sin_solucion_pct' => round($tasaSinSolucion, 1),
                'tasa_revision_pct' => round($tasaRevision, 1),
                'signals' => $signals,
                'read' => $read . $medianLine,
                'period' => [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'days' => $days,
                    'prev_from' => $hasPrev ? $prevFrom->toDateString() : null,
                    'prev_to' => $hasPrev ? $prevTo->toDateString() : null,
                    'prev_available' => $hasPrev,
                ],
                'medians' => [
                    'first_response_median_s' => $current['first_response_median_s'],
                    'first_response_p90_s' => $current['first_response_p90_s'],
                    'first_response_samples' => $current['first_response_samples'],
                    'delivery_median_s' => $current['delivery_median_s'],
                    'delivery_samples' => $current['delivery_samples'],
                    'coverage_pct' => $current['coverage_pct'],
                    'prev_delivery_median_s' => $previous !== null
                        ? $previous['delivery_median_s'] : null,
                ],
            ];
        });
    }

    // =================================================================
    // Ventana
    // =================================================================

    /**
     * Agregados crudos de una ventana de fechas (mismo alcance que el
     * tablero, siempre sin avisos de prensa).
     *
     * @param  array<int, string> $codes
     * @return array<string, mixed>
     */
    private function window(Carbon $from, Carbon $to, array $codes): array
    {
        $baseQuery = function () use ($from, $to, $codes) {
            $q = DB::table('tk_tickets as t')
                ->whereNotNull('t.fecha')
                ->whereBetween('t.fecha', [$from, $to])
                ->when($codes !== ['*'], fn ($q) => $q->whereIn('t.client_code', $codes));

            return SupportTicketScope::apply($q, 't');
        };

        $total = (int) (clone $baseQuery())->count();

        $byState = (clone $baseQuery())
            ->selectRaw('t.state, count(*) as n')
            ->groupBy('t.state')
            ->get()
            ->pluck('n', 'state')
            ->map(fn ($n) => (int) $n);

        $sum = fn (array $states) => (int) collect($states)
            ->sum(fn ($s) => $byState->get($s, 0));

        $fuera = $byState->get('informativo', 0);
        $entregados = $sum(self::FIXED);
        $sinSolucion = $sum(self::LOSS);
        $enRevision = $sum(self::OPEN);
        $parciales = $byState->get('parcial', 0);

        // Reloj de entrega del período (percentiles con la MISMA fórmula
        // que los totales del tablero: delivery >= fecha).
        $clock = (clone $baseQuery())
            ->join('tk_ticket_clock as c', 'c.ticket_id', '=', 't.id')
            ->whereNotNull('c.delivery_at')
            ->whereColumn('c.delivery_at', '>=', 't.fecha')
            ->selectRaw('count(*) as n')
            ->selectRaw('percentile_cont(0.5) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (c.delivery_at - t.fecha))) as median_s')
            ->first();

        $samples = (int) ($clock->n ?? 0);

        // 1ª respuesta del sistema de origen (mismo reloj que la plataforma).
        $fr = (clone $baseQuery())
            ->whereNotNull('t.first_response_seconds')
            ->selectRaw('count(*) as n')
            ->selectRaw('percentile_cont(0.5) WITHIN GROUP (ORDER BY t.first_response_seconds) as median_s')
            ->selectRaw('percentile_cont(0.9) WITHIN GROUP (ORDER BY t.first_response_seconds) as p90_s')
            ->first();

        return [
            'total' => $total,
            'fuera' => $fuera,
            // El tablero del origen calcula efectividad sobre TODOS los
            // tickets de soporte (incluye comunicados en el denominador).
            'base' => $total,
            'first_response_median_s' => $fr?->median_s !== null ? (int) round($fr->median_s) : null,
            'first_response_p90_s' => $fr?->p90_s !== null ? (int) round($fr->p90_s) : null,
            'first_response_samples' => (int) ($fr->n ?? 0),
            'entregados' => $entregados,
            'sin_solucion' => $sinSolucion,
            'en_revision' => $enRevision,
            'parciales' => $parciales,
            'delivery_median_s' => $clock?->median_s !== null ? (int) round($clock->median_s) : null,
            'delivery_samples' => $samples,
            'coverage_pct' => $total > 0 ? round($samples * 100 / $total, 1) : 0.0,
        ];
    }

    // =================================================================
    // Helpers
    // =================================================================

    /**
     * @param  string      $unit      'n' (conteo) | 'pp' (puntos) | 'min'
     * @param  string      $good      'good' subir es bueno · 'bad' bajar es bueno · 'flat' neutro (volumen)
     * @param  string      $direction 'up'|'down' = el valor conocido; 'auto' = según el signo del delta
     * @return array<string, mixed>
     */
    private function signal(
        string $label,
        ?string $value,
        ?float $delta,
        string $unit,
        string $good,
        string $direction
    ): array {
        $arrow = 'flat';
        $text = null;
        $tone = 'flat';

        if ($delta !== null && abs($delta) > 0.0001) {
            $arrow = $delta > 0 ? 'up' : 'down';
            $text = ($delta > 0 ? '+' : '') . rtrim(rtrim(number_format($delta, 1), '0'), '.')
                . ($unit === 'n' ? '' : ' ' . $unit);

            if ($good !== 'flat') {
                if ($direction === 'auto') {
                    // Subir es bueno para 'good'; subir es MALO para 'bad'.
                    $isGood = ($good === 'good') === ($arrow === 'up');
                    $tone = $isGood ? 'good' : 'bad';
                } else {
                    $tone = $arrow === $direction ? 'good' : 'bad';
                }
            }
        }

        return [
            'label' => $label,
            'value' => $value,
            'delta' => $text,
            'arrow' => $arrow,
            'tone' => $tone,
        ];
    }

    private function fmtSeconds(int $s): string
    {
        if ($s < 60) {
            return $s . ' s';
        }
        if ($s < 3600) {
            $m = intdiv($s, 60);
            $r = $s % 60;

            return $m . ' min' . ($r > 0 ? ' ' . $r . ' s' : '');
        }

        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);

        return $h . ' h' . ($m > 0 ? ' ' . $m . ' min' : '');
    }

    /**
     * Primera fecha registrada para el alcance, como `YYYY-MM-DD`.
     *
     * Ventana de comparación: `''` si no hay registro (nada es comparable).
     */
    private function coverageFirst(array $codes): string
    {
        static $cache = [];

        $k = md5(json_encode($codes));
        if (isset($cache[$k])) {
            return $cache[$k];
        }

        $query = DB::table('tk_tickets')
            ->whereNotNull('fecha')
            ->when($codes !== ['*'], fn ($q) => $q->whereIn('client_code', $codes));
        SupportTicketScope::apply($query, '');

        $first = $query->min('fecha');

        return $cache[$k] = $first !== null
            ? Carbon::parse($first)->toDateString()
            : '';
    }

    /**
     * Clave de invalidación: mismo criterio que los reportes.
     */
    private function epoch(): string
    {
        return (string) DB::table('tk_sync_state')->where('id', 1)->value('last_ok_at');
    }
}
