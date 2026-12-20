# soporte-paridad-metricas-origen

- Objective: que el módulo Soporte de Tcloud sea un espejo de la plataforma origen (`Sistema_ticket_Tcloud`, 192.168.0.118:8080) en métricas: misma taxonomía replicada, mismo filtro de soporte, y los tiempos del origen expuestos rotulados como valores del origen sin reemplazar el reloj verificado de entrega.
- Branch: **sin commit**. El trabajo se aplicó en el árbol de trabajo del checkout de producción y, del lado del origen, en `Tcloud/Aplicaciones/99_Multimedia/RTMP/Sistema_ticket_Tcloud/` (repo del microservicio, fuera de este repo). Registrado en L6.
- Delivery strategy: `ask-on-risk` (`odd/config.yaml:15`) · commits de unidad diferidos: el operador no los autorizó.
- Test runner: `cd app && php artisan migrate` · `php artisan soporte:sync --full` · `php artisan soporte:recompute-clocks` · `php tests/harness_soporte_module.php` · `php tests/harness_route_contract.php` · `php tests/tailwind_coverage_check.php` · comparación campo por campo contra `/api/v1/metrics/*` del origen y contra su SQLite con sus propias funciones de métricas.
- Sesión de origen: `ses_d7a447bc7ffeFRLnGNoK4wMY9O` (2026-12-17). Artefactos OpenSpec: `openspec/changes/soporte-paridad-metricas-origen/` (proposal · design · tasks · specs/soporte-metric-parity).
- TDD: `odd/config.yaml` declara `tdd.mode: off` → verificación funcional y estructural proporcional, sin ciclo RED/GREEN obligatorio.

## Specs

- **S1 — La taxonomía del origen llega a Tcloud** (cita textual, L1): *"desde la aplicación donde se alimenta hice algunos cambios robustos en el rendimiento, el planeo, categorización y demás. Y no sé si acá en este módulo ya esa información está actualizada."* El origen expone `case_class`, `novelty`, `started_by`, `ended_by`, `analyzed_at` y una `revision` barata en `sync/status`; Tcloud los replica en el espejo.
- **S2 — El espejo se actualiza y también poda** (misma cita de L1, la duda es si «la actualiza»): `MirrorSyncService` replica los campos, la huella incorpora la `revision` del origen para detectar **reclasificaciones** sin cambio de conteos, y se podan tickets, relojes, vínculos, bitácora y vocabulario que el origen ya no lista.
- **S3 — Las métricas usan el filtro de soporte del origen** (cita textual, L2): *"actualmente veo métricas de entrega mediana, entrega P90, tickets, efectividad, que lo comparo directamente con la plataforma y dan valores totalmente diferentes."* Tcloud aplica `is_press_notice = false AND (case_class IS NULL OR case_class = 'reporte_real')`, la misma regla que `support_ticket_filter()` del origen.
- **S4 — El tablero es espejo, y el reloj propio se conserva rotulado** (cita textual, L3): *"necesito actualizar el módulo de soporte buscando ser un espejo en ese tipo de métricas al módulo donde se toman los datos de origen."* Y sobre la brecha pequeña (L4): *"hay siete u ocho tickets de diferencia del que se muestren soporte versus al origen."* La 1ª respuesta y el cierre del origen (mediana/P90) se muestran como valores **del origen**; el reloj verificado de entrega por `shares` sigue siendo indicador propio, separado y rotulado, sin reemplazarlo.
- **S5 — La frecuencia de sincronización es configurable** (cita textual, L3): *"también hay que hacer que esta sincronización se haga, no sé, cada 30 minutos para que mantengas los registros semi actualizados."* El intervalo se lee de `SOPORTE_SYNC_INTERVAL_MINUTES` (default 15, ya más fresco que los 30 pedidos) sin tocar código.
## Tasks

- [x] **T1 — Origen: taxonomía canónica y revision barata** (S1) — inline — done — commit: n/a (repo del microservicio) — evidence: `TicketOut` expone `case_class`, `novelty`, `started_by`, `ended_by`, `analyzed_at` en `app/schemas.py`; `/api/v1/admin/sync/status` expone `revision` (`tickets_updated_at` + `taxonomy_version`) en `app/api/admin.py`; servicio reiniciado y campos verificados en vivo — risk: item 3 (cambia el contrato de la API que Tcloud consume)
- [x] **T2 — Espejo: migración de taxonomía en `tk_tickets`** (S2) — inline — done — commit: - — evidence: migración `2026_12_17_210000_add_taxonomy_fields_to_tk_tickets.php` aplicada; `TkTicket` con los campos nuevos; `tk_tickets` 1.791 → 1.691 tras el sync con poda — risk: item 1 (migración sobre el espejo; reconstruible con `soporte:sync --full`)
- [x] **T3 — `MirrorSyncService`: campos, huella con revision, poda y vocabulario** (S2) — inline — done — commit: - — evidence: la huella incorpora `revision` del origen, así una reclasificación sin cambio de conteos ya cambia la huella; poda tickets/relojes/vínculos/bitácora (eliminó los **100 tickets fantasma**); poda de vocabulario retirado (`parcial`, `fallido`) y réplica de `naturaleza` — risk: item 1 (borra filas del espejo; se reconstruyen con `--full`)
- [x] **T4 — Métricas: el mismo filtro de soporte que el origen** (S3) — inline — done — commit: - — evidence: `App\Services\Soporte\SupportTicketScope` replica `support_ticket_filter()` del origen (`is_press_notice = false AND (case_class IS NULL OR case_class = 'reporte_real')`), aplicado en tablero, pulso, reportes, control y cobertura — risk: item 4 (concurrencia ninguna; cambia el denominador de toda métrica del módulo)
- [x] **T5 — Tablero: tiempos del origen rotulados, reloj de entrega intacto** (S4) — inline — done — commit: - — evidence: bloque «Sistema de origen (comparable con la plataforma)」 con 1ª respuesta y cierre (mediana/P90), separado del reloj verificado por `shares`; `originResponseStats` en `SoporteReportService` — risk: none
- [x] **T6 — Verificación: sync completo, harness y paridad contra el origen** (S1,S2,S3,S4) — inline — done — commit: - — evidence: `soporte:sync --full` → 1.691 tickets; `harness_soporte_module.php` 167 aserciones OK; paridad exacta con `/api/v1/metrics/effectiveness` (1.499 / 1.125 / 75,05 %) y `/api/v1/metrics/response-time` (240/720/222 y 1.140/14.142/468); `tailwind_coverage_check` y `harness_route_contract` OK — risk: none
- [x] **T7 — Tablero y reportes como espejo del origen: KPIs y tres gráficos** (S4) — inline — done — commit: - — evidence: pedido del usuario tras comparar dos capturas (L4). Serie mensual a la definición del origen (suma 1.691 en 11 meses), tendencia mensual a 1ª respuesta y cierre del origen, pulso con la efectividad del origen, y los tres gráficos que faltaban: combo mensual, tipo de requerimiento y estados de tickets — risk: item 3 (cambia el shape de la respuesta que consume la vista)
- [x] **T8 — Comparación campo por campo con lectura interna del origen** (S1,S2,S3,S4) — inline — done — commit: - — evidence: el origen estaba mutando entre capturas, así que la brecha de «7-8 tickets» era frescura del espejo, no lógica. `soporte:sync --full` (1.692 tickets · 15.026 mensajes · 10,5 s) y comparación con las funciones reales del origen (`monthly_tickets`, `effectiveness`, `response_time`, `recording_loss`, `metrics_by_client`) contra el HTTP de Tcloud para global y Punto Cardinal: **0 diferencias** — risk: none
- [x] **T9 — Intervalo de sync configurable** (S2) — inline — done — commit: - — evidence: el operador pidió 30 min; ya corría cada 15 (más fresco), así que se dejó configurable con `SOPORTE_SYNC_INTERVAL_MINUTES` (default 15) en `routes/console.php`; `schedule:list` confirma `*/15` — risk: item 5 (entrega: una variable de entorno nueva que el scheduler lee)
## Acceptance Criteria

- [x] `tk_tickets` tiene 1.691 filas tras el sync (coincide con el origen) y `case_class` replica la clasificación del origen — medido: 1.791 → 1.691 con la poda de los 100 fantasma; distribución de `case_class` verificada contra el SQLite del origen.
- [x] Total de tickets de soporte y efectividad de Tcloud coinciden con `/api/v1/metrics/effectiveness` del origen — 1.499 de soporte y 75,05 % (1.125/1.499) en ambos lados; con el sync fresco de T8: 1.500 y 75 % (1.125/1.500).
- [x] El tablero muestra la 1ª respuesta (mediana/P90) del origen coincidiendo con `/api/v1/metrics/response-time` — 240 s / 720 s con 222 muestras bajo el filtro de soporte y 227 bajo la definición del tablero; cierre 1.260 s / 14.682 s con 488.
- [x] El reloj verificado de entrega se conserva separado y rotulado — la tarjeta de entrega por `shares` (87 muestras) sigue existiendo como indicador propio del proyecto, rotulada como no comparable con la plataforma; no reemplaza ni reemplazó al del origen.
## Verification

Registrado con la salida observada en la sesión `ses_d7a447bc7ffeFRLnGNoK4wMY9O` (2026-12-17) y su continuación. No es una corrida nueva: el change se aplicó y verificó ese día, y este cierre ordena el registro.

### Paridad medida contra el origen (`/api/v1/metrics/*` y su SQLite)

| Métrica (todo el registro) | Origen | Tcloud |
|---|---:|---:|
| Tickets del espejo `tk_tickets` | 1.691 (antes de la poda: 1.791) | 1.691 · **100 fantasma eliminados** |
| Tickets de soporte (filtro del origen) | 1.499 | 1.499 |
| Avisos de prensa excluidos | 180 | 180 |
| Efectividad | 75,05 % (1.125/1.499) | 75,05 % (1.125/1.499) |
| 1ª respuesta mediana / P90 / muestras | 240 s / 720 s / 222 | 240 s / 720 s / 222 |
| Cierre mediana / P90 / muestras | 1.140 s / 14.142 s / 468 | 1.140 s / 14.142 s / 468 |
| Solicitudes / Incidencias | 865 / 520 | 865 / 520 |
| Margen de pérdida | 0,002476 (164/6.624.000) | 0,002476 (164/6.624.000) |

Con el sync fresco de T8 (el origen mutaba entre corridas): 1.692 tickets · 1.500 de soporte · efectividad 75 % (1.125/1.500) · solicitudes 864 · incidencias 522 · margen 0,002506 (166/810). Comparación **campo por campo** con las funciones reales del origen (`monthly_tickets`, `effectiveness`, `response_time`, `recording_loss`, `metrics_by_client`) contra el HTTP de Tcloud, para alcance global y para Punto Cardinal: **0 diferencias**.

### Suites

| Check | Salida |
|---|---|
| `php artisan migrate` | migración `2026_12_17_210000_add_taxonomy_fields_to_tk_tickets` aplicada |
| `php artisan soporte:sync --full` | 1.691 → 1.692 tickets · 15.026 mensajes · ~10,5 s |
| `php artisan soporte:recompute-clocks` | relojes recalculados sobre el espejo local (válido con el origen caído) |
| `php tests/harness_soporte_module.php` | **167 aserciones OK** en la corrida de paridad. En una corrida posterior: 165 ✓ y **2 ✗ ambientales** por `throttle` 429 sobre el endpoint de recálculo del propio harness (el harness agrupa por IP); no son regresión de métricas |
| `php tests/harness_route_contract.php` | OK, ninguna ruta huérfana |
| `php tests/tailwind_coverage_check.php` | OK, clases nuevas del tablero en el CSS compilado |
| `schedule:list` | `soporte:sync` registrado como `*/15` con `SOPORTE_SYNC_INTERVAL_MINUTES` configurable |

### Hallazgo que explica las diferencias de pocos tickets (no era un bug del espejo)

El origen usa **dos** definiciones de «soporte» en sus propias pantallas, y compararlas entre sí siempre da brechas de 7-8 tickets o de 227 vs 222 muestras:

| Contador del origen | Qué cuenta | Valor |
|---|---|---:|
| KPI «Tickets de soporte» | TODOS los del alcance, incluidos los 180 de prensa | 1.692 |
| Encabezado «1.687 confirmados · 2 por revisar» | estado de la IA (`confirmed` / `ai_proposed`), no clase de ticket | 1.689 + 1 |
| Denominador de efectividad y tiempos | filtro de soporte (`case_class`): sin prensa y sin ruido | 1.500 |
| «1ª respuesta medida en 227» (tablero) | todos los tickets del alcance | 227 |
| «…en 222» (reporte del origen) | filtro de soporte | 222 (misma mediana 240 s / P90 720 s) |

Tcloud espeja la definición que la captura del operador muestra (tablero: 227), y el encabezado «confirmados · por revisar» se añadió para que ambos lados tengan el mismo contador.

### Cheques no corridos en este cierre (honesto)

- La verificación **visual** de que el tablero de Tcloud y el del origen se parezcan en pantalla quedó en el operador: en esa sesión el modelo no podía leer las dos imágenes que él adjuntó (`this model does not support image input`), así que la comparación se hizo por datos y por lectura interna del origen, no por pixeles. El operador confirmó después que el alcance era la causa de lo que veía distinto.
- **Sin commit**: el trabajo vive en el árbol de trabajo del checkout de producción y, del lado del origen, en el repo del microservicio. No hay `git revert` que lo deshaga; el espejo se reconstruye con `soporte:sync --full` (~10 s) y los relojes con `soporte:recompute-clocks`.

## Progress

- 2026-12-17 — Diagnóstico contra SQLite del origen y su API: el espejo **sí** se actualizaba y la categorización del operador había llegado, pero con tres huecos: 100 tickets fantasma que el sync nunca borraba, huella ciega a reclasificaciones sin cambio de conteos, y catálogo nuevo del origen (`naturaleza`, `medios`, `mapa_consulta_cliente`, `sla.labels`, `config`) sin replicar.
- 2026-12-17 — Change OpenSpec `soporte-paridad-metricas-origen` creado (proposal · design · tasks · specs/soporte-metric-parity) y documento ODD levantado **después** de la implementación: por eso `Tasks` estaba en formato de tubería (0 tareas legibles por `odd status`) y `Log` no tenía el pedido textual del usuario.
- 2026-12-17 — T1-T5 implementados (origen + espejo + scope + tablero) y T6 verificado: paridad exacta con `/api/v1/metrics/effectiveness` y `/response-time`, harness 167 aserciones OK.
- 2026-12-17 — T7-T9: el operador compara dos capturas y pide ser «un espejo en ese tipo de métricas». Tablero y reportes alineados a las definiciones del origen (KPIs, tres gráficos, serie mensual, tendencia, pulso), comparación campo por campo con lectura interna del origen → 0 diferencias, e intervalo de sync configurable (default 15 min, ya más fresco que los 30 que él proponía).
- 2026-12-20 — **Cierre ODD**: header con Objective/Branch/Delivery/Test runner, las 6 tareas de tubería convertidas a gramática ODD y las 3 que solo estaban en `Progress` (T7-T9) agregadas como tareas con su evidencia, las 4 ACs marcadas con los números medidos, `Verification` con la paridad real y los cheques no corridos registrados. Corregido el `Log` para que L1 sea el pedido textual del usuario (ver L1 abajo y la nota de renumeración en L7).

## Next Step

Ninguno. La feature está implementada, verificada con paridad exacta contra el origen y documentada en `AGENTS.md` (módulo de Soporte y Tiempos de Respuesta). Quedan dos cosas que no son trabajo de este change:

1. **Commits**: sin autorizar. El trabajo está en el árbol de trabajo del servidor; el operador decide cuándo y en qué forma.
2. **El repo del microservicio origen** (`Sistema_ticket_Tcloud`) recibió los cambios de T1 fuera de este repo. Si ese servicio se reinstala desde su propio git, hay que verificar que sus cambios estén commiteados allí; desde Tcloud no se puede asegurar.
## Log

- **L1** — 2026-12-17 — pedido original del usuario, textual (sesión `ses_d7a447bc7ffeFRLnGNoK4wMY9O`): *"Tengo un módulo en plataforma llamado soporte. Este guarda en base de datos parte de la información, pero no tengo claro si la actualiza, ya que desde la aplicación donde se alimenta hice algunos cambios robustos en el rendimiento, el planeo, categorización y demás. Y no sé si acá en este módulo ya esa información está actualizada."*
- **L2** — 2026-12-17 — segunda instrucción, textual: *"Sí, crea el propósito correspondiente y aplica la corrección, ya que actualmente veo métricas de entrega mediana, entrega P90, tickets, efectividad, que lo comparo directamente con la plataforma y dan valores totalmente diferentes."*
- **L3** — 2026-12-17 — instrucción que define el alcance del change, textual: *"necesito actualizar el módulo de soporte buscando ser un espejo en ese tipo de métricas al módulo donde se toman los datos de origen."* Y sobre la frecuencia: *"también hay que hacer que esta sincronización se haga, no sé, cada 30 minutos para que mantengas los registros semi actualizados."*
- **L4** — 2026-12-17 — instrucción que destapa el hallazgo de las dos definiciones del origen, textual: *"si es correcto, las imágenes tienen la información de esta manera, pero yo puse en la plataforma origen, si algo puedo emular el navegador y utilizar prin o lecturas internas y tenemos el mismo comportamiento y esa es la parte que me tiene confundido porque si se toma el mismo lugar porque hay siete u ocho tickets de diferencia del que se muestren soporte versus al origen."* El usuario ofreció emular el navegador o usar lecturas internas; se optó por lecturas internas del origen (su SQLite y sus funciones de métricas), que es el camino más directo y no depende de un modelo con visión.
- **L5** — 2026-12-17 — diagnóstico confirmado contra SQLite y la API del origen: 100 tickets fantasma en el espejo (el sync hacía `upsert` de todo pero nunca `delete`), `case_class` no expuesto por la API del origen, huella ciega a reclasificaciones sin cambio de conteos, y `first_response_seconds` del origen (heurística de texto) contra el reloj verificado de entrega por `shares` de Tcloud.
- **L6** — 2026-12-17 — aplicado: en el origen (`TicketOut` + `revision` en `sync/status`, servicio reiniciado, en el repo del microservicio, fuera de este repo), y en Tcloud migración `2026_12_17_210000`, sync con poda y vocabulario/revisión, `SupportTicketScope`, métricas del origen en el tablero y aserciones de paridad en el harness. Sin commits.
- **L7** — 2026-12-20 — nota de renumeración del `Log`, transparente porque los IDs estables no se reutilizan: el documento se levantó **después** de la implementación y su `L1` original era un diagnóstico, no el pedido del usuario (`odd validate` lo reportaba como `problem: ## Log has no entries; L1 must hold the user's original request verbatim`). Los dos textos que estaban como `L1:` y `L2:` sin fecha se conservan **íntegros** en contenido, ahora como L5 y L6, y las L1-L4 nuevas son las citas textuales del usuario recuperadas de la transcripción de la sesión. No se inventó ninguna cita: las cuatro son literales.
- **L8** — 2026-12-20 — cierre. Tres defectos de registro, no de código: (a) `Tasks` estaba en formato de tubería (`- T1 | S1 | inline: … | pending | — | —`), que la gramática de ODD (`TASK_LINE`) no reconoce, así que `odd status` reportaba **0 tareas** y el change parecía no trazado; (b) `Progress` afirmaba «T7-T9» cuando `Tasks` solo listaba T1-T6; (c) faltaba el header con Objective/Branch/Delivery/Test runner. Los tres corregidos: 9 tareas en gramática ODD con su evidencia, ACs marcadas con los números medidos, `Verification` con la paridad real y los cheques no corridos registrados.

- **ENTREGA** — 2026-12-20 — el operador autorizó «sube los cambios a github». El corte se commiteó en 3 porciones por capa y se pusheo a la rama `feat/solicitud-puntual-control-ventana`: `10e22d14` (código) · `b0a012a3` (assets binarios) · `09588e5f` (docs, HEAD). Remoto `origin/feat/solicitud-puntual-control-ventana` verificado idéntico a local; escaneo de secretos en el diff = 0 (la key vive solo en `app/.env` gitignored; `.env.example` sube las variables vacías). **No** se creó PR ni se mergeó a `main`: el push autoriza subir, no integrar. Este reemplaza las notas anteriores de «commits diferidos / sin commit».
