# Diseño: paridad de métricas con la plataforma origen

## Contexto

```
Sistema_ticket_Tcloud (FastAPI + SQLite, 192.168.0.118:8080)
  │  /api/v1/tickets            (TicketOut: sin case_class hoy)
  │  /api/v1/admin/sync/status  (cobertura + chats + runs)
  │  /api/v1/metrics/*          (números de la plataforma)
  ▼
soporte:sync  ── huella (cobertura + chats) ──►  tk_* (PostgreSQL)
  ▼
SoporteController / SoporteReportService / MonthPulseService
```

Los endpoints de métricas del origen demuestran las fórmulas:

| Métrica | Origen | Valor actual |
|---|---|---|
| Tickets de soporte (`effectiveness.total`, `response-time.totals.tickets`) | `support_ticket_filter()` | 1.499 |
| Efectividad dashboard/API | `entregados / total_support` (incluye comunicados) | 75,05 % |
| Efectividad ejecutiva mensual | `entregados / (total - comunicados)` | 82,78 % |
| 1ª respuesta mediana / P90 | `first_response_seconds` sobre soporte | 4 min / 12 min (222) |
| Cierre mediana / P90 | `resolution_seconds` sobre soporte | 19 min / 235 min (468) |
| Entrega verificada Tcloud | `delivery_at - fecha` (shares) | 65 min / 24 h (87) |

`support_ticket_filter()` es:

```sql
is_press_notice = false
AND (case_class IS NULL OR case_class = 'reporte_real')
```

## Cambios

### 1. Origen — exponer taxonomía y revisión

`app/schemas.py::TicketOut` agrega `case_class`, `novelty`, `started_by`,
`ended_by`, `analyzed_at` (todos nullables). `app/api/admin.py::sync_status`
agrega un bloque `revision`:

```json
{
  "tickets_updated_at": "2026-12-17T20:24:45.669982",
  "taxonomy_version": 1
}
```

`tickets_updated_at` es `max(tickets.updated_at)` (SQLAlchemy actualiza
`updated_at` en cada reclasificación) y `taxonomy_version` es la versión activa
de la taxonomía. Son baratos y cambian ante reclasificación o edición de
taxonomía. Se requiere `systemctl restart mediaclouding-tickets`.

### 2. Tcloud — migración aditiva

`2026_12_17_210000_add_taxonomy_fields_to_tk_tickets.php`: agrega las cinco
columnas nullable + índice `case_class`. Reversible.

### 3. Tcloud — espejo

- `MirrorSyncService::fingerprint()` incorpora `revision` a `$parts`.
- `syncTickets()` mapea los campos nuevos y, al terminar la paginación
  completa, poda:
  - ids que ya no están en el origen de `tk_ticket_clock`,
    `tk_ticket_messages`, `tk_changes` y `tk_tickets`;
  - si la paginación fue incompleta no poda (defensa ante fallo parcial).
- `syncVocabulary()` agrega `naturaleza` → kind `ticket_kind` y poda filas
  ausentes del catálogo para los kinds que administra (elimina `parcial` y
  `fallido` retirados del origen).
- El estado del sync reporta `tickets_pruned` / `vocabulary_pruned` cuando
  aplica.

### 4. Tcloud — filtro de soporte único

`App\Services\Soporte\SupportTicketScope::apply($query, string $alias = '')`
aplica el equivalente a `support_ticket_filter()`:

```php
$q->where($p . 'is_press_notice', false)
  ->where(fn ($w) => $w->whereNull($p . 'case_class')
      ->orWhere($p . 'case_class', 'reporte_real'));
```

Se usa en: `SoporteReportService` (monthlySeries, byReq/byState, trendSeries,
requirementMix, stateMix, topMedia, recordingLoss), `MonthPulseService::window`,
`SoporteController::ticketQuery(..., excludePress: true)`, `control()` y
`coverageFor()`. La bandeja (`/soporte/tickets` sin corte de período) y las
vistas de detalle conservan todos los registros para que el operador pueda
auditar incluso el ruido excluido de las métricas.

### 5. Tcloud — tablero y reportes espejo del origen

- `SoporteReportService::monthlySeries` replica `monthly_tickets(include_press=True)`:
  barras con TODOS los tickets (`total`), `press_notices` aparte, `base = total - press`;
  `by_requirement`/`by_state` de todos; línea `efectividad` = entregados/support_total
  del mes (`_effectiveness_by_month`). La serie suma 1.691, igual que el origen.
- `trendSeries` replica `response_time(group_by=month)`: mediana mensual de
  `first_response_seconds` y `resolution_seconds` sobre soporte, en minutos.
- `requirementMix` y `stateMix` usan todos los tickets del período (como el
  tablero del origen).
- `SoporteController::dashboard` devuelve: `totals.tickets` = todos los tickets
  del período (1.691), `support_tickets` (1.499), `press_notices` (180),
  `efectividad` (75,1%), `entregados/base`, `solicitudes_material` (865),
  `incidencias` (520), `origin` (todos los tickets: 227/240s/720s y
  488/1260s/14682s), `loss` (margen con el rango de soporte: 0,002476), `series`
  y `charts` (combo mensual, mezcla, estados). El pulso usa 1ª respuesta
  (mediana) del origen y efectividad sobre soporte.
- La vista del tablero muestra los KPIs y los tres gráficos del origen; el reloj
  verificado de entrega queda en una tarjeta secundaria rotulada "Entrega
  verificada Tcloud".
- `reports` devuelve `totals` de efectividad del backend (1499/1125 = 75,1%) y
  la tendencia usa 1ª respuesta/cierre del origen; el JS ya no suma `series.base`.
- `SvgCharts::monthlyCombo` escala y etiqueta con `total` (la barra apila todos
  los tickets); `trendChart` rotula "1ª respuesta (origen)" / "Cierre (origen)".
- `coverageFor` mide el universo completo de tickets (incluye un aviso antiguo
  de 2025-08) para que «Todo el registro» abarque 1.691; el margen de pérdida
  del tablero usa el rango de tickets de soporte (276 días) como el origen.

## Verificación

- Harness `tests/harness_soporte_module.php`: se agregan aserciones de poda de
  tickets/vocabulario, filtro `case_class`, presencia de campos de taxonomía y
  bloque `origin` en el tablero.
- Comparación numérica contra `/api/v1/metrics/dashboard`,
  `/api/v1/metrics/effectiveness` y `/api/v1/metrics/response-time` del origen
  con el mismo alcance y período.
- `soporte:sync --full` y `soporte:recompute-clocks`.
