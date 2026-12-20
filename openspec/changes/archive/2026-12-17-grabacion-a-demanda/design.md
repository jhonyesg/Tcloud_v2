## Context

Ver `proposal.md`. Estado actual verificado:

- Slots "Solicitudes_01..08" (radio, grabador 1 / Tcloud Local) y `tv_Siglo_01..10` (grabador 3 / Tcloud Tv) en `canales`; hoy atados a `usuario_id` (9, 11) y a la `ruta_base` del pivote `grabador_usuario`. Solo algunos tienen `api_canal_id`: el estado local y el remoto ya se deriva.
- Grabador (Sistema_Grabador_Tcloud, Flask en 192.168.0.118:5002): graba por ciclos cada 20 min (:00/:20/:40) con `duracion_grabacion` 00:21:00 (el solape reemplaza al hueco). Expone `POST/PUT/DELETE /api/canales`, `POST /grabador/iniciar`, `GET /grabador/estado`, `POST /api/canales/{id}/autodetect-format` y `fix-codec`. Escribe en `<ruta_descarga>/DDMMAAAA/<archivo>`.
- `TcloudApiService` ya encapsula crear/actualizar/eliminar canal (Tcloud v2, `App\Services\GrabacionesPuntuales`).
- Depuración nocturna: `ejecutar_depurador.py` 01:30 diario con configuración por slot en BD del grabador.
- El motor de Solicitud Puntual es reutilizable: `PuntualResolver` (anclaje por nombre `_DDMMYYYY_HHMMSS`, franja voraz, tolerancia de borde 60 s), `PuntualRequestService` (shares gestionados + snapshot), `PuntualReportService` (control por cliente con ventana y TXT), `isRequestManaged()` ya genérico en `ShareController`.
- Rutas en `app/routes/web.php` bajo el bloque de solicitud-puntual (misma zona); sidebar en `app/resources/views/layouts/app.blade.php` (línea ~219).

## Goals / Non-Goals

**Goals:**
- Autoservicio completo sin intervención del admin para la creación, extensión y revocación.
- Exclusividad por ventana garantizada a nivel de BD, con visibilidad de disponibilidad para todos.
- Programación automática de los bordes de la ventana contra el grabador.
- Entrega/registro/control reutilizando al máximo el patrón de Solicitud Puntual.

**Non-Goals:**
- Ver `proposal.md` (Non-goals).

## Decisions

**D1 — Reserva como entidad propia, no como `Canal` del cliente.** Los `canales` siguen siendo el taller de slots (grabador + pool). La solicitud vive en tablas nuevas: `grabacion_reservas` y `grabacion_reserva_items` (clon de `solicitud_puntual_item`). Se evita sobrecargar `usuario_id` de `canales` (semántica del módulo legacy) y se preserva el historial aunque el slot se reconfigure.
*Alternativa descartada*: reservar escribiendo `canales.usuario_id` (rompería el cupo por par y el módulo legacy).

**D2 — Exclusividad con constraint de exclusión en PostgreSQL.**
```sql
ALTER TABLE grabacion_reservas ADD CONSTRAINT grabacion_reserva_sin_solape
EXCLUDE USING gist (canal_id WITH =, tstzrange(inicio, fin, '[)') WITH &&)
WHERE (status IN ('programada','grabando'));
```
Requiere extensión `btree_gist`. La carrera de dos POST simultáneos se resuelve capturando `23505` (= patrón `idx_backup_requests_unique_live`). La comprobación en la app queda como error amable, el constraint es el guard real.
*Alternativa descartada*: validar solo en la app (raza) o lock del pivote (no cubre ventanas abiertas).

**D3 — Disponibilidad leída de la BD, no del grabador.** La reja "libre/ocupado" se calcula con `tstzrange && live-range` sobre `grabacion_reservas` + el pool derivado de `canales` (tipo por `grabadores.tipo`). Nunca se consulta el grabador por disponibilidad (latencia y estado divergente). La identidad del ocupante no sale al cliente.

**D4 — Programador de ventanas como job periódico de Tcloud.** Un comando cada minuto (`grabacion:tick`, registrados en `routes/console.php` con `withoutOverlapping`) hace tres cosas: `t < inicio-5min` → programar canal (`PUT` link_origen/nombre/ruta + activo, vía `TcloudApiService`); `t >= fin+5min` sin reserva siguiente solapada → desactivar; resolver reservas fallidas (reintentos acotados). No se usa `hora_inicio_no_grabar` del canal remoto: es ventana diaria recurrente, no datetime (hacky y ambiguo).
*Alternativa descartada*: cron del grabador (cross-repo, ciclos propios y ya saturados).

**D5 — Sonda de grababilidad en el host del grabador.** Endpoint nuevo en Sistema_Grabador_Tcloud (`POST /api/probar-url`, solo lectura, timeout corto): `ffprobe` + `autodetect-format`. Razón: la red del grabador decide la alcanzabilidad real (geo-bloqueo / IP distinta) y decide codec→contenedor (reglas de su AGENTS.md: aac→.m4a, mp3→.mp3, alterno→transcodificar). Tcloud solo hace el pre-parseo barato (regex de stream directo, patrones de proveedor conocidos tipo streamtheworld/zeno/paulatina, `<audio>`/jwplayer/og:audio del HTML) y NO renderiza JS ni headless en v1. Guard SSRF en Tcloud (bloquea RFC1918/localhost/metadata, solo http/https) y allowlist de esquemas en el grabador (nunca `file:`/`concat:` sobre URLs de clientes).
*Alternativa descartada*: sonda desde Tcloud (mide mal la alcanzabilidad del grabador).

**D6 — Rutas y material por cliente.** `ruta_destino` del slot temporal/renta: `Puntual_conf/<username>/<nombre-medio-normalizado>/DDMMAAAA/` bajo el mismo storage del grupo `pruebas`; el cliente no recibe `user_storages` (regla vigente). Los shares se crean con el patrón de `BackupRequestService` / `PuntualRequestService` (creados por el servicio, con `isRequestManaged()` protegiéndolos) y el snapshot de items con `file_id` nullable + copia de nombre/ruta/bytes (sobrevive al prune).

**D7 — Alineación de retención.** La configuración de depuración del grabador para los rutas de este módulo SHALL leer (endpoint de consulta en el grabador o job de Tcloud que consulta la config del depurador) y el tick (D4) marcará la ventana de retención mínima = vigencia del enlace + margen. Defensa simple y acotada: **no tocar el depurador cross-repo en v1**; las rutas de solicitudes se registran en una config de depuración propia con retención ≥ 4 días (3 de vigencia + 1 margen) y el módulo reporta en el panel de salud si una reserva viviente se acerca a la purga.
*Alternativa descartada*: modificar `CleanupExecutor` del grabador para consulta por reserva (cross-repo, acoplamiento fuerte — queda para v2).

**D8 — UI y navegación.** Vista única `app/resources/views/grabacion_demanda/index.blade.php` con Alpine (`state` de mockup: análisis → ventana → confirmación → historial; pestaña admin), sin nuevo bundle; estilo igual a `solicitud-puntual/index.blade.php`. Route literal antes de cualquier comodín. Tour: paso nuevo en `startX` del módulo con anclas (`data-grabacion-tour`). Icono `fa-record-vinyl`. Throttles: analizar 30/min, reservar 20/min, lecturas 60/min (patrón existente).

**D9 — Estados de la reserva.** `programada → grabando → lista | parcial → extendida?, revocada, fallida, liberada`. `parcial` cuando la cobertura real < pedida (origen caído, max_fallos del grabador). Al liberarse el slot (fin+post-roll) la fila queda histórica y el constraint deja de aplicarla.

## Risks / Trade-offs

- [Deriva estado local↔remoto del canal] → reconciliación en el tick: si `GET /api/canales` no refleja la config esperada, re-`PUT` con tolerancia; alerta tras N intentos.
- [Cliente pega página con player JS-only] → v1 dice `no_grabable` con motivo claro ("requiere navegador"); el headless queda como extensión futura.
- [Sonda expone SSRF del lado grabador] → allowlist de esquemas + bloqueo de destinos internos en ambos lados; el endpoint `probar-url` es solo lectura con timeout.
- [Retención del depurador < vigencia de enlace] → config dedicada con retención ≥ 4 días + aviso en salud del pool (D7).
- [Ventanas contiguas de clientes distintos y el solape de 60-90 s del ciclo] → post-roll y pre-roll se truncan al solape con la reserva siguiente (el tick resuelve el orden; el constraint protege el nominal).
- [CPU del grabador con muchos slots temporales simultáneos] → tope configurable de slots temporales activos (SystemSetting), rechazo amable al agotarlo.
- [Nombres de medio repetidos entre clientes] → `ruta_destino` por `username` evita colisión; unique parcial en BD por `(user_id, canal_id, fecha, inicio, fin)` para reservas vivas (mismo patrón de solicitud puntual).

## Migration Plan

1. Migraciones (aditivas): tablas + índices + `CREATE EXTENSION IF NOT EXISTS btree_gist` (idempotente). Down reversible.
2. Deploy Tcloud (routes + controller + servicios + vista + sidebar + tour). Sin tocar módulos existentes.
3. Config de depuración del grabador para las rutas del módulo (retención ≥ 4 días) + endpoint `POST /api/probar-url` (deploy cross-repo, opcional para v1: sin él, análisis responde solo con patrones + sonda deshabilitada con motivo).
4. Rollback: `git revert` + `migrate:rollback --step=1`. Reservas históricas quedan en tablas; shares ya vencen solos. Sin estado más allá de los canales creados en el grabador (comando de depuración `grabacion:desmontar-temporales` para limpiar slots temporales huérfanos).

## Open Questions

- ¿El cobro por minutos/horas de grabación es real para v1 o solo el reporte? (el TXT del control ya soporta cobro a mano, igual que Solicitud Puntual).
- ¿El pool de TV arranca habilitado o solo radio hasta validar la sonda de streams HLS?
