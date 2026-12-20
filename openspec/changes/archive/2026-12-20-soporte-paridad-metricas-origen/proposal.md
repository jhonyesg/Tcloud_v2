# Propuesta: paridad de métricas del módulo Soporte con la plataforma origen

## Por qué

El módulo `/soporte` replica el microservicio `Sistema_ticket_Tcloud` en las
tablas `tk_*` de PostgreSQL, pero sus métricas (tickets, efectividad, 1ª
respuesta / entrega, P90) no coinciden con las que muestra la plataforma. El
diagnóstico contra el origen y el espejo encontró cuatro causas acumuladas:

1. **La taxonomía canónica del origen no se replica.** El origen agregó
   `case_class` (filtro de tres cubetas: `reporte_real`, `ruido_informativo`,
   `aviso_prensa`) y `support_ticket_filter()` excluye el ruido de las métricas
   de soporte. La API `/api/v1/tickets` no serializa `case_class` (ni
   `novelty`, `started_by`, `ended_by`, `analyzed_at`), así que Tcloud no puede
   aplicar el mismo filtro. Hoy hay 12 tickets `ruido_informativo` que Tcloud
   cuenta como soporte.
2. **El espejo nunca poda.** El origen eliminó 100 tickets que siguen en
   `tk_tickets` (1.791 vs 1.691), con sus filas de reloj y sus tiempos de
   origen. Inflan conteos, efectividad y las estadísticas de `first_response_seconds`.
3. **La huella no detecta recategorizaciones en sitio.** Se compone sólo de
   conteos (`cobertura` + por chat). Reclasificar un ticket (cambiar
   `case_class`, `state`, `requirement_type`, etc.) o editar la taxonomía no
   cambia la huella, así que `soporte:sync` responde `unchanged` y no
   descarga. El vocabulario además conserva valores retirados (`parcial`,
   `fallido`) porque sólo hace upsert.
4. **Relojes distintos por diseño, pero sin comparable visible.** Tcloud mide
   la "Entrega" como `shares.created_at - tk_tickets.fecha` (87 muestras
   verificables, mediana ~65 min, p90 ~24 h). La plataforma muestra
   `first_response_seconds` (mediana 4 min, p90 12 min sobre 222 tickets de
   soporte) y `resolution_seconds`. Por la spec `response-clocks` el reloj
   verificado no debe reemplazarse, pero el operador necesita ver el valor
   comparable del origen al lado para poder contrastar pantallas sin confundir
   relojes.

## Qué cambia

- **Origen (`Sistema_ticket_Tcloud`)**: `/api/v1/tickets` expone los campos de
  taxonomía canónica (`case_class`, `novelty`, `started_by`, `ended_by`,
  `analyzed_at`). `/api/v1/admin/sync/status` expone una `revision` barata
  (`tickets_updated_at` + `taxonomy_version`) para que la huella de Tcloud
  detecte reclasificaciones y cambios de taxonomía.
- **Tcloud — migración**: columnas aditivas y nullables en `tk_tickets`
  (`case_class`, `novelty`, `started_by`, `ended_by`, `analyzed_at`) con índice
  por `case_class`.
- **Tcloud — sync**: replica los campos nuevos, incluye `revision` en la
  huella, poda tickets/relojes/vínculos/cambios que ya no existen en el origen,
  poda el vocabulario retirado y sincroniza `naturaleza` como vocabulario
  `ticket_kind`.
- **Tcloud — métricas**: helper único `SupportTicketScope` que replica
  `support_ticket_filter()` del origen (`is_press_notice = false` y
  `case_class IS NULL OR case_class = 'reporte_real'`) y se aplica a tablero,
  pulso, reportes, control y cobertura. La efectividad y los conteos quedan
  comparables con la plataforma.
- **Tcloud — espejo de tablero y reportes**: el tablero replica los KPIs del
  tablero del origen (tickets totales con avisos de prensa aparte, efectividad
  75%, 1ª respuesta y cierre mediana/P90, solicitudes, incidencias, margen de
  pérdida) y sus tres gráficos (combo mensual, tipo de requerimiento, estados).
  La serie mensual vuelve a la definición del origen (`monthly_tickets` incluye
  todos los tickets y la línea de efectividad usa el filtro de soporte). La
  tendencia mensual pasa a 1ª respuesta y cierre del origen por mes. El reloj
  verificado de entrega queda como tarjeta secundaria rotulada como propio.

## Fuera de alcance

- Sustituir el reloj verificado de entrega (`shares`) por `first_response_seconds`.
  La spec `response-clocks` lo prohíbe; el valor del origen se muestra aparte.
- Cambiar la definición ejecutiva de efectividad que excluye comunicados
  (`MonthPulseService`), que ya coincide con `monthly_summary` del origen.
  El reporte mensual usa la definición de `effectiveness`/`monthly_tickets`
  del origen y queda con el filtro de soporte aplicado.
- Sincronizar el catálogo de medios con aliases o el mapa consulta→cliente;
  no afectan las métricas de paridad solicitadas.

## Riesgo

Modifica el contrato de lectura de la API del origen (aditivo), el esquema de
`tk_tickets` (aditivo, nullable) y el filtro de agregados de Tcloud (cambia
cifras, que es el objetivo). Requiere reiniciar el microservicio del origen
para que FastAPI recargue `TicketOut`. Riesgo: alto (contrato consumido por
Tcloud, entrega al entorno). Mitigación: campos aditivos, migración reversible,
harness de regresión y verificación numérica contra los endpoints
`/api/v1/metrics/*` del origen.
