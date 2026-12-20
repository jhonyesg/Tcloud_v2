<?php

namespace App\Services\Soporte;

use Illuminate\Database\Query\Builder;

/**
 * Filtro único de "ticket de soporte" para réplicas de métricas.
 *
 * Replica `support_ticket_filter()` del microservicio de tickets:
 *
 *   is_press_notice = false
 *   AND (case_class IS NULL OR case_class = 'reporte_real')
 *
 * Los avisos de prensa y el ruido/informativo quedan fuera de las métricas
 * (SLA, efectividad, tiempos, margen), pero siguen visibles en la bandeja y
 * en el detalle para auditoría.
 */
class SupportTicketScope
{
    public static function apply(Builder $query, string $alias = 't'): Builder
    {
        $prefix = $alias !== '' ? $alias . '.' : '';

        return $query
            ->where($prefix . 'is_press_notice', false)
            ->where(function ($w) use ($prefix) {
                $w->whereNull($prefix . 'case_class')
                    ->orWhere($prefix . 'case_class', 'reporte_real');
            });
    }
}
