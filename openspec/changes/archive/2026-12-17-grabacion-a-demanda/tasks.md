## 1. Datos y configuración base

- [x] 1.1 Migración: `CREATE EXTENSION IF NOT EXISTS btree_gist`, tablas `grabacion_reservas` + `grabacion_reserva_items` (estados, snapshot, FKs con `ON DELETE SET NULL` para `file_id`/`share_id`), constraint `EXCLUDE USING gist` de exclusividad y unique parcial de reserva viva (D2, D9)
- [x] 1.2 Down reversible de la migración + verificación de rollback en staging (harness de migración)
- [x] 1.3 SystemSettings del módulo: vigencia enlaces (3 días), pre/post-roll (5 min), tope de slots temporales activos, flag de aprovisionamiento automático por tipo
- [x] 1.4 Confirmar con el operador las dos preguntas abiertas de design.md (cobro en v1: solo reporte TXT; pool de TV habilitado desde el día uno o solo radio)

## 2. Backend — servicios de dominio

- [x] 2.1 `App\Services\GrabacionDemanda\StreamResolver`: detección de stream directo (m3u8/aac/mp3, icy-*), patrones de proveedor conocidos, parseo HTML simple (`<audio>`, jwplayer, og:audio), nombre sugerido (og:title / fallback del host), tipo radio|tv; guard SSRF (solo http/https, bloqueo RFC1918/localhost/metadata)
- [x] 2.2 `App\Services\GrabacionDemanda\SondaRemotaService`: `POST /api/probar-url` contra el grabador (timeout corto, fail-closed con estado `no_grabable_con_motivo` si el grabador no tiene el endpoint aún)
- [x] 2.3 `App\Services\GrabacionDemanda\ReservaService`: disponibilidad por solape (tstzrange) sobre pool derivado de `canales`+`grabadores.tipo`, asignación automática del primer libre, oferta de franjas alternativas, creación con captura de `23505` (conflicto explícito), estados `programada|grabando|lista|parcial|revocada|fallida|liberada` (D1–D3)
- [x] 2.4 `App\Services\GrabacionDemanda\ProgramadorVentana` + comando `grabacion:tick` (cada minuto, `withoutOverlapping`): programar canal en `inicio−pre-roll` vía `TcloudApiService`, desactivar en `fin+post-roll` si no hay reserva solapada siguiente, reconciliar config remota (re-`PUT` con tolerancia), marcar `fallida` tras N reintentos (D4)
- [x] 2.5 `App\Services\GrabacionDemanda\EntregaService`: franja de bloques reutilizando anclaje por nombre `_DDMMYYYY_HHMMSS` + sincronización de la carpeta del día (`StorageSyncService::syncFolder`), shares de solo lectura creados por el servicio (patrón `PuntualRequestService`), snapshot de ítems con copia de nombre/ruta/bytes, estados `parcial`/`no disponible` cuando falta material (D6)
- [x] 2.6 Ampliaciones: retroactiva (nuevos shares sobre bloques existentes de la misma solicitud) y hacia adelante (re-valida exclusividad de la franja extendida; rechazo con motivo) — según spec `on-demand-recording-request`
- [x] 2.7 `App\Services\GrabacionDemanda\ReporteDemandaService`: control por cliente con ventana (45 días por defecto, presets), agregados exactos, detalle acotado, TXT sin límite (patrón `PuntualReportService`)

## 3. Backend — rutas y controller

- [x] 3.1 `GrabacionDemandaController` + rutas bajo `auth` con throttles (analizar 30/min, reservar 20/min, lecturas 60/min, control admin), declaradas antes de cualquier comodín en `routes/web.php`; `session('user')`/`session('user_id')`, guard `admin` repetido dentro del controller para el control
- [x] 3.2 Endpoints: `POST /analizar`, `GET /disponibilidad`, `POST /reservas`, `GET /historial`, `POST /reservas/{id}/ampliar`, `DELETE /reservas/{id}` (revocar), `GET /control` + `/control/clientes` + `/control/exportar` (admin)

## 4. Frontend (Blade/Alpine/Tailwind)

- [x] 4.1 Vista `app/resources/views/grabacion_demanda/index.blade.php`: flujo de 4 pasos del mockup (análisis con veredicto, ventana + reja de slots libre/ocupado sin identidad del ocupante, confirmación con cobertura estimada, historial con estados/bloques/enlaces/ampliar/revocar + pestaña admin "Control por cliente" solo admin)
- [x] 4.2 Tailwind: `npm run build` + `php tests/tailwind_coverage_check.php`
- [x] 4.3 Sidebar `app/resources/views/layouts/app.blade.php`: entrada "Grabación a demanda" (icono `fa-record-vinyl`) inmediatamente después de "Solicitud Puntual" con `data-nav-path="/grabacion-a-demanda"` + estado activo
- [x] 4.4 Tour interactivo: paso nuevo del módulo con anclas `data-grabacion-tour` en `public/js/interactive-tour.js` (los partials no aplican; anclar título del medio, reja de slots, confirmación)

## 5. Grabador (cross-repo: Sistema_Grabador_Tcloud)

- [x] 5.1 Endpoint `POST /api/probar-url`: ffprobe + autodetect, allowlist de esquemas (bloquear `file:`/`concat:`/internos), timeout, respuesta con codec→contenedor y motivo si no grabable
- [x] 5.2 Config de depuración dedicada a las rutas `Puntual_conf/<username>/…` con retención ≥ 4 días y (opcional v2) endpoint de consulta de la config para el panel de salud — verificación: el depurador conserva material con enlace vigente (spec on-demand-recording-slot-pool, retención)

## 6. Verificación y cierre

- [x] 6.1 `php tests/harness_grabacion_demanda.php`: exclusividad por gist (carrera de dos POST), disponibilidad con solape parcial, auto-asignación, slot temporal crear/liberar, estados de falla, entrega por rango con tolencia 60 s, ampliación retro/forward con rechazo, material purgado → `no disponible`, 403 en control para no-admin, SSRF bloqueado
- [x] 6.2 `php tests/harness_route_contract.php` (sin rutas huérfanas) + `php tests/harness_shares_module.php` (enlaces de la solicitud protegidos por `isRequestManaged`)
- [x] 6.3 Unit tests: `StreamResolverTest` (patrones, SSRF, nombre/tipo), disponibilidad/tstzrange, cobertura de franja (tolerancia de borde)
- [x] 6.4 E2E manual en staging: flujo completo radio (pegar URL → grabar → enlaces → ampliar → revocar) y el check del tour; replicar visual del mockup antes de producción
- [x] 6.5 Documentar en AGENTS.md (contrato, runbook de salud del pool, rollback) y archivar el change cuando todo pase
