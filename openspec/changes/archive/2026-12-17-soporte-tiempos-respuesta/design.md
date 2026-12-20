## Context

Ver `proposal.md - Why` para la motivación. Este documento fija las decisiones técnicas.

Estado actual relevante (verificado en el entorno, 2026-11-26):

```
  Microservicio  192.168.0.118:8080  (este mismo host, uvicorn, systemd)
                 FastAPI + SQLite  data/tickets.db  (25 MB, sin git)
                 mediaclouding-tickets.service · cwd .../RTMP/Sistema_ticket_Tcloud
                 CORS abierto · /openapi.json · 63 rutas
                 auth: cookie de sesión web | X-API-Key (mct_…)

  Contenido      1.685 tickets · 14.235 mensajes · 12.900 vínculos mensaje↔ticket
                 4.699 cambios de bitácora · 8 chats · 8 clientes · 59 medios
                 messages.sender = NULL en el 100% de las filas
                 tickets.client_id = NULL en el 100% (se deriva del chat)
                 messages.direction = 'outbound' sólo en 1.854 filas, y en prensa
                   significa "aviso de PDF", no "respuesta del operador"

  Tcloud v2      12 usuarios (2 admin) · users.username UNIQUE case-sensitive
                 login compara LOWER(username) → no determinista si hubiera colisión
                 shares: token UNIQUE + created_by + created_at + file_id → files.path
                 user_storages(permissions) → visibilidad por storage
                 patrón de módulo cliente: solicitud-puntual (pestañas admin gated)
                 patrón de gating: user_alerts_inteligentes + middleware 'misavisos'
                 patrón de mapeo declarado: storage_providers.backup_folder_name
```

Restricciones que condicionan el diseño:

- `users.username` es **editable** (`UserController::update:113`) y de él dependen
  `StorageProvider::isOwnedBy()` y el `base_path` del storage personal. No puede
  ser clave de nada nuevo.
- El microservicio **no está en git** y su SQLite puede reconstruirse: sus ids
  autoincrementales no son estables.
- El árbol NFS de producción (`Disco_D/backup`) ya es alcanzable por el storage 5,
  así que cualquier consulta a `files` debe acotarse por `storage_provider_id`.
- Xdebug fue retirado de PHP-FPM (2026-11-18): el costo de serialización ya no
  está amplificado, pero el módulo igual no debe hacer joins contra `files`
  (1,24 M filas) dentro de un request.

## Goals / Non-Goals

**Goals:**

- Espejo completo y barato: 25 MB, sin HTTP en el request, sync incremental por huella.
- Un solo espacio de nombres de usuario: `users.username`, con `user_id` como identidad.
- Reloj de entrega con evidencia auditable (token → `shares` → `files`), no inferencia de texto.
- Superficie única `/soporte` con pestañas admin, más `/admin/soporte` para asignaciones.
- Gating que no repita el bug de `Mis Avisos`: el admin siempre entra.

**Non-Goals:**

- No se escribe nada hacia el microservicio.
- No se toca la UI de `Mis Archivos` para marcar tickets (change posterior).
- No se re-segmenta ni se re-clasifica: el vocabulario se consume, no se produce.
- No se corrige `messages.sender` en el origen: se trabaja con lo que hay.
- No se usa `tickets.first_response_seconds` como métrica propia.

## Decisions

### D1 · Espejo en PostgreSQL con claves naturales, no proxy en vivo

**Decisión**: replicar `clients`, `chats`, `tickets`, `messages`, `ticket_messages`
y `ticket_changes` en tablas `tk_*`, con upsert por clave natural
(`code`, `chat_id`, `id`, `message_id`, `(ticket_id, ordinal)`).

**Por qué**:

| | Proxy en vivo | Espejo |
|---|---|---|
| Join con `shares` en SQL | ✘ (N+1 HTTP) | ✔ |
| `GET /metrics/dashboard` | 3,7 s constantes | no se usa |
| Servicio caído | módulo muerto | datos congelados + aviso |
| Filtros/paginación | delegados o en PHP | SQL nativo |

**Costo real medido** (no estimado): tickets 4 páginas / 1.287 ms · mensajes 29
páginas / 1.284 ms · bitácora 188 ms → **sync completo 2,76 s**. La huella
(`/admin/sync/status`, 20 ms) evita la descarga cuando no hay cambios.

**Alternativa descartada**: vista en PHP sobre la API + caché. Se midió que no
permite cruzar con `shares` sin N+1 de HTTP, que es justamente el reloj principal.

**Alternativa descartada**: iframe del panel remoto. Bloqueado por `X-Frame-Options`,
mismo muro ya documentado en `sites/show.blade.php`.

### D2 · La identidad es `user_id`; el username es la etiqueta de presentación

**Decisión**: `tk_client_user(user_id → users.id, remote_code TEXT, enabled, note)`
con PK/UNIQUE `(user_id, remote_code)`. El nombre visible sale de `users.username`
en cada render. `remote_code` es string y no FK numérica.

**Por qué**: renombrar un username ya rompe `isOwnedBy()` y el nombre del storage
personal; no debe romper además el acceso a tickets. `remote_code` sobrevive a una
reconstrucción del SQLite remoto; un `client_id` numérico no.

**Alternativa descartada**: `tk_client_user.username` como FK lógica. Un rename
silencioso dejaría 525 tickets huérfanos sin error.

**Alternativa descartada**: renombrar `clients.code` en el remoto por SQL. Su API
sólo permite editar `name`/`description`/`color` (`admin.py:93`); tocar SQLite
acopla a su esquema interno.

### D3 · Habilitación = mapeo, en una sola tabla

**Decisión**: no hay columna `soporte_enabled` en `users` ni tabla de flags. La
existencia de fila con `enabled=true` **es** el acceso.

**Por qué**: el proyecto ya tiene tres mecanismos de gating que no coinciden en la
regla del admin (`user_alerts_inteligentes` sin bypass, `media_editor_enabled` con
bypass). Un cuarto mecanismo agrava la inconsistencia. Con una tabla, el panel del
admin es a la vez el interruptor y el mapeo, y no hay dos fuentes que puedan
desincronizarse.

**El admin siempre entra**, con bypass explícito en middleware y controlador. El
caso `santiago` (admin con `user_alerts_inteligentes.enabled=0`, hoy fuera de Mis
Avisos) es el contraejemplo que este change no repite.

### D4 · El reloj de entrega se resuelve por token de share, en dos pasos

**Decisión**: durante el sync se extraen los tokens de enlace de
`mediaserver.com.co/s/{token}` de los textos de los mensajes, se cargan en bloque
contra `shares` y se materializa `tk_ticket_clock(ticket_id, share_id, delivery_at,
actor_user_id, storage_provider_id, confidence)`. El cálculo es
`shares.created_at − tickets.fecha`, sólo si `delivery_at >= tickets.fecha`.

**Evidencia medida sobre datos reales**: 384 tokens extraídos → 145 existen en
`shares` → 98 pares temporalmente coherentes → mediana 0,86 h, p90 24,6 h.

**Por qué no se usa `messages.direction`**: 439 de 1.854 "outbound" son eco del
inbound (mismo texto, mismo minuto); 423 de los 444 enlaces del operador están
marcados `inbound`; en prensa los "outbound" de las 03:00 son nombres de PDF
(`Portafolio_20261013.pdf`).

**Por qué no se usa `first_response_seconds`**: 925 tickets lo tienen sin ningún
mensaje saliente; 231 de 504 difieren en más de una hora del primer saliente real.

**Alternativa descartada**: marcado explícito del ticket al crear el share. Es más
fiel pero exige tocar `Mis Archivos`; queda como change posterior. Los dos caminos
son compatibles: el explícito llenaría la misma tabla con `confidence='verified'`.

### D5 · El filtro de canal es una lente, nunca un muro

**Decisión**: dos niveles ortogonales. Nivel 1 (muro): `user_id → remote_code →
chats → tickets`. Nivel 2 (lente, opcional): `medios → storage_providers →
user_storages`. Un canal sin vínculo declarado **sigue visible**.

**Por qué**: sólo 23 de 59 medios de los tickets matchean un storage por nombre. Si
la lente fuera el muro, 36 medios esconderían tickets legítimos del cliente. La
tabla `tk_medium_storage` es declarada (como `backup_folder_name`), no deducida.

### D6 · Índice único `LOWER(username)` en `users`

**Decisión**: agregar `CREATE UNIQUE INDEX users_username_lower_unique ON users (LOWER(username)) WHERE username IS NOT NULL`.

**Por qué**: verificado que hoy el índice case-sensitive permite insertar `'punto'`
con `'Punto'` existente, y `AuthController:43` busca con `LOWER(username) = ?` sin
`ORDER BY` → selección no determinista. Si el username pasa a ser la etiqueta
canónica del cliente, la unicidad case-insensitive es un contrato, no una casualidad.

Los 12 usernames actuales son únicos también en minúsculas, así que la migración
no requiere backfill. El `down()` simplemente dropea el índice.

### D7 · Una sola superficie `/soporte`, con pestañas admin

**Decisión**: `/soporte` (cliente) y `/admin/soporte` (asignaciones + sync). Las
pestañas de **control por cliente** y **estado de sincronización** viven dentro de
`/soporte` y se renderizan con `@if(session('user_role') === 'admin')`, replicando
`solicitud-puntual/index.blade.php:46`. `/admin/soporte` es sólo la pantalla de
mapeo, alcanzable desde el sidebar de Administración.

**Por qué**: `Solicitud Puntual` ya resolvió este patrón (tab `control`, guard en
`SolicitudPuntualController::control:369`). Duplicar el tablero en dos rutas crea
dos vistas que divergen. El sidebar de Administración apunta a `/admin/soporte`
porque es donde el operador espera encontrar la administración, y el módulo de
cliente no aparece en el menú de administración.

**Rutas**:

```
GET    /soporte                                  SoporteController::index            auth + soporte
GET    /soporte/tablero                          SoporteController::dashboard        auth + soporte
GET    /soporte/tickets                          SoporteController::tickets          auth + soporte
GET    /soporte/tickets/{id}                     SoporteController::ticket           auth + soporte
GET    /soporte/filtros                          SoporteController::filters          auth + soporte
GET    /soporte/control                          SoporteController::control          auth + admin
GET    /soporte/control/exportar                 SoporteController::export           auth + admin
GET    /soporte/sync-status                      SoporteController::syncStatus       auth + admin
GET    /admin/soporte                            Admin\SoporteAdminController::index  auth + admin
GET    /admin/soporte/data                       Admin\SoporteAdminController::data   auth + admin
POST   /admin/soporte/asignaciones               Admin\SoporteAdminController::store  auth + admin
PATCH  /admin/soporte/asignaciones/{id}          Admin\SoporteAdminController::update auth + admin
DELETE /admin/soporte/asignaciones/{id}          Admin\SoporteAdminController::destroy auth + admin
POST   /admin/soporte/sincronizar                Admin\SoporteAdminController::sync   auth + admin
GET    /admin/soporte/sugerencias                Admin\SoporteAdminController::suggestions auth + admin
```

Todas bajo `throttle`.

### D8 · El espejo no escribe `files` ni `shares`

**Decisión**: el sync lee `shares`/`files` sólo para resolver tokens a evidencia.
La escritura de `tk_ticket_clock` es del módulo; `shares` y `files` se leen.

**Por qué**: respeta la frontera ya documentada (AGENTS.md, "Frontera Mis Archivos
↔ API Transcriptor"): hay un solo escritor por tabla. `tk_*` es del módulo de
soporte; `files` es de Mis Archivos; `shares` de Compartidos.

### D9 · El vocabulario se consume de `/catalog`, no se duplica

**Decisión**: estados, tipos, naturalezas y buckets de SLA se leen del endpoint
`/catalog` del origen durante el sync y se guardan en `tk_vocabulary(kind, value,
label, color, meta)`. La UI renderiza desde esa tabla.

**Por qué**: el origen ya expone `/catalog` con `estados` (8, con
`label_gerencial`), `estados_revision` (4), `tipos_requerimiento` (12, con color) y
`sla.buckets`. Duplicar ese vocabulario en PHP crearía una segunda verdad que se
desactualiza cuando el origen cambie una etiqueta.

### D10 · La frescura es dato de primera clase

**Decisión**: `tk_sync_state(id, fingerprint, last_run_at, last_ok_at, last_status,
last_error, last_duration_ms, skipped_runs)` en fila única. La UI lo lee en todas
las pantallas y avisa cuando `now() − last_ok_at` supera `config('soporte.stale_after_minutes')`.

**Por qué**: el módulo puede funcionar con el origen caído (es la ventaja del
espejo), pero no puede mentir sobre la antigüedad de los números. Un tablero de
tiempos con datos de hace tres días sin aviso es peor que un error.

## Risks / Trade-offs

| Riesgo | Mitigación |
|---|---|
| **El espejo envejece sin que nadie lo note** | Aviso de frescura en todas las pantallas + `tk_sync_state.last_ok_at` visible para admin. El comando corre cada 15 min y la huella cuesta 20 ms. |
| **Los ids del SQLite remoto cambian al reconstruirlo** | Claves naturales (`code`, `chat_id`, `message_id`). Ningún id autoincremental del origen es clave de negocio. |
| **El reloj de entrega sólo cubre 145 de 384 tokens (38%)** | Se declara la cobertura junto a cada cifra (spec `response-clocks`). La cobertura sube cuando se instrumente el marcado explícito en `Mis Archivos`. |
| **El vínculo de 36 de 59 medios no existe** | El filtro de canal es una lente (D5): un medio sin vínculo sigue visible. La tabla `tk_medium_storage` se puebla por declaración en `/admin/soporte`. |
| **`users.username` se puede renombrar y romper la etiqueta** | `user_id` es la identidad (D2). El rename cambia sólo el texto mostrado. Ya rompe otras dos cosas preexistentes (`isOwnedBy`, nombre del personal storage) — no se agrava. |
| **Crear cuentas para el equipo de soporte** | El módulo mide por cliente (eje resuelto). El eje operador depende de que quien crea el share sea un usuario de Tcloud; hoy los 145 matches son de `jsuarez`. No se resuelve aquí. |
| **Los 127 tickets semilla (mar–ago) no tienen dueño** | `chat_id IS NULL` → sólo admin. Se declara en `tenant-scope`. |
| **`Archivos Tcloud` e `Infomedios` con 0 mensajes** | El panel muestra la fila con estado "sin datos" y el motivo (`last_sync_status='truncado'`), no la oculta. |
| **Dependencia de un servicio que no está en git** | El espejo hace el módulo independiente en lectura. El contrato con el origen se documenta en `config/soporte.php` y en el harness; el microservicio no se modifica. |
| **`GET /metrics/dashboard` tarda 3,7 s** | No se usa. El tablero se compone de tablas locales y, si se necesita un dato del origen, se pide a `/executive` (120 ms). |
| **Índice `LOWER(username)` puede fallar si apareciera un duplicado case-insensitive** | Verificado: los 12 usernames actuales son únicos en minúsculas. La migración valida antes de crear el índice y falla con un mensaje claro si encontrara colisión, en vez de crear un índice parcial silencioso. |

## Migration Plan

1. **Migraciones** (aditivas, todas reversibles):
   - `create_tk_clients`, `create_tk_chats`, `create_tk_tickets`, `create_tk_messages`,
     `create_tk_ticket_messages`, `create_tk_changes`, `create_tk_vocabulary`
   - `create_tk_client_user` (pivote declarada)
   - `create_tk_medium_storage` (vínculo declarado)
   - `create_tk_ticket_clock` (derivada del sync)
   - `create_tk_sync_state` (fila única)
   - `add_lower_username_unique_index_to_users`
   - Cada `down()` dropea sólo lo que creó. Ninguna toca tablas existentes salvo el índice.
2. **API key**: crear una `mct_...` dedicada en el microservicio
   (`POST /api/v1/admin/api-keys`, nombre `tcloud-v2-produccion`) y guardarla en
   `.env` como `SOPORTE_API_KEY`. Hay 17 claves y 15 son residuo de verificaciones;
   la limpieza es opcional y se hace desde su panel.
3. **Sync inicial**: `php artisan soporte:sync --full` (2,76 s medidos). Verificar
   conteos: 1.685 / 14.235 / 12.900 / 4.699 / 8 / 8.
4. **Declarar mapeos** en `/admin/soporte` para los 6 usuarios que ya coinciden
   por nombre. Los dos restantes (`siglo-data` → `sigloprensa`) se declaran con
   `note` explicando que el vínculo es por contenido, no por nombre.
5. **Scheduler**: `Schedule::command('soporte:sync')->everyFifteenMinutes()->withoutOverlapping(14)`.
6. **Sidebar**: entrada condicional en `layouts/app.blade.php` (flag del view
   composer) + entrada "Soporte" en el bloque Administración.

**Rollback**:

```bash
git revert <commit>
cd app && php artisan migrate:rollback --step=11
systemctl reload php84-php-fpm     # liberar opcode cache del middleware nuevo
```

Sin estado persistente fuera de las tablas `tk_*` (todas del módulo). Las claves
`mct_` del origen se pueden revocar desde su panel sin afectar a Tcloud. El índice
`LOWER(username)` se dropea en el `down()` de su migración.

## Open Questions

- **Instrumentación del marcado explícito de ticket al crear un share**: cambia la
  cobertura de entrega de 38% a ~100%, pero toca `Mis Archivos`. No cambia las
  specs ni el esquema (`tk_ticket_clock.confidence` ya contempla `verified`). Se
  decide después de ver el módulo en uso.
- **Cuentas de Tcloud para el equipo de soporte**: sin ellas, el eje operador sigue
  midiendo sólo a quien genera enlaces. Afecta la atribución por persona, no la
  medición por cliente. Decisión de negocio, no de diseño.
- **Volumen futuro**: si el origen superara ~100 k mensajes, el sync completo dejaría
  de caber en una corrida corta y haría falta paginación por rango de fechas. Hoy
  son 14.235 mensajes y 2,76 s; el umbral está lejos.
