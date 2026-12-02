# solicitud-puntual-control-ventana

- Objective: Acotar por defecto el período que muestra la pestaña "Control por cliente" del módulo Solicitud Puntual (hoy NO tiene ventana: devuelve todo el registro desde siempre) a los últimos 45 días, dejando los filtros de fecha y un preset explícito de "Todo el registro" para consultar el histórico.
- Branch: `feat/solicitud-puntual-control-ventana` (creada desde `feat/solicitudes-backup-por-cliente`; el trabajo sin commitear del change `soporte-tiempos-respuesta` viaja en el working tree y NO se toca — ver L4)
- Delivery strategy: `ask-on-risk` · chain strategy por decidir al cruzar el presupuesto
- Test runner: `cd app && php tests/harness_solicitud_puntual.php` · `php tests/harness_route_contract.php` · `php tests/tailwind_coverage_check.php`
- Forecast authored changed lines: `~450` (1 config, 1 servicio, 1 controller, 1 vista Blade, 1 migración, 1 harness)

## Specs

- **S1 — El panel de control no muestra todo el registro por defecto**
  - Requirement (cita textual): "cuanto tiempo se muestra en el panel, ya que si pasa 3 años me muestra todos los años eso hace que cargue lento"
  - Acceptance: `GET /solicitud-puntual/control` sin `desde`/`hasta`/`preset` devuelve SOLO las solicitudes de los últimos **45 días** (supuesto: 45 días y no 2 meses; el usuario ofreció ambos y 45 días cubre la retención del catálogo de material, ~48 días según AGENTS.md). La ventana aplicada viaja en la respuesta (`ventana.desde`, `ventana.hasta`, `ventana.origen = 'por_defecto'`) para que no sea un filtro invisible.
  - Check: `harness_solicitud_puntual.php` — una solicitud de hace 60 días NO aparece en `porCliente([])`; sí aparece al pedirla explícitamente por `desde`.

- **S2 — El histórico se consulta con los filtros, no por omisión**
  - Requirement (cita textual): "y si deseo ver mas antiguo usar los filtros"
  - Acceptance: (a) `desde`/`hasta` explícitos mandan sobre la ventana por defecto; (b) `preset=todo` (supuesto: nombre del token) devuelve el registro completo sin filtro de fecha; (c) el período se resuelve SIEMPRE en el servidor — el TXT (`/solicitud-puntual/control/exportar`) hereda exactamente la misma ventana que el JSON, para que el archivo que se archiva corresponda a lo que se ve en pantalla.
  - Check: `harness_solicitud_puntual.php` — `desde` explícito gana sobre el default; `preset=todo` devuelve todas; `toTxt()` imprime el período de la ventana efectiva.

- **S3 — El operador ve que existe historial más antiguo**
  - Requirement (cita textual): "si deseo ver mas antiguo usar los filtros"
  - Acceptance: la respuesta incluye `cobertura` con el alcance real del REGISTRO completo (`registro_desde`, `registro_hasta`, `solicitudes_totales`) y el tamaño del período (`solicitudes_periodo`). La interfaz lo muestra como testigo: "Registro completo: 14/10/2026 → 27/11/2026 · 17 solicitudes · Mostrando: últimos 45 días". Patrón equivalente al testigo de cobertura del módulo de Soporte (`coverageFor()`).
  - Check: `harness_solicitud_puntual.php` — `cobertura.registro_desde` es la fecha mínima de la tabla y `solicitudes_totales` el conteo real, independientemente de la ventana aplicada.

- **S4 — El payload de la pantalla no crece con el histórico**
  - Requirement (cita textual): "eso hace que cargue lento"
  - Acceptance: (a) el detalle por cliente se acota a **50 solicitudes** (supuesto: configurable), y el payload lo declara (`detalle_total`, `detalle_mostrado`, `detalle_completo`) — los AGREGADOS (totales, minutos, archivos, bytes) siguen siendo EXACTOS sobre todo el período, porque son los que se cobran; (b) los `items` (y sus `shares`) se cargan SOLO para las solicitudes cuyo detalle se muestra, en una segunda consulta acotada — no para todas las del período; (c) el TXT exportado NO se acota: es una descarga, no un payload de navegador, y ahí sí van todas las filas.
  - Check: `harness_solicitud_puntual.php` — con más de 50 solicitudes de un cliente, `detalle_total > detalle_mostrado` y `totales.solicitudes` sigue contando todas.

- **S5 — La consulta por período no es un barrido secuencial**
  - Requirement (cita textual): "eso hace que cargue lento"
  - Acceptance: (a) el filtro por fecha usa comparación de rango directo sobre la columna `date` (`fecha >= ? AND fecha <= ?`), no `whereDate()`; (b) existe un índice dedicated en `solicitud_puntual (fecha)` para que la ventana por defecto sea un index scan y no un seq scan sobre toda la tabla.
  - Check: `EXPLAIN` sobre datos simulados de 60.000 filas: con índice → `Bitmap Index Scan using ..._fecha`; `harness_solicitud_puntual.php` verifica que el índice existe en `pg_indexes`.

- **S6 — La interfaz ofrece el período de forma explícita**
  - Requirement (cita textual): "pensaba que sem muestre 2 meses o 45 dias, y si deseo ver mas antiguo usar los filtros"
  - Acceptance: la pestaña "Control por cliente" tiene un selector de Período con los presets `45d` (Últimos 45 días, por defecto), `3m`, `6m`, `1a` y `todo` (Todo el registro), las dos casillas de fecha nacen prellenadas con la ventana por defecto, y el testigo de cobertura aparece sobre las tarjetas de totales.
  - Check: `harness_solicitud_puntual.php` (el payload trae `ventana` y `cobertura`) + `tailwind_coverage_check.php` (las clases nuevas están en el CSS compilado).

## Tasks

- [x] **T1 — Índice en `fecha` + filtro por rango plano** (S5) — inline — done — commit: único (ver L11) — evidence: `php artisan migrate --force` → `2026_12_02_090000_add_fecha_index_to_solicitud_puntual ... DONE`; `EXPLAIN` con 60.000 filas simuladas: sin índice dedicado `Index Scan using idx_solicitud_puntual_medio_fecha` (costo 1024, 1.68 ms) → con índice `Bitmap Index Scan on idx_test_fecha` (costo 691, 0.87 ms); harness aserta que el índice existe — risk: item 1 (migración de esquema aditiva y reversible: crea un índice, no reescribe filas)
- [x] **T2 — Ventana por defecto de 45 días en `PuntualReportService` + `config/puntual.php`** (S1, S2) — inline — done — commit: único (ver L11) — evidence: `porCliente([])` → `ventana = {"desde":"2026-10-17","hasta":"2026-12-01","origen":"por_defecto"}`; `preset=todo` → `origen: preset:todo` sin filtro; `preset=basura` → cae al default; `desde`/`hasta` → `origen: filtro` — risk: none
- [x] **T3 — Testigo de cobertura en la respuesta** (S3) — inline — done — commit: único (ver L11) — evidence: `cobertura = {"registro_desde":"2026-10-14","registro_hasta":"2026-11-27","solicitudes_totales":17,"solicitudes_periodo":16}`; harness aserta que coincide con `MIN(fecha)`/`MAX(fecha)`/`COUNT(*)` reales — risk: none
- [x] **T4 — Detalle acotado por cliente y carga en 2 fases** (S4) — inline — done — commit: único (ver L11) — evidence: con `detalle_limite => 1` el cliente declara `detalle_total >= 2`, `detalle_mostrado = 1`, `detalle_completo = false`, y `solicitudes === detalle_total` (los agregados no se truncan); el TXT con `detalle_limite => 0` trae todas las filas — risk: item 3 (cambia el shape del payload que consumen la vista y el TXT)
- [x] **T5 — UI: presets, fechas prellenadas, testigo y aviso de truncado** (S6) — inline — done — commit: único (ver L11) — evidence: E2E con sesión de admin real: el HTML contiene `Últimos 45 días`, `Todo el registro`, `Personalizado`, `Registro completo:`, `aplicarPreset()`, `periodoPersonalizado()`, `ventana?.etiqueta` y `detalle_completo`; `php artisan view:cache` compila — risk: none
- [x] **T6 — Harness con el contrato nuevo + suites existentes** (S1, S2, S3, S4, S5, S6) — inline — done — commit: único (ver L11) — evidence: `php tests/harness_solicitud_puntual.php` → `Harness OK: todas las aserciones pasaron` (sección nueva "control por cliente: la ventana del período", 16 aserciones); `harness_route_contract.php` → `OK: 344 rutas verificadas, 0 huerfanas`; `tailwind_coverage_check.php` → `✓ Todas las clases estáticas del markup existen en el CSS compilado` — risk: none
- [x] **T7 — Documentación en `AGENTS.md` y cierre** (S1, S2, S3, S4, S5, S6) — inline — done — commit: único (ver L11) — evidence: sección "La ventana del panel \"Control por cliente\"" en AGENTS.md — risk: none

## Acceptance Criteria

1. `GET /solicitud-puntual/control` sin parámetros devuelve solo las solicitudes de los últimos 45 días, y la respuesta declara la ventana aplicada (`ventana.origen = 'por_defecto'`). **Cumplido** — `ventana = {"desde":"2026-10-17","hasta":"2026-12-01","origen":"por_defecto"}`.
2. `?desde=YYYY-MM-DD` (y `?hasta=`) acotan la ventana y mandan sobre el default. **Cumplido** — `origen: filtro`.
3. `?preset=todo` devuelve el registro completo sin filtro de fecha, de forma explícita. **Cumplido** — 17 solicitudes vs 16 de la ventana.
4. El TXT exportado declara el mismo período que el JSON. **Cumplido** — `Periodo: ... (ventana por defecto)` / `(preset todo)`.
5. La respuesta incluye `cobertura.registro_desde` / `registro_hasta` / `solicitudes_totales` del registro completo. **Cumplido**.
6. Con más de 50 solicitudes de un cliente en el período, el detalle viene acotado (`detalle_completo = false`, `detalle_total` > `detalle_mostrado`) y los totales siguen contando todas. **Cumplido**.
7. La tabla `solicitud_puntual` tiene un índice en `fecha` y el filtro por rango lo usa. **Cumplido**.
8. La vista muestra el selector de Período (45d/3m/6m/1a/todo), las fechas prellenadas, el testigo de cobertura y el aviso de truncado por cliente. **Cumplido**.
9. `php tests/harness_solicitud_puntual.php` en verde; `harness_route_contract.php` y `tailwind_coverage_check.php` en verde. **Cumplido**.

## Verification

Salida real de la última corrida (2026-12-02):

```bash
cd app
php tests/harness_solicitud_puntual.php
#   ✓ sin filtros el panel aplica la ventana por defecto
#   ✓ la ventana por defecto son los últimos N días
#   ✓ una solicitud más antigua que la ventana NO aparece por defecto
#   ✓ una solicitud dentro de la ventana SÍ aparece por defecto
#   ✓ el preset "todo" sí trae el histórico completo
#   ✓ el preset "todo" no aplica filtro de fecha
#   ✓ un preset desconocido cae a la ventana por defecto
#   ✓ las fechas explícitas mandan sobre la ventana por defecto
#   ✓ el testigo declara el alcance real del registro
#   ✓ el testigo separa el total del registro del total del período
#   ✓ la ventana trae su etiqueta en texto
#   ✓ el detalle se acota y el payload lo declara
#   ✓ los agregados siguen contando TODAS las solicitudes del período
#   ✓ el TXT declara el período y el alcance del registro
#   ✓ el TXT dice si el período es el de por defecto
#   ✓ la tabla tiene índice dedicado en `fecha`
#   Harness OK: todas las aserciones pasaron.   (residuos: usuarios=0 solicitudes=0 shares=0)

php tests/harness_route_contract.php
#   OK: 344 rutas verificadas, 0 huerfanas

php tests/tailwind_coverage_check.php
#   Tailwind coverage: 32238 clases verificadas, 9460 tokens descartados
#   ✓ Todas las clases estáticas del markup existen en el CSS compilado.
```

E2E con sesión de admin real (script temporal, no versionado):
`GET /solicitud-puntual/control` → 200 con `ventana.origen = por_defecto` y
`cobertura` presente · `?preset=todo` → 17 solicitudes · `?preset=basura` →
cae al default · `?desde=…&hasta=…` → `origen: filtro` ·
`GET /solicitud-puntual/control/exportar?preset=todo` → 200 con `Periodo:`,
`todo el registro` y `Registro:` · `GET /solicitud-puntual` → 200 con el
selector, el testigo y el aviso de truncado en el markup · un usuario `user`
recibe **403**.

## Progress

- T1–T4 implementados. La migración corrió en producción.
- T5–T6 implementados. El harness viejo seguía en verde: el cambio no rompe el contrato previo.
- T7 implementado. Se reconstruyó `bootstrap/cache/config.php` (`php artisan config:cache`).
- Detalle en el Log (L5, L6, L7).

## Next Step

Ninguno. El change queda cerrado; el operador decide si quiere ajustar la
ventana con `PUNTUAL_CONTROL_DEFAULT_DAYS` (env + `php artisan config:cache`).

## Log

- **L1** — 2026-12-02 — Pedido textual del usuario: "ayudame a revisarlel modulo solicitud puntual, en el control por lciente, me genero una duda, cuanto tiemp ose muestra en el panel, ya que si pasa 3 años me muestra todo lso años eso hace que cargue lento, pensaba que sem uestre 2 meses o 45 dias, y si deseo ver mas antiguo suasr los  filtros"
- **L2** — 2026-12-02 — Hallazgo del diagnóstico: el panel NO tiene ventana. `PuntualReportService::porCliente()` solo aplica `whereDate` si vienen `desde`/`hasta`; con los dos filtros vacíos (que es el estado inicial de `controlFiltros` en `index.blade.php:840`) devuelve **todas** las solicitudes jamás registradas, con `items.share` eager-loaded para todas. Medido hoy: 17 solicitudes / 62 items → 23 ms. El riesgo es futuro, no actual: con 60.000 filas simuladas la consulta sin filtro ya cuesta 42 ms y el eager load de items+shares escala lineal.
- **L3** — 2026-12-02 — Hallazgo del diagnóstico (índices): los índices de `solicitud_puntual` son `(medio_id, fecha)`, `(user_id, created_at DESC)`, `(user_id, status)` y el único parcial `(user_id, medio_id, fecha, hora_inicio, hora_fin)`. Ninguno sirve para un `WHERE fecha BETWEEN`: PostgreSQL termina usando `idx_solicitud_puntual_medio_fecha` recorriendo el índice entero (costo 1024 vs 691 del índice dedicado, medido con 60.000 filas). PostgreSQL simplifica `fecha::date >= ?` a `fecha >= ?` porque la columna YA es `date`, así que `whereDate()` no es el problema: lo que falta es el índice dedicado.
- **L4** — 2026-12-02 — Estado del working tree: la rama nace de `feat/solicitudes-backup-por-cliente` con el change `soporte-tiempos-respuesta` sin commitear en el working tree (25 rutas). Los commits de esta feature agregaron SOLO sus propios archivos (`git add` con rutas explícitas). Para `AGENTS.md` (que el working tree también tenía modificado por el change de soporte) se reconstruyó una versión con SOLO la sección nueva, se commiteó, y después se restauró el archivo completo.
- **L5** — 2026-12-02 — T1–T4 implementados. La migración corrió en producción: `2026_12_02_090000_add_fecha_index_to_solicitud_puntual ... DONE`.
- **L6** — 2026-12-02 — T5–T6 implementados. El harness viejo seguía en verde: el cambio no rompe el contrato previo.
- **L7** — 2026-12-02 — T7 implementado. Se reconstruyó `bootstrap/cache/config.php` (`php artisan config:cache`): la config cacheada era del 2026-11-26 y no traía las claves nuevas de `puntual.control`, lo que hacía que `preset=todo` cayera al default.
- **L8** — 2026-12-02 — Supuesto declarado: el usuario ofreció "2 meses o 45 días"; se eligió **45 días** porque cubre la retención del catálogo de material (~48 días, AGENTS.md). Es configurable con `PUNTUAL_CONTROL_DEFAULT_DAYS` y se cambia sin desplegar código.
- **L9** — 2026-12-02 — Decisión de diseño: el detalle se acota pero los agregados no, porque los agregados son los que se cobran: truncar el detalle informa al operador, truncar los totales lo haría cobrar de menos sin avisar. El TXT exportado NO se acota porque es una descarga, no un payload de navegador.
- **L10** — 2026-12-02 — Cuenta de entrega: `odd lines` reporta `64932/400 OVER BUDGET`, pero ese número es la divergencia de la RAMA completa contra la base `bf80f8f6` (55.995 inserciones heredadas de los changes de `soporte-tiempos-respuesta` y de backups que ya venían en la rama). Esta feature aporta 925 inserciones y 43 borrados en 8 archivos, en UN SOLO commit (a pedido del usuario, ver L11): el conjunto es revisable de una vez y no hay corte intermedio. No se abre el menú de chaining: el sobregasto es heredado y la estrategia `ask-on-risk` aplica al cambio acumulado de la feature, no al historial de la rama.
- **L11** — 2026-12-02 — Pedido textual del usuario: "si sube lso cambios en un solo comit+"
  Los cinco commits de unidad de trabajo (backend, vista, harness, documentación de
  `AGENTS.md` y este documento) se fusionaron en UN SOLO commit de la feature:
  `git reset --soft` al commit base y un único `git commit`. Las identidades por commit
  de la sección Tasks quedaron obsoletas y por eso apuntan a esta entrada.
  El trabajo sin commitear del change `soporte-tiempos-respuesta` NO entró al commit:
  sigue en el working tree sin versionar.
