<?php

namespace App\Services\Soporte\Charts;

/**
 * Generador de gráficos SVG en el servidor, sin dependencias externas.
 *
 * POR QUÉ SVG EN EL SERVIDOR Y NO UNA LIBRERÍA JS:
 *
 *  1. El microservicio de tickets que este módulo reemplaza ya lo hace así
 *     (`app/web/charts.py`): 4 funciones, ~250 líneas, cero dependencias.
 *  2. El proyecto NO tiene una librería de gráficos instalada (se verificó
 *     `package.json` y el layout): agregar Chart.js/ApexCharts serían 200-400
 *     KB de JS que el navegador parsea en cada carga, contra ~2 KB de SVG
 *     inline que el servidor ya tiene calculado.
 *  3. El SVG se sirve con los datos ya agregados: no hay round-trip de JSON
 *     ni estado de carga. Con 9 meses de serie son ~40 rects.
 *  4. Es accesible y seleccionable: cada barra lleva su `<title>`, así el
 *     navegador muestra el tooltip nativo sin JS.
 *
 * CONVENCIÓN DE COLORES: sale de `tk_vocabulary.color` cuando existe. Los
 * estados NO traen color en `/catalog` del origen (los tiene hardcodeados en
 * `charts.py::STATE_COLORS`), así que `stateColor()` mantiene ese mapa como
 * fallback documentado.
 *
 * Todas las funciones devuelven HTML listo para `{!! !!}`. El texto se escapa
 * con `htmlspecialchars`: los nombres de medio vienen del chat de WhatsApp y
 * NO son confiables.
 */
class SvgCharts
{
    /** Paleta de requerimientos, alineada con `tk_vocabulary.color`. */
    private const PALETTE_FALLBACK = [
        'entrega' => '#4f8cff',
        'calidad' => '#ffb020',
        'backup_bk' => '#a78bfa',
        'soporte_plataforma' => '#2fd3a5',
        'configuracion' => '#f472b6',
        'cobertura' => '#fb923c',
        'grabacion' => '#60a5fa',
        'programacion' => '#22d3ee',
        'consulta' => '#cbd5e1',
        'comunicado' => '#94a3b8',
        'aviso_prensa' => '#64748b',
        'otro' => '#7c8798',
    ];

    /**
     * Colores de estado. El origen los hardcodea en `charts.py::STATE_COLORS`
     * y `/catalog` NO los expone; se mantiene el mismo mapa para que la UI de
     * ambos sistemas se lea igual.
     */
    private const STATE_COLORS = [
        'positivo' => '#2fd3a5',
        'resuelto' => '#4f8cff',
        'parcial' => '#ffb020',
        'negativo' => '#ff7b7b',
        'fallido' => '#ff4d4d',
        'informativo' => '#b6bcd0',
        'en_revision' => '#e0b25f',
        'en_proceso' => '#e0b25f',
    ];

    /**
     * Etiquetas de estado pensadas para gerencia: cada uno con su lectura.
     * Se usa `label_management` de `tk_vocabulary` si existe; este mapa es el
     * fallback cuando el vocabulario no se sincronizó.
     */
    private const STATE_LABELS = [
        'positivo' => 'entregado',
        'resuelto' => 'resuelto',
        'parcial' => 'parcial',
        'negativo' => 'negativo (respondieron, sin material)',
        'fallido' => 'fallido (causa técnica)',
        'informativo' => 'comunicado (sin solicitud)',
        'en_revision' => 'en revisión (sin cerrar)',
        'en_proceso' => 'en proceso (sin cerrar)',
    ];

    public function paletteColor(string $requirementType): string
    {
        return self::PALETTE_FALLBACK[$requirementType] ?? '#7c8798';
    }

    public function stateColor(string $state): string
    {
        return self::STATE_COLORS[$state] ?? '#7c8798';
    }

    public function stateLabel(string $state, ?string $management = null): string
    {
        return $management ?: (self::STATE_LABELS[$state] ?? str_replace('_', ' ', $state));
    }

    // =================================================================
    // 1. Combo mensual: barras apiladas por tipo + línea de efectividad
    // =================================================================

    /**
     * @param  array<int, array{month: string, total: int, by_requirement: array<string,int>, efectividad: ?float, en_curso?: bool}>  $months
     * @param  array<int, string>  $categories  orden de apilado (mayor volumen primero)
     * @param  array<string, string>  $labels  value => etiqueta legible
     */
    public function monthlyCombo(
        array $months,
        array $categories,
        array $labels = [],
        int $width = 1040,
        int $height = 340
    ): string {
        if ($months === []) {
            return '<p class="text-sm text-slate-400 py-8 text-center">Sin datos para graficar.</p>';
        }

        $padL = 52; $padR = 46; $padT = 18; $padB = 46;
        $plotW = $width - $padL - $padR;
        $plotH = $height - $padT - $padB;
        $n = count($months);
        $slot = $plotW / $n;
        $barW = min(46.0, $slot * 0.62);

        // Igual que el combo chart del origen: las barras se apilan con
        // `by_requirement` de TODOS los tickets del mes y la escala/etiqueta
        // usa `total`. La línea de efectividad es el filtro de soporte.
        $maxTotal = max(1, max(array_map(fn ($m) => (int) ($m['total'] ?? 0), $months)));
        $hasLine = false;
        foreach ($months as $m) {
            if (($m['efectividad'] ?? null) !== null) {
                $hasLine = true;
                break;
            }
        }

        $parts = [sprintf(
            '<svg viewBox="0 0 %d %d" class="soporte-chart" role="img" aria-label="Evolución mensual de tickets">',
            $width,
            $height
        )];

        // Rejilla horizontal + eje Y izquierdo (conteo)
        $steps = 4;
        for ($i = 0; $i <= $steps; $i++) {
            $y = $padT + $plotH - ($plotH * $i / $steps);
            $value = $maxTotal * $i / $steps;

            $parts[] = sprintf('<line x1="%d" y1="%.1f" x2="%d" y2="%.1f" class="chart-grid"/>', $padL, $y, $width - $padR, $y);
            $parts[] = sprintf(
                '<text x="%d" y="%.1f" class="chart-axis" text-anchor="end">%s</text>',
                $padL - 8,
                $y + 4,
                $this->fmt($value)
            );
        }

        // Barras apiladas
        foreach ($months as $i => $month) {
            $cx = $padL + $slot * $i + $slot / 2;
            $x = $cx - $barW / 2;
            $baseY = $padT + $plotH;

            foreach ($categories as $cat) {
                $value = (int) ($month['by_requirement'][$cat] ?? 0);
                if ($value === 0) {
                    continue;
                }

                $h = ($value / $maxTotal) * $plotH;
                $y = $baseY - $h;

                $parts[] = sprintf(
                    '<rect x="%.1f" y="%.1f" width="%.1f" height="%.1f" fill="%s" rx="2"><title>%s · %s: %d</title></rect>',
                    $x,
                    $y,
                    $barW,
                    max($h, 1),
                    $this->paletteColor($cat),
                    $this->e($month['month']),
                    $this->e($labels[$cat] ?? $cat),
                    $value
                );

                $baseY -= $h;
            }

            $total = (int) ($month['total'] ?? 0);
            $parts[] = sprintf(
                '<text x="%.1f" y="%.1f" class="chart-bar-label" text-anchor="middle">%d</text>',
                $cx,
                $padT + $plotH - ($total / $maxTotal) * $plotH - 6,
                $total
            );

            // Etiqueta del mes (AA-MM → MM/AA para leerlo como fecha)
            $parts[] = sprintf(
                '<text x="%.1f" y="%d" class="chart-axis" text-anchor="middle">%s</text>',
                $cx,
                $height - 22,
                $this->e($this->monthLabel($month['month']))
            );

            if (!empty($month['en_curso'])) {
                $parts[] = sprintf(
                    '<text x="%.1f" y="%d" class="chart-axis-note" text-anchor="middle">en curso</text>',
                    $cx,
                    $height - 8
                );
            }
        }

        // Línea de efectividad (eje derecho 0-100%)
        if ($hasLine) {
            $points = [];
            foreach ($months as $i => $month) {
                $value = $month['efectividad'] ?? null;
                if ($value === null) {
                    continue;
                }

                $cx = $padL + $slot * $i + $slot / 2;
                $y = $padT + $plotH - (max(0.0, min(1.0, (float) $value)) * $plotH);
                $points[] = [$cx, $y, (float) $value];
            }

            if ($points !== []) {
                $path = '';
                foreach ($points as $idx => [$cx, $y]) {
                    $path .= ($idx === 0 ? 'M' : 'L') . sprintf(' %.1f %.1f', $cx, $y) . ' ';
                }

                $parts[] = '<path d="' . trim($path) . '" class="chart-line-effectiveness" fill="none"/>';

                foreach ($points as [$cx, $y, $value]) {
                    $parts[] = sprintf(
                        '<circle cx="%.1f" cy="%.1f" r="4" class="chart-dot-effectiveness"><title>Efectividad %.1f%%</title></circle>',
                        $cx,
                        $y,
                        $value * 100
                    );
                }

                // Eje derecho
                for ($i = 0; $i <= $steps; $i++) {
                    $y = $padT + $plotH - ($plotH * $i / $steps);
                    $parts[] = sprintf(
                        '<text x="%d" y="%.1f" class="chart-axis" text-anchor="start">%d%%</text>',
                        $width - $padR + 8,
                        $y + 4,
                        (int) round($i / $steps * 100)
                    );
                }

                $parts[] = sprintf(
                    '<text x="%d" y="%d" class="chart-axis-note">efectividad</text>',
                    $width - $padR + 8,
                    $padT - 4
                );
            }
        }

        $parts[] = sprintf(
            '<line x1="%d" y1="%d" x2="%d" y2="%d" class="chart-axis-line"/>',
            $padL,
            $padT + $plotH,
            $width - $padR,
            $padT + $plotH
        );
        $parts[] = '</svg>';

        return implode('', $parts);
    }

    // =================================================================
    // 2. Barras horizontales genéricas
    // =================================================================

    /**
     * @param  array<int, array{label: string, value: float, extra?: string, color?: string}>  $items
     */
    public function hbars(array $items, string $defaultColor = '#4f8cff'): string
    {
        if ($items === []) {
            return '<p class="text-sm text-slate-400 py-6 text-center">Sin datos.</p>';
        }

        $max = max(1.0, max(array_column($items, 'value')));

        $rows = '';
        foreach ($items as $item) {
            $pct = ($item['value'] / $max) * 100;
            $color = $item['color'] ?? $defaultColor;
            $extra = isset($item['extra']) && $item['extra'] !== ''
                ? '<span class="chart-hbar-extra">' . $this->e($item['extra']) . '</span>'
                : '';

            $rows .= sprintf(
                '<div class="chart-hbar-row">'
                . '<div class="chart-hbar-label">%s%s</div>'
                . '<div class="chart-hbar-track"><span class="chart-hbar-fill" style="width:%.1f%%;background:%s"></span></div>'
                . '<div class="chart-hbar-value">%s</div>'
                . '</div>',
                $this->e($item['label']),
                $extra,
                $pct,
                $this->e($color),
                $this->fmt($item['value'])
            );
        }

        return '<div class="chart-hbars">' . $rows . '</div>';
    }

    // =================================================================
    // 3. Barras de estado (con el color y la etiqueta de gerencia)
    // =================================================================

    /**
     * @param  array<string, int>  $byState
     * @param  array<string, string>  $managementLabels  value => label_gerencial
     */
    public function stateBars(array $byState, array $managementLabels = []): string
    {
        if ($byState === []) {
            return '<p class="text-sm text-slate-400 py-6 text-center">Sin datos.</p>';
        }

        arsort($byState);
        $total = max(1, array_sum($byState));

        $rows = '';
        foreach ($byState as $state => $count) {
            $pct = $count / $total * 100;

            $rows .= sprintf(
                '<div class="chart-hbar-row">'
                . '<div class="chart-hbar-label"><span class="chart-state-dot" style="background:%s"></span>%s</div>'
                . '<div class="chart-hbar-track"><span class="chart-hbar-fill" style="width:%.1f%%;background:%s"></span></div>'
                . '<div class="chart-hbar-value">%d<span class="text-slate-400"> · %.0f%%</span></div>'
                . '</div>',
                $this->stateColor($state),
                $this->e($this->stateLabel($state, $managementLabels[$state] ?? null)),
                $pct,
                $this->stateColor($state),
                $count,
                $pct
            );
        }

        return '<div class="chart-hbars">' . $rows . '</div>';
    }

    // =================================================================
    // 4. Tendencia de tiempos (dos líneas: entrega verificada y cierre)
    // =================================================================

    /**
     * Serie mensual de tiempos en MINUTOS. `null` = mes sin medición, y en el
     * gráfico sencillamente no se dibuja punto: NUNCA se asume cero.
     *
     * @param  array<int, array{month: string, delivery: ?float, closed: ?float}>  $rows
     */
    public function trendChart(array $rows, int $width = 1040, int $height = 300): string
    {
        if ($rows === []) {
            return '<p class="text-sm text-slate-400 py-8 text-center">Sin datos para graficar.</p>';
        }

        $padL = 54; $padR = 54; $padT = 18; $padB = 44;
        $plotW = $width - $padL - $padR;
        $plotH = $height - $padT - $padB;
        $n = count($rows);
        $slot = $plotW / $n;

        $series = [
            ['key' => 'delivery', 'label' => '1ª respuesta (origen)', 'color' => '#10b981'],
            ['key' => 'closed', 'label' => 'Cierre (origen)', 'color' => '#f59e0b'],
        ];

        $values = [];
        foreach ($rows as $row) {
            foreach ($series as $s) {
                if (($row[$s['key']] ?? null) !== null) {
                    $values[] = (float) $row[$s['key']];
                }
            }
        }

        $maxValue = max(1.0, ...($values ?: [1.0]));

        $parts = [sprintf(
            '<svg viewBox="0 0 %d %d" class="soporte-chart" role="img" aria-label="Evolución de los tiempos por mes">',
            $width,
            $height
        )];

        $steps = 4;
        for ($i = 0; $i <= $steps; $i++) {
            $y = $padT + $plotH - ($plotH * $i / $steps);
            $value = $maxValue * $i / $steps;

            $parts[] = sprintf('<line x1="%d" y1="%.1f" x2="%d" y2="%.1f" class="chart-grid"/>', $padL, $y, $width - $padR, $y);
            $parts[] = sprintf(
                '<text x="%d" y="%.1f" class="chart-axis" text-anchor="end">%s</text>',
                $padL - 8,
                $y + 4,
                $this->fmt($value)
            );
        }

        $parts[] = sprintf(
            '<text x="%d" y="%d" class="chart-axis-note" text-anchor="end">min</text>',
            $padL - 8,
            $padT - 4
        );

        foreach ($series as $s) {
            $points = [];

            foreach ($rows as $i => $row) {
                $raw = $row[$s['key']] ?? null;
                if ($raw === null) {
                    continue;
                }

                $cx = $padL + $slot * $i + $slot / 2;
                $y = $padT + $plotH - (((float) $raw) / $maxValue * $plotH);
                $points[] = [$cx, $y, (float) $raw];
            }

            if ($points === []) {
                continue;
            }

            $path = '';
            foreach ($points as $idx => [$cx, $y]) {
                $path .= ($idx === 0 ? 'M' : 'L') . sprintf(' %.1f %.1f', $cx, $y) . ' ';
            }

            $parts[] = sprintf(
                '<path d="%s" fill="none" stroke="%s" stroke-width="2.5" stroke-linejoin="round"/>',
                trim($path),
                $s['color']
            );

            foreach ($points as [$cx, $y, $raw]) {
                $parts[] = sprintf(
                    '<circle cx="%.1f" cy="%.1f" r="4" fill="%s"><title>%s: %s</title></circle>',
                    $cx,
                    $y,
                    $s['color'],
                    $this->e($s['label']),
                    $this->e($this->fmtMinutes($raw))
                );
            }
        }

        foreach ($rows as $i => $row) {
            $cx = $padL + $slot * $i + $slot / 2;
            $parts[] = sprintf(
                '<text x="%.1f" y="%d" class="chart-axis" text-anchor="middle">%s</text>',
                $cx,
                $height - 20,
                $this->e($this->monthLabel($row['month']))
            );
        }

        $parts[] = '</svg>';

        // Leyenda
        $legend = '<div class="chart-legend">';
        foreach ($series as $s) {
            $legend .= sprintf(
                '<span class="chart-legend-item"><i style="background:%s"></i>%s</span>',
                $s['color'],
                $this->e($s['label'])
            );
        }
        $legend .= '</div>';

        return implode('', $parts) . $legend;
    }

    /**
     * Leyenda para el combo mensual (tipos de requerimiento).
     *
     * @param  array<int, string>  $categories
     * @param  array<string, string>  $labels
     */
    public function legend(array $categories, array $labels = []): string
    {
        if ($categories === []) {
            return '';
        }

        $items = '';
        foreach ($categories as $c) {
            $items .= sprintf(
                '<span class="chart-legend-item"><i style="background:%s"></i>%s</span>',
                $this->paletteColor($c),
                $this->e($labels[$c] ?? $c)
            );
        }

        return '<div class="chart-legend">' . $items . '</div>';
    }

    // =================================================================
    // Helpers
    // =================================================================

    /**
     * Formato numérico compacto: 1.234 · 128 · 4,5 · 0,82
     */
    private function fmt(float $value): string
    {
        $abs = abs($value);

        if ($abs >= 1000) {
            return number_format($value, 0, ',', '.');
        }
        if ($abs >= 10) {
            return number_format($value, 0, ',', '.');
        }
        if ($abs >= 1) {
            return number_format($value, 1, ',', '.');
        }

        return number_format($value, 2, ',', '.');
    }

    private function fmtMinutes(float $minutes): string
    {
        if ($minutes < 1) {
            return round($minutes * 60) . ' s';
        }
        if ($minutes < 60) {
            return round($minutes) . ' min';
        }
        if ($minutes < 1440) {
            return round($minutes / 60, 1) . ' h';
        }

        return round($minutes / 1440, 1) . ' d';
    }

    private function monthLabel(string $ym): string
    {
        // "2026-11" → "11/26"
        if (preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
            return $m[2] . '/' . substr($m[1], 2);
        }

        return $ym;
    }

    /**
     * Escapa para HTML/SVG. Los nombres de medio y los textos del chat NO son
     * confiables: vienen de WhatsApp.
     */
    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
