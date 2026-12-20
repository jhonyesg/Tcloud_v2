# Tasks: paridad de métricas del módulo Soporte con la plataforma origen

- [x] **T1** Origen: exponer `case_class`, `novelty`, `started_by`, `ended_by`, `analyzed_at` en `TicketOut` y bloque `revision` en `/api/v1/admin/sync/status`. Reiniciar el microservicio y verificar la respuesta.
- [x] **T2** Tcloud: migración aditiva `add_taxonomy_fields_to_tk_tickets` + modelo `TkTicket`.
- [x] **T3** Tcloud sync: mapear campos nuevos, incorporar `revision` a la huella, podar tickets/relojes/vínculos/cambios y podar/replicar vocabulario (`naturaleza` → `ticket_kind`).
- [x] **T4** Tcloud métricas: crear `SupportTicketScope` y aplicarlo en tablero, pulso, reportes, control y cobertura.
- [x] **T5** Tcloud tablero: exponer `totals.origin` (1ª respuesta y cierre mediana/P90 del origen) y mostrarlo en la vista con rótulo de origen.
- [x] **T6** Verificación: migrar, correr `soporte:sync --full`, `soporte:recompute-clocks`, harness de Soporte y comparar cifras con `/api/v1/metrics/*` del origen.

- [x] **T7** Tcloud: `monthlySeries`, `trendSeries`, `requirementMix`, `stateMix` y `recordingLoss` replican las fórmulas del origen (combo mensual con todos los tickets, efectividad con filtro de soporte, tendencia 1ª respuesta/cierre).
- [x] **T8** Tcloud: tablero devuelve y renderiza los KPIs y los tres gráficos del origen; el pulso usa 1ª respuesta del origen; el reloj verificado queda como tarjeta secundaria.
- [x] **T9** Verificados los valores del tablero/reportes Tcloud contra `/api/v1/metrics/dashboard`, `/monthly-tickets`, `/effectiveness` y `/response-time` del origen (paridad exacta).
