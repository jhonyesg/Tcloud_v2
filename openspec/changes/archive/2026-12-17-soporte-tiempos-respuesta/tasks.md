## 1. Preparación del origen y configuración

- [x] 1.1 Crear la API key dedicada `tcloud-v2-produccion` en el microservicio (`POST /api/v1/admin/api-keys`) y guardar el valor en `.env` como `SOPORTE_API_KEY`. Verificar con `GET /api/v1/admin/sync/status` (esperado 20 ms).
- [x] 1.2 Crear `app/config/soporte.php` con: `base_url` (`SOPORTE_BASE_URL`, default `http://192.168.0.118:8080`), `api_key`, `sync_interval_minutes` (15), `stale_after_minutes` (90), `http_timeout_seconds` (60), `page_size` (500), `coverage_min_pct` (60), `share_token_regex`, `exclude_press_from_times` (true), `medium_link_cache_ttl` (300).
- [x] 1.3 Agregar las variables a `.env.example` y correr `php artisan config:cache`.
- [x] 1.4 Crear `App\Services\Soporte\TicketsApiClient` con métodos `syncStatus()`, `clients()`, `chats()`, `tickets(array $filters)`, `messages(array $filters)`, `audit(int $offset)`, `catalog()`. Timeout configurado, `X-API-Key` en header, y excepción propia `SoporteApiException` con el status y el mensaje. Sin dependencias nuevas (usar el cliente HTTP de Laravel).

## 2. Migraciones (base de datos)

- [x] 2.1 `create_tk_clients_table`: `id`, `remote_id` (bigint nullable), `code` (string 80, UNIQUE), `name`, `description`, `color`, `active`, timestamps. Índice en `code`.
- [x] 2.2 `create_tk_chats_table`: `id`, `remote_id` (nullable), `chat_id` (string 128, UNIQUE), `name`, `description`, `client_code` (string 80, nullable, indexado), `press_dominant` (bool), `message_count` (int), `last_sync_status`, `last_message_at`, `include_in_dashboard`, timestamps. Sin FK a `tk_clients` (el origen permite nulos y el sync puede llegar desordenado).
- [x] 2.3 `create_tk_tickets_table`: `id` (PK = id remoto), `code` (UNIQUE), `chat_id` (string 128, indexado), `client_code` (string 80, nullable, indexado), `fecha` (timestamp nullable, indexado), `requester_name`, `requester_phone`, `entity`, `medium`, `medium_norm` (string, indexado), `channel`, `time_slot`, `requirement` (text), `response_time_text`, `first_response_seconds` (int nullable), `resolution_seconds` (int nullable), `state` (indexado), `state_detail`, `status` (indexado), `source`, `ai_backend`, `ai_confidence`, `flags` (jsonb), `validated_by`, `validated_at`, `requirement_type` (indexado), `is_press_notice` (bool, indexado), `reviewed` (bool), `ticket_kind`, `closed_at`, `created_at`, `updated_at`. Índice compuesto `(client_code, fecha DESC)`.
- [x] 2.4 `create_tk_messages_table`: `id` (bigint PK propio), `chat_id` (string 128, indexado), `message_id` (string 64), `direction`, `datetime` (timestamp nullable, indexado), `text` (text), `caption` (text), `type`, `attachment` (jsonb), `sender` (string 200 nullable), `raw` (jsonb). UNIQUE `(chat_id, message_id)`. Índice `(chat_id, datetime DESC)`.
- [x] 2.5 `create_tk_ticket_messages_table`: `ticket_id` (bigint, indexado), `message_id` (string 64), `role`, `ordinal` (int). PK `(ticket_id, message_id)`. Índice `(ticket_id, ordinal)`. Sin FK a `tk_messages` (el orden del sync no lo garantiza).
- [x] 2.6 `create_tk_changes_table`: `id` (PK = id remoto), `ticket_id` (bigint, indexado), `field`, `old_value` (text), `new_value` (text), `actor` (string 120), `note` (text), `created_at` (timestamp, indexado). Índice `(ticket_id, created_at)`.
- [x] 2.7 `create_tk_vocabulary_table`: `kind` (string 32: `state`, `review_state`, `requirement_type`, `source`, `sla_bucket`), `value` (string 64), `label`, `label_management`, `color`, `meta` (jsonb), `sort_order` (int). PK `(kind, value)`.
- [x] 2.8 `create_tk_client_user_table`: `id`, `user_id` (FK `users.id` ON DELETE CASCADE), `remote_code` (string 80), `enabled` (bool, default true), `note` (string 255 nullable), `created_by` (FK `users.id` nullable ON DELETE SET NULL), timestamps. UNIQUE `(user_id, remote_code)`. Índice `(remote_code)`.
- [x] 2.9 `create_tk_medium_storage_table`: `id`, `medium_norm` (string 200, UNIQUE), `storage_provider_id` (FK `storage_providers.id` ON DELETE CASCADE), `note`, timestamps.
- [x] 2.10 `create_tk_ticket_clock_table`: `ticket_id` (PK, FK `tk_tickets.id` ON DELETE CASCADE), `ack_at` (nullable), `ack_confidence` (string 16), `ack_source` (string 32), `delivery_at` (nullable, indexado), `delivery_share_id` (FK `shares.id` ON DELETE SET NULL), `delivery_file_id` (FK `files.id` ON DELETE SET NULL), `delivery_storage_id` (FK `storage_providers.id` ON DELETE SET NULL), `delivery_actor_user_id` (FK `users.id` ON DELETE SET NULL), `delivery_confidence` (string 16), `closed_at` (nullable), `closed_source` (string 32), `closed_is_batch` (bool), `computed_at`. Índices en `delivery_at` y `closed_at`.
- [x] 2.11 `create_tk_sync_state_table`: fila única (`id=1`), `fingerprint` (string 64), `last_run_at`, `last_ok_at`, `last_status` (`ok`/`unchanged`/`failed`/`skipped`), `last_error` (text), `last_duration_ms` (int), `skipped_runs` (int), `totals` (jsonb: tickets, messages, changes, chats, clients).
- [x] 2.12 `create_tk_share_token_scan_table`: `id`, `chat_id`, `message_id`, `token` (string 64, indexado), `found_at`. Sirve para no re-escanear textos ya procesados en cada corrida. UNIQUE `(chat_id, message_id, token)`.
- [x] 2.13 `add_lower_username_unique_index_to_users`: validar primero que no haya duplicados `LOWER(username)` (si los hay, abortar con mensaje explícito listando los conflictos); luego `CREATE UNIQUE INDEX users_username_lower_unique ON users (LOWER(username)) WHERE username IS NOT NULL`. `down()` dropea el índice.
- [x] 2.14 Correr `php artisan migrate` y verificar `\d tk_tickets`, `\d tk_client_user`, `\d users` (índice nuevo presente).

## 3. Servicio de espejo y sincronización (backend)

- [x] 3.1 `App\Services\Soporte\MirrorSyncService::fingerprint()`: llama `syncStatus()`, arma una huella `sha256` con `cobertura.mensajes + cobertura.tickets + cobertura.hasta + por chat (message_count, tickets, last_sync_status)`. Devuelve la huella y el payload crudo.
- [x] 3.2 `MirrorSyncService::syncClients()` y `syncChats()`: upsert por `code` / `chat_id`, mapeando `client_id` remoto → `client_code` resolviendo contra el mapa de clientes ya sincronizados (segunda pasada para chats, porque el orden de llegada no está garantizado).
- [x] 3.3 `MirrorSyncService::syncTickets()`: paginación de 500 con `page`, upsert por `id`. Materializa `client_code` desde `tk_chats` (nunca desde el `client_id` del ticket, que viene nulo) y `medium_norm` con el normalizador compartido.
- [x] 3.4 `MirrorSyncService::syncMessages()`: paginación de 500, upsert por `(chat_id, message_id)`. Reporta el total descargado y lo compara con `cobertura.mensajes`; si difieren en más de un 1%, lo registra como advertencia en el log (no aborta).
- [x] 3.5 `MirrorSyncService::syncTicketMessages()`: reconstruye los vínculos desde `tickets.source_message_ids` (JSON) ya descargado, sin endpoint adicional. Borra e inserta por ticket dentro de una transacción.
- [x] 3.6 `MirrorSyncService::syncChanges()`: paginación de 1000 con `offset` hasta `total_changes`, upsert por `id`.
- [x] 3.7 `MirrorSyncService::syncVocabulary()`: lee `/catalog` y hace upsert en `tk_vocabulary` de `estados`, `estados_revision`, `tipos_requerimiento`, `fuentes` y `sla.buckets`.
- [x] 3.8 `MirrorSyncService::run(bool $full, bool $dryRun)`: orquesta huella → corta si es igual y `!$full` → sync de catálogos → entidades → vocabulario → relojes → actualiza `tk_sync_state`. Todo en transacción por entidad, no una transacción gigante. Devuelve un informe `{status, fingerprint_changed, counts, duration_ms, warnings[]}`.
- [x] 3.9 `App\Console\Commands\SoporteSyncCommand` (`soporte:sync`): flags `--full`, `--dry-run`, `--only=tickets,messages,...`. Log a `storage/logs/soporte-sync.log`. Exit 0 en ok/unchanged, 1 en failed.
- [x] 3.10 Registrar en `routes/console.php`: `Schedule::command('soporte:sync')->everyFifteenMinutes()->withoutOverlapping(14)`.
- [x] 3.11 `App\Services\Soporte\MediumLinkService::normalize(string $name): string` — normalizador único (minúsculas, sin tildes, sin prefijo numérico, sin sufijo `_bk`, colapsa espacios). Usado por el sync y por el panel admin. Test unitario con los 59 medios reales y los casos `Bésame/Besame`, `La FM/La Fm`, `09 Redmas/05_Redmas`.
- [x] 3.12 `MediumLinkService::resolveStorageId(string $mediumNorm): ?int` con cache de 300 s, leyendo `tk_medium_storage`. **Nunca** deduce por nombre: sólo devuelve lo declarado.
- [x] 3.13 `MediumLinkService::suggestions()`: propone vínculos por coincidencia exacta normalizada contra `storage_providers.name` y `medios.name`, devolviendo `{medium_norm, tickets, candidate_storage_id, candidate_name, reason}`. Sólo lectura, no escribe.

## 4. Relojes de tiempo (backend)

- [x] 4.1 `App\Services\Soporte\ShareTokenScanner::scanTicket(int $ticketId): array`: extrae tokens de `mediaserver.com.co/s/{token}` de los mensajes del ticket, registra en `tk_share_token_scan` los nuevos y devuelve los tokens únicos.
- [x] 4.2 `ShareTokenScanner::bulkScan(?int $chatId)`: recorre los mensajes pendientes de escanear (los que no tienen fila en `tk_share_token_scan`) en lotes de 500. Idempotente.
- [x] 4.3 `App\Services\Soporte\ResponseClockService::computeDelivery()`: con los tokens escaneados, carga `shares` + `files` + `storage_providers` en un solo `whereIn` (nunca N+1, nunca join contra `files` completo), y hace upsert en `tk_ticket_clock` con `delivery_at = shares.created_at` sólo si `>= tk_tickets.fecha` y dentro de una ventana máxima de 30 días. `confidence='verified'`.
- [x] 4.4 `ResponseClockService::computeAck()`: primer mensaje del hilo posterior al primero del ticket, excluyendo chats `press_dominant=true`. Marca `confidence='low'` y `ack_source='chat_inference'`. Si no hay candidato, deja `ack_at` nulo (no inventa).
- [x] 4.5 `ResponseClockService::computeClose()`: primer `tk_changes` con `field='state'` y `new_value` terminal (desde `tk_vocabulary`). Si el mismo segundo tiene ≥ 10 cierres en el sistema, marca `closed_is_batch=true`.
- [x] 4.6 `ResponseClockService::recompute(?string $clientCode, ?string $from, ?string $to)`: orquesta los tres y actualiza `computed_at`. Llamado al final del sync y disponible como `soporte:recompute-clocks`.
- [x] 4.7 `App\Console\Commands\SoporteRecomputeClocksCommand` (`soporte:recompute-clocks`): flags `--client=`, `--from=`, `--to=`, `--dry-run`. Útil cuando se declara un mapeo de medios nuevo (no cambia relojes) o se corrige un token.

## 5. Alcance de tenant y gating (backend)

- [x] 5.1 `App\Services\Soporte\TenantScopeService::codesFor(User $user): array` — `[]` si no hay filas; `['*']` si admin; si no, la lista de `remote_code` con `enabled=true`.
- [x] 5.2 `TenantScopeService::apply(Builder $q, User $user, string $column = 'client_code')`: si es admin no toca la query; si es cliente aplica `whereIn`. Si la lista está vacía, lanza `SoporteForbiddenException`.
- [x] 5.3 `TenantScopeService::assertTicketAccess(int $ticketId, User $user)`: resuelve el ticket, aplica el scope, y lanza `SoporteForbiddenException` si no pertenece. Los tickets con `client_code IS NULL` sólo pasan para admin.
- [x] 5.4 `App\Http\Middleware\EnsureSoporteEnabled`: alias `soporte` en `bootstrap/app.php`. Sin fila habilitada y sin rol admin → `403` JSON si `expectsJson()`, `abort(403)` si no. **Bypass explícito de admin documentado en el docblock** (contraste deliberado con `EnsureMisAvisosEnabled`).
- [x] 5.5 `App\Services\Soporte\ChannelLensService::storagesFor(User $user): array` — ids de storage con permiso de lectura, más los medios sin vínculo marcados como `unlinked`. Documentar que es lente opcional (design D5).
- [x] 5.6 Handler de `SoporteForbiddenException` en `bootstrap/app.php` → `403` con `{error: 'Forbidden'}`.

## 6. API del módulo de cliente (backend)

- [x] 6.1 `App\Http\Controllers\SoporteController::index` → `view('soporte.index')` con el flag `data-admin` y el `sync_state` inyectado.
- [x] 6.2 `SoporteController::dashboard`: período por defecto (últimos 30 días, declarado en la respuesta), mediana/p90/cobertura del reloj de entrega global y por `client_code` y por `medium_norm`, volumen por `state`, y `generated_at` + `last_ok_at`. Sin joins a `files`.
- [x] 6.3 `SoporteController::tickets`: filtros `state`, `requirement_type`, `kind`, `medium`, `chat_id`, `from`, `to`, `q`, `page`, `size`. **Valida el vocabulario** contra `tk_vocabulary` y devuelve `422` ante un valor fuera de rango (no lo ignora). Aplica `TenantScopeService::apply`.
- [x] 6.4 `SoporteController::ticket(int $id)`: detalle con hilo (`tk_ticket_messages` + `tk_messages` ordenado por `ordinal`), relojes, `tk_changes` y evidencia de entrega (share, archivo, storage, actor). Aplica `assertTicketAccess`.
- [x] 6.5 `SoporteController::filters`: devuelve el vocabulario desde `tk_vocabulary` + los canales del alcance del usuario (con `linked: true/false`) + los chats de sus clientes.
- [x] 6.6 `SoporteController::control` y `export`: sólo admin, con la guarda repetida dentro del método además del middleware (patrón `SolicitudPuntualController::control`). Exporta texto plano con el mismo formato que `/admin/backups/control/exportar`.
- [x] 6.7 `SoporteController::syncStatus`: sólo admin, devuelve `tk_sync_state` + conteos por tabla + la huella actual del origen. Es el **único** endpoint de cliente que llama al servicio remoto, y sólo cuando el admin lo pide.
- [x] 6.8 Registrar todas las rutas de `/soporte` en `routes/web.php` bajo `['auth', 'soporte', 'throttle:...']`, y las de control bajo `['auth','admin']`.

## 7. Administración de asignaciones (backend)

- [x] 7.1 `App\Http\Controllers\Admin\SoporteAdminController::index` → `view('admin.soporte')`.
- [x] 7.2 `SoporteAdminController::data`: lista todos los usuarios `role='user'` + admins marcados, con su fila de `tk_client_user` si existe, el conteo de tickets alcanzables (`COUNT` sobre `tk_tickets` por `client_code`), el estado del chat (`last_sync_status`, `message_count`) y los clientes remotos disponibles con su conteo.
- [x] 7.3 `SoporteAdminController::suggestions`: usa `MediumLinkService` y un comparador de nombres (exacto normalizado, prefijo, plural) para proponer `user_id ↔ remote_code`. Devuelve `reason` explicando cada sugerencia. **No escribe**.
- [x] 7.4 `SoporteAdminController::store/update/destroy`: CRUD de `tk_client_user` con validación (`user_id` existe y es `role='user'` o admin, `remote_code` existe en `tk_clients`), `note` obligatoria al crear (mín. 5 caracteres) y registro en el log de auditoría `soporte.mapping.changed`.
- [x] 7.5 `SoporteAdminController::sync`: dispara `soporte:sync` en background usando el trait `RunsBackgroundCommands` ya existente; responde `202` con `runId`.
- [x] 7.6 Advertir en `data` cuando dos usuarios mapeados comparten el mismo `storage_provider_id` de lectura (el caso `StakeholdersPrensa`/`sigloprensa` sobre el árbol `Prensa`): campo `overlap_warning` por fila, informativo.

## 8. Interfaz de cliente (frontend)

- [x] 8.1 `resources/views/soporte/index.blade.php`: estructura de pestañas (Tablero / Tickets / Tiempos / Control si admin / Sincronización si admin) siguiendo `solicitud-puntual/index.blade.php`. `x-data="soporteManager()"` con `data-admin` y `data-stale-after`.
- [x] 8.2 Componente Alpine `soporteManager()`: estado `tab`, `loading`, `dashboard`, `tickets`, `filters`, `syncState`, `toast`; métodos `loadDashboard()`, `loadTickets()`, `openTicket()`, `loadControl()`, `loadSyncStatus()`, `fmtDuration()`, `coverageLabel()`. Usar `apiFetch` (ya existe el wrapper con CSRF) y `session('user_role')` para las pestañas admin.
- [x] 8.3 Tablero: tarjetas de mediana/p90/cobertura del reloj de entrega con la cobertura **junto a la cifra** (no en el pie), barras por cliente y por canal, y el aviso de frescura. Los canales sin evidencia se listan con "sin evidencia", nunca con `0`.
- [x] 8.4 Bandeja: tabla paginada con filtros, columna "Entrega" que muestra el reloj verificado o "sin evidencia", y badge de estado con el color del vocabulario. Ordenamiento determinista.
- [x] 8.5 Detalle (modal o panel lateral): hilo de mensajes, relojes con su rótulo de confianza (`verificado` vs `estimado`), lista de enlaces con actor y archivo, y bitácora. El valor `first_response_seconds` del origen se muestra separado y rotulado "sistema de origen".
- [x] 8.6 Pestaña "Control por cliente" (sólo admin): tabla por cliente con volumen, estados, relojes y cobertura, más la demanda por canal, con botón de exportación.
- [x] 8.7 Pestaña "Sincronización" (sólo admin): huella actual, última corrida, duración, resultado, motivo del fallo, botón "Sincronizar ahora" con polling del runId, y conteos por tabla.
- [x] 8.8 Estado vacío honesto: cuando el usuario tiene mapeo pero sus chats están en cero, mostrar "tu consulta está configurada pero no tiene mensajes sincronizados (último estado: truncado)" en lugar de un tablero en ceros.
- [x] 8.9 Aviso de datos desactualizados: banner cuando `now() - last_ok_at > stale_after_minutes`, con el instante de la última corrida buena. Sin bloquear el uso.

## 9. Administración de asignaciones (frontend)

- [x] 9.1 `resources/views/admin/soporte.blade.php`: tabla de usuarios con columnas `Usuario` (username), `Soporte` (toggle), `Cliente remoto` (select), `Tickets` (conteo), `Estado del chat`, `Nota`, acciones. Ordenar: mapeados primero, luego sin datos, luego sin módulo (patrón `asignaciones_listado_asignados_primero`).
- [x] 9.2 Modal de asignación con select de cliente remoto, campo `note` obligatorio y ayuda contextual (incluye la nota de que `siglo-data` corresponde a `sigloprensa` por contenido).
- [x] 9.3 Sección de vínculos de medios (`tk_medium_storage`): lista de los 59 medios con sus tickets, el storage declarado (si existe) y el botón de sugerencia. Marcar visualmente los 36 sin vínculo.
- [x] 9.4 Toasts para éxito/error (patrón `partials/flash-toast.blade.php` y el feedback inline de `admin/media-editor.blade.php`). Sin `alert()`.
- [x] 9.5 Tour interactivo con anclas `data-soporte-tour`, siguiendo el contrato de `public/js/interactive-tour.js` (selector válido, pasos condicionales con `.filter(Boolean)`).

## 10. Navegación y gating de UI

- [x] 10.1 En `app/Providers/AppServiceProvider.php`, dentro del view composer de `layouts.app`, calcular `$soporteEnabled` (admin → true; si no, `exists()` sobre `tk_client_user` con `enabled=true`) y pasarlo a la vista. Cuidado con el costo: una consulta indexada, no un `count`.
- [x] 10.2 En `resources/views/layouts/app.blade.php`, agregar la entrada "Soporte" en el bloque de cliente gateada por `@if($soporteEnabled)`, y la entrada "Soporte" en el bloque Administración apuntando a `/admin/soporte` (sólo admin).
- [x] 10.3 Verificar que el admin vea ambas entradas y que un usuario sin fila no vea ninguna, con `jsuarez` y `ACR` respectivamente.
- [x] 10.4 Correr `npm run build` y `php tests/tailwind_coverage_check.php` (obligatorio: clases nuevas en el CSS compilado).

## 11. Verificación

- [x] 11.1 `app/tests/harness_soporte_mirror_sync.php`: fixtures con tag único, valida upsert por clave natural (correr el sync dos veces no duplica), corte por huella (`unchanged` sin descargas), fallo del origen no borra filas, y `tk_sync_state` refleja el resultado. Limpieza en `finally`.
- [x] 11.2 `app/tests/harness_soporte_tenant_scope.php`: admin ve todo incluidos los `client_code IS NULL`; cliente ve sólo lo suyo; `?client_id=` ajeno → 403; ticket ajeno por id → 403 sin atributos; usuario sin fila → 403 en `/soporte` y en `/soporte/tickets`; fila `enabled=false` → 403.
- [x] 11.3 `app/tests/harness_soporte_response_clocks.php`: entrega calculada con `share` real; enlace anterior al ticket no cuenta; ticket sin enlace → `delivery_at` nulo (no cero); acuse excluido en chat `press_dominant`; cierre en lote marca `closed_is_batch`; cobertura reportada correctamente.
- [x] 11.4 `app/tests/harness_soporte_medium_link.php`: `normalize()` con los casos reales; `resolveStorageId()` sólo devuelve lo declarado (no deduce); un medio sin vínculo no desaparece de los filtros.
- [x] 11.5 `app/tests/harness_soporte_admin_mapping.php`: CRUD de `tk_client_user` con sesión de admin real (fila en `user_sessions` + payload en Redis, patrón `harness_backup_mapping.php`); borrar un usuario elimina su fila (CASCADE); `note` obligatoria; sugerencias no escriben.
- [x] 11.6 `php tests/harness_route_contract.php` (ninguna ruta huérfana con las 15 nuevas).
- [x] 11.7 `php tests/harness_dashboard_partials.php` y `php tests/harness_route_contract.php` sin regresión.
- [x] 11.8 Verificación E2E manual: sync real → declarar los 6 mapeos por nombre + `siglo-data`→`sigloprensa` con nota → abrir `/soporte` con `Punto`, `sigloprensa`, `ACR` (sin módulo) y `santiago` (admin) → confirmar que el reloj de entrega coincide con `shares.created_at` de un ticket conocido (TKT-0224: +9 min, `televid_23072026_103802.mp4`).
- [x] 11.9 Documentar en `AGENTS.md` una sección "Módulo de Soporte y Tiempos de Respuesta": el contrato del espejo, la regla habilitación=mapeo, el bypass de admin deliberado, por qué el reloj de entrega es el principal, y los comandos (`soporte:sync`, `soporte:recompute-clocks`).

## 12. Despliegue

- [x] 12.1 `php artisan migrate` en producción (11 migraciones, todas aditivas + 1 índice).
- [x] 12.2 `php artisan soporte:sync --full` y verificar conteos: 1.685 / 14.235 / 12.900 / 4.699 / 8 / 8.
- [x] 12.3 `php artisan soporte:recompute-clocks` y verificar que la mediana de entrega cae en el rango medido (~0,86 h) con cobertura declarada.
- [x] 12.4 Declarar los mapeos en `/admin/soporte`, con nota en los dos casos que no coinciden por nombre.
- [x] 12.5 `php artisan config:cache && php artisan route:cache` (si el proyecto usa route cache) y `systemctl reload php84-php-fpm`.
- [x] 12.6 Confirmar en el log `soporte-sync.log` que la primera corrida programada reporta `unchanged` (la huella funciona).

## 13. Gráficos y reportes (agregado 2026-11-26)

- [x] 13.1 `SvgCharts`: generador SVG en el servidor (combo mensual con barras apiladas + línea de efectividad, tendencia de tiempos, barras de estado, barras de mezcla). Sin librería JS: se verificó que el proyecto no tiene una y el origen también genera SVG en servidor.
- [x] 13.2 `SoporteReportService`: series mensuales, tendencia de los relojes del módulo, mezcla por requerimiento/estado, medios con más tickets, y margen de pérdida de grabación.
- [x] 13.3 `GET /soporte/reportes` con el muro de tenant aplicado y `403` ante un cliente ajeno. Cache de 5 min con clave por `last_ok_at` del espejo.
- [x] 13.4 Pestaña "Reportes" en la vista de cliente con KPIs, los cuatro gráficos y la tabla de medios.
- [x] 13.5 CSS de los gráficos en `resources/css/app.css` (selectores propios del SVG, no utilidades) y `npm run build`.
- [x] 13.6 Harness: 13 aserciones nuevas (escapado XSS, barras = segmentos, mes sin medición ≠ cero, efectividad en [0,1], margen declara cota inferior, HTTP del endpoint).
- [x] 13.7 Corregido: la etiqueta del total usaba `total` (con avisos de prensa) mientras la barra apilaba `base` (sin ellos). En 2026-11 decía 228 y la barra sumaba 185.
- [x] 13.8 Declarados los tickets sin fecha (7) en `series_notes.undated`: no entran en una serie mensual y se dice, en vez de desaparecerlos.

## 14. Cortes de período y testigo de cobertura (agregado 2026-11-26)

- [x] 14.1 `config/soporte.php`: cinco presets (1m, 3m, 6m, 12m, all) como MESES CALENDARIO, no días móviles. Default configurable por env.
- [x] 14.2 `resolvePeriod()` acepta `preset` además de `from`/`to`, con prioridad fechas > preset > default. Ajusta el rango al primer registro real del alcance.
- [x] 14.3 `coverageFor()`: cobertura real del alcance (primer/último ticket, días, tickets, meses distintos, desglose por cliente). Es el "testigo".
- [x] 14.4 El tablero y el control devuelven `period.preset`, `period.label`, `period.kind`, `period.clamped` y `period.coverage`.
- [x] 14.5 Reportes usa la misma regla de presets: las dos pestañas hablan del mismo corte.
- [x] 14.6 Interfaz: botones de corte con el activo resaltado, rango manual que gana sobre el preset, y línea de testigo ("Registro disponible: 26/06/2026 → 26/11/2026 · 6 meses de registro · Mostrando: Últimos 3 meses").
- [x] 14.7 Los presets que piden más historia de la que existe se marcan con un punto y, al hacer clic, el servidor devuelve el rango ajustado con el aviso "se ajustó al inicio del registro". No se deshabilitan: informar es mejor que bloquear.
- [x] 14.8 Harness: 11 aserciones nuevas (los cinco presets, mes calendario, fechas manuales ganan, preset inválido cae al default, clamped cuando no hay historia, rango ajustado = primer registro, reportes usa el mismo rango).

## 15. Segmentación por cliente y renombre de pestaña (agregado 2026-11-26)

- [x] 15.1 El admin puede segmentar el TABLERO por cliente: `?client=` acota `by_client`/`by_channel`/totales a ese cliente. Un cliente común recibe 403 si pide otro.
- [x] 15.2 Los REPORTES aceptan `?client=`: serie mensual, tendencia, mezcla, medios y margen de pérdida se acotan al cliente. `period.client` declara el segmento activo.
- [x] 15.3 La BANDEJA acepta `preset` y `client`: comparte el mismo corte que tablero y reportes. Sin parámetros conserva su contrato previo (todo el alcance, `meta.period = null`).
- [x] 15.4 Selector de cliente visible sólo para admin en las tres pestañas. `onClientChange()` alinea las tres al cambiar el segmento una sola vez.
- [x] 15.5 Testigo de cobertura: muestra el segmento activo con un badge y el "Registro disponible" se recalcula para el cliente elegido.
- [x] 15.6 Pestaña "Bandeja" renombrada a "Tickets".
- [x] 15.7 Throttle de `/soporte/reportes` y `/soporte/filtros` subido de 60 a 120 req/min (endpoints de lectura, cacheados).
- [x] 15.8 Harness: 18 aserciones nuevas (segmentación del tablero y reportes, muro de tenant en el segmento, gating de UI por rol, bandeja con los cinco cortes). IP única por corrida para no agotar el throttle entre ejecuciones.

## 16. Orden de los encabezados del listado de tickets (agregado 2026-11-26)

- [x] 16.1 Orden en el SERVIDOR, no en el navegador: la lista está paginada, así que ordenar sólo la página visible repetiría y omitiría filas al cambiar de página.
- [x] 16.2 Lista blanca de claves (`code`, `fecha`, `medium`, `client`, `state`, `delivery`) validada con `in:`. Un `sort` inventado devuelve 422, nunca se interpola el nombre de columna del cliente.
- [x] 16.3 Desempate obligatorio por `t.id` para que dos filas con la misma clave no se intercambien entre páginas.
- [x] 16.4 `NULLS LAST` en todos los campos ordenables: sin eso, ordenar por fecha descendente ponía los 7 tickets sin fecha ARRIBA (PostgreSQL pone NULL primero en DESC).
- [x] 16.5 Encabezados clicables con icono que refleja la clave y la dirección; cambiar de campo reinicia a ascendente (salvo fecha, que va descendente por utilidad).
- [x] 16.6 Al reordenar se vuelve a la página 1: la fila que estabas viendo ya no está en el mismo lugar.
- [x] 16.7 Corregido el cleanup del harness: usaba `TKT-<tag>` y no cubría el ticket de corrección `TKT-CORR-<tag>`, dejando fixtures huérfanos entre corridas.
- [x] 16.8 Verificado con 1.686 tickets: ascendente y descendente cubren el mismo conjunto, sin duplicados, 6 claves × 2 direcciones.

## 17. «Entrega» ordena por duración, no por instante (agregado 2026-11-26)

- [x] 17.1 Bug: la columna «Entrega» MUESTRA una duración (`delivery_at - fecha`) pero ORDENABA por `c.delivery_at` (fecha absoluta del enlace). Consecuencia: descendente ponía arriba los enlaces más recientes (todos de hoy, ~2 h) y dejaba abajo los más LENTOS (140 h de un enlace creado hace un mes). El operador no podía encontrar los casos a corregir.
- [x] 17.2 Orden por `EXTRACT(EPOCH FROM (delivery_at - fecha))`: ASC = más rápidos primero; DESC = más demorados primero.
- [x] 17.3 `CASE WHEN delivery_at >= fecha`: un acuse con fecha anterior al ticket no es una duración negativa, es un dato inválido; no debe colarse arriba en ascendente.
- [x] 17.4 Verificado con los 99 tickets con evidencia: ambas direcciones quedan correctamente ordenadas por duración, y el máximo (140,9 h) aparece primero en descendente.
- [x] 17.5 Harness: 4 aserciones nuevas (descendente = más demorado, ascendente = más rápido, el máximo supera 1 h, hay evidencia para comparar).
