# AGENTS.md

Convenciones operativas y de código para agentes (Kilo u otros) que trabajen en TCloud.

## Regla crítica: sesiones en Redis

Toda consulta o eliminación de claves de sesión DEBE pasar por:
- `SessionService::sessionExistsInRedis($sid)`
- `SessionService::sessionRedisKey($sid)` (privado, pero las pruebas deben
  validar la lógica vía el método público)
- `SessionService::killSession($record)`

**Nunca** usar `Redis::connection('cache')` ni `Redis::connection('default')`
directamente para sesiones. Las sesiones reales viven en `Redis::connection('session')`
(DB lógica configurable vía `REDIS_SESSION_DB`, default `2`) bajo la clave
`{database.redis.options.prefix}{cache.prefix}{session_id}` (ej.
`tcloud_tcloud_cache_abc123`).

**Cuidado con `config/session.php`**: `session.store` (que apunta a un
`Cache::store()` registrado en `config/cache.php::stores`) y `session.connection`
(que se pasa a `Redis::setConnection()` internamente) son cosas DISTINTAS.
Solo se modifica `session.connection` para apuntar a la nueva conexión
`session`. `session.store` se deja en null (default = `redis`). Setear
`session.store = 'session'` rompe la app con HTTP 500 porque no existe un
cache store con ese nombre (verificado en deploy 2026-09-05).

Razón histórica: el bug original (2026-09-05) hacía que `cleanOrphans()`
borrara el 100% de las filas de `user_sessions` cada 30 minutos, causando
logout silencioso a todos los usuarios — incluyendo admins con
`session_lifetime_minutes=0` (nunca expira). El bug estaba en
`sessionExistsInRedis()` y `killSession()` apuntando a la conexión `cache`
(DB 1) cuando las sesiones viven en DB 0 (vía override de
`SessionManager::createRedisDriver()`).

## Helpers disponibles

| Helper | Uso |
|--------|-----|
| `SessionService::sessionExistsInRedis($sid): bool` | ¿La sesión existe en Redis? |
| `SessionService::killSession(UserSession $s): void` | Borrar sesión (DB + Redis) |
| `SessionService::killAllUserSessions(User $u, ?string $exceptSid = null): int` | Borrar todas las sesiones de un usuario |
| `SessionService::cleanOrphans(bool $dryRun = false): int` | Borrar user_sessions huérfanas (con guardarraíl de ratio) |
| `SessionService::cleanExpired(): int` | Borrar user_sessions expiradas |
| `SessionService::getEffectiveLifetimeMinutes(User $u): int` | Lifetime efectivo (per-user override o global) |
| `SessionService::getEffectiveMaxSessions(User $u): int` | Max sesiones simultáneas |

## Monitoreo operativo

Detectar anomalías en la limpieza de sesiones:

```bash
# ¿Cuántas sesiones se escanearon vs cuántas se borraron en las últimas 24h?
grep "sessions.cleanup" /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2/app/storage/logs/laravel.log | tail -50

# ¿Hubo abortes por purga masiva?
grep "sessions.cleanup.aborted_mass_delete" /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2/app/storage/logs/laravel.log

# ¿Cuántas sesiones activas tenemos ahora mismo?
PGPASSWORD=cloud123 psql -h 127.0.0.1 -U cloud -d tcloudstorage \
  -c "SELECT COUNT(*) FROM user_sessions WHERE expires_at IS NULL OR expires_at > now();"

# ¿Cuántas sesiones hay realmente en Redis (DB de sesiones)?
redis-cli -a 'Clouding2026!Redis' -n 2 KEYS 'tcloud_tcloud_cache_*' | wc -l
```

Síntomas de problemas:
- `sessions.cleanup.aborted_mass_delete` con ratio alto: cleanOrphans detectó
  que estaba a punto de borrar casi todas las sesiones. Investigar antes de
  aprobar un nuevo deploy.
- `user_sessions` cayendo a 0 cíclicamente: el bug original — significa que
  `sessionExistsInRedis` apunta a la conexión incorrecta de nuevo. NO
  desplegar más cambios hasta arreglar.
- `intervals_too_aggressive` repetido: alguien bajó el intervalo de
  `sessions_cleanup_interval_minutes` por debajo de 5 min.

## Operaciones Redis

### Migración de la DB de sesiones (DB 0 → DB 2)

Si necesitas migrar sesiones legacy desde DB 0 (donde vivían antes del fix)
hacia DB 2 (la nueva conexión dedicada):

```bash
# 1. Verificar cuántas claves hay en DB 0 (sessions antiguas)
redis-cli -a 'Clouding2026!Redis' -n 0 --scan --pattern 'tcloud_tcloud_cache_*' | wc -l

# 2. Copiar una a una (RENAME preserva el TTL)
redis-cli -a 'Clouding2026!Redis' -n 0 --scan --pattern 'tcloud_tcloud_cache_*' \
  | xargs -I{} redis-cli -a 'Clouding2026!Redis' -n 2 RENAME "{}" "{}"

# 3. Validar que ahora DB 2 tiene las sesiones
redis-cli -a 'Clouding2026!Redis' -n 2 KEYS 'tcloud_tcloud_cache_*' | wc -l

# 4. Esperar 24h para confirmar estabilidad, luego purgar DB 0
redis-cli -a 'Clouding2026!Redis' -n 0 --scan --pattern 'tcloud_tcloud_cache_*' \
  | xargs -r redis-cli -a 'Clouding2026!Redis' -n 0 DEL
```

⚠️ **Crítico**: NO borrar las claves de DB 0 antes del paso 2, o todos los
usuarios quedan deslogueados.

### Rollback (si el deploy tumba sesiones)

```bash
# 1. Revertir el merge en git
git revert <commit-hash>

# 2. Mover sesiones de vuelta a DB 0
redis-cli -a 'Clouding2026!Redis' -n 2 --scan --pattern 'tcloud_tcloud_cache_*' \
  | xargs -I{} redis-cli -a 'Clouding2026!Redis' -n 0 RENAME "{}" "{}"
```

## Convenciones de código

- **PHP**: ver `phpcs.xml` / `pint.json` (si existen). PSR-12 por defecto.
- **Tests**: ver `phpunit.xml`. Tests de integración usan el harness
  `tests/harness_*.php` que ejecuta contra PostgreSQL y Redis reales.

## Schema clarity policy

Dos tablas distintas usando el mismo nombre de columna para conceptos
diferentes es **clarity debt**. Se resuelve vía rename, no vía documentación.

Contrato formal: ver `openspec/specs/schema-clarity-rename-policy/spec.md`.

**Reglas operativas** (resumen):

- **Mismo nombre en tablas distintas SOLO permitido cuando el concepto es el
  mismo** (`id`, `created_at`, `updated_at`, `name`, `path`). Si dos tablas
  tienen FKs distintas con el mismo nombre de columna, renombrar.
- **Audit-log `action` values son inmunes al rename**: `link_mirror`,
  `unlink_mirror`, `repoint_share`, etc. describen la operación conceptual,
  no la columna. No se renombran aunque cambie el nombre de la columna.
- **Deprecated helpers conservan nombre viejo por 1 ciclo de release**:
  aplica solo a helpers que SIGUEN existiendo. La familia mirror/canónico de
  `files` fue RETIRADA por el restore de agosto 2026
  (`2026_09_20_120000_drop_mirror_columns_and_restore_baseline`): **NO**
  existen `files.canonical_folder_id`, `files.merged_into_id`,
  `files.merged_at`, `files.merged_reason`, `files.base_path_snapshot`, ni las
  tablas `file_mirror_audit_log`, `files_owner_canonical_audit` y
  `files_prune_batches`. **NO** existen `File::isMirror()`,
  `File::canonical()`, `File::isFolderMirror()` ni `File::canonicalFolder()`.
  El modelo vigente de identidad física es
  `storage_providers.parent_storage_id` (DERIVADA por
  `StorageHierarchyService::recomputeParent()`, no mass-assignable) más la
  equivalencia por ruta normalizada
  (`storage_providers.physical_path_normalized`). Sobrevive
  `storage_providers.duplicate_of_storage_id` con su FK e índice.
  Guardarraíl: `tests/harness_merged_into_rename_compat.php` verifica que la
  familia retirada NO reaparezca en el código de aplicación.
- **Cualquier propuesta de columna nueva debe incluir grep de blast radius**
  (archivos, migrations, harnesses) en el `proposal.md`. Sin audit previo
  no se aprueba el PR.
- **Cada rename entrega**: una migration reversible atómica (BEGIN/COMMIT,
  renombra columna + FK constraint + índice), `down()` que restaura los
  nombres viejos, y todos los call sites actualizados en el mismo commit.
  No hay ventana de convivencia de nombres.

**Reglas operativas para columnas ambiguas**: `storage_providers.type` (legacy)
se conserva deprecado mientras exista `kind` (canónico) — la eliminación total
queda en un PR posterior una vez confirmado que `type='s3' | kind='local'` (1 fila
divergente) se resuelve manualmente. Migración no-breaking.

## Invariante de `files.owner_id` (change `files-canonical-owner-by-storage`, 2026-09-18)

**Contrato**: cada `(storage_provider_id, path)` tiene UN `owner_id` canónico,
resuelto por `StorageProvider::canonicalOwnerId($storageId)`. **NUNCA** usar
`$storage->userStorages()->first()?->user_id ?? 1` sin `orderBy` en código
nuevo (es no-determinístico en PostgreSQL).

**Resolución del canónico**:
1. Si `is_personal = true`: extraer `username` del último segmento de `base_path`
   (formato `/home/www/Usuarios_tcloud/{username}/`). Si el user existe, ese es
   el canónico. Esto previene que admin global robe ownership de storages
   personales ajenos donde incidentalmente tiene `full`.
2. Sino, `user_id` con `permissions='full'` y **menor `user_storages.id`**
   (insertion order) sobre el storage.
3. Si no hay `full` propio, subir por `parent_storage_id` aplicando la misma
   regla 2.
4. Si la cadena completa no tiene `full`, retornar `NULL`. Las vías de creación
   de archivos DEBEN lanzar excepción en ese caso.

**Visibilidad per-user NO depende de `files.owner_id`**. Se deriva de
`user_storages.permissions` para el `storage_provider_id` del file. El check
canónico es `FileController::checkFilePermission()` o `User::hasStoragePermission()`.
Cualquier callsite que autorice contra `owner_id` per-fila reintroduce el bug
original y debe refactorizarse a `storage_provider_id + user_storages`.

**Papelera cambió de UX**: post-fix, cada usuario ve la papelera de los storages
donde tiene acceso (`whereIn('storage_provider_id', $user->userStorages)`), no
"papelera de lo que es mío". Admin sigue viendo TODO. La invalidación del cache
del sidebar se hace por actor (quien operó), no por `owner_id`.

## Harnesses de regresión (`tests/harness_*.php`)

Suite de scripts PHP ejecutables directamente contra PostgreSQL/Redis
reales. Cada uno valida un contrato operacional o una regresión específica
sin levantar el stack completo. Patrón común:

- Tag único por corrida (ej. `hmv_<8-hex>`, `harness_<8-hex>`, `hmcl_<8-hex>`)
  para que todo INSERT/UPDATE sea trazable y limpiable.
- Helpers `h_ok` / `h_fail` / `h_section` / `h_check(cond, ok, fail?)` con
  contador global `$failures`; exit code `0` (todos OK) o `1` (algún fail).
- Bloque `try { ... } finally { cleanup por tag }` que borra en orden
  inverso. Cleanup defensivo al inicio elimina residuos de corridas
  previas con `LIKE 'hmcl_%'` (mismo prefijo) para no acumular basura.

### Inventario de harnesses actuales

| Harness | Change | Contrato verificado |
|---|---|---|
| `harness_mis_avisos_viewer.php` | `2026-09-05-mis-avisos-mentions-viewer` | Visor: `visibleTranscription`, `pageVisibleSegments`, `todayHits`, capabilities por fila; `MediaClipController::canAccessFile`. |
| `harness_storage_sync_is_file_linked.php` | `fix-storage-sync-missing-db-facade-import` | Regresión: facade `DB` resuelve a `Illuminate\Support\Facades\DB` (no `App\Services\DB`); `syncFolderWithReport()` end-to-end sin 500. |
| `harness_mis_avisos_clip_limit.php` | `verify-mis-avisos-clip-counts-toward-editor-limit` | **Cupo mensual del editor de medios**: clips desde Mis Avisos cuentan en `mediaEditorClipsThisMonth()`; al alcanzar `media_editor_clip_limit` el endpoint responde **HTTP 403** ("Límite mensual alcanzado..."). Previews, jobs `status='failed'`, admin y `limit=0` NO cuentan. |
| `harness_canales_cupo.php` | `medios-puntuales-cupos-y-adopcion-remota` | **Cupo de canales por par (grabador × usuario)**: límite leído de `grabador_usuario` (no del modelo `Grabador`), `uso >= limite` bloquea, límite subido se aplica, pivote inexistente y `limite=0` deniegan explícitamente (no "ilimitado"), admin bypassa, bajar el límite **no** borra canales. |
| `harness_canales_adopcion.php` | `medios-puntuales-cupos-y-adopcion-remota` | **Adopción de canales remotos huérfanos**: detección por `api_canal_id`/`slot_nombre` normalizado, clasificación `adoptable` (hijo directo del `ruta_base` + familia compartida) vs `sugerido` vs `fuera_de_alcance`, adopción = INSERT espejo sin escrituras al grabador, idempotencia (`ya_ok`), `formato_salida` nulo resuelto por `grabadores.tipo`, y adopción no bloqueada por cupo. |
| `harness_dashboard_partials.php` | `dashboard-modular-partials` | **Contrato de partials auto-gated del dashboard**: 22 aserciones sobre gating (no renderiza cuando flag=false), shape por contexto (admin/client), privacidad (cliente NO incluye `hits_`/`audit_`/`drift_*`), separación de contexto (`bg-jobs-active` solo admin), y presencia de selectores `data-dashboard-partial="..."` para tours. |
| `harness_merged_into_rename_compat.php` | `schema-clarity-rename-merged-into` / `fix-shares-module-regression` | **Guardarraíl de la retirada mirror**: verifica que `files.canonical_folder_id`/`merged_into_id`/`merged_at`/`merged_reason`/`base_path_snapshot` y las tablas `file_mirror_audit_log`/`files_owner_canonical_audit`/`files_prune_batches` NO existen, que `storage_providers.duplicate_of_storage_id` sí existe con su FK e índice, y que **ningún archivo de aplicación** consulta la familia retirada (una query contra una columna inexistente es un 500 en producción). |
| `harness_merged_into_create_edit_delete.php` | `schema-clarity-rename-merged-into` / `fix-shares-module-regression` | **E2E del modelo vigente de storages**: creación (`kind` canónico + `type` legacy + `physical_path_normalized` derivado), jerarquía `parent_storage_id` como campo DERIVADO y no mass-assignable (`StorageHierarchyService::recomputeParent()`), detección de duplicados por ruta normalizada (`findByNormalizedPath`/`canonicalFor`), merge/un-merge por `duplicate_of_storage_id`, y el guardarraíl de retirada mirror. |
| `harness_route_contract.php` | `fix-shares-module-regression` | **Contrato de rutas**: toda ruta registrada debe resolver a un método de controller existente. Es el guardarraíl que faltaba: el 2026-09-21 dos commits eliminaron métodos sin retirar rutas ni UI, y el síntoma fue HTTP 500 en producción sin que ningún harness lo detectara. Incluye una lista de **deuda conocida** (rutas ya huérfanas de módulos modalizados, fuera de alcance) que NO debe crecer: cualquier ruta huérfana nueva falla el harness. |
| `harness_shares_module.php` | `fix-shares-module-regression` | **Contrato del módulo de compartidos** (60 aserciones): la navegación de navegador devuelve la VISTA y la API devuelve JSON, previsualización que no muta, depuración bulk que respeta el alcance del usuario y reporta omitidos/fallidos, verificación por cursor que cubre cada enlace exactamente una vez, filtros de estado que particionan el conjunto, orden por NIVEL de permiso y por GRUPO de estado, `422` en sort/filtro inválido, autorización por propietario en el detalle, `password_hash` ausente de toda respuesta, y la depuración que nunca borra filas de `files`. |
| `harness_modules_rename_audit.php` | `schema-clarity-rename-merged-into` | **Auditoría módulo-por-módulo** (10 módulos, 36 aserciones): Mis Archivos, Shares, Admin Storages, Mis Avisos, API Transcriptor, Media Editor, Dashboard, Papelera, Canal/Grabador, Cross-Module (observers + casts). Cada módulo valida su operación crítica con los nombres nuevos y reporta PASS/FAIL por sección. |

### Runbook: `harness_mis_avisos_clip_limit.php`

```bash
# Desde la raíz del repo
cd app && php tests/harness_mis_avisos_clip_limit.php
# exit 0 = OK, exit 1 = alguna aserción falló
```

**Cuándo correrlo:**
- Tras cualquier cambio en `MediaClipController.php` (lógica de `clip()`,
  `processLegacySegments`, guard de la línea 126).
- Tras cualquier cambio en `User::hasReachedClipLimit()` /
  `User::mediaEditorClipsThisMonth()` / `User::canUseMediaEditor()`.
- Tras cualquier cambio que toque la capability `can_clip` en
  `MentionsSearchService` o el deep-link Mis Avisos → editor.
- Tras migraciones que agreguen/modifiquen columnas en `media_edit_jobs`
  (`status`, `user_id`, `created_at`).

**Qué verifica (8 aserciones):**
1. **(a)** 1 clip confirmado → `MediaEditJob` con `status='done'` → `count=1`,
   `hasReachedClipLimit()=false`.
2. **(b)** `preview=true` con `count=limit` → response `!= 403` (guard NO
   dispara; resto puede fallar 5xx en fixture fake — eso prueba el bypass).
3. **(c)** 2 clips → `count=2=limit`, `hasReachedClipLimit()=true`.
4. **(d)** 3er intento sin preview → **HTTP 403** con body conteniendo
   "Límite" (o su forma unicode-escaped `\u00ed`).
5. **Admin**: 3 jobs done con `limit=1` → `hasReachedClipLimit()=false`
   (admin bypass en `User.php:126`).
6. **Failed**: `status='failed'` no incrementa el conteo.
7. **`limit=0`**: ilimitado (`hasReachedClipLimit()=false` aunque `count=5`).
8. **Sin editor**: `media_editor_enabled=false` → **HTTP 403** con body
   "Editor de medios no habilitado" (guard previo al del cupo).

**Caveats documentados:**
- La aserción (b) NO verifica que la pipeline ffmpeg/ffprobe del preview
  funcione — solo verifica que el guard del 403 NO dispara. Esto es
  intencional (decisión de diseño 4: "sin ejecutar ffmpeg en el harness").
- El fixture mp4 (`/tmp/hmcl_<tag>/emision.mp4`) contiene bytes random;
  suficiente para pasar el check `file_exists()` pero no para que ffmpeg
  produzca un output válido. Esa parte la cubren los tests de integración
  del transcriptor.
- El harness hace queries ligeras y acotadas a filas con prefijo
  `hmcl_*`; no satura la BD.
- **Migrations**: prefijo de fecha, ej. `2026_05_13_100002_add_session_fields_to_users_table.php`.
- **OpenSpec**: specs en `openspec/specs/`, cambios activos en `openspec/changes/`.
- **Acceso a `$validated`/`$request` para claves opcionales**: SIEMPRE
  extraer a variable local con `?? null` antes de usarla, o usar `data_get(...)`.
  PHP 8.4 lanza `Undefined array key` como `ErrorException` para claves
  faltantes, lo que produce un 500 opaco `{"message":"Server Error"}` para
  el operador. Referencia: regresión del 2026-09-09 documentada en
  `openspec/changes/archive/2026-09-09-fix-avisos-scanlaunch-from-undefined-key/`
  (línea 416 de `AvisosInteligentesController`). Patrón seguro:
  ```php
  $preset = $validated['preset'] ?? null;
  $from   = $validated['from']   ?? null;
  $to     = $validated['to']     ?? null;
  'window_label' => $preset ?: (($from || $to) ? 'custom' : 'global'),
  ```
- **Auth**: SIEMPRE `session('user_id')`, NUNCA `auth()->user()`.
- **Servidor**: NO Vercel ni Supabase. nginx + PHP-FPM sobre cloud.mediaserver.com.co.
- **Facades**: todo facade (`DB`, `Cache`, `Log`, `Storage`, `Mail`, etc.)
  usado dentro de `app/app/Services/*.php` debe tener su
  `use Illuminate\Support\Facades\X;` correspondiente. Sin el import, PHP
  resuelve `X` dentro del namespace actual (`App\Services\X`) y lanza
  `Class "App\Services\X" not found` → HTTP 500. Referencia: regresión del
  2026-09-06 documentada en
  `openspec/changes/fix-storage-sync-missing-db-facade-import/` (caso
  `StorageSyncService::isFileLinked()` con `DB`). Harness de regresión:
  `tests/harness_storage_sync_is_file_linked.php`.
**Watermarks del escaneo de avisos** (change `avisos-keyword-storage-watermark` +
  `avisos-scan-coverage-reconciler-and-partition` +
  `avisos-scan-coverage-observability-and-ux`):
  `(keyword_id, storage_provider_id)` en la tabla `keyword_scan_watermarks`
  con PK compuesta y avance monotónico vía UPSERT `GREATEST`. El cursor global
  `SystemSetting('avisos_scan_cursor')` está RETIRADO.

  Cualquier mutación sobre `keyword_scan_watermarks` DEBE pasar por el servicio
  `App\Services\Ia\WatermarkReconciler` (`ensureForUser`, `ensureForKeyword`,
  `ensureForStorage`, `rewindPair`). NUNCA SQL inline en modelos.

  Toda mutación queda registrada en `watermark_audit_log` (append-only):
  `actor_user_id` (NULL para hooks automáticos), `action` (enum:
  `rewind_pair`, `full_scan`, `hook_auto`, `reconcile`), `keyword_id`,
  `storage_id`, `before_value`, `after_value`, `metadata` (JSONB).

  Endpoints sensibles (`POST /scan/rewind`, `POST /scan/full`) usan el
  middleware `audit.admin.action` para inyectar el actor y registrar la
  traza automáticamente.

  **Cache epoch (invalidación inmediata)**: `system_settings.coverage_cache_epoch`
  se incrementa vía `CacheEpoch::bump()` en cada mutación del Reconciler. La
  cache key de `coveragePaginated` lo incluye, así el rewind se ve en la UI
  sin esperar al TTL.

  **Retención de audit log**: `avisos:archive-audit-log --days=90 --dry-run`
  cuenta; sin `--dry-run` mueve filas de `watermark_audit_log` a
  `watermark_audit_log_archive` en chunks de 1000 (sin pérdida de auditoría).

  **Full scan en background**: `POST /scan/full-bg` retorna runId + 202.
  El worker `avisos:full-scan-run` actualiza la cache key cada iteración.
  La UI hace polling cada 2s al endpoint de status.

  Runbook operativo:
  - `php artisan avisos:reconcile-watermarks [--dry-run] [--user=ID]`:
    detecta drift en cobertura y repara pares faltantes.
  - `php artisan avisos:reset-watermark-counters`: reinicia los contadores.
  - `php artisan avisos:ensure-month-partition --month=YYYY-MM`:
    scaffolding para particionamiento de `segment_keyword_hits` (NO activa
    la partición hoy; ver `Change 'partition-segment-keyword-hits'` cuando
    se supere el trigger de 10M filas).
  - `php artisan avisos:archive-audit-log --days=90`: archiva log viejo.
  - `php artisan avisos:rescan-keyword {keyword|id} [--dry-run] [--user=ID]`:
    re-indexa una keyword con la regla de matching vigente (borra sus hits
    en chunks, rebobina watermarks vía `WatermarkReconciler::rewindPair`
    con auditoría, re-escanea por pares). Usado por el change
    `avisos-keyword-word-boundary-matching` para limpiar los falsos
    positivos de "petro" (petróleo/Petromil/...). Siempre correr `--dry-run`
    primero.

## Regla de matching de menciones: frontera de palabra

El matching de keywords (motor universal `KeywordMatcher`, backfill
`MentionBackfillService`, fallback `LegacyKeywordMatcher` y el resaltado JS
del visor) exige FRONTERA DE PALABRA: una keyword solo matchea cuando el
carácter adyacente a ambos lados del match no es letra ni dígito Unicode.
La verificación es por CARÁCTER UTF-8 completo (no por byte) — mismo enfoque
que `CorrectionService::isWordCharAt`. Helper central:
`App\Services\Ia\KeywordBoundaryMatcher` (`countOccurrences`,
`firstPosition`, `matchesWord`). El `str_contains`/LIKE por subcadena se
conserva SOLO como pre-filtro rápido (es superset de la frontera).
Regresión: `tests/Unit/KeywordBoundaryMatcherTest.php`.

Guardrail anti-abuso en creación de keywords (cliente y admin): la forma
normalizada debe medir >= 3 caracteres (`MisAvisosController::passesMinLength`).
No invalida keywords cortas preexistentes.

  Referencia: `app/app/Services/Ia/WatermarkReconciler.php`,
  `app/app/Services/Ia/AuditLogArchiver.php`,
  `app/app/Services/Ia/CacheEpoch.php`,
  `app/app/Services/Ia/AvisosScanService.php` (métodos `selectCandidates`,
  `bumpWatermarks`, `runFullScan`, `coveragePaginated`).

## Caveats del módulo de cobertura de watermarks

Tres situaciones conocidas con comportamiento aceptable-no-óptimo, documentadas
para futuros mantenedores:

### (a) Mutaciones directas en BD bypassan la cache

Si un admin o script hace `INSERT` / `UPDATE` / `DELETE` directo en `keyword_scan_watermarks`
sin pasar por `WatermarkReconciler`, el contador `CacheEpoch` NO se incrementa y la UI
sigue mostrando el estado cacheado hasta que el TTL de 60s expire o se ejecute
`avisos:reset-cache-coverage`.

**Workaround**: ejecutar `php artisan avisos:reset-cache-coverage` después de mutaciones directas.

### (b) Race condition teórica aceptada entre CacheEpoch y lecturas concurrentes

`CacheEpoch::bump()` ejecuta `UPDATE system_settings SET value = value + 1` que es atómico
en PG, pero DOS mutaciones concurrentes generan DOS bumps distintos. Una lectura
concurrentada puede ver el primer bump sin el segundo, lo que daría un cache miss
"temprano" pero no incorrecto (siempre refleja un epoch ya committed).

**Severidad**: baja. El peor caso es una lectura extra a BD, nunca datos stale.

### (c) `AvisosScanService::coverage()` deprecado pero existente

El método legacy (no paginado) sigue existiendo por compatibilidad. Emite
`E_USER_DEPRECATED` solo en `APP_DEBUG=true`. En producción es silencioso.
Un caller externo que use el método seguirá funcionando idénticamente al
comportamiento pre-deprecation.

**Workaround**: si necesitas paginación, usa `coveragePaginated()` directamente.

## Rollback del change `optimize-transcriptor-dispatch-throughput`

Tres pasos para volver al estado anterior si la feature rompe en producción:

```bash
# 1. Revertir la migración (las cuatro columnas son nullable, drop limpio).
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2/app
php artisan migrate:rollback --step=1

# 2. Revertir el merge (mantiene la migracion revertida en sync con el codigo).
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2
git revert <commit-hash-de-la-feature>

# 3. Reiniciar los workers para que vuelvan a la clase anterior de
#    TranscriptionTickCommand (cachean la definicion en memoria).
systemctl restart 'tcloud-transcription-batch-*'
```

**Freno de emergencia alternativo** (sin deploy): `dispatch_paused=true` en
`system_settings` o `TRANSCRIPTOR_DISPATCH_PAUSED=true` en `.env` deja el
descubrimiento corriendo pero corta el envio. El siguiente tick NO encola,
los endpoints de envio devuelven HTTP 423, y el resto del sistema sigue
funcionando. Es el interruptor de seguridad antes de decidirse por el
rollback completo.

## Freno de emergencia del botón "Ver transcripción" en Mis Archivos

**Change:** `mis-archivos-transcript-viewer` (2026-09-10). El botón nuevo en
la columna Acciones de Mis Archivos puede ocultarse globalmente sin deploy
poniendo `FEATURE_MIS_ARCHIVOS_TRANSCRIPT_VIEWER=false` en `.env` (y luego
`php artisan config:cache`). El visor en sí (Mis Avisos y Mis Archivos)
sigue funcionando: solo se oculta el botón que lo abre desde Mis Archivos.
El visor compartido (`Alpine.store('transcriptViewer')` en
`layouts/app.blade.php`) lee el flag desde `window.tcloudFeatures` en cada
render del botón, así que basta con refrescar la página para que aplique.
Comportamiento equivalente al rollback completo: el cliente ve sus archivos
como antes del change.

Para volver al estado normal: quitar la línea del `.env` y correr

## Reprocesar completados (`--include-done` / checkbox "Incluir completados")

**Change:** `transcriptor-rescan-completed`. El botón "Escanear storages" tiene
un tercer checkbox, "Incluir completados", que reprocesa transcripciones en
`state='done'` (mismo trato que el path de fallidos, distinto `state`).

**Comportamiento:**
- Conserva el archivo en disco y la fila; solo sobreescribe `srt_content` al
  confirmar el nuevo resultado del upstream.
- Bumpea `retries++` (sirve como "veces reprocesado").
- Si el archivo se borró del disco, promueve la fila a `state='dead'` con
  `error_message` mencionando "Archivo no accesible".
- Si el reenvío falla upstream, la fila queda en `state='error'` con el
  `srt_content` viejo intacto como fallback. En el siguiente batch con
  `--include-failed`, la fila es elegible para un nuevo reintento.
- El filtro de fecha es por `finished_at` (no `created_at`): el operador piensa
  en "lo que terminó hoy", no en "lo que se creó hoy".

**Lock `ShouldBeUnique` (R1):** `ConvertAndTranscribeJob` es `ShouldBeUnique`
con `uniqueFor=900s` keyed por `file_id`. Antes del dispatch, `collectDoneCandidates`
libera el lock vía `Cache::lock('laravel_unique_job:' . ConvertAndTranscribeJob::class . ':' . $fileId)->forceRelease()`.
El patrón del cache key viene de `Illuminate\Bus\UniqueLock::getKey()`
(vendor/laravel/framework/src/Illuminate/Bus/UniqueLock.php).

**Verificación operacional:**
- Log por corrida: `grep "rescan-done\|collectDoneCandidates" /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2/app/storage/logs/laravel.log`
- Conteo en estimación previa: campo `done_rescan` en `/ia/api-transcriptor/scan/estimate`.
- Comando CLI directo: `php artisan transcription:scan-and-submit --include-done --days=0 --batch=200 --from=12092026 --to=12092026`

**Rollback (sin deploy de emergencia):** ignorar la flag en cualquiera de los
tres puntos — UI checkbox, controller propaga al comando, comando invoca el
service. Cero migración que revertir. Si se quisiera reversión completa:

```bash
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2
git revert <commit-hash>
systemctl reload php84-php-fpm   # liberar opcode cache
```

No hay workers que reiniciar (cambio NO toca `ConvertAndTranscribeJob` ni
`TranscriptorTickCommand`). El regulador de cola Redis y el cron automático
siguen funcionando idéntico.

`php artisan config:cache`.

## Rollback del change `fix-transcriptor-batch-bg-launcher`

Tres pasos para volver al estado anterior si el botón "Escanear storages"
vuelve a fallar en producción. El cambio es NO disruptivo: solo toca el
trait `RunsBackgroundCommands` y un controller. No hay migración de BD
involucrada y los workers supervisord (`tcloud-transcription-batch-*`)
no necesitan reinicio — el bug original era 100% en el wrapper de
lanzamiento del controller, no en los workers de Redis.

```bash
# 1. Revertir el merge (un solo archivo crítico: el trait).
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2
git revert <commit-hash-de-la-feature>

# 2. Recargar PHP-FPM para que el trait revieja quede en memoria de
#    los workers. Sin esto, PHP-FPM sigue corriendo la versión cacheada
#    en opcode del trait viejo.
#    Ajustar al sistema de gestión de PHP-FPM propio del servidor:
systemctl reload php84-php-fpm    # o el equivalente según el entorno
# (alternativa equivalente): `nginx -s reload` + reload del pool FPM

# 3. Verificación rápida post-rollback (sanity, no obligatoria):
#    Click en "Escanear storages" manualmente en la UI. Si el bug
#    ORIGINAL (modal colgado en "Iniciando proceso en background...")
#    vuelve a aparecer, el rollback no se aplicó completo — revisar
#    que `git revert` haya tocado
#    app/app/Http/Controllers/Concerns/RunsBackgroundCommands.php.
```

**Por qué este rollback es seguro**:
- Los otros dos callers del trait (`CorreccionesController::apply`,
  `AvisosInteligentesController::scan`) ya respetaban el contrato
  antes del cambio (pasaban `$cmd` sin `&` ni redirección). El
  revert NO rompe esas rutas — siguen funcionando porque la firma
  del trait con `?string $logFile = null` y `?string $cacheKey = null`
  es backward-compatible (Laravel/IDE ignoran los args extra en
  callers que no los pasan).
- Si el operador quiere volver a usar "Escanear storages" con el
  revert aplicado, el bug original reaparece (modal colgado). Eso
  ES la señal de que el revert funcionó: significa que el trait
  viejo está activo y el controller viejo (que le pasaba `&` al
  `$cmd`) está corriendo. En ese caso, **no seguir usando el botón
  manual** y aplicar el fix nuevamente cuando se diagnostique la
  regresión.

**Freno de emergencia alternativo** (sin deploy): mientras se
diagnostica, el operador puede ejecutar el escaneo desde CLI
mientras el botón UI está roto:

```bash
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2/app
/usr/bin/php84 artisan transcription:scan-and-submit --days=0 --batch=200
```

El cron `TranscriptionTickCommand` también corre el mismo comando
in-process (no vía `execBackground`), por lo que el escaneo
automático sigue funcionando aunque el botón manual esté roto.

## Cómo agregar un nuevo módulo al dashboard (`dashboard-modular-partials`)

El dashboard (`/dashboard`, `dashboard.admin` + `dashboard.user`) usa el patrón
**partials auto-gated**: cada módulo inteligente expone una tarjeta como partial
Blade independiente en `app/resources/views/dashboard/partials/` que decide
internamente si renderiza según el flag del modelo. El `DashboardController`
siempre hace `@include` sin condicionar, así agregar un módulo nuevo cuesta:

1. Crear `app/resources/views/dashboard/partials/_<modulo>.blade.php` con
   header documentando el shape de `$data` (admin) y/o `$user` (cliente).
   Cada partial declara su flag de gating en el primer `@if`.
2. Agregar el helper correspondiente en `App\Services\Dashboard\DashboardDataProvider`
   (`buildAdminXxxData()` y/o `buildClientXxxData()`) que retorne el slice
   de datos ya calculado (queries acotadas, sin N+1). El provider decide el
   tier de cache (frío/tibio/caliente) de cada bloque.
3. Registrar el bloque en `buildAdmin()` / `buildClient()` y agregar el
   `@include('dashboard.partials._<modulo>', ['context' => 'admin', 'data' => $dashboardData['<modulo>']])`
   (o `'context' => 'client', 'user' => $user`) en `admin.blade.php` /
   `user.blade.php`. El controller desembolsa `['data']` de cada sobre antes
   de pasar a la vista.

Contrato del partial (header del archivo):
```
Recibe $context ('admin' | 'client') + $user? + $data (shape tipado).
Reglas:
  1. Decide solo si renderiza según $context + flag del modelo.
  2. Si no aplica → vacío (nunca rompe el dashboard).
  3. data-dashboard-partial="<id>" en el contenedor para tours estables.
  4. Icono FontAwesome consistente + shell `bg-white rounded-xl shadow-sm
     border border-slate-200 p-5`.
```

**Privacidad**: los partials en contexto cliente NO deben incluir datos
derivados de `watermark_audit_log`, `keyword_matches`, `alert_logs`,
`drift_missing`/`drift_orphan`. Solo estado del módulo (config + cuotas).

**Validación**: cualquier cambio en partials debe pasar
`php tests/harness_dashboard_partials.php` (22 aserciones sobre gating,
shape, privacidad y separación de contexto).

## Cupo de canales por par y adopción remota (`medios-puntuales-cupos-y-adopcion-remota`, 2026-10-22)

**Bug corregido**: `CanalController::store()` leía `$acceso->limite_canales` sobre un
modelo `Grabador` (columna inexistente → `null`), y `usados >= null` evalúa **siempre
true**. Ningún usuario no-admin podía crear canales con cualquier límite; el valor
editado en Grabadores (4→5) se guardaba pero no se aplicaba. El rechazo además era
invisible porque ninguna vista del módulo renderizaba `session('error')`.

### Fuente única del cupo

```php
App\Services\GrabacionesPuntuales\CupoCanalesService
  ->limite($grabadorId, $userId): ?int      // null = sin asignación (NO ilimitado)
  ->uso($grabadorId, $userId): int          // count(canales) del par
  ->resumen($grabadorId, $userId): ?array   // limite, usados, disponibles, ruta_base
  ->resumenBloqueado(...)                   // idem + lockForUpdate (dentro de transacción)
  ->puedeCrear($grabadorId, $userId, $isAdmin): bool
```

Reglas invariantes:
- **NUNCA** leer el límite como atributo del modelo `Grabador`. Vive en
  `grabador_usuario.limite_canales`.
- `limite = 0` se trata como **sin asignación** (null), no como ilimitado.
- Sin pivote → denegar con mensaje explícito, nunca comparar contra `null`.
- El admin bypassa el cupo.
- `store()` evalúa el cupo y hace el INSERT en la misma transacción con
  `lockForUpdate` del pivote (dos POST concurrentes no exceden el límite).

### Bajar el límite NO borra canales

`GrabadorController::actualizarAsignacion` escribe el pivote y, si
`usados > limite`, responde con `warning` + `excedentes[]`. La poda requiere
`prune=true` explícito; si el `DELETE` remoto falla, la transacción aborta
completa y no se borra ninguna fila local.

`GrabadorController::asignarUsuario` persiste el `limite_canales` recibido
(default 10) y provisiona exactamente esa cantidad de slots. Antes hardcodeaba 10.

### Detección y adopción de canales remotos

`App\Services\GrabacionesPuntuales\AdopcionRemotaService` clasifica los canales
del grabador sin fila local:

| Confianza | Regla | Acción |
|---|---|---|
| `adoptable` | hijo **directo** del `ruta_base` del par **y** prefijo compartido con algún slot local | se puede integrar con un clic |
| `sugerido` | vive bajo el `ruta_base` pero sin coincidir familia, o en subdirectorio anidado | solo selección manual explícita |
| `fuera_de_alcance` | no cuelga de ningún `ruta_base` | no se ofrece |

**Adoptar = INSERT local espejo. NUNCA emite POST/PUT/DELETE al grabador.**
Idempotente por `(grabador_id, api_canal_id)` y `(grabador_id, slot_nombre)`.
Re-verifica el `api_canal_id` contra la API antes de insertar. Resuelve
`formato_salida` nulo desde `grabadores.tipo`. **No se bloquea por cupo**: el
canal ya graba; la respuesta reporta `par.excedido` para que el admin suba el
límite.

### Endpoints y comando

- `POST /grabaciones-puntuales/canales/sincronizar` — vinculación + detección
  (devuelve `actualizados`, `ya_ok`, `sin_match`, `remotos_detectados`,
  `adoptables`, `sugeridos`, `fuera_de_alcance`).
- `POST /grabaciones-puntuales/canales/adoptar` — admin only, body
  `{grabador_id, user_id, api_canal_ids[]}`.
- `GET /grabaciones-puntuales/canales/detectar/{grabador}` — solo lectura, para
  el panel de cupos del modal de usuarios en Grabadores.
- `php artisan canales:detectar-remotos [--grabador=] [--user=] [--json] [--adoptar]`
  — dry-run por defecto; `--adoptar` solo integra los `adoptable`.

### Feedback visible

`resources/views/partials/flash-toast.blade.php` renderiza
`session('success'|'warning'|'error')` como toast con auto-dismiss. Está incluido
en `canales/{index,create,edit}` y `grabadores/{index,show}`. Los formularios
preservan `old()`. Sin este partial, cualquier `back()->with('error', ...)` del
módulo era invisible para el usuario.

### Regresión

```bash
cd app
php tests/harness_canales_cupo.php        # cupo: 24 aserciones
php tests/harness_canales_adopcion.php    # adopción: 30 aserciones
php tests/Unit/CupoCanalesServiceTest.php # unitario: 10 tests
```

### Rollback

`git revert` del commit. Sin migración. La adopción solo INSERTa filas con
`api_canal_id`; revertir el código las deja válidas y visibles.

## Cache por tiers del dashboard (`dashboard-tiered-cache`)

El payload de `/dashboard` se cachea por tiers de volatilidad en
`App\Services\Dashboard\DashboardDataProvider`. Cada bloque se expone en un
sobre uniforme `{data, generated_at, stale}`; el controller desembolsa `data`
y la vista muestra `Datos actualizados hace X` a partir de `generated_at`.

| Tier | Bloque | Key | Fresh / Stale | Mecanismo |
|---|---|---|---|---|
| ❄ frío | stats globales (`total_*`, `storage_used`) | `dashboard:cold:stats` | 900 / 1800 s | `Cache::flexible` |
| ❄ frío | agregados admin media editor | `dashboard:cold:media-editor` | 900 / 1800 s | `Cache::flexible` |
| ~ tibio | resumen Mis Avisos (4 KPIs) | `dashboard:warm:mis-avisos:e{epoch}` | 120 / 600 s | `Cache::flexible` |
| ☀ caliente | RAM/SHM, sesiones, bg_jobs | sin cache | — | por request |

- **TTLs configurables por env**: `DASHBOARD_COLD_TTL`,
  `DASHBOARD_COLD_STALE_TOTAL`, `DASHBOARD_WARM_TTL`,
  `DASHBOARD_WARM_STALE_TOTAL` (ver `app/config/dashboard.php`). Subir el TTL
  no requiere deploy de código, solo `php artisan config:cache`.
- **Invalidación del tibio**: la key incluye `CacheEpoch::get()`; un
  rewind/reconcile de watermarks se ve en la siguiente carga sin esperar TTL.
- **El resumen tibio es acotado**: `DashboardService::coverageSummary()` solo
  calcula `pairs_*` + `drift_negative`. NO paga `auditRecent`, `scansRecent`,
  `readiness` ni `driftReport` completo.
- **Cliente sin cache**: los bloques de `buildClient()` son por-usuario y
  baratos; se sirven en vivo para no filtrar datos entre usuarios.

### Invalidación manual

```bash
cd app && php artisan dashboard:clear-cache
```

Olvida `dashboard:cold:*` y `dashboard:warm:mis-avisos:e{epoch-5..epoch+1}`.
NO toca `coverage:dashboard` ni las keys del `WatermarkReconciler` (esas se
invalidan solas con el bump del epoch).

### Verificación

```bash
cd app && php tests/harness_dashboard_tiered_cache.php
```

Mide frío vs caliente (referencia: ~1.5 s → ~9 ms, ratio ~170x), valida el
sobre uniforme, la preservación de shapes, la frescura y la key por epoch.

### Rollback

1. `git revert <commit-hash-de-la-feature>` (el change NO tiene migración).
2. `php artisan config:cache` si se tocó `.env`.
3. No hay estado persistente que limpiar: las claves Redis expiran solas.
   Para forzar limpieza inmediata tras el revert: `redis-cli -a '...' -n 1
   --scan --pattern 'tcloud_cache_dashboard:*' | xargs -r redis-cli ... DEL`
   (usar la DB del cache, no la de sesiones).

**Freno de emergencia sin deploy**: subir `DASHBOARD_COLD_TTL` (y
`..._STALE_TOTAL`) en `.env` + `php artisan config:cache` hace el cache más
conservador; el comportamiento funcional no depende del cache.

## Cómo agregar un nuevo job al indicador global (`bg-job-indicator-widget`)

El widget flotante global (`app/resources/views/components/bg-job-indicator.blade.php`,
incluido desde el layout) muestra cards con los jobs en background activos en
cualquier módulo. Cada módulo expone su job a través de un "scanner".

Para agregar un módulo nuevo:

1. Crear `app/app/Services/BgJobs/XxxJobScanner.php` con un método estático
   `scan(): array` que devuelva `[]` si no hay jobs activos, o un array de
   jobs normalizados al shape:
   ```php
   [
       'kind' => 'kebab-case-id',
       'runId' => '<identificador único de la corrida>',
       'module' => '<nombre legible>',
       'label' => '<etiqueta humana>',
       'startedAt' => '<ISO8601>',
       'progress' => [ ... ],   // campos arbitrarios; el widget los renderiza
       'url' => '/path?focus=bg-{kind}-{runId}',
   ]
   ```
2. Si el job se lanza en background (vía `RunsBackgroundCommands::execBackground`
   o similar), asegurarse de que el módulo registre su runId en una cache key
   que el scanner pueda consultar (ej: `transcription_batch:active_runs` para
   el transcriptor). Al terminar el job, remover el runId de esa lista.
3. Registrar el scanner en `app/app/Services/BgJobRegistry.php`:
   ```php
   private array $scanners = [
       'kebab-case-id' => [App\Services\BgJobs\XxxJobScanner::class, 'scan'],
   ];
   ```
4. Si el módulo tiene una página con modal que se beneficia del deep-link
   `?focus=bg-{kind}-{runId}` desde el widget, leer el parámetro en su `init()`
   de Alpine y abrir el modal manualmente. Sin ese focus, NO auto-abrir nada
   (dejar que el operador decida cuándo).

Convención de deep-link: `?focus=bg-{kind}-{runId}`. El módulo debe
parsearlo y abrir su modal solo si coincide con un runId activo.

## Cambios de UX documentados

- **Módulo de Avisos Inteligentes**: recargar la página con un escaneo activo
  ya NO fuerza el cambio a la pestaña "Escaneo" ni abre el modal de progreso
  automáticamente. El operador ve el widget global en la esquina inferior
  derecha y decide cuándo abrir el detalle haciendo click en "Ver detalles".
  Esto era un bug reportado el 2026-09-09.
- **Módulo del API Transcriptor**: mismo principio. El modal del batch solo
  se abre con click explícito en "Escanear storages" o vía deep-link
  `?focus=bg-transcriptor-batch-{runId}` desde el widget.

## Modo mensual del escaneo de avisos (fix-avisos-scan-by-months-no-saturation)

Cuando el operador elige **"Histórico completo"** + **"Forzar re-escaneo"**
en `/ia/avisos-inteligentes`, el worker itera por meses en vez de hacer un
scan monolítico. La unidad de trabajo acotada evita saturar las conexiones
de PostgreSQL (cada mes es una query barata por índice).

**Reglas operativas:**
- Se activa solo con la combinación `noWindow=true && force=true && !from && !to && !preset`.
- El planning usa `min/max(finished_at) WHERE state='done'` (query barata).
- Cada mes usa rango semi-abierto `[inicio_del_mes, inicio_del_mes_siguiente)`.
- Entre meses el worker hace `DB::disconnect()` + `sleep(1)` para liberar
  conexiones de BD y darle espacio a PHP-FPM.
- El plan persiste en `avisos_scan_bg:{runId}.month_plan` con el mismo
  TTL (2h). Si el worker crashea, retoma desde el último mes `pending`.
- Los `runId` que llegan con `scan_cutoff_at` viejo siguen funcionando
  porque el plan es un snapshot.

**Endpoints:**
- `POST /ia/avisos-inteligentes/scan/run-bg` — devuelve `{runId, mode: 'monthly'|'classic', month_count, first_month, last_month}` cuando es mensual.
- `POST /ia/avisos-inteligentes/scan/run-bg/preview` — solo planning, no muta nada. Usado para mostrar el `# de meses` al operador antes del launch.

**Cache shape (modo mensual):**
```php
'avisos_scan_bg:{runId}' => [
    'mode' => 'monthly',
    'month_plan' => [['2024-03', 'done'], ['2024-04', 'running'], ...],
    'months_total' => 30,
    'months_done' => 1,
    'current_month' => '2024-04',
    'scan_cutoff_at' => '2026-09-09T14:25:42-05:00',
    // ... campos legacy (scanned, hits_new, etc.) se mantienen
]
```

**Migración opcional:**
- `transcriptions_state_finished_at_idx` — `CREATE INDEX CONCURRENTLY`
  sobre `(state, finished_at) WHERE state='done'`. Acelera el query por mes.
  Si no se aplica, el plan mensual sigue acotando el trabajo aunque las
  queries tarden más.

**Deduplicación del bulk INSERT de watermarks (fix-avisos-watermarks-cardinality-violation):**
cuando el scan procesa varias transcripciones del mismo storage que
comparten keywords activas, el bulk INSERT a `keyword_scan_watermarks`
podía disparar `SQLSTATE[21000]: Cardinality violation` (filas
duplicadas dentro del mismo batch). El service expone
`AvisosScanService::dedupeBumpSet()` que consolida por
`(keyword_id, storage_provider_id)` antes del INSERT: MAX de
`scanned_until`, SUM de `candidates_total`, SUM de `hits_total`. Helper
estático testeable en `tests/Unit/AvisosScanServiceBumpDedupeTest.php`.
Se invoca automáticamente al inicio de `bumpWatermarks()`.

Reproducido y resuelto el 2026-09-10: el modo mensual procesó 3/3 meses
con `failed: 0` (150 transcripciones escaneadas, sin el error).

## Cache del scope heredado de `StorageProvider`

**Change:** `2026-09-12-api-transcriptor-index-perf-cache`.

`StorageProvider::resolveInheritedTranscriptionScope(int $rootId)` está cacheado
en Redis con TTL configurable (default **300 s**). La cache del propio TTL
(`transcriptor.scope.ttl`) vive 60 s.

### Contrato de invalidación

**Quién debe invalidar** — toda mutación de `storage_providers.base_path` o
`transcription_enabled` DEBE llamar `StorageProvider::forgetInheritedTranscriptionScope($rootId)`
(o el helper que ya lo hace, ej. `ApiTranscriptorController::toggleStorage`).

Único mutador hoy: `ApiTranscriptorController::toggleStorage` (línea 738+ del
controller). Si se agrega un endpoint UI que edite `base_path`, ese endpoint
debe invalidar también. Mismo criterio para `StorageFunnelService::resolveRootIdFor`
(key `transcriptor.root_id_for.{storageId}`, TTL 600 s).

### Helpers públicos

```php
StorageProvider::resolveInheritedTranscriptionScope(int $rootId): array  // cacheado
StorageProvider::forgetInheritedTranscriptionScope(int $rootId): void     // invalidar
StorageProvider::inheritedTranscriptionScopeInfo(int $rootId): array      // hereda cache
```

### Settings relacionados

| Setting | Default | Efecto |
|---------|---------|--------|
| `SystemSetting('transcriptor_scope_cache_ttl')` | `300` | TTL de la cache del scope. `0` = bypass (freno de emergencia). Rango válido `[0, 3600]`. Cambiar el setting tarda hasta 60 s en aplicarse (la key `transcriptor.scope.ttl` cachea el valor leído). |

### Performance observada

- Cold (compute): 4-24 ms / scope
- Warm (cache hit): 1-2 ms / scope
- Reducción de queries en `indexData()` warm: 544 → 24 (cache de SystemSetting TTL + resolveRootIdFor incluida)
- Latencia warm `indexData()`: ~950 ms → ~470 ms

### Diagnóstico

```bash
# Cuantas keys de scope hay cacheadas:
redis-cli -a 'Clouding2026!Redis' -n 1 --scan --pattern 'tcloud_tcloud_cache_transcriptor.scope.inherited.*' | wc -l

# Forzar bypass:
php -r 'require "vendor/autoload.php"; ... App\Models\SystemSetting::set("transcriptor_scope_cache_ttl","0");'

# Reset completo:
redis-cli -a 'Clouding2026!Redis' -n 1 --scan --pattern 'tcloud_tcloud_cache_transcriptor.scope.*' | xargs -r redis-cli -a 'Clouding2026!Redis' -n 1 DEL
```

### Harness de regresión

`tests/harness_api_transcriptor_index_perf.php` — 22 aserciones sobre el cache,
invalidación, bypass, e índice `storage_providers_base_path_pattern_idx`.

## Cache de `/stats`, `/health` y `/empty-folders` (transcriptor)

**Change:** `2026-09-12-api-transcriptor-pending-perf`.

Tres endpoints AJAX del módulo API Transcriptor disparados durante el Alpine
init tienen caches Redis para evitar HTTP calls al upstream transcriptor y
rescaneos de filesystem.

### Endpoints cacheados

| Endpoint | Cache key | TTL default | Override |
|----------|-----------|-------------|----------|
| `GET /ia/api-transcriptor/stats` | `transcriptor:stats:combined` | **300 s** (5 min) | `SystemSetting('transcriptor_stats_cache_ttl')` |
| `GET /ia/api-transcriptor/health` | `transcriptor:health:combined` | **120 s** (2 min) | `SystemSetting('transcriptor_health_cache_ttl')` |
| `GET /ia/api-transcriptor/empty-folders` | `transcriptor:empty_folders:{storage_id}:max{maxDirs}` | 600 s (10 min) | (hardcoded; revisar si necesita override) |

**Justificación del TTL de `/stats` y `/health`**: el operador recarga `/ia/api-transcriptor` después de navegar 1-3 minutos por otros módulos. Con TTL 60s/30s originales, esos caches expiraban antes de la vuelta y la página se sentía lenta al regresar. Con 300s/120s, el reload tras navegación prolongada encuentra los caches calientes y los AJAX pesan <100 ms en lugar de 200-500 ms. Si el operador necesita tiempo real, `SystemSetting::set('transcriptor_stats_cache_ttl', '0')` (bypass).

Ambos `/stats` y `/health` emiten `Cache-Control: max-age=30, private` para
que el navegador no revalide en cada navegación entre pestañas.

### Contrato de invalidación

**Quién debe invalidar** — `POST /api-transcriptor/storages/{id}/toggle`
(=`ApiTranscriptorController::toggleStorage`) ya invalida las tres caches
relevantes en una sola pasada:

```php
foreach ([200, 300, 400, 500] as $cap) {
    Cache::forget("transcriptor:empty_folders:{$storage->id}:max{$cap}");
}
Cache::forget('transcriptor:stats:combined');
Cache::forget('transcriptor:health:combined');
```

Las mutaciones individuales de `transcriptions` (crear / completar / fallar)
**NO invalidan `/stats`**. El TTL de 60 s es aceptable para contadores
informativos; si el operador necesita tiempo real, esperar 60 s.

### Race-safe scan en `/empty-folders`

El scan inicial de cada storage usa `Cache::lock("transcriptor:empty_folders:lock:{storage_id}", 30)`
para serializar: dos requests concurrentes que llegan en cold path solo
ejecutan UN `scandir()` por storage. El segundo espera el resultado del primero.

Sentinel `__none__`: si un storage no tiene carpetas vacías, se cachea ese
sentinel para no re-escanear en cada hit.

### Performance observada (medición live, 2026-09-12)

| Endpoint | Cold | Warm |
|----------|------|------|
| `/stats` | 288 ms | **1.9 ms** |
| `/health` | 8 ms | **1.3 ms** |
| `/empty-folders` (todos los 70 storages) | 3.6 s | **18 ms** |

Page load warm del módulo API Transcriptor (browser total): **~3.5 s → ~1.5 s**.

### Diagnóstico

```bash
# Cuantas stats cacheadas hay:
redis-cli -a 'Clouding2026!Redis' -n 1 --scan --pattern 'tcloud_tcloud_cache_transcriptor:stats:*'

# Forzar bypass global de stats:
php -r 'require "vendor/autoload.php"; ... App\Models\SystemSetting::set("transcriptor_stats_cache_ttl","0");'

# Reset completo:
redis-cli -a 'Clouding2026!Redis' -n 1 --scan --pattern 'tcloud_tcloud_cache_transcriptor:*' \
  | xargs -r redis-cli -a 'Clouding2026!Redis' -n 1 DEL
```

## Cache de endpoints pesados de Avisos Inteligentes, Correcciones y Admin Storages

**Change:** `2026-09-13-perf-audit-and-improve`.

Audit Playwright (2026-09-13) identificó 4 endpoints con latencias inaceptables (>500 ms warm).
Todos ahora cacheados en Redis con TTL configurable.

### Endpoints cacheados

| Endpoint | Cache key | TTL default | Override |
|----------|-----------|-------------|----------|
| `GET /ia/avisos-inteligentes/scan` | `avisos:scan_status` | 60 s | `SystemSetting('avisos_scan_status_cache_ttl')` |
| `GET /ia/correcciones/mining-status` | `correcciones:mining_status` | 30 s | (hardcoded) |
| `GET /ia/correcciones/ai-suggest-status` | `correcciones:ai_suggest_status` | 30 s | (hardcoded) |
| `GET /ia/correcciones/ai-suggest-settings` | `correcciones:ai_suggest_settings` | 60 s | (hardcoded) |
| `GET /admin/storages` (AJAX) | `admin:storages:index` | 60 s | `SystemSetting('admin_storages_cache_ttl')` |

### Contrato de invalidación

**`avisos:scan_status`** — invalidada en:
- `WatermarkReconciler::ensureForUser/Keyword/Storage/rewindPair` (cualquier `bump`).
- `AvisosInteligentesController::saveScanSettings`.

**`correcciones:mining_status` / `correcciones:ai_suggest_status`** — TTL-only. Cambian solo cuando se crea/resuelve una correccion; 30 s de staleness es aceptable.

**`correcciones:ai_suggest_settings`** — invalidada en:
- `aiSuggestSettingsUpdate` (POST).
- `aiSuggestSettingsReset` (DELETE).
- `aiSuggestSettingsRefreshModels` (POST /refresh-models).
- `aiSuggestSettingsApiKey` (POST /api-key).

**`admin:storages:index`** — invalidada en:
- `StorageProviderController::store/update/destroy`.
- `ApiTranscriptorController::toggleStorage()` (afecta `transcription_enabled`).

### Performance observada (medición live, 2026-09-13)

| Endpoint | Cold | Warm |
|----------|------|------|
| `/ia/avisos-inteligentes/scan` | 4939 ms | **2.6 ms** |
| `/ia/correcciones/mining-status` | 78 ms | **0.6 ms** |
| `/ia/correcciones/ai-suggest-status` | 6 ms | **0.4 ms** |
| `/admin/storages` (AJAX) | 1254 ms | **4.0 ms** |

### Runbook de diagnóstico

```bash
# Ver todas las caches del modulo:
redis-cli -a 'Clouding2026!Redis' -n 1 --scan --pattern 'tcloud_tcloud_cache_avisos:scan_status*'
redis-cli -a 'Clouding2026!Redis' -n 1 --scan --pattern 'tcloud_tcloud_cache_correcciones:*'
redis-cli -a 'Clouding2026!Redis' -n 1 --scan --pattern 'tcloud_tcloud_cache_admin:storages:*'

# Forzar bypass:
php -r 'require "vendor/autoload.php"; ... App\Models\SystemSetting::set("avisos_scan_status_cache_ttl","0");'

# Reset completo de las caches nuevas:
redis-cli -a 'Clouding2026!Redis' -n 1 --scan --pattern 'tcloud_tcloud_cache_avisos:*' \
  | xargs -r redis-cli ... DEL
```

## Procesamiento personalizado / "Procesar históricos" (2026-09-16)

Botón + modal en `/ia/api-transcriptor` (cabecera del módulo y tarjeta "Tarea
programada") para **descubrir y encolar manualmente** trabajo por alcance:

- **Alcance**: Hoy / Rango de fechas / Histórico.
- **Tipo de trabajo**: sin transcripción (`--include-failed` ausente, descubrimiento),
  con error (`--include-failed`), completados (`--include-done`).

### Endpoints

| Endpoint | Rol |
|---|---|
| `POST /ia/api-transcriptor/scan/estimate` | **Solo lectura**: cuenta trabajo disponible (sin fila, error, done). No muta. |
| `POST /ia/api-transcriptor/scan/run` | Lanza `transcription:scan-and-submit` en background; devuelve `run_id` (HTTP 202). |
| `GET /ia/api-transcriptor/scan/status/{runId}` | Polling del progreso (cada 2 s desde la UI). |

### Piezas

- `App\Services\Ia\TranscriptorWorkEstimator` — estimación acotada
  (`COUNT_CAP = 50000`); devuelve `capped: true` cuando un conteo toca el techo.
  Mide latencia: hoy ≈ 0.5 s, histórico ≈ 1.4 s.
- `ApiTranscriptorController::estimateScan/runScan/scanStatus` + helpers
  `resolveScanScope` y `toDmY` (ISO `YYYY-MM-DD` → carpeta `DDMMYYYY`).
- Estado Alpine: `pz*` en `index.blade.php`; markup del modal en
  `_settings-tab.blade.php`.

### Reglas de diseño

- **El modal DESCUBRE y ENCOLA, no salta el regulador.** El envío sigue
  gobernado por el stager, el worker PG y la histéresis de la cola remota.
- **Candado de concurrencia** `transcriptor:scan_run:lock`: un segundo lanzamiento
  simultáneo devuelve HTTP 409. Lo libera el comando `ScanAndSubmitCommand` en un
  `finally`, así no depende de que el navegador siga haciendo polling.
- **Estimación barata**: los conteos de `transcriptions` usan `recorded_at`; el
  "sin fila" se resuelve contra la tabla `files` (no recorre el disco).

### Regla histórica que este botón habilita

El worker PG y el stager filtran `recorded_at >= hoy`, así que las filas de
**fechas pasadas** no las toma el pipeline automático. Para procesar históricos
hay que usar este modal con alcance Rango/Histórico; el descubrimiento las crea
y el `bulkDispatch` las encola explícitamente.

## Filtro de tamaño en el escaneo (`min_file_size_bytes`, 2026-09-16)

Una grabación con el stream caído existe en disco pero pesa **0 bytes**. El
tick la encolaba igual, el stage la rechazaba por `min_file_size_bytes`, la
reencolaba cada 5 min y consumía los reintentos (~40 min) antes de morir: la
fila aparecía como "en cola" esperando algo que nunca podría convertirse, con
CPU de ffprobe pagada en cada intento.

**Ahora el filtro se aplica en el ORIGEN**: `DiskScannerService::scanStorage()`
salta los archivos por debajo de `min_file_size_bytes`, así la fila **ni se
crea**. El filtro se reevalúa en cada escaneo, así que si el grabador estaba
escribiendo y el archivo crece después, el siguiente tick lo levanta normal.

| Setting | Default | Notas |
|---|---|---|
| `min_file_size_bytes` | **512000** (500 KB) | `0` = desactivar. Antes 1024. |

También se aplica en `TranscriptionSubmitService::stage()` (para filas ya
creadas) y en `TranscriptionBackfillLostCommand`.

**Ámbito**: solo el pipeline del transcriptor (`DiskScannerService`). El
explorador de archivos usa `StorageSyncService`, que NO filtra por tamaño: un
archivo pequeño sigue siendo visible y descargable.

**Referencia de tamaño**: un programa de 21 min pesa ~20 MB en MP3 y ~12 MB en
M4A; 500 KB equivale a ~30 s de audio. Los archivos por debajo de ese umbral
medidos en producción tenían `word_count = 0` (grabaciones vacías).

**Reversión**: `SystemSetting::set('transcriptor.min_file_size_bytes', '1024')`
(o el valor que se quiera). No hay migración.

## Incidente 2026-09-16: bucle de stagers por `dispatched_at` no limpiado

**Síntoma**: CPU del host al 70-80% sin conversiones visibles en el panel,
25-30 procesos `transcription:stage` concurrentes, load average 42 en 32 cores.

**Causa raíz (dos bugs propios, corregidos en `TranscriptionStageCommand`):**

1. `candidates()` seleccionaba `pending` + `staged_path IS NULL` pero **no
   filtraba `dispatched_at IS NULL`**, mientras que el claim condicional de
   `TranscriptionSubmitService::stage()` sí lo exige. Una fila `pending` con
   `dispatched_at` seteado era candidata pero el claim la rechazaba: ffmpeg se
   pagaba, devolvía `lost_claim` y **el inventario nunca crecía**, así que el
   loop de lotes elegía las mismas filas para siempre.
2. El resultado `lost_claim` se contaba como `staged`, así que el loop no
   detectaba que no había progreso.

Se sumó el `withoutOverlapping(5)` del scheduler: a los 5 min vencía el lock y
arrancaba **otro** stager en paralelo mientras el primero seguía girando.

**Correcciones aplicadas:**

- `candidates()` ahora exige `whereNull('dispatched_at')` (misma condición que
  el claim).
- `lost_claim` es un bucket propio; se propaga por `absorbParallelPayload` /
  `absorbStageResult` / `mergeBatchOut`.
- **Tope duro `MAX_BATCHES_PER_RUN = 20`** por corrida.
- Si un lote entero pierde el claim sin progreso (`lost_claim > 0` y
  `staged === 0` y `requeued === 0`), la corrida corta con warning.
- Fix de datos: `UPDATE transcriptions SET dispatched_at = NULL WHERE
  state='pending' AND dispatched_at IS NOT NULL` (109 filas el 2026-09-16).

**Regla para cualquier reset manual de filas a `pending`**: limpiar SIEMPRE
`dispatched_at` (y `staged_path` si se quiere reconvertir). El worker PG
selecciona por `dispatched_at IS NULL`, y el stager por la misma condición; una
fila `pending` con el sello puesto es invisible para ambos caminos.

```sql
-- Reset correcto de una fila a pending:
UPDATE transcriptions
SET state='pending', job_id=NULL, dispatched_at=NULL, requeue_after_at=NULL,
    error_message=NULL, staged_path=NULL, staged_bytes=NULL, staged_at=NULL
WHERE id = :id;
```

## El paso 1 del poller competía con los workers por CPU

`transcription:poll-results` tiene dos fases: **(1)** reenviar hasta
`stale_resend_limit` pendientes atascados ejecutando **ffmpeg + POST
síncronos**, y **(2)** sondear resultados.

Cada reenvío medido: **~4 s** (ffmpeg). Con el default de 50, la fase 1 consume
**~3.5 min del ciclo** y la fase 2 no llega a correr: los jobs que ya están
`done` en el nodo remoto **nunca se recogen** y el backlog crece.

Medición 2026-09-16: `sondeadas_10min = 0` con ~1.800 filas en `queued`.

**Fix operativo**: `transcriptor.stale_resend_limit = 0`. El reenvío de
atascados lo hace el worker PG con staging paralelo, que es su diseño correcto;
duplicarlo dentro del poller solo destruye el ciclo de sondeo.

| Métrica | Antes | Después |
|---|---|---|
| `queued` | 1.796 | 9 |
| `done` en 10 min | ~0 | 1.059 |
| Ritmo | estancado | -54 queued / +100 done cada 150 s |

**Regla**: el poller sondea, el worker PG convierte y envía. No mezclar ffmpeg
dentro del ciclo de polling.

## Coherencia IA del transcriptor: manual-only (2026-09-16)

`transcriptor.ai_coherence_enabled` arranca en **`false`** (default en código:
`config/transcriptor.php` y `TranscriptorSettings`). El pase LLM de coherencia
NO se ejecuta solo.

**Por qué**: `TranscriptionCoherencePass::apply()` corre dentro de
`TranscriptionProcessor::processDone()`, o sea en el **poller**, en CADA
transcripción ingestada. Con el toggle encendido se gastan tokens en todo el
volumen y el poller cae a ~9.5 s/job (con el gateway LLM caído el tiempo se
paga igual sin obtener corrección). Medición 2026-09-16: **9.5 s/job → 0.26
s/job** (37x) al apagarlo.

Esto completa el change archivado
`2026-08-25-llm-coherence-manual-only-defaults-off`, que ordenaba el default en
`false` pero quedó a medias (solo se aplicó a `llm-correction.enabled`).

### Cómo correrlo a propósito

```bash
# 1. Encender el toggle (AI Settings o directo):
#    SystemSetting::set('transcriptor.ai_coherence_enabled', '1');
#    TranscriptorSettings->flush()
# 2. Disparar el pase sobre el rango deseado:
cd app && php artisan transcription:backfill-coherence --days=7 --batch=5 --sleep=2
# 3. Apagarlo otra vez al terminar.
```

El comando `transcription:backfill-coherence` aborta con WARNING si el toggle
está apagado (no gasta tokens ni toca BD).

### Circuit breaker

`TranscriptionCoherencePass::callWithRetry()` excluye un proveedor LLM tras 5
fallos consecutivos en 10 min (`coherence_breaker:{provider}` en cache). Si
todos quedan excluidos, el pase cae al texto del diccionario sin corrección.

## Zona horaria de PostgreSQL (`fix-pg-session-timezone-bogota`, 2026-09-16)

La conexión `pgsql` fija `timezone => America/Bogota` (override:
`DB_TIMEZONE` en `.env` + `php artisan config:cache`). **No quitar esa clave.**

**Por qué**: Laravel formatea los bindings `DateTimeInterface` con
`format('Y-m-d H:i:s')` en la zona del Carbon (`America/Bogota`), y PostgreSQL
interpreta ese texto naive en la zona de la **sesión**. Con la sesión en UTC
(default de PostgreSQL), cada `timestamptz` escrito desde la app quedaba
corrido **-5 h**: la hora local se guardaba como si fuera UTC.

Columnas `timestamptz` afectadas (las únicas interpretadas):

| Tabla | Columna |
|---|---|
| `transcriptions` | `recorded_at`, `staged_at` |
| `files` | `file_modified_at` |
| `transcription_storage_snapshots` | `captured_at` |

Las columnas naive (`created_at`, `dispatched_at`, `started_at`,
`finished_at`, `last_polled_at`, `requeue_after_at`) NO se ven afectadas:
se guardan como hora de pared y se comparan contra `now()` en el mismo marco.
Ese mismo marco es el que necesitan el watchdog
(`dispatched_at < now()-900s`) y el filtro "hoy" del worker — con la sesión en
UTC, el watchdog se retrasaba 5 h y dejaba filas `processing` varadas.

### Regla para escribir fechas

Todo `Carbon::createFromTimestamp($ts)` debe pasar la zona de la app:

```php
Carbon::createFromTimestamp($ts, config('app.timezone'))  // correcto
Carbon::createFromTimestamp($ts)                          // UTC -> desfase +5h
```

`DiskScannerService` ya usaba `config('app.timezone')`; el fix alineó
`StorageSyncService` (3 sitios) y `FileController` (3 sitios).

### Backfill de datos ya desfasados

```bash
cd app
php artisan transcription:fix-recorded-at-timezone --days=N          # dry-run
php artisan transcription:fix-recorded-at-timezone --days=N --apply
```

Corrige **solo** las filas donde el desfase es demostrable: `recorded_at` ==
hora de pared del nombre tratada como UTC (derivadas de `RecordedAt`). Es
idempotente y no toca las que provinieron de `file_modified_at`/`finished_at`.
Aplicado el 2026-09-16: 35.670 filas de los últimos 2 días.

## Freno con histéresis de la cola remota (`transcriptor-remote-queue-hysteresis-brake`)

El envío al nodo remoto ya **NO** compara `queue_queued >= target_remote_queue`
en crudo. Esa comparación producía ping-pong alrededor del techo: frena en 180,
el nodo drena 1 job, la cola queda en 179 y se reanuda — goteo de 1-2 jobs por
ciclo y el nodo nunca baja de verdad.

Ahora el freno vive en `App\Services\Ia\RemoteQueueBrake` con dos umbrales:

| Setting | Default | Efecto |
|---|---|---|
| `target_remote_queue` | 180 | FRENO inmediato al alcanzarlo. |
| `resume_remote_queue` | 120 | REANUDO solo cuando la cola baja a este valor. |
| `remote_queue_recheck_seconds` | 30 | Con el freno activo, cada cuánto se revalida la cola. |
| `remote_queue_requeue_seconds` | 30 | Aplazamiento del sender al rebotar por este freno (reemplaza los 5 min genéricos solo para este motivo). |

**Comportamiento:**
- Freno **inmediato** en el techo, sin esperar la ventana de revalidación.
- Entre `resume` y `target` el envío permanece frenado (colchón de respiro).
- Reanuda solo si la cola `<= resume` **y** venció la ventana de revalidación.
- **Fail-open**: sin telemetría (`remoteInfo === null`) el freno no aplica.
- Invariante garantizada en código: `resume` se clampea siempre a `< target`
  (aunque el setting sea absurdo), para que el freno no se levante con la
  misma cola que lo activó.

**Pestillo compartido**: `RemoteQueueBrake::CACHE_KEY`
(`transcriptor:remote_queue_brake`) guarda `{braked, queue, checked_at}`. Lo
usan el **planner** (`TranscriptionTickCommand::computeEffectiveBatch` devuelve
0 si el pestillo está activo) y el **sender**
(`TranscriptionSubmitService::send` reencola conservando el staged). Ambos
toman la misma decisión, así que no hay carrera entre tick y worker.

**Invalidación**: `TranscriptorSettingsController::update()` y `reset()` llaman
`RemoteQueueBrake::forget()` cuando cambia la configuración, para que un
pestillo viejo no sobreviva a un cambio de umbrales.

**Observabilidad**: el panel muestra `cfgRuntime.remote_brake`
(`braked`, `queue`, `target`, `resume`, `recheck_seconds`, `requeue_seconds`).
La barra de la cola remota se pinta ámbar cuando el pestillo está activo, y el
pie dice "Frenada (baja a 120 para reanudar) · revalida cada 30s".

**Harness**: `tests/harness_remote_queue_brake.php` (18 aserciones: freno en el
techo, ausencia de ping-pong en 179/150, reanudo con ventana vencida, ventana
vigente, fail-open, coherencia con el planner, aplazamiento corto, invariante
`resume < target`).

**Rollback sin deploy**: poner `resume_remote_queue` igual a
`target_remote_queue - 1` (o cualquier valor cercano al techo) reduce la
histéresis al mínimo; con `resume = target - 1` el comportamiento vuelve a ser
casi el original. No hay migración ni estado persistente que limpiar: el
pestillo expira solo.

## Staging paralelo (`transcriptor-stage-parallel-lotes`, 2026-09-16)

El comando `transcription:stage` (fase 1 del pipeline) ya **NO** opera en
goteo de 1 ffmpeg + sleep. Opera en **lotes paralelos** vía `pcntl_fork`:

- `staging_parallel` (default **4**, rango 1..8): cuántos ffmpeg corren a la
  vez. Cada hijo es un proceso independiente que ejecuta
  `TranscriptionSubmitService::stage()` y reporta el resultado al padre por
  un `stream_socket_pair`. El hijo hace `DB::disconnect()` al arrancar y
  termina con `posix_kill(getmypid(), SIGKILL)` para NO ejecutar destructores
  de Laravel sobre sockets heredados.
- `staging_pace_seconds` (default **0**): pausa al final de cada lote. Con
  0 el stager arranca el lote siguiente apenas termina el actual.
- `staging_budget_bytes` (default 8GB): freno duro por bytes. El stager no
  arranca un lote si el total staged excedería el presupuesto.
- `staging_target_inventory` (default 60): freno por conteo. El tope real es
  `min(inventario, presupuesto)`.

**Razón operativa**: el goteo anterior desperdiciaba el host. Entre
conversiones el CPU caía a ~3% mientras la cola seguía creciendo, y el sender
quedaba sin inventario durante esos huecos. Con 4 paralelos y sin pausa, el
stager mantiene el RAM disk cargado (limitado por `staging_budget_bytes`) y
el sender tiene siempre munición lista. La saturación del host se gobierna
por bytes de tmpfs y por `staging_parallel`, no por un sleep fijo.

**Watchdog por hijo**: 900 s (`CHILD_TIMEOUT_SECONDS`). Si un ffmpeg se
cuelga, el padre lo mata con SIGKILL y cuenta la fila como failed; el
siguiente ciclo del cron la vuelve a candidatar (no tiene staged_path).

**Fallback sin pcntl**: si `pcntl_fork` no está disponible, el comando cae a
secuencial (1 conversión a la vez, sin pausa) y loguea warning. Es señal de
entorno mal configurado, no un modo soportado.

**Rollback sin deploy**: poner `staging_parallel=1` (vía UI o `php artisan
tinker`) vuelve al comportamiento secuencial. Para suspender todo el staging
sin tocar workers: `staging_enabled=false`.

**Comando de diagnóstico**:

```bash
cd app && php artisan transcription:stage --dry-run
# muestra: inventario actual, presupuesto libre, paralelos, candidatos
```

Logs por corrida: `storage/logs/transcription-stage.log` (cada lote) y
`laravel.log` (warnings por hijo sin payload o timeout).

## Cola nativa PG del transcriptor (change `transcriptor-pg-native-queue`)

Post-migracion (cutover 2026-09-15) el modulo API Transcriptor ya **NO usa
Redis como cola de despacho**. La cola ES la tabla PostgreSQL `transcriptions`
misma: las filas `state='pending'` con `dispatched_at IS NULL` y
`recorded_at >= today` son candidatas; el worker las toma con `FOR UPDATE
SKIP LOCKED`.

### Componentes nuevos

| Archivo | Rol |
|---------|-----|
| `app/app/Console/Commands/TranscriptionWorkerCommand.php` | Poleador PG. Una instancia por unit supervisord; corre `SELECT FOR UPDATE SKIP LOCKED LIMIT N` en loop. Signal handlers SIGTERM/SIGINT para salida limpia. |
| `app/app/Console/Commands/TranscriptionWatchdogCommand.php` | Recupera filas en `processing` con `dispatched_at < now() - processing_timeout_seconds` y `submission_committed_at IS NULL` → las pone en `pending` con `regulator_skip_reason='watchdog_recover'`. |
| `app/app/Console/Commands/TranscriptionStorageSnapshotCommand.php` | Cada 15 min: agrega `pending/inflight/sent/error` por storage en `transcription_storage_snapshots`. Alimenta la tarjeta del tab Storages. |
| `app/app/Console/Commands/TranscriptionPruneSnapshotsCommand.php` | Purga diaria (03:00 Bogota) snapshots > 7 dias. |
| `app/app/Console/Commands/TranscriptorPurgeBacklogCommand.php` | One-shot de cutover: migra `target_redis_queue` → `target_pg_queue` y borra backlog pre-migracion. |
| `app/app/Services/Ia/TranscriptionBulkDispatchService.php` | Reemplaza `ConvertAndTranscribeJob::dispatch`. Usado por `POST /ia/api-transcriptor/jobs/bulk-dispatch`, `ScanAndSubmitCommand` y `TranscriptionBackfillLostCommand`. |
| `app/database/migrations/2026_09_15_130000_add_pending_today_dispatch_index_to_transcriptions.php` | Indice parcial `(recorded_at DESC, discovered_at DESC) WHERE state='pending' AND dispatched_at IS NULL`. Acelera el worker query a <5 ms. |
| `app/database/migrations/2026_09_15_130100_create_transcription_storage_snapshots_table.php` | Tabla de snapshots por storage. PK compuesta `(storage_provider_id, captured_at)`. |
| `app/config/supervisor/tcloud-transcription-worker.conf` | Unit supervisord del worker. numprocs=3, stopwaitsecs=3600. |

### Schedules (registrados en routes/console.php)

- `transcriptor:watchdog-processing` cada minuto (withoutOverlapping 60)
- `transcriptor:storage-snapshot` cada 15 minutos (withoutOverlapping 60)
- `transcriptor:prune-storage-snapshots` diario 03:00 Bogota (withoutOverlapping 120)

### Settings renombrados / retirados

- `transcriptor.target_redis_queue` → `transcriptor.target_pg_queue` (mismo valor, mismo semantica)
- `transcriptor.dispatch_stagger_ms` **retirado**. Sin dispatch step como fase distinta; el ritmo lo controla el regulador (lee `/api/metrics/overview`) y el guardrail de `/dev/shm` en `TranscriptionSubmitService::markRequeueable`.

### Decisiones operativas

- **Sin kill switch**: el rollback completo via `git revert <commit>` cubre los escenarios. `dispatch_paused` (existente) + `TRANSCRIPTOR_DISPATCH_PAUSED` (env) siguen siendo los frenos de emergencia.
- **Concurrencia**: N units supervisord. Sin funnel Redis (`LimitTranscriptionConcurrency` eliminado).
- **Privacidad cliente**: `GET /ia/api-transcriptor/storages/{id}/snapshot` filtra campos para rol `cliente`.

### Cutover (ya ejecutado)

El cutover fue un procedimiento operativo documentado en `design.md §1.7` del change. Pasos clave: backup pre-cutover (`pg_dump` + `COPY transcriptions TO ...`), drenado del pipeline legacy, `transcriptor:purge-backlog --execute`, migracion de las dos tablas nuevas, deploy del codigo, arranque de `tcloud-transcription-worker-*`.


## Helper central `BogotaTime` (change `bogota-end-to-end-timezone`, 2026-09-16)

Todas las queries que preguntan "¿qué es hoy?" en el módulo transcriptor pasan
por `App\Services\Ia\BogotaTime::todayStart()`. Métodos disponibles:

- `BogotaTime::todayStart(): CarbonImmutable` — inicio del día Bogota actual
- `BogotaTime::now(): CarbonImmutable` — instante actual en Bogota
- `BogotaTime::todayAsDateString(): string` — `YYYY-MM-DD` del día Bogota
- `BogotaTime::TIMEZONE` — constant `'America/Bogota'`

**Regla**: cualquier código nuevo que pregunte por "hoy" usa este helper. Nunca
`CarbonImmutable::today()` sin argumento, nunca `Carbon::today('UTC')`. Si se
necesita otra zona en el futuro, el cambio es refactor del helper, no de cada
call site.

## Backfill de `recorded_at` con desfase Bogota

El comando `transcription:fix-recorded-at-timezone` corrige filas donde
`recorded_at` quedó desfasado por sesiones PG que interpretaron la hora como UTC
en vez de Bogota. **No se ejecuta automáticamente** — queda como tarea manual
del operador:

```bash
# Auditoría primero (no muta):
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2/app
php artisan transcription:fix-recorded-at-timezone --days=30 --dry-run

# Si el dry-run muestra filas afectadas que parecen razonables, aplicar:
php artisan transcription:fix-recorded-at-timezone --days=30 --apply
```

El comando es idempotente: detecta si la fila ya está en Bogota y la salta.
Ver `design.md` del change para el algoritmo exacto.

## Diagnóstico operacional en Bogota (psqlrc del operador)

`/root/.psqlrc` aplica en cada conexión psql interactiva del usuario root:

- `SET timezone = 'America/Bogota';` — toda query devuelve timestamps Bogota
- `\set today_bogota \`date +%Y-%m-%d\`` — variable psql con la fecha Bogota
- `\pset null '[NULL]'` y `\encoding UTF8` — defaults menores

Para escalar a otros usuarios del sistema operativo, mover a `/etc/psqlrc`
o crear `/etc/profile.d/psql.sh` que lo copie al home de cada usuario.

## Frontera Mis Archivos ↔ API Transcriptor (`transcriptor-physical-file-identity`, 2026-09-16)

**Regla de oro**: Mis Archivos **escanea y escribe** `files`; API Transcriptor
**consulta y no escribe** `files`. Toda la independencia de los dos módulos se
sostiene sobre esta frontera.

### Qué puede y qué no puede hacer cada módulo

| | Mis Archivos | API Transcriptor |
|---|---|---|
| Escanea el filesystem | **sí** (`storage:sync`, botón Actualizar) | **no** |
| Escribe `files` | **sí** (único escritor) | **no, jamás** |
| Crea carpetas en `files` | sí, al indexar | **no** |
| Escribe `transcriptions` | no | **sí** (único escritor) |
| Lee `transcription_enabled` para pertenencia | **no** | sí (elegibilidad) |

### Las dos preguntas que NO se deben mezclar

```php
// ¿DE QUIÉN ES la fila?  -> geometría pura, sin mirar tx
$owner = $hierarchy->resolveGeometricOwner($absolutePath);   // Mis Archivos

// ¿QUIÉN PUEDE PROCESARLA? -> cadena de ancestros + tx
$owner = $hierarchy->ownerOf($absolutePath);                 // Transcriptor
```

Mezclarlas fue el origen del acoplamiento: `StorageSyncService` filtraba por
`transcriptionEnabled()` para decidir dueño, así que **apagar la transcripción
de un storage hijo cambiaba dónde Mis Archivos asignaba archivos** y producía
cientos de miles de filas duplicadas.

### Elegibilidad por CADENA, no por el storage de la fila

El panel "Pendientes de hoy", el estimador y el descubrimiento determinan si un
archivo es target de transcripción por la **cadena de ancestros de su ruta**
(`EXISTS ancestro con tx=true`), **nunca** por `files.storage_provider_id`.
Medición 2026-09-16: filtrar por fila perdía **9.074 archivos de hoy** (28.530
elegibles por cadena vs 19.456 por fila, casi todos de `00 Discos`, tx=false,
bajo ancestros habilitados).

### Identidad física del archivo

- `transcriptions.source_absolute_path` (UNIQUE) es el identificador del
  pipeline. Un archivo físico → **una** transcripción, aunque `files` tenga N
  filas (una por gestor).
- `transcriptions.file_id` es nullable con FK `ON DELETE SET NULL`: borrar en
  Mis Archivos **no** destruye el resultado transcrito.
- Los reintentos (`--include-failed`, `--include-done`) **reusan** la fila; no
  crean otra.

### Jerarquía persistida

`storage_providers.parent_storage_id` es la fuente única del parentesco (ya no
se deduce por `LIKE` de `base_path`). Rutas normalizadas **idénticas** son
**nodos equivalentes** (mismo nodo físico, dos gestores): no se enlazan
padre/hijo ni se fusionan.

**Invalidación obligatoria**: quien cambie `transcription_enabled` o
`base_path` DEBE llamar `StorageHierarchyService::forgetAll()` (toggle) o
`forget($id)` + `recomputeParent($storage)` (base_path). Sin eso, la cache de
60 s deja el dueño efectivo stale.

**Un solo escritor de la bandera**: `transcription_enabled` se escribe
únicamente en `ApiTranscriptorController::toggleStorage`. Ningún otro módulo
la modifica (Avisos y Correcciones la leen).

### Comandos

```bash
# Reconciliar identidades físicas (auditable, dry-run por defecto)
cd app && php artisan transcription:reconcile-physical-identities           # dry-run
cd app && php artisan transcription:reconcile-physical-identities --apply   # aplicar

# Verificar invariantes
PGPASSWORD=cloud123 psql -h 127.0.0.1 -U cloud -d tcloudstorage -c "
SELECT count(*) FILTER (WHERE source_absolute_path IS NULL) AS sin_ruta,
  (SELECT count(*) FROM (SELECT source_absolute_path FROM transcriptions
     WHERE source_absolute_path IS NOT NULL GROUP BY 1 HAVING count(*)>1) x) AS duplicados
FROM transcriptions;"
# Ambas deben ser 0.
```

**Harness**: `cd app && php tests/harness_transcriptor_physical_identity.php`
(27 aserciones sobre jerarquía, nodos equivalentes, dueño efectivo vs
geométrico, elegibilidad por cadena, frontera de escritura, identidad física y
CASCADE roto).

### Rollback

```bash
git revert <commit-hash>
php artisan migrate:rollback --step=3   # drop parent_storage_id, source_absolute_path, FK
systemctl restart 'tcloud-transcription-*'
```

`parent_storage_id` y `source_absolute_path` son nullable y aditivas. El
`down()` de la FK `SET NULL` **aborta** si quedaron transcripciones con
`file_id IS NULL` (archivos borrados): hay que resolverlas antes.


## Runbook: limpieza de datos corruptos en Mis Archivos (`mis-archivos-depurar-registros-fantasma`, 2026-09-21)

Tras el restore de agosto (`restore-mis-archivos-august`) el código quedó sano pero quedaron **datos corruptos** que solo se purgan con comandos:

1. **Carpetas fantasma en `files`**: carpetas con `file_modified_at IS NULL` y `parent_id IS NULL` cuyo path no existe en disco. Creadas en masa por el sync pre-restore. Detectadas originalmente en storage 5 (`00 Discos`) pero pueden aparecer en cualquier storage (storage 59 = 00 Aplicaciones reportado con 54 candidatas adicionales).
2. **`user_storages` con permisos cruzados en personales**: un storage personal con `is_personal=true` puede tener filas de usuarios no-canonicos (ej. `Personal - StakeholdersPrensa` con jsuarez asignado). El filtro de visibilidad los oculta pero la fila persiste.

### Comandos

```bash
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2/app

# 1) Limpiar user_storages de personales con permisos cruzados
php artisan user-storages:fix-personal-visibility          # dry-run (default)
php artisan user-storages:fix-personal-visibility --apply --yes [--user=ID]

# 2) Limpiar carpetas fantasma (file_modified_at IS NULL + path no en disco)
php artisan files:purge-ghost-folders                       # dry-run (default), todos los storages
php artisan files:purge-ghost-folders --storage=5          # dry-run, un storage
php artisan files:purge-ghost-folders --apply --yes --storage=5

# 3) Limpiar archivos (no carpetas) con parent_id IS NULL en el root de un storage.
#    Para cada uno: si tiene duplicado en OTRO storage -> drop. Si duplicado
#    en el mismo storage con path distinto -> drop. Si el path encaja con un
#    sub-storage -> reasignar storage_provider_id. Resto -> keep_root.
php artisan files:purge-orphan-roots                        # dry-run
php artisan files:purge-orphan-roots --apply --yes --storage=5

# 4) Limpiar archivos cuyo path completo en BD NO existe en disco. Cubre
#    archivos movidos/borrados sin re-sync, carpetas padre desmontadas, etc.
php artisan files:cleanup-disappeared                       # dry-run
php artisan files:cleanup-disappeared --apply --yes --storage=5
```

### Patrón de snapshot

Los cuatro comandos `--apply` crean ANTES del DELETE una tabla snapshot persistente:

- `files:purge-ghost-folders` → `files_ghost_pre_purge_<YYYYMMDD_HHMMSS>`
- `files:purge-orphan-roots` → `files_orphan_roots_pre_purge_<YYYYMMDD_HHMMSS>`
- `files:cleanup-disappeared` → `files_disappeared_pre_purge_<YYYYMMDD_HHMMSS>`

Cada una contiene copia exacta de las filas a borrar. Para restaurar (rollback granular de una pasada):

```bash
PGPASSWORD=cloud123 psql -h 127.0.0.1 -U cloud -d tcloudstorage -c "
INSERT INTO files SELECT * FROM files_<comando>_pre_purge_<ts>
ON CONFLICT (id) DO NOTHING;
"
```

Las tablas persisten (no se borran automáticamente). Backups completos de referencia:
- `backups/mis-archivos-depura-pre-20260921_104436.sql.gz` (44MB, files + user_storages).
- `backups/mis-archivos-depura-files-only-20260921_111623.sql.gz` (44MB, files).

### Helpers de StorageProvider

```php
StorageProvider::personalCanonicalUsername(): ?string  // 'jsuarez' para personal, null en otro caso
StorageProvider::isOwnedBy(User $user): bool           // true si user es dueno canonico del personal
```

El segundo es consumido por `FileController::storages()` para excluir personales ajenos del listado de Mis Archivos (admin bypass).

### Verificación

```bash
cd app
php tests/harness_mis_archivos_personal_visibility.php   # 18+ aserciones
php tests/harness_purge_ghost_folders.php                # 12+ aserciones
```

Ambos harnesses crean fixtures con tag unico (`hmpv_<hex>` / `hmfg_<hex>`) y limpian en `finally`.

## Contrato del breadcrumb de Mis Archivos (change `fix-mis-archivos-breadcrumb-current-folder-double-render`, 2026-09-30)

El array `breadcrumbs` que devuelve `/files` (AJAX) en respuesta a la navegación de una carpeta SHALL contener **únicamente los ancestros** del folder solicitado, ordenados desde el storage root hasta el padre inmediato. La carpeta actual (el folder solicitado) SHALL **NO** aparecer en el array. La UI renderiza la carpeta actual por separado desde `currentFolderName` / `currentFolder` (bloque `x-if` separado en `index.blade.php:2368`).

Esto aplica en ambos modos:

- **BD-first** (`FileController::index` líneas 117-129): el CTE recursivo arranca con la fila del `parent_id`; esa primera fila se descarta (`array_shift`) antes de invertir el array.
- **FS-first** (`FilesystemListingService::parentChain`): el último segmento (último elemento de `subPath`) se descarta (`array_pop`) tras construir la cadena.

### Cache de listado afectado

Las claves `folder_listing:{storageId}:{pid}:{gen}:{page}` en Redis cachean el payload completo (incluido `breadcrumbs`). Al cambiar el shape de `breadcrumbs`, las claves cacheadas siguen mostrando el breadcrumb viejo hasta que el TTL venza (60s para root, 300s para folders de hoy, 86400s para folders antiguos).

**Operación obligatoria al deploy de cualquier cambio que afecte la forma de `breadcrumbs`**:

```bash
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2/app
php -r '
require "vendor/autoload.php";
$app = require_once "bootstrap/app.php";
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
foreach (DB::select("SELECT DISTINCT storage_provider_id FROM files WHERE is_folder=true") as $r) {
    Cache::increment("folder_gen:{$r->storage_provider_id}:null");
    echo "bumped folder_gen:{$r->storage_provider_id}:null\n";
}
'
```

Esto incrementa la generación (`gen`) en una sola pasada, dejando inalcanzables las claves cacheadas con el shape viejo. Sin este paso, los usuarios ven el breadcrumb con el bug hasta que el TTL expire naturalmente (hasta 24h para los folders más cacheados).

### Verificación manual

Navegar a una carpeta profunda (ej. `Disco_I > television > Telemedellin > 30092026` en storage 5 `00 Discos`). El breadcrumb debe mostrar **una sola vez** cada nombre: `Home > 00 Discos > Disco_I > television > Telemedellin > 30092026`.

### Diagnóstico

```bash
# Inspeccionar el shape actual del breadcrumb (debe NO incluir la carpeta actual):
curl -sk -b /tmp/cookies.txt -H "Accept: application/json" -H "X-Requested-With: XMLHttpRequest" \
  "https://cloud.mediaserver.com.co/files?parent_id=8499102&storage_id=5&nb=0" \
  | python3 -c "import json,sys; d=json.load(sys.stdin); print('len:', len(d['breadcrumbs']), 'names:', [b['name'] for b in d['breadcrumbs']])"
# Esperado: len: 3, names: ['Disco_I', 'television', 'Telemedellin']
```

## Runbook: permisos de storage y creación de carpetas (change `fix-mis-archivos-new-folder-500-toast`, 2026-10-01)

**Síntoma**: el operador crea una carpeta desde el modal y el usuario ve un toast rojo con "El directorio no es escribible por el usuario del servidor" (post-fix). En `app/storage/logs/laravel.log` aparecen líneas `folder.create_failed` o `share.folder_create_failed` con `reason=parent_not_writable`.

**Diagnóstico** (ejecutar como root):

```bash
# 1. Confirmar el UID/GID del FPM (esperado: www / 1000)
id www

# 2. Listar la raíz del storage problemático (reemplazar <base_path>)
ls -la /www/wwwroot/data.mediaserver.com.co/Tcloud/Disco_I/

# 3. Confirmar el último error en logs
grep "folder.create_failed\|share.folder_create_failed" /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2/app/storage/logs/laravel.log | tail -5
```

Si el `ls -la` muestra propietario `root` y grupo `root` (o cualquiera ≠ `www`) y el log tiene `parent_not_writable`, el problema es de filesystem ownership — PHP-FPM no puede escribir ahí.

### Fix A — chown completo (más simple, menos seguro para auditoría)

```bash
chown -R www:www /www/wwwroot/data.mediaserver.com.co/Tcloud/Disco_I/
systemctl reload php84-php-fpm  # opcional, refresca caches de stat() en FPM
```

**Trade-off**: cualquier herramienta administrativa que asuma `root:root` (backups con rsync, scripts de mantenimiento) puede romperse.

### Fix B — grupo escribible (recomendado, preserva ownership)

```bash
# Crear grupo si no existe
groupadd storage-admins 2>/dev/null || true

# Agregar www al grupo
usermod -aG storage-admins www

# Hacer las raíces de storage grupo-escribibles (sin cambiar owner)
chmod -R g+w /www/wwwroot/data.mediaserver.com.co/Tcloud/Disco_I/

# Asegurar que el grupo del directorio sea storage-admins
chgrp -R storage-admins /www/wwwroot/data.mediaserver.com.co/Tcloud/Disco_I/

systemctl reload php84-php-fpm
```

**Trade-off**: pasos adicionales, pero `root:root` se conserva para auditoría y las nuevas carpetas creadas por `www` heredan el grupo `storage-admins` (g+s se aplica por separado si se quiere que los hijos hereden automáticamente).

### Verificación post-fix

```bash
# Desde la UI: ir a la carpeta raíz del storage afectado, abrir modal "Nueva Carpeta",
# escribir nombre de prueba (ej. test_20261001_fix), Crear. Esperado: toast verde
# "Carpeta creada correctamente" y la fila aparece en el listado.
# Borrar la carpeta de prueba tras confirmar.

# Vía curl (alternativa):
curl -sk -b /tmp/cookies.txt -H "X-Requested-With: XMLHttpRequest" \
  -H "Content-Type: application/json" -H "Accept: application/json" \
  -X POST -d '{"name":"test_20261001_fix","parent_id":<PID>,"storage_id":<SID>,"is_folder":true}' \
  "https://cloud.mediaserver.com.co/files"
# Esperado: HTTP 201 con {"id":...,"name":"test_20261001_fix",...}
```

### Rollback del chown

```bash
# Fix A:
chown -R root:root /www/wwwroot/data.mediaserver.com.co/Tcloud/Disco_I/

# Fix B:
chmod -R g-w /www/wwwroot/data.mediaserver.com.co/Tcloud/Disco_I/
chgrp -R root /www/wwwroot/data.mediaserver.com.co/Tcloud/Disco_I/
gpasswd -d www storage-admins
```

**Defensa en código**: aunque el chown no se aplique, el operador ve ahora un toast rojo con el motivo exacto (`El directorio no es escribible por el usuario del servidor` o `No se pudo crear el directorio en el almacenamiento: <mensaje de PHP>`) en vez del genérico `{"message":"Server Error"}` con `HTTP 500` opaco. El log `laravel.log` siempre tiene el contexto completo (`storage_id`, `physicalPath`, `uid`, `message`).

## Runbook: detección y reparación de directorios no traversables (change `storage-readability-audit-and-repair`, 2026-10-05)

**Síntoma**: en Mis Archivos, navegar a una carpeta profunda muestra el toast rojo `el directorio no es legible por el usuario del servidor` (post-cambio) / `la ruta ya no existe en disco` (pre-cambio, indistinguible). En el dashboard admin aparece una tarjeta "Permisos de almacenamiento" con `N untraversable` para el storage afectado. En BD hay filas registradas bajo esos paths (cruzados con `bd_count > 0`).

**Causa operativa**: el directorio existe físicamente pero PHP-FPM (corriendo como `www`) no puede entrar porque su modo (ej. `700`) y/o owner (ej. `root:root`) lo excluyen. El `find` del comando existente `storage:audit-ownership` también es ciego a este caso: corriendo como `www`, tropieza con `EACCES` al descender y salta el directorio sin reportarlo.

**Diagnóstico**:

```bash
# 1. Verificar qué storagees tienen untraversable ahora mismo:
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2/app
php artisan storage:audit-ownership --scope=untraversable --limit=50

# 2. Ver el detalle por storage (incluye mode, owner, group, bd_count):
PGPASSWORD=cloud123 psql -h 127.0.0.1 -U cloud -d tcloudstorage -t -c \
  "SELECT key, value FROM system_settings WHERE key LIKE 'storage_health:%:untraversable_count';"

# 3. Confirmar visualmente que un hijo directo del base_path tiene modo excluyente:
stat -c '%A %a %U:%G %n' /www/wwwroot/data.mediaserver.com.co/Tcloud/Disco_H/RD6/*
# (buscar entradas tipo drwx------ root:root que NO estén en denylist)
```

### Categorías de hallazgo

| Categoría | Significado | Acción |
|---|---|---|
| `untraversable` (categoría nueva) | hijo directo del base_path con modo que excluye a `www` y BD con contenido | reparar |
| `metadata_skip` | hijo cuyo nombre cae en denylist (System Volume Information, $RECYCLE.BIN, dotfiles) | ignorar |
| `owner_mismatch` (categoría legacy) | archivo/dir bajo base_path con owner != `www` (puede ser descendiente de hijo traversable) | reparar con `--apply` |

**Denylist invariante** (no modificable por flag): `System Volume Information`, `$RECYCLE.BIN`, `.Recycle_bin`, `.Trash*`, `lost+found`, y todo lo que arranque con `.`.

### Repair (SOLO local disqueras ext4 — NFS requiere acción server-side)

```bash
# Dry-run primero (recomendado). Imprime path/mode/owner:group/bd_count sin mutar:
sudo php artisan storage:repair-ownership --storage=55

# Aplicar (UID 0 requerido):
sudo php artisan storage:repair-ownership --storage=55 --apply --yes
#   - Crea tabla snapshot files_owners_pre_repair_<ts> con filas afectadas (37048 max snapshot observados).
#   - Ejecuta chown -R www:storage-admins + chmod -R u+rwX,g+rwX sobre cada path.
#   - Resetea storage_health:<id>:untraversable_count a 0.
#   - Requiere `--yes` o confirmación interactiva cuando >5 paths.

# Limpiar tablas snapshot viejas (>30 días):
sudo php artisan storage:repair-ownership --drop-old-snapshots=30

# Limitar cantidad por corrida (default 10):
sudo php artisan storage:repair-ownership --storage=55 --apply --yes --limit=100
```

**Limitación crítica en NFS con `root_squash`**: storage `Disco_H` es NFS4 (`192.168.0.112:/mnt/grabador/radios2`) con `root_squash` por defecto. El cliente root queda mapeado a `nobody` en el server, así que `chown` y `chmod` devuelven "Permission denied" / "Operation not permitted" para archivos ajenos. La solución es server-side:

```bash
# Opción 1: SSH al NFS server (192.168.0.112) y aplicar el mismo chown/chmod allí:
ssh root@192.168.0.112 "chown -R www:storage-admins /mnt/grabador/radios2/Casanare && chmod -R u+rwX,g+rwX /mnt/grabador/radios2/Casanare"

# Opción 2: cambiar el export NFS a `no_root_squash` (afecta TODOS los clientes, decisión operativa).
```

**Después del repair server-side, re-correr audit local**:

```bash
php artisan storage:audit-ownership --storage=55 --scope=untraversable
# Esperado: untraversable: 0
```

### Surface admin

El partial `dashboard.partials._storage_health` se renderiza automáticamente en `/dashboard` cuando:
1. `SystemSetting('storage_health_enabled') === '1'`, y
2. hay al menos un storage con `untraversable_count > 0` o `owner_mismatch_count > 0`.

La tarjeta muestra el comando CLI exacto para inspeccionar (`php artisan storage:audit-ownership --storage=N`) y reparar (`sudo php artisan storage:repair-ownership --storage=N --apply --yes`). El partial **NO se renderiza para rol cliente**.

### Activación del flag del dashboard

```bash
# Activar la tarjeta del dashboard (default off):
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2/app
PGPASSWORD=cloud123 psql -h 127.0.0.1 -U cloud -d tcloudstorage -c \
  "INSERT INTO system_settings (key, value, updated_at) VALUES ('storage_health_enabled','1', now()) ON CONFLICT (key) DO UPDATE SET value = '1', updated_at = now();"

# Desactivar:
PGPASSWORD=cloud123 psql -h 127.0.0.1 -U cloud -d tcloudstorage -c \
  "DELETE FROM system_settings WHERE key = 'storage_health_enabled';"
```

### Rollback del change

```bash
# 1. Revertir el merge:
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2
git revert <commit-hash>

# 2. El flag se puede dejar activo sin deploy:
SystemSetting::set('storage_health_enabled', '0');

# 3. Droppear snapshots manualmente:
PGPASSWORD=cloud123 psql -h 127.0.0.1 -U cloud -d tcloudstorage -c \
  "DROP TABLE IF EXISTS files_owners_pre_repair_<ts>;"

# 4. Limpiar SystemSettings de storage_health:* (opcional):
PGPASSWORD=cloud123 psql -h 127.0.0.1 -U cloud -d tcloudstorage -c \
  "DELETE FROM system_settings WHERE key LIKE 'storage_health:%';"
```

**Sin migration**: el change es NO-breaking a nivel schema (SystemSetting es JSONB genérico). Rollback completo vía `git revert`.

## Xdebug cargado en PHP-FPM de producción (hallazgo 2026-10-05)

**Hallazgo**: PHP-FPM 8.4 corre con **Xdebug cargado en `xdebug.mode=develop`**
en producción. Verificado:
- `/www/server/php/84/etc/php.ini:1862` declara
  `zend_extension=.../xdebug.so` (php.ini compartido por CLI y FPM).
- El SAPI de FPM (`cgi-fcgi`, vía `/www/server/php/84/bin/php-cgi -i`) reporta
  `xdebug.mode=develop`.
- `/proc/<fpm-worker>/maps` muestra `xdebug.so` mapeado en los workers.

**Impacto medido**: Xdebug añade overhead enorme a código con muchas llamadas a
función (serialización Eloquent `toArray()`, hidratación de modelos). Medición
del listado `/admin/storages` (196 filas):

| | Con Xdebug (CLI) | Sin Xdebug |
|---|---|---|
| `get()->toArray()` (nuevo) | ~640 ms | **~80 ms** |
| `withCount('files')->get()->toArray()` (viejo) | ~1.2-2.5 s | ~550-843 ms |

El SQL crudo de las 196 filas tarda ~6 ms; el resto es CPU de serialización
que Xdebug amplifica ~8x. **Los benchmarks de PHP en CLI de este host están
contaminados por Xdebug** — para medir performance real usar
`php -d xdebug.mode=off ...`.

**Nota**: no se desactivó en este change (es configuración global del servidor,
fuera de scope y con riesgo operativo). Queda como candidato de optimización
server-wide de alto impacto si el operador lo aprueba:
`xdebug.mode=off` o `xdebug.start_with_request=no` en `php.ini` + reload FPM.

## El listado de Admin Storages NO computa `files_count` (change `admin-storages-list-drop-files-count`, 2026-10-05)

`GET /admin/storages` (AJAX) devuelve los `storage_providers` **sin** el
atributo derivado `files_count`. La columna "Archivos" fue eliminada del
listado porque pagar 196 `count(*)` contra `files` (1.36M filas / 2.5 GB)
costaba 625 ms-1.8 s para un dato informativo que no aporta en esa pantalla.

- **Nunca** volver a agregar `withCount('files')` a `computeAdminStorages()`
  (`StorageProviderController.php`). El listado debe tocar solo
  `storage_providers` (~6 ms SQL, ~80 ms con serialización sin Xdebug).
- El conteo exacto se expone **bajo demanda** en `show()`
  (`GET /admin/storages/{id}`), que sí conserva `withCount('files')`. El único
  consumidor es el modal de confirmación de borrado (`openDeleteModal()` en
  `admin/storages.blade.php`), que lo pide para UN storage (~40-105 ms). NO
  usar `show()` en bucles.
- La caché `admin:storages:index` (TTL 60 s) se conserva, pero ya no es
  requisito de rendimiento. Se puede retirar como follow-up.
- El listado ahora tiene estado de carga explícito (`loadingStorages`) y toast
  de error: nunca más queda en blanco en silencio mostrando "No hay storages
  configurados" mientras el fetch está en vuelo.

## Borrado de carpetas en Mis Archivos (change `fix-mis-archivos-folder-delete`, 2026-10-05)

**Síntoma**: al eliminar una carpeta desde la UI, los archivos individuales se
borraban bien pero las carpetas NO: la fila desaparecía un momento y la carpeta
reaparecía al recargar. No había error visible (toast de éxito) y en consola
solo aparecía un `Failed to load resource: 500` genérico.

**Causa raíz (dos bugs combinados):**

1. **Ownership**: el cron `qhb_medellin.sh` (`/www/server/cron/`, ejecutado por
   crontab de **root**) corre `procesar_qhb_medellin.py`, que crea
   `20261003/`, `20261004/`, `20261005/imagenes`, `pdf_paginas_ocr/` con owner
   `root:root`. PHP-FPM corre como `www`, así que `unlink`/`rmdir` devuelven
   `Permission denied`. El listado fs-first seguía viendo la carpeta en disco.
2. **Borrado BD-only**: `FileController::deleteRecursive()` recorría **solo las
   filas de `files`** (recursión por `parent_id`). Las carpetas de QHB tienen
   ~64 archivos físicos por 1 fila de BD, así que el disco nunca quedaba vacío y
   `rmdir` fallaba en silencio; aun así se borraban las filas y se respondía
   `200 Deleted` (falso éxito).

**Contrato nuevo** (disco-primero, sin falso positivo):

- `deleteRecursive()` purga el **árbol físico completo** con
  `purgeDirectoryTree()` (`RecursiveDirectoryIterator` CHILD_FIRST), que
  incluye contenido NO rastreado en BD. Solo si el disco queda limpio se borran
  las filas (`parent_id` CASCADE) y los clip-thumbs de los descendientes.
- Si algún `unlink`/`rmdir` falla, devuelve el path del fallo y **NO borra
  ninguna fila**; el endpoint responde **HTTP 500** con `permission_denied=true`
  y la UI muestra toast rojo. La carpeta queda visible para reintentar.
- **Guards de seguridad** en `deleteRecursive()`:
  - Nunca borra un path que sea `base_path` de otro StorageProvider (los
    storages pueden anidarse, ej. storage 5 `00 Discos` contiene canales).
  - `purgeDirectoryTree()` no desciende en mountpoints anidados (device distinto).
- El borrado de **archivo individual** sigue igual: `deleteFile()` devuelve
  `bool`, y en fallo de disco responde 500 (la fila sí se borra — el archivo
  huérfano no bloquea el listado).

**Normalización de ownership (recurrencia):** el wrapper
`/www/server/cron/qhb_medellin.sh` ahora normaliza tras cada corrida:

```bash
find "$OUTPUT_ROOT" -maxdepth 1 -xdev -not -user www -exec chown -R www:storage-admins {} +
find "$OUTPUT_ROOT" -maxdepth 1 -xdev -not -user www -exec chmod -R u+rwX,g+rwX {} +
```

`www` está en el grupo `storage-admins` (uid 1000), así que el grupo escribible
basta para `rmdir`/`unlink`.

**Reparación de lo ya creado** (storage 1104, 2026-10-05):

```bash
cd "/www/wwwroot/data.mediaserver.com.co/Tcloud/Disco_I/Impresos 02/QHB Medellin"
chown -R www:storage-admins ./20261003 ./20261004 ./20261005 QHB_Medellin_2026100*.pdf
chmod -R u+rwX,g+rwX  ./20261003 ./20261004 ./20261005 QHB_Medellin_2026100*.pdf
# Verificar: php artisan storage:audit-ownership --storage=1104  -> owner_mismatch: 0
```

**Verificación**: `cd app && sudo -u www php tests/harness_folder_delete_contract.php`
(16 aserciones: purga física con archivos no rastreados, archivo individual,
y fallo por permisos conservando BD). Correr como `www` (uid != 0), no root.

**Rollback**: `git revert <commit>` del change. No hay migración. Las filas de
BD nunca se tocan en el path de fallo, así que no queda estado inconsistente.


## Contrato del módulo de compartidos (change `fix-shares-module-regression`, 2026-10-27)

**Origen de la regresión**: el 2026-09-21 dos commits (`b07e434` y `13645ca`)
eliminaron métodos de controller y servicios SIN retirar las rutas ni la UI
que los invocaban. En producción eso fue **HTTP 500** en cada depuración
masiva de compartidos y en **todo enlace público con contraseña** (el
formulario de `shares/public-password.blade.php` posteaba a un endpoint
inexistente). Además, los filtros que la UI enviaba (`availability`, rangos
de fecha, `status=never`) eran **inertes** y el ordenamiento por
`permission`/`status` caía en silencio a `created_at`.

Specs que gobiernan el módulo (son el contrato, no la documentación):

- `openspec/specs/share-management/spec.md`
- `openspec/specs/share-security/spec.md`
- `openspec/specs/share-file-availability/spec.md`
- `openspec/specs/share-link-lifecycle/spec.md`
- `openspec/specs/shares-tabs-bulk-delete/spec.md`
- `openspec/specs/share-folder-identity-canonical/spec.md` (re-escrita contra
  el modelo vigente)

### Contrato de API

| Endpoint | Método | Notas |
|---|---|---|
| `GET /shares` | `GET` | Filtros: `q`, `permission`, `status` (`active`/`expired`/`never`), `availability` (`available`/`missing`/`unknown`), `storage_id`, `created_from/to`, `expires_from/to`, `accessed_from/to`. Sort: `name`, `created_at`, `expires_at`, `accesses`, `size`, `permission`, `status`. **Un valor fuera del vocabulario se rechaza con `422`**, no se ignora. |
| `POST /shares` | `POST` | Sin `expires_at` y sin `never_expires` aplica `SHARE_DEFAULT_EXPIRY_DAYS` (30). |
| `GET /shares/{id}` | `GET` | Exige propietario o admin. |
| `PUT /shares/{id}` | `PUT` | `expires_at: null` = quitar vencimiento. |
| `POST /shares/bulk-preview` | `POST` | `{count, summary}`. No muta. |
| `POST /shares/bulk-delete` | `POST` | `{deleted_count, omitted_count, failed_count, omitted_ids}`. `409` si el conjunto cambió desde la previsualización. **Nunca borra `File`, archivo físico ni transcripciones.** |
| `POST /shares/availability/verify` | `POST` | Recorrido por cursor. `{checked, available, missing, unknown, has_more, next_cursor}`. `checked` cuenta **enlaces**, no archivos. |
| `POST /s/{token}/authenticate` | `POST` | Formulario HTML de contraseña. `401` si falla, `302` si acierta. |

**Vocabulario cerrado de expiración**: `never` (sin fecha) · `active` (fecha
futura) · `expired` (fecha pasada). Los tres **particionan** el conjunto: el
filtro `active` NO incluye los enlaces sin vencimiento. El alias legacy
`permanent` se rechaza con `422`.

### Estado de disponibilidad del recurso

Tres columnas en `files`, aditivas y nullables:

| Columna | Significado |
|---|---|
| `availability_state` | `unknown` (sin verificación confiable) · `available` (el filesystem confirma que existe) · `missing` (confirmado ausente) |
| `last_verified_at` | Instante de la última verificación |
| `missing_since_at` | Desde cuándo se detectó la ausencia |

**Frontera de escritura**: el estado es un dato DERIVADO de una sonda de
filesystem, **no catálogo**. `ShareAvailabilityService` lo escribe con un
`UPDATE` acotado sobre esas tres columnas y **no toca ningún otro atributo
de la fila ni `updated_at`**. Mis Archivos sigue siendo el único módulo que
crea y actualiza el catálogo de `files`.

Una fila **nunca verificada** tiene `availability_state IS NULL` y se
comporta como `unknown` en el filtro, pero **no** como `missing`: un NULL
nunca afirma que el archivo se borró.

### Listing de carpeta pública (cross-storage)

`PublicShareController::folderContents()` reúne los hijos directos de la
fila de la carpeta **más** las filas raíz (`parent_id IS NULL`) de los
storages cuyo `base_path` cae dentro de su ruta física. Sin eso, el
contenido de un sub-storage nunca aparecería en el enlace.

- Deduplica por **nombre**; ante el mismo nombre gana la fila del storage
  más específico (`base_path` más largo).
- `isDescendantOf()` tiene fallback por **ruta física**: sin él, las
  acciones sobre archivos de un sub-storage respondían `403`.
- El listing se limita a `SHARE_FOLDER_LISTING_MAX_ITEMS` (2000): una
  carpeta que sea la raíz física de un sub-storage puede tener decenas de
  miles de entradas y la vista las serializa todas en el DOM. Al superar el
  tope, la vista **lo dice** en vez de truncar en silencio.

### Verificación

```bash
cd app
php tests/harness_route_contract.php            # contrato de rutas
php tests/harness_shares_module.php              # contrato de compartidos
php tests/harness_merged_into_rename_compat.php  # retirada mirror
php tests/harness_merged_into_create_edit_delete.php
```

### Rollback

`git revert` del change + `php artisan migrate:rollback --step=2` (las tres
columnas de disponibilidad son aditivas; la tabla
`share_notification_log` se recrea con su schema). Sin estado persistente en
Redis más allá de la caché pública, que expira sola.
`systemctl reload php84-php-fpm` para liberar el opcode cache.

### Verificación en producción (2026-10-27)

| Comprobación | Resultado |
|---|---|
| Previsualización de expirados (no muta) | `count=72`, resumen `{expired:72, missing:5, unknown:12, permissions:{read:50, upload:8, full:7, write:7}}` |
| Verificación por cursor (2 lotes) | `checked=72` · `available=55` · `missing=5` · `unknown=12` |
| Partición de estados | 1 `active` + 72 `expired` + 244 `never` = 317 |
| Filtro de disponibilidad | 165 `available` + 37 `missing` + 115 `unknown` = 317 |
| Sort inválido | `422` |
| `password_hash` en listado/detalle | ausente |
| Detalle de share ajeno | `403`, sin filtrar el token |
| Enlace con contraseña por HTTP | `GET /s/{token}` → 200 con el formulario (antes 500) · `POST /s/{token}/authenticate` con contraseña incorrecta → **401** (antes 500) |
| Listing de carpeta con sub-storage | 22.508 elementos físicos → se listan 2.000 con aviso de truncado (payload JSON 353 KB) |
| Migrations | `2026_10_27_140000_add_share_availability_to_files` (1.240.274 filas intactas) · `2026_10_27_141000_drop_share_notification_log_table` (histórico en `backups/share_notification_log_20261027_093303.csv`) |
| Guardarraíles | `harness_route_contract` 12 ✓ · `harness_shares_module` 60 ✓ · `harness_merged_into_rename_compat` 23 ✓ · `harness_merged_into_create_edit_delete` 28 ✓ |

**La depuración real NO se ejecutó contra los 72 shares expirados de producción**:
el endpoint quedó verificado con fixtures propias (el harness borra lo que crea) y
con la previsualización real. Borrar enlaces vigentes es decisión del operador.

## Zona horaria de `files.file_modified_at` (`fix-fechas-mis-archivos-shares`, 2026-11-06)

**Regla**: todo timestamp de filesystem (`filemtime`, `stat.mtime`) que se escriba
o serialice en Mis Archivos DEBE pasar por `App\Support\FilesystemTime`
(`::fromTimestamp()`, `::fromPath()`). **Nunca** llamar
`Carbon::createFromTimestamp($ts)` sin segundo argumento en ese camino.

**Por qué**: en Carbon 3, `createFromTimestamp($ts)` sin zona devuelve el instante
en **UTC**. Eloquent serializa el binding con la hora de pared UTC y PostgreSQL la
interpreta en la zona de la sesión (`America/Bogota`, ver
`database.connections.pgsql.timezone`): la hora local real se guarda **5 h
adelantada**. La regresión la introdujo `b07e434` (2026-09-21) al quitar el
segundo argumento de tres llamadas en `StorageSyncService`.

Síntoma operativo: un archivo con `mtime` `2026-11-05 20:42:24 -05` aparecía en
la UI como `6 nov 2026, 01:42`. También afectaba a Prensa (`Disco_C/Prensa/*`).

### Helpers

```php
App\Support\FilesystemTime::fromTimestamp(int|float|string|null $ts): ?CarbonImmutable
App\Support\FilesystemTime::fromPath(?string $path): ?CarbonImmutable
App\Support\FilesystemTime::zone(): string   // 'America/Bogota'
```

Call sites migrados (antes sin zona): `StorageSyncService:231,295,410`,
`FilesystemDbMatcher:166,327,392,407`, `FilesystemListingService:259`,
`FileController:549,1353,1488`.

### Runbook: reparar filas ya desfasadas

```bash
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2/app

# 1. Auditoría (dry-run por defecto, no escribe):
php artisan files:fix-modified-at-timezone --since=2026-09-21

# 2. Reparar la firma exacta del bug (+5 h) en los storages legibles:
php artisan files:fix-modified-at-timezone --since=2026-09-21 --apply --yes

# 3. Valores imposibles restantes (file_modified_at > now()):
php artisan files:fix-modified-at-timezone --since=2026-09-21 --mode=all --future-only --apply --yes

# 4. Limitar a un storage:
php artisan files:fix-modified-at-timezone --storage=34 --since=2026-09-21 --apply --yes
```

| Flag | Efecto |
|---|---|
| *(ninguno)* | Dry-run: reporta y no escribe |
| `--apply` | Ejecuta. **Crea snapshot `files_mtime_pre_fix_<ts>` ANTES** de escribir |
| `--yes` | Omite la confirmación interactiva |
| `--storage=N` | Limita a un storage |
| `--since=YYYY-MM-DD` | Solo filas con `updated_at >= fecha` (default `2026-09-21`, inicio de la regresión) |
| `--mode=shift` (default) | Solo drift +5 h: la firma exacta del bug |
| `--mode=all` | Cualquier drift contra el mtime del disco |
| `--future-only` | Solo `file_modified_at > now()` |

**Idempotente**: una fila ya correcta no vuelve a matchear. Verificado en
producción: 140.115 filas corregidas en 113 storages; segunda corrida reporta
`desfasadas (+5h): 0` y `Nada que corregir`.

**Filas que quedan sin tocar (a propósito)**:
- `ilegibles` (~41k): el archivo/carpeta ya no existe en disco o su storage está
  omitido. Sin `mtime` no hay forma de probar el instante correcto.
- `otro drift`: el mtime del directorio cambió después del sync (drift ≠ +5 h).
  No es evidencia de la regresión; se reconcilia con `--mode=all` si el operador
  lo decide.
- Storages con `base_path_no_existe` o mount de red caído: se reportan como
  omitidos. **Nunca** se hace `stat()` sobre un mount NFS caído (modo `hard`
  bloquea PHP-FPM; usa `MountGuard`).

### Rollback

```sql
-- Restauración granular de una pasada (usa el snapshot que el comando reportó):
INSERT INTO files SELECT * FROM files_mtime_pre_fix_<ts>
ON CONFLICT (id) DO UPDATE SET file_modified_at = EXCLUDED.file_modified_at;
```

`git revert` del change restaura el comportamiento anterior (con el bug). Las
tablas `files_mtime_pre_fix_*` persisten hasta que el operador las dropee.

### Verificación

```bash
cd app
php vendor/bin/phpunit tests/Unit/FilesystemTimeTest.php --no-coverage   # 6 tests
php tests/harness_files_mtime_timezone.php                               # 12 aserciones
cd .. && python3 tests/playwright_mis_archivos_fechas.py                 # E2E con jsuarez
```

El harness crea un archivo con `touch()` a un epoch fijo y compara:
round-trip DB con `FilesystemTime` (epoch correcto), control negativo
(`createFromTimestamp` sin zona → +18000 s), dry-run que no muta, apply que
corrige y snapshot, e idempotencia.

## Modal "Enlace Compartido": el campo de fecha debe nacer habilitado (2026-11-06)

**Regla**: el estado `shareForm` de `fileManager()` en
`resources/views/files/index.blade.php` DEBE incluir siempre la clave
`never_expires`. `openDetailModal()`, el reset inicial y el reset post-creación
tienen que declararla.

**Por qué**: el input usa `:disabled="shareForm.never_expires"`. Si la clave no
existe en el objeto (Alpine la evalúa a `undefined`), el atributo `disabled="disabled"`
queda aplicado y el operador no puede escribir una fecha de caducidad hasta
marcar y desmarcar "Sin vencimiento" — exactamente el síntoma reportado.

```js
// correcto en los tres sitios:
this.shareForm = { permissions: 'read', password: '', expires_at: '', never_expires: false };
```

Verificación E2E: `tests/playwright_mis_archivos_fechas.py` asserta que el input
nace habilitado, que el toggle deshabilita/rehabilita, y que una fecha
personalizada (`2026-12-20T21:29`) se persiste tal cual en `shares.expires_at`.

## Solicitud de backup de producción (change `solicitud-backup-mis-archivos`, 2026-11-06)

Submódulo de Mis Archivos: el cliente pide el material del árbol de
producción ("Producción") de una carpeta-día y recibe un enlace público de
solo lectura con 2 días de vigencia.

### Los dos árboles

| | Origen | Producción |
|---|---|---|
| Raíz | `Tcloud/Disco_{A,B,C,E,F,H,I}/…/<canal>/<DDMMYYYY>/` | `Tcloud/Disco_D/backup/<NN_Canal_BK>/<DDMMYYYY>/` |
| Storage | p. ej. `01 Caracol Tv` (id 6) | `30 Television Bk` (id 34) |
| Origen | discos locales | **NFS** `192.168.0.131:/media/difusor02/Backup_TV` (nfs4, modo `hard`) |

La producción **no la genera Tcloud**: la escribe el sistema de difusor02.
Tcloud solo la localiza y la comparte. No hay que copiar nada.

### El vínculo NO se deduce del nombre

`09 Redmas` ↔ `05_Redmas`, `05 Institucional` ↔ `22_Institucional_BK`,
`13_Telecafe_BK` y `13_Telepacifico_Bk` comparten prefijo. El vínculo se
declara en el **storage de origen**:

```sql
storage_providers.backup_storage_id   -- → id del storage raíz del backup (34)
storage_providers.backup_folder_name  -- → '01_Caracol_BK'
```

Se administra con:

```bash
cd app
php artisan backups:map-storages --root=34                 # reporte (dry-run)
php artisan backups:map-storages --root=34 --apply --yes   # escribe los pares confiables
php artisan backups:map-storages --root=34 --map=6:01_Caracol_BK --apply --yes
```

El comando solo escribe los pares con un token compartido **único** (nombre
normalizado sin el prefijo numérico ni el sufijo `BK`). El resto queda
pendiente de mapeo explícito con `--map=<storage_id>:<carpeta>`: son 21 de 28
canales con mapeo automático; los que faltan por ambigüedad de nombre
(`01_Caracol_BK`, `01_Caracol_internacional`, `02_Canal_Rcn_bk`,
`04_Canal_UNO_BK`, `14_Cosmovicion_bk`, `19_Capital_BK`, `30_Calitv`,
`51_Blu_BK`) los declara el operador.

### Invariantes del resolver (`App\Services\MisArchivos\BackupResolver`)

1. **Anclaje**: la fila del día se busca por
   `(storage_provider_id = backup_storage_id, path = '<carpeta>/<DDMMYYYY>')`.
   NUNCA por nombre entre storages: `files` tiene **dos catálogos paralelos**
   del mismo árbol (el 34 con los días recientes y el 5 `00 Discos` con días
   viejos) porque el índice UNIQUE es `(storage_provider_id, path)`.
2. **Disponibilidad EN DISCO, nunca en el catálogo**: 536 carpetas-día
   catalogadas frente a 368 en disco (168 fantasma, 31 %). Resolver desde
   `files` entregaría enlaces a carpetas que ya no existen.
3. **Contención por cadena**, sin `realpath()`: los exports NFS son `hard` y
   un `realpath()` colgado bloquea PHP-FPM.
4. **Guarda de montaje**: `MountGuard::isNetworkMountDown()`. OJO:
   `isNetworkMount()` solo reconoce el punto de montaje **exacto** y devuelve
   false para `Disco_D/backup/01_Caracol_BK/05112026`; la resolución por
   ancestro vive en `MountGuard::enclosingNetworkMount()`.
5. **El catálogo no se escribe con SQL**: si la fila del día falta, se
   materializa con `StorageSyncService::syncFolder()` (la vía canónica del
   módulo).

### El share lo crea el servicio, no `ShareController::store()`

El cliente **no** tiene permiso sobre el storage 34 (escala de privilegio
deliberada y acotada). `ShareController::store()` autoriza con `read` sobre el
`storage_provider_id` del archivo, así que la ruta normal daría 403.
**No se debilita ese endpoint**: `BackupRequestService` valida por su cuenta
(`read` sobre el storage de ORIGEN) y crea el `Share` con `permissions=read`,
`expires_at = now + config('backups.link_validity_days')` (2 días) y
`created_by = solicitante`.

El cliente **no** recibe filas en `user_storages` para el storage de backup:
el árbol de producción no aparece en su listado de storages y el acceso es
solo el enlace temporal.

### El enlace de backup lo administra Mis Archivos, no el módulo de compartidos

El share se crea con `created_by = solicitante`, así que el cliente lo
"poseía" en `/shares`. Eso abría una escalada: `PUT /shares/{id}` con
`{"expires_at": null}` convertía el enlace de 2 días al master de producción
en un enlace **permanente** (`ShareController::update()` solo autoriza por
`created_by`, y `resolveUpdateExpiry()` acepta `null`).

Por eso `ShareController` rechaza editar o borrar un enlace que tenga una
solicitud de backup (`Share::backupRequest()`), y la purga masiva los excluye
y los reporta en `protected_count` / `protected_ids`. La única vía para
desactivarlo es **revocar la solicitud** en Mis Archivos.

Si se agrega otra clase de enlace "gestionado por otro módulo", el patrón es
el mismo: una relación desde `shares` hacia su dueño y un guard en el
controller.

### Idempotencia con carrera

El invariante "un enlace vivo por (usuario, canal, día)" está respaldado por
un índice único **parcial**:

```sql
CREATE UNIQUE INDEX idx_backup_requests_unique_live
ON backup_requests (user_id, source_storage_id, day) WHERE status = 'ready';
```

Dos POST simultáneos para el mismo día no pueden mintear dos enlaces públicos:
el que pierde la carrera captura el `23505` y devuelve la solicitud que ganó.

### Caveat: el árbol de producción ya era alcanzable por el storage 5

El razonamiento de seguridad de este módulo ("el master solo se alcanza por el
enlace temporal") **no es el estado real del sistema**. El storage 5
(`00 Discos`, `base_path = Tcloud`) indexa el árbol completo, así que bajo
`Disco_D/backup%` tiene 3.150 filas, de ellas **842 carpetas-día** con
**2.278 archivos de medios reales**. El usuario `santiago` tiene `read` sobre
el storage 5.

Es exposures **preexistente** (no lo introduce este change), pero invalida la
premisa: el master de producción se puede listar y descargar hoy sin pasar
por una solicitud de backup. Decisión del operador: des-indexar
`Disco_D/backup*` del storage 5, o quitarle `read` a `santiago`, o aceptarlo
explícitamente.

### `backup_requests` es la fuente de verdad, no el share
`shares.file_id` es FK `ON DELETE CASCADE` y el árbol rota (~13 carpetas-día
rodantes): cuando la carpeta-día sale del disco, el prune borra su fila de
`files` y el share **muere solo**, dejando un 404 mudo. `backup_requests`
sobrevive y reporta el material como no disponible.

### API

| Endpoint | Notas |
|---|---|
| `GET /files/backup-requests/eligibility?file_id=` | ficha resuelta del modal |
| `GET /files/backup-requests` | historial del usuario (`{data: [...]}`) |
| `POST /files/backup-requests` | `{file_id, motivo}` → `{request, share}` |
| `DELETE /files/backup-requests/{id}` | revoca la solicitud |

**Orden de registro obligatorio**: estas rutas se declaran **antes** de
`Route::resource('files')` en `routes/web.php`, porque el resource declara
`GET /files/{file}` y ese comodín se tragaría `GET /files/backup-requests`.
No reordenar esas líneas.

### Verificación

```bash
cd app
php tests/harness_backup_requests.php   # 38 aserciones (PG + NFS reales)
php vendor/bin/phpunit tests/Unit/BackupResolverTest.php --no-coverage
php tests/harness_route_contract.php
php tests/harness_shares_module.php
```

E2E en navegador (script local, no versionado: el repo ignora `/tests/`):
`python3 tests/playwright_backup_request.py` — botón, modal, validación del
motivo, día sin backup, envío, historial, enlace público que responde 200,
revocación y cero errores de JavaScript.

### Rollback

```bash
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2
git revert <commit>            # el change va en 3 commits
cd app && php artisan migrate:rollback --step=2   # quita tabla y columnas
```

Las dos columnas y la tabla son aditivas. Si se borra `backup_requests`, los
shares ya creados siguen sirviendo hasta vencer su vigencia (son filas de
`shares`, tabla aparte).

## Administración del vínculo de backup (change `admin-backup-mapping`, 2026-11-09)

**Pantalla**: `/admin/backups`, entrada "Backup" en el sidebar (grupo
Administración). Es la superficie de ADMINISTRACIÓN para declarar qué carpeta
del árbol de producción corresponde a cada storage de origen. El cliente no la
ve: su punto de entrada sigue siendo el botón "Solicitar backup".

### Dónde vive el vínculo

`storage_providers.backup_storage_id` (FK al storage del árbol) +
`storage_providers.backup_folder_name` (un solo segmento). **NUNCA** se
deduce del nombre: los dos lados no se corresponden (`09 Redmas` ↔
`05_Redmas`, `05 Institucional` ↔ `22_Institucional_BK`, `13_Telecafe_BK` y
`13_Telepacifico_Bk` comparten prefijo).

### Fuente única de las reglas

`App\Services\MisArchivos\BackupMappingService` es el dueño del vínculo. La
UI (`Admin\BackupMappingController`) y el comando `backups:map-storages`
comparten las validaciones, para que no exista una puerta trasera por consola
con reglas más débiles.

| Método | Rol |
|---|---|
| `tree(?int $rootId, bool $fresh)` | storage raíz + carpetas de canal leídas DEL DISCO |
| `validate(int $sourceId, int $backupStorageId, string $folder)` | reglas sin escribir |
| `assign(...)` / `unassign(int $sourceId)` | escriben el par (asignar valida primero) |
| `coverage(?int $rootId)` | carpetas del árbol, mapeadas, huérfanas, vínculos inválidos |
| `candidateSources(?int $rootId)` | storages locales fuera del árbol, candidatos a origen |
| `suggestions(?int $rootId)` | ayuda visual por token compartido; NUNCA escribe |

### Reglas que la validación aplica

| Error | Regla |
|---|---|
| `invalid_folder_name` | un solo segmento: sin `/`, sin `\`, sin `..`, sin `%`, sin caracteres de control, ≤ 120 |
| `folder_not_found` | la carpeta tiene que existir **en disco** bajo el árbol |
| `folder_already_mapped` | una carpeta no puede estar asignada a dos orígenes |
| `same_storage` | el origen y el árbol no pueden ser el mismo storage |
| `source_inside_backup_tree` | un storage que ya vive dentro del árbol no se mapea |
| `backup_inside_source` | el árbol no puede estar dentro del storage de origen |
| `backup_not_local` | el árbol debe ser `kind='local'` con `base_path` |
| `mount_down` | el montaje de red está caído: no se toca el disco |

### Guarda de NFS

El árbol de producción es un export NFS en modo **hard**. Antes de cualquier
`is_dir()` se consulta `MountGuard::isNetworkMountDown()`, que resuelve el
punto de montaje MÁS ESPECÍFICO que contiene el path (`Tcloud/Disco_D`).
`MountGuard::isNetworkMount()` NO sirve aquí: solo reconoce el punto exacto y
devolvería `false` para un path profundo. La contención se verifica por
cadena, **sin `realpath()`**.

### Rutas

| Ruta | Método | Notas |
|---|---|---|
| `GET /admin/backups` | `index` | pantalla; acepta `?root=<id>` para ver otro árbol |
| `GET /admin/backups/folders` | `folders` | JSON con las carpetas del árbol; `?fresh=1` relee el disco |
| `POST /admin/backups` | `store` | declara el vínculo; `422` con el mensaje del error |
| `DELETE /admin/backups/{storage}` | `destroy` | quita el vínculo; idempotente |

Todas bajo `['auth','admin']`. El listado de carpetas se cachea 60 s en Redis
(`backup.mapping.folders.<rootId>`) porque es una lectura de NFS; `assign()` y
`unassign()` invalidan la key.

### Verificación

```bash
cd app
php tests/harness_backup_mapping.php   # contrato del módulo (servicio + HTTP real)
php tests/harness_route_contract.php   # ninguna ruta huérfana
php tests/harness_backup_requests.php  # el módulo cliente sigue funcionando
```

El harness de mapeo crea una sesión de admin real (fila en `user_sessions` +
payload en la sesión de Redis) para despachar peticiones HTTP de verdad, y
borra ambas al terminar.

### Rollback

`git revert` del commit. Sin migración: el módulo no cambia el esquema, solo
escribe las dos columnas que ya existían.

### Qué NO aparece en el módulo: personales y prensa

| Excluido | Por qué |
|---|---|
| **Personales** (`Personal - Multiarchivo`, …) | son el home de cada usuario (`/home/www/Usuarios_tcloud/<user>`): no son material de emisión ni tienen contraparte en el árbol de producción |
| **Prensa** (`/Disco_C/Prensa/…`) | material impreso (diarios y revistas), no emisión: el árbol de producción no tiene contraparte para ellos |
| **Aplicaciones** (`/Aplicaciones/…`) | scripts de emisión, documentación, tutoriales, multimedia y configuración de puntuales: es software y soporte, no material de emisión |

Las tres exclusiones viven en `BackupMappingService::candidateSources()`
(`is_personal = false` + los segmentos de ruta `Prensa` y `Aplicaciones` en
`EXCLUDED_PATH_SEGMENTS`). El listado del módulo pasó de 169 a **140** filas.

### Los que "listan el disco"

`BackupMappingService::isDiskContainer()` marca los storages cuya `base_path` es
la raíz de los discos o una carpeta de PRIMER NIVEL de un disco
(`Disco_E/RD4`, `Disco_H/Emisoras`, `Disco_H/RD6`, `Disco_E/backup`). Su
contenido son las emisoras, no el material de un canal: nunca son candidatos
a origen de un backup.

En la pantalla van **después de los ya mapeados** (orden de revisión:
primero lo declarado → luego los contenedores → luego lo que falta), con
una etiqueta "Lista el disco" y un filtro "Solo los que listan el disco".

### Encabezados ordenables y reparación de rutas

**Encabezados**: las cabeceras de la tabla son botones. Un click ordena por esa
columna (ascendente/descendente); el orden por defecto (primero lo ya
declarado) se preserva en los empates porque el sort es estable sobre esa base.

**Reparación**: un storage cuya `base_path` ya no existe es invisible para el
cliente (no lista carpetas, no hay nada que compartir). El botón "Buscar" de
esa fila llama a `GET /admin/backups/{id}/repair-candidates`, que busca la
misma carpeta en los demás discos y devuelve candidatos ORDENADOS y EXPLICADOS
(score + por qué). El operador elige y `POST /admin/backups/{id}/repair` aplica
el repunto.

`App\Services\StoragePathRepairService`:

| Método | Rol |
|---|---|
| `diskRoots()` | raíces `Disco_*` bajo `filesystems.cloud_root` |
| `index()` | índice de directorios por disco (TTL 300 s en Redis) |
| `scanFor(iterable $storages, int $limit)` | escanea un lote: reutiliza el índice una sola vez |
| `candidates(StorageProvider $storage, int $limit)` | candidatos con score y razones |
| `repair(StorageProvider $storage, string $newPath)` | valida, crea snapshot, actualiza, invalida caches |

La clave del índice incluye la raíz (`storage.path_repair.index.<hash>`): con una
clave global, un índice construido sobre otra raíz (pruebas) envenena el de
producción.

**Escaneo masivo**: el botón "Escanear rutas rotas" (visible solo cuando hay
storages con la ruta rota) llama a `GET /admin/backups/repair-scan`, que escanea
TODOS los storages con `base_path` inexistente y devuelve, para cada uno, sus
candidatos. No escribe: el operador elige y aplica con
`POST /admin/backups/{id}/repair`. El escaneo completo de 19 storages tarda
~700 ms con el índice cacheado (~11 s la primera vez, reconstruye el índice).

**Score**: +6 mismo nombre de canal · +4 mismo nombre con distinta grafía ·
+1 por token compartido (máx. 3) · +1 por carpeta padre compartida (máx. 3).
Se muestran los de score ≥ 2. Cada candidato dice si OTRO storage ya lo
declara (`claimed_by`): apuntar dos storages al mismo material es una decisión
del operador, no un efecto colateral.

**Reglas de `repair()`**: la ruta destino tiene que existir, ser directorio, estar
bajo `filesystems.cloud_root` y NO estar dentro del árbol de producción (ese
árbol es el destino del backup, no el origen). Antes de escribir crea el
snapshot `storage_providers_repair_pre_<ts>`.

**Guarda de NFS**: los exports son `hard`; un `stat()` sobre un montaje caído
deja PHP-FPM esperando. El índice se construye con `MountGuard` y el recorrido
ignora los discos con el montaje caído.

**Nota**: `filesystems.cloud_root` se lee de la config CACHEADA. Después de
cambiar `config/filesystems.php` hay que correr `php artisan config:cache`.


## Control de solicitudes de backup por cliente (change `solicitudes-backup-por-cliente`, 2026-11-20)

**Pantalla**: dentro de `/admin/backups` (Administración → Backup), la sección
"Solicitudes de backup por cliente". Antes, `/admin/backups` solo declaraba
vínculos y el único listado de solicitudes era
`BackupRequestService::listFor(User $user)` → `GET /files/backup-requests`,
filtrado por `user_id`: el administrador veía SU historial (vacío) y no sabía
quién pedía qué.

**Endpoints** (grupo `auth` + `admin`, con `throttle`):

| Ruta | Método | Notas |
|---|---|---|
| `GET /admin/backups/control` | GET | reporte por cliente: `{totales, clientes[], canales[]}` |
| `GET /admin/backups/control/clientes` | GET | clientes con solicitudes, para el selector |
| `GET /admin/backups/control/exportar` | GET | el reporte en TXT (`text/plain`, adjunto) |

Filtros: `desde`, `hasta` (sobre `created_at`), `estado`
(`todas` | `vigentes` | `expiradas` | `revocadas` | `sin_material`) y
`user_id`. Un estado fuera del vocabulario cae en `todas`.

**El estado que se reporta es el EFECTIVO**, no el de la columna: vive en
`BackupRequest::effectiveStatus()` (el modelo) y lo usan el historial del
cliente y este reporte. Una fila `ready` con el enlace vencido se reporta
`expired`; una `ready` sin share se reporta `unavailable`. El filtro por
estado se aplica sobre la columna y la vigencia, así que una fila `ready` sin
share aparece en `todas` y se reporta `unavailable` en el detalle.

**El enlace solo se expone si la solicitud está viva** (`isLive()`): estado
`ready`, `share_id` presente y vigencia no vencida. Un enlace muerto no se
muestra: no hay token que exponer.

**Es de SOLO LECTURA**: no crea, no revoca y no borra. La revocación sigue
siendo del cliente ("Revocar la solicitud en Mis Archivos es la única forma de
desactivar ese enlace"). `BackupRequestController` repite la guarda de admin
DENTRO del controller, además del middleware: si alguien mueve la ruta a otro
grupo, el reporte no queda expuesto por accidente.

**La demanda por canal** (`canales[]`) agrupa por storage de origen: es lo que
le dice al administrador qué canales se piden y, por tanto, cuáles merecen un
backup declarado.

**Verificación**:

```bash
cd app
php tests/harness_backup_control_por_cliente.php   # 57 aserciones del control
php tests/harness_backup_requests.php               # el módulo cliente sigue funcionando
php tests/harness_backup_mapping.php                # el módulo admin sigue funcionando
php tests/harness_route_contract.php                # ninguna ruta huérfana
php tests/tailwind_coverage_check.php               # clases nuevas en el CSS compilado
```

**Rollback**: `git revert` de los commits del change. Sin migración: solo
lee `backup_requests`, `users`, `storage_providers` y `shares`. El cambio de
`BackupRequestService::effectiveStatus()` es una delegación al modelo (misma
lógica), reversible con el mismo revert.


## Rendimiento del dashboard y CSS compilado (change `dashboard-perf-backup-guide`, 2026-11-18)

**Veredicto de memoria: no hay fuga por request.** 6 renders consecutivos de
`dashboard.admin` dan `usage=7.36 MB / peak=13.95 MB` idénticos y
`grep -c "Allowed memory size" laravel.log` → `0`. Lo que sí había era
**acumulación por worker sin reciclado** (35 workers de 62-69 MB con 2 d 23 h
de uptime). Se corrigió con `pm.max_requests = 500`.

### Causa dominante de la lentitud (y qué la resolvió)

| Factor | Antes | Ahora |
|---|---|---|
| `COUNT(*)+SUM(size)` sobre `files` (1,2 M filas / 2,5 GB, seq scan) **dentro del request** | 237-737 ms | 0 (se calcula en background) |
| Xdebug en `mode=develop` en PHP-FPM | `toArray()` de 196 storages: 612 ms | 69 ms |
| Tailwind Play CDN (407 KB de JIT en runtime) | FCP 424 ms · DCL 502 ms | FCP 212 ms · DCL 162 ms |
| `personalStorageId()` materializando la colección | 106 ms (122 storages) | 8 ms |
| Build warm del dashboard | 359-2607 ms | **8 ms** · 5 queries |

Medición HTTP real (`/dashboard`, sesión de `jsuarez`): **0,97 s → 0,20 s** en frío.

### Agregado de `files` en background (T5)

`App\Services\Dashboard\DashboardStatsCache` es el dueño del número:

```php
DashboardStatsCache::get(): array       // {total_files, storage_used, captured_at}
DashboardStatsCache::refresh(): array   // recalcula y publica
DashboardStatsCache::forget(): void
```

- Key: `dashboard:stats:aggregate` (TTL 7 días de respaldo).
- **Nunca** volver a meter `COUNT(*)+SUM(size)` de `files` dentro de un request:
  es el seq scan que hacía lento el dashboard. Si aparece un consumidor nuevo,
  que lea del `DashboardStatsCache`.
- Refresco: `dashboard:refresh-stats` programado cada 10 min
  (`routes/console.php`). Manual: `php artisan dashboard:refresh-stats
  [--dry-run]`.
- Si la key no existe (primer deploy, cache limpio) se calcula en línea **una
  vez**: el dashboard nunca muestra un cero inventado por falta de cache.
- Invalidación: `php artisan dashboard:clear-cache` también borra esta key.

### Xdebug retirado de PHP-FPM (T2)

`/www/server/php/84/etc/php.ini:1867` apunta el `zend_extension` a
`xdebug.so.disabled`. **CLI conserva la extensión** (`php-cli.ini`), así que
para depurar alcanza con `php -d xdebug.mode=debug ...`.

Backup de la configuración original: `/root/php84-backup-20261118/`.

Para revertir: renombrar `xdebug.so.disabled` → `xdebug.so` en la línea 1867 y
`systemctl reload php-fpm-84`.

### CSS compilado (T3) — **no volver al Play CDN**

`public/js/tailwind.js` (Play CDN) fue retirado. El CSS vive en
`public/css/app.css`, generado desde `resources/css/app.css` con
`tailwind.config.js`.

```bash
cd app
npm install          # solo la primera vez (tailwindcss 3.4.17)
npm run build        # compila public/css/app.css (minificado, ~108 KB)
npm run build:watch  # durante desarrollo de UI
php tests/tailwind_coverage_check.php   # guardarraíl obligatorio
```

**Reglas:**

1. **Toda clase nueva en Blade/PHP/JS entra sola al build** porque el escáner
   cubre `resources/views`, `app/`, `routes/` y `public/js`. Después de agregar
   UI, correr `npm run build` y commitear el `app.css` regenerado.
2. **Clases armadas por concatenación** (`'bg-' . $color`) NO las ve el
   escáner. Se declaran literales en el markup o en `safelist`
   (`tailwind.config.js`).
3. La paleta `brand` vive SOLO en `tailwind.config.js`. No volver a inyectar
   `tailwind.config = {...}` en el layout: el CDN ya no existe.
4. `php tests/tailwind_coverage_check.php` es el guardarraíl: verifica que
   cada clase estática del markup tenga su selector en el CSS compilado. Si
   falla, la UI se degrada en silencio (botones sin color, tablas sin bordes) y
   ningún test funcional lo detecta.
5. `w-13`/`h-13` **no existen** en la escala de Tailwind (no hay paso 13). Usar
   `w-[52px]` o `style` inline.

### Harness de rendimiento y memoria

```bash
cd app && php tests/harness_dashboard_perf_memory.php
```

Mide build cold/warm, queries por request, deriva de memoria en 6 renders
consecutivos, pico por request y ausencia de `Allowed memory size` en el log.
Umbrales actuales (guardarraíles, no objetivos): warm < cold, ≤ 8 queries,
deriva < 2 MB, pico < 64 MB.

### Guías interactivas — contrato

Tres tours cubren el flujo de backup. Si se agrega un módulo o partial nuevo,
**hay que extender el tour**: es el mecanismo de descubrimiento del proyecto.

| Tour | Dónde se define | Anclas |
|---|---|---|
| Mis Archivos | `startFilesTour()` en `resources/views/files/index.blade.php` | `title="Mis solicitudes de backup"`, `title="Solicitar backup"` |
| Dashboard admin | `startAdminDashboardTour()` en `resources/views/dashboard/admin.blade.php` | `data-dashboard-partial="<id>"` |
| Administración de backup | `startBackupTour()` en `resources/views/admin/backups.blade.php` | `data-backup-tour="<name>"` |

**Contrato del motor** (`public/js/interactive-tour.js`):

- `selector` puede ser string CSS o función que devuelve el elemento.
- Un selector inválido o un target ausente **no rompe el tour**: el paso se
  muestra centrado (`_resolveTarget()` atrapa la excepción). Nunca usar
  pseudo-selectores de Playwright (`:has-text`) en un tour: no son CSS.
- Los pasos condicionales usan `conditionalStep(id, step)` y el array cierra
  con `.filter(Boolean)`: un partial apagado no deja un paso muerto.

**Regla**: si un partial expone `data-dashboard-partial`, el tour del dashboard
DEBE mencionarlo. `tests/harness_dashboard_partials.php` lo verifica.

### El vínculo de backup, explicado para la Guía (S4)

Por qué solo algunos canales ofrecen "Solicitar backup": el vínculo
`storage_providers.backup_storage_id` + `backup_folder_name` **se declara**, no
se deduce del nombre (los dos lados no coinciden: `09 Redmas` ↔ `05_Redmas`).
La pantalla de administración es `/admin/backups` y su Guía lo explica paso a
paso. Hoy: **28 de 205** storages con vínculo declarado.

## Badge azul del botón "Compartir" (`share-badge-azul`, 2026-11-18)

En Mis Archivos, la columna Acciones (vista lista y vista tarjetas) pinta el
botón **Compartir** con fondo azul (`bg-blue-100` / `text-blue-600`) cuando el
archivo o carpeta **ya tiene al menos un enlace generado**; sin enlaces mantiene
su aspecto original (`bg-white hover:bg-indigo-100` en tarjetas, gris en lista).
Permite distinguir a simple vista qué ya se compartió.

### Cómo se resuelve el flag

- `FileController::annotateShareFlags()` anota `has_share_link` en **cada
  entrada del listado** (BD-first, sync, auto-scan y fs-first) con **una sola
  query `IN` sobre `shares.file_id`**. Entradas sin `id` (fs-first sin fila en
  BD) quedan en `false`.
- La anotación corre en el **path de computo, antes de cachear** el payload
  (`folder_listing:{storage}:{pid}:{gen}:{page}`). El cache hit NO se re-anota:
  la frescura la garantiza `folder_gen` (ver abajo).

### Frescura: `FileController::bumpListingGeneration(storage, parent)`

Al crear o revocar un enlace se incrementa `folder_gen:{storage}:{parent}`, la
misma invalidación O(1) que ya usan sync/repair/remap. La siguiente carga de la
carpeta cambia de key, recalcula y el badge queda correcto (antes el TTL del
listing llegaba a 86400 s). Call sites:

- `ShareController::store()` / `destroy()` — alta y revocación individual.
- `ShareController::bulkDelete()` — los pares se resuelven
  (`listingPairsFor()`) **ANTES** del delete porque `shares.file_id` es
  `ON DELETE CASCADE`.
- `BackupRequestService::create()` / `revoke()` — enlaces de solicitud de
  backup (creados por el servicio, no por `store()`).

En la vista, `generateShareLink()` / `deleteShareLink()` / `bulkDeleteShares()`
además reflejan el flag en el objeto local (`selectedFile.has_share_link`) para
que el badge cambie al instante, sin recargar.

### Semántica (supuestos del usuario, 2026-11-18)

- Cuenta **cualquier** fila en `shares` con `file_id` = la entrada, incluidos
  enlaces **vencidos** y enlaces de backup: "ya genere link" = existe historial.
- Borrar el último enlace vuelve el botón a gris.
- No se toca el TTL ni la estructura de la cache.

## Guías interactivas actualizadas (2026-12-19)

- **Grabación a demanda**: faltaba cargar `/js/interactive-tour.js` en la vista (el botón «Guía»
  no hacía nada). Ahora está incluido y la guía es role-aware (`@json($esAdmin)`): cliente ve 7
  pasos (enlace+historial derecho, ventana con calendario/futuras/duración 1-2-3h, confirmar,
  Mis grabaciones en tabla estándar, Listo); admin ve además Control por cliente, Configuración,
  Gateway de IA (valores guardados/timestamp), Patrones aprendidos y Nodos del pool. Cada paso
  con `onShow` cambia la pestaña/paso (`Alpine.$data`) y espera antes de posicionar el spotlight.
- **Solicitud Puntual**: la guía ahora abre el modal de solicitud para los pasos del formulario,
  cierra el modal y cambia a «Mis solicitudes» para el paso de historial, y oculta a los clientes
  los pasos de «Control por cliente» (admin 16 pasos, cliente 14). Selecciones por
  `[data-puntual-tour=...]` y `onShow` async soportado por `interactive-tour.js`.
- **Screenshots y estado demo (2026-12-19)**: `interactive-tour.js` soporta `step.image`
  (miniatura clicable que abre la imagen completa), `onDismiss` y cierre con `Esc`. Las guías
  muestran capturas recortadas en `public/images/guides/{grabacion,solicitud-puntual}/*.png`.
  En Grabación, los pasos de ventana/confirmar inyectan un `analisis`/`disponibilidad` demo
  (con backup y restauración al cerrar o finalizar) para que los campos estén visibles;
  «Mis grabaciones» usa historial demo si está vacío. En Puntual, el modal abre con un rango
  de 3 h para que se vean cobertura y recomendación. Las capturas usan datos demo (no exponen
  clientes reales).

## Solicitud Puntual de TV y Radio (change `solicitud-puntual-tv-radio`, 2026-11-18)

Módulo de cliente en `/solicitud-puntual` (sidebar: bajo "Compartidos"). El
cliente pide una **franja horaria** o el **día completo** de un medio que
**NO tiene asignado**, y recibe enlaces de solo lectura con 3 días de
vigencia. La pantalla de administración del catálogo es `/admin/medios`.

### El medio es un índice, no un storage

La tabla `medios` identifica un canal como par `(storage_id, subpath)`.
`subpath` vacío = el medio ES el storage; con valor = el canal cuelga de una
carpeta interna (`Antioquia/BLU` dentro de `02 Emisoras 01 Reg`).

**Regla dura: NO se crea un `storage_providers` por sub-canal.** El cron
`storage:sync --all` (cada 15 min) recorre el árbol FÍSICO del storage
contenedor y volvería a catalogar sus filas bajo el contenedor: duplicación
de `files` y navegación BD-first huérfana. Precedente: el change de backup
ya descartó ese patrón. Si un sub-canal tiene storage propio (56 de 122),
el medio se declara sobre **ese** storage (`MedioCatalogService::resolveTarget()`).

### El módulo es el COMPLEMENTO de lo asignado

`MedioCatalogService::availableFor()` devuelve los medios que el usuario no
tiene. Un medio cuenta como asignado si el usuario tiene lectura sobre su
storage **o sobre cualquier ancestro** por ruta física (`isAssignedTo()`).
Lo asignado NO aparece en el módulo: para eso está Mis Archivos.

`POST /solicitud-puntual` revalida las tres reglas (activo, no asignado, no
árbol de producción): un POST directo no puede saltarse el filtro del
catálogo.

### La cobertura NO es una rejilla rígida

La cadencia de emisión real **no es uniforme** (medido 2026-11-18):

```
  01 Caracol Tv             15 min, desfase +13 s
  Caracol Radio Bogotá      15 min con saltos de hasta 17 min
  Antioquia/BLU (regional)  ~14 min IRREGULAR (13:59 / 14:01 / 14:00)
  producción (NFS)          20 min   <-- otro maestro, no es fuente
```

`PuntualResolver::coverage()` calcula el conjunto **mínimo de intervalos**
que cubre el rango (voraz), que es la pregunta física ("¿hay material que
cubra cada instante?"). La tolerancia de borde (60 s) hace que el desfase
del grabador no cuente como hueco. El paso (`deriveStep()`) es la **mediana**
de los deltas entre inicios consecutivos: la moda se rompe con las pausas de
programación.

El anclaje del material es el **nombre** del archivo (`_DDMMYYYY_HHMMSS.ext`),
no el `path`: conviven dos formatos de `path` (relativo al `base_path` y
legacy relativo a la raíz Tcloud) y tres layouts físicos. El `parent_id` no
sirve: hay filas planas con `parent_id` nulo.

### Entrega por franja y por día

```
  MODO FRANJA                          MODO DÍA
  1 enlace por archivo exacto          1 enlace sobre la carpeta del día
  N tokens, N vencimientos             1 token, 1 vencimiento
```

**En modo franja NUNCA un enlace a la carpeta del día**: esa carpeta tiene
las 96 capturas del día (18 GB en TV) y el cliente pidió una hora.

Por encima de `puntual.umbral_dia_minutos` (120) la interfaz recomienda el
día: una franja de 2 h 30 son 8-10 enlaces que vencen por separado.

### La solicitud es la fuente de verdad, no el share

`shares.file_id` es FK `ON DELETE CASCADE`: cuando el prune borra la fila de
`files`, el share muere solo. `solicitud_puntual_item` guarda el **snapshot**
de nombre, ruta y bytes, así que el control contable sobrevive al prune.

Los enlaces de un flujo de solicitud (backup **o** puntual) están protegidos:
`ShareController::isRequestManaged()` los excluye de editar, borrar y de la
purga masiva. La vía para desactivarlos es revocar la solicitud.

### Reglas de seguridad (verificadas por verificador independiente)

- La ficha de cobertura **NO** devuelve `file_id` ni `path`: son el oráculo
  que convierte un id adivinable en la ruta confirmada de material no
  asignado. La interfaz solo usa instante, nombre y tamaño.
- `MediaPreviewController` comprueba el mismo permiso que
  `FileController::preview()` (admin, lectura sobre el storage, o el dueño).
  Sin esto, la vigencia de 3 días y la revocación eran decorativas.
- El **árbol de producción** (`Disco_D/backup`) no es fuente ni es pedible:
  es un maestro distinto (otra bitrate, grilla de 20 min, 13 días, NFS
  `hard`). Se excluye por `config('backups.root_storage_id')` o, si no está
  declarada, por el `backup_storage_id` de los canales mapeados.
- `estimate()` es de **solo lectura**: no materializa el catálogo. Si el día
  está en disco pero sin indexar, lo dice (`material_no_indexado`) y la
  materialización ocurre al confirmar.
- Las rutas del módulo llevan `throttle`.

### Materialización bajo demanda

El catálogo puede estar **atrasado** respecto del disco (el storage 49 tenía
indexados los días hasta septiembre para `Antioquia/BLU` con 48 días en
disco). `PuntualResolver::materializeDay()` lo pone al día por la vía
canónica (`StorageSyncService::syncFolder`, un nivel por llamada: carpeta del
medio → carpeta-día → archivos). Nunca SQL inline: Mis Archivos es el único
escritor de `files`.
### Verificación

```bash
cd app
php tests/harness_share_badge.php      # 26 aserciones (flag, bump, cache, bulk, fs-first)
php tests/tailwind_coverage_check.php   # las clases azules en public/css/app.css
php tests/harness_route_contract.php
php tests/harness_shares_module.php
```

**Rollback**: `git revert` del commit. Sin migración ni estado persistente
(los bump de `folder_gen` son degradables).
php tests/harness_solicitud_puntual.php        # 46 aserciones
php vendor/bin/phpunit tests/Unit/PuntualResolverTest.php --no-coverage
php tests/harness_route_contract.php           # 312 rutas, 0 huérfanas
php tests/harness_shares_module.php            # guard de compartidos
php tests/tailwind_coverage_check.php
```

Comandos: `medios:bootstrap` (siembra los canales planos) y
`medios:remapear --todos` (da de alta los sub-canales de los contenedores
Emisoras 01/02/03/04). Los dos son informe por defecto y escriben solo con
`--apply --yes`. La UI y la consola comparten `MedioCatalogService`.

## La ventana del panel "Control por cliente" (change `solicitud-puntual-control-ventana`, 2026-12-02)

La pestaña "Control por cliente" (`/solicitud-puntual/control`, solo admin)
**NO muestra todo el registro**: mira una VENTANA.

### Por qué

El reporte agregado por cliente con `items.share` eager-loaded para todas las
solicitudes hace que el payload crezca con el histórico. Con 3 años de
registro la pantalla deja de ser usable. Antes el panel no tenía ventana
ninguna: los dos campos de fecha nacían vacíos y eso significaba "todo".

### La precedencia (en `PuntualReportService::resolverVentana()`)

```
fechas explícitas (desde/hasta)  >  preset  >  ventana por defecto (45 días)
```

- `puntual.control.default_days` = **45** (`PUNTUAL_CONTROL_DEFAULT_DAYS`).
  45 días cubre la retención del catálogo de material (~48 días).
- `puntual.control.period_presets`: `45d` · `3m` · `6m` · `1a` · `todo`.
  `todo` = sin filtro de fecha. Un preset **desconocido** cae a la ventana por
  defecto (vocabulario cerrado: nunca se ignora en silencio).
- La ventana se resuelve SIEMPRE en el servidor: el JSON y el TXT exportado
  usan la misma, así que el archivo que se archiva corresponde a lo que se ve
  en pantalla.

### El testigo de cobertura

La respuesta lleva `cobertura` con el alcance del **REGISTRO COMPLETO**
(`registro_desde`, `registro_hasta`, `solicitudes_totales`) y el del período
(`solicitudes_periodo`). La interfaz lo muestra arriba:

```
Registro completo: 14/10/2026 → 27/11/2026 · 17 solicitudes en total · Mostrando: los últimos 45 días (por defecto)
```

Es el mismo patrón del testigo de cobertura del módulo de Soporte
(`coverageFor()`): informar es mejor que bloquear.

### El detalle se acota, los agregados NO

| | |
|---|---|
| Totales (solicitudes, minutos, archivos, bytes) | **exactos** sobre todo el período: son los que se cobran |
| Detalle por cliente | acotado a `puntual.control.max_detalle_por_cliente` (50) |

El payload lo declara (`detalle_total`, `detalle_mostrado`,
`detalle_completo`) y la interfaz avisa en ámbar. El TXT exportado **no se
acota** (`detalle_limite => 0`): es una descarga, no un payload de navegador.

Los `items` (y sus `shares`) se cargan en una **segunda consulta acotada** a
las solicitudes cuyo detalle se devuelve. Eager-loadearlos para todas las del
período es justo lo que se quería evitar.

### Índice

`idx_solicitud_puntual_fecha` (migración `2026_12_02_090000`). Antes el
filtro por período no tenía índice que lo sirviera: `(medio_id, fecha)`
obliga a recorrer el índice entero (medido con 60.000 filas: costo 1024 vs
691 del dedicado). El filtro usa comparación de rango directo
(`fecha >= ? AND fecha <= ?`), no `whereDate()`.

### Verificación

```bash
cd app
php tests/harness_solicitud_puntual.php    # ventana, presets, testigo, truncado, índice
php tests/harness_route_contract.php
php tests/tailwind_coverage_check.php
```

### Rollback

`git revert` de los commits del change + `php artisan migrate:rollback --step=1`
(quita el índice). Sin estado persistente: la ventana es una regla de
configuración, no un dato.

## Catálogo de medios: TV, Radio y Prensa (change `catalogo-medios-tv-radio-prensa`, 2026-11-20)

El módulo de administración `/admin/medios` se llama **"Catálogo de medios"**
(antes "Medios", y "Medios de TV y Radio" en el título). La URL NO cambia:
`data-nav-path="/admin/medios"` es el ancla que marca la sección activa.

### Las tres familias

`medios.media_kind` admite `tv`, `radio` y **`prensa`**. La migración
`2026_11_20_120000_allow_prensa_media_kind_in_medios` rehace el `CHECK` de la
base; es reversible y su `down()` **falla de forma segura** si quedan medios
de prensa (el `CHECK` no los admite y la transacción revierte el `DROP`).

### La prensa se cataloga pero NO se solicita

**Regla dura**: la prensa se ve y se mapea en administración, pero no existe
para el cliente. El motivo es estructural, no una preferencia: la entrega
por franja se valida contra una grilla de slots derivada del instante del
nombre del archivo (`_DDMMYYYY_HHMMSS`), y el material de prensa se fecha a
nivel de DÍA —un PDF o una carpeta de día—. "Media hora del Espectador del
martes" no existe como unidad.

`Medio::KINDS_SOLICITABLES` (tv, radio) es la lista; `Medio::scopeSolicitables()`
la aplica. **El filtro va ANTES de la excepción del admin** en
`MedioCatalogService::availableFor()`: el admin ve el catálogo COMPLETO de
lo solicitable, y la prensa no está en él.

**Las CUATRO vías que aceptan un `medio_id` deben aplicar el guard**:

| Vía | Guard |
|---|---|
| `GET /solicitud-puntual/catalogo` | `availableFor()` → `scopeSolicitables()` |
| `GET /solicitud-puntual/estimate` | `PuntualRequestService::estimate()` → `assertSolicitable()` |
| `GET /solicitud-puntual/dias` | `assertMedioSolicitable()` (público, en el servicio) |
| `POST /solicitud-puntual` | `PuntualRequestService::create()` → `assertSolicitable()` |

La ficha y el listado de días son **oráculos**: aunque no devuelvan el
`file_id` ni la ruta física, el instante, el nombre y el tamaño confirman que
el material existe, y el `medio_id` se puede adivinar. Un endpoint nuevo que
acepte un medio y lea material SIN pasar por el guard es una fuga.

### La detección: el contenido manda

El tipo se deduce de la extensión de un archivo real, leyendo el disco:

| Extensión | Tipo |
|---|---|
| `mp4 mkv avi mov m4v webm mpg mpeg ts m2ts` | `tv` |
| `mp3 m4a aac wav flac ogg oga opus wma amr` | `radio` |
| `pdf jpg jpeg png txt doc docx` | `prensa` |

El muestreo recorre **tres niveles**: los archivos de las carpetas-día, un
nivel dentro de la carpeta-día (el material de prensa escaneada:
`pdf_paginas_ocr/01.pdf`) y los archivos sueltos de la raíz del outlet (la
prensa sin carpeta-día: `Opinion_20261118.pdf`). El nivel 1 se consulta
primero para no cambiar el comportamiento de TV y radio.

Una carpeta es un medio si tiene carpetas-día **O** documentos sueltos en la
raíz. **Las rutas bajo `Aplicaciones` quedan excluidas**: ahí viven los
scripts, la documentación y la configuración de los puntuales.

**Los archivos ocultos se ignoran.** Un rsync en curso deja `.fuse_hidden*`
en el directorio, y `pathinfo` de ese nombre devuelve una extensión de adorno
(`fuse_hidden00030577000000a9`) que no corresponde a ningún formato: dos
canales perdían su material y caían al fallback del mime.

### Una carpeta física, una identidad

`MedioCatalogService::resolveTarget()` reconoce el storage que **CONTIENE**
la ruta, no solo el que coincide exactamente (`findByNormalizedPath()` hace
coincidencia exacta de `physical_path_normalized`). Sin eso, `Revista/Semana`
visto desde la raíz `Disco_C/Prensa` y `Semana` visto desde la raíz
`Revista` serían dos medios para la misma carpeta.

El escaneo de una raíz **no desciende** en un subárbol que cubre otro
mecanismo (otro contenedor o el bootstrap de canales planos). Un canal con
storage propio pero SIN material NO se salta: nadie más lo propone.

### Las raíces por mapear

La pantalla lista **raíces**, no solo contenedores:

- el **CONTENEDOR** declarado (`folder_layout = grouped_by_subfolder`): su
  subárbol lo recorre el escaneo de contenedor;
- la **RAÍZ DERIVADA**: el directorio que agrupa a los canales planos de una
  familia (`Disco_C/television`, `Disco_C/Prensa`…). **No se crea un storage
  para una raíz derivada**: indexar el árbol completo de TV en `files` añadiría
  ~402.000 filas para obtener una lista que el bootstrap ya produce.

Los canales con material pero **sin storage** (`Canal_Congreso`,
`Telemedillin`, `tv_Siglo_01` en `Disco_I/television`; `El_Diario`, `Patria`,
`QHB_Cali`, `QHB_Pereira` en `Disco_C/Prensa`) se reportan como huérfanos con
su path exacto. El sistema **NO los crea**: sin storage no hay dónde
anclarlos, y quién ve un storage nuevo es una decisión de negocio.

### Una ruta que existe pero NO entra en la cobertura

`tv_Siglo_01` (`Disco_I/television`) es un **grabador flexible**: el grabador
lo escribe (`canales.codigo = 'tv_siglo_01'`, activo) pero su material no
entra en la cobertura del catálogo.

Su storage existe con **`enabled = false`**. Esa es la marca de "ruta
conocida y gestionada, pero fuera del catálogo":

- el escaneo de raíz lo ve como storage, así que **deja de reportarlo como
  huérfano** (`storagePathIndex()` incluye los deshabilitados);
- `flatChannelStorages()` exige `enabled = true`, así que **no se propone
  como medio** ni entra al bootstrap;
- el cron `storage:sync` exige `enabled = true`, así que **no se indexa**;
- `MedioCatalogService::declare()` rechaza declararlo, así que **no hay medio**.

La alternativa sería una lista de exclusión por ruta en la config, pero el
storage deshabilitado deja constancia de la decisión en `/admin/storages` y no
necesita tocar código.

### Limpieza de una carpeta de grabación huérfana

`Disco_I/television/Telemedillin` (con doble L) era una captura puntual del
16-nov que quedó en una carpeta mal escrita: ningún canal del grabador
apuntaba ahí, no estaba indexada en `files` y sus archivos no coincidían con
los del canal real (`Telemedellin/`, storage 21). Se borró: 7,4 GB liberados,
el canal real intacto.

**Antes de borrar una carpeta de grabación** hay que verificar cuatro cosas,
en este orden (los nombres casi idénticos son la trampa):

```bash
# 1. ¿Algún canal del grabador apunta a esa ruta?
PGPASSWORD=... psql -h 192.168.0.138 -p 5433 -U grabador_app -d tcloud \
  -c "SELECT codigo, activo, ruta_descarga FROM canales WHERE ruta_descarga ILIKE '%<carpeta>%';"

# 2. ¿Se sigue escribiendo? (la mtime del archivo más reciente)
find <carpeta> -type f -printf '%T@ %p\n' | sort -rn | head -1

# 3. ¿Está indexada en Tcloud?
PGPASSWORD=cloud123 psql -h 127.0.0.1 -U cloud -d tcloudstorage \
  -c "SELECT storage_provider_id, count(*) FROM files WHERE path LIKE '%<carpeta>%' GROUP BY 1;"

# 4. ¿Los archivos coinciden con los del canal real?
comm -12 <(ls -1 <carpeta>/<dia> | sort) <(ls -1 <canal_real>/<dia> | sort) | wc -l
```

El escaneo de disco cuesta ~1,5 s, así que las raíces se cachean 60 s
(`medios:roots`) y se invalidan al declarar, editar o dar de baja un medio.

### El rendimiento de la pantalla (2026-11-20)

**La pantalla no debe tocar el disco.** Es una pantalla de administración:
se abre pocas veces y el material casi no cambia. El escaneo de las raíces
recorre el disco de los contenedores de medios, y **dos de ellos están en
montajes NFS `hard`** (`Disco_E/RD4` y `Disco_H/Emisoras`): ahí un
`scandir()` no falla, ESPERA.

Medido contra el sitio real (60 peticiones):

| | antes | después |
|---|---|---|
| mediana | 163 ms | **153 ms** |
| p99 | — | **201 ms** |
| **máximo** | **8.839 ms** | **319 ms** |
| consultas por carga | **467** | **10** |

Los 8,8 s eran el escaneo en frío cayendo en un TTL de 60 s: cada minuto
alguna visita pagaba el escaneo completo, y si el NFS estaba lento, la
pantalla se quedaba colgada.

**La cache está partida en dos**, y esa es la clave:

- el **ESCANEO** (qué outlets hay en disco, de qué familia, qué carpetas
  quedan huérfanas) va cacheado en `medios:roots:scan` con TTL de 30
  minutos. Es lo caro y lo que no cambia;
- los **CONTEO** (cuántos declarados, cuántos pendientes) se calculan
  FRESCOS contra la tabla `medios`, que es una consulta de milisegundos. Así
  el número que ve el operador nunca está viejo, aunque el escaneo sí.

**El escaneo no se hace en el request.** Lo calcula el comando
`medios:refresh-roots` en background:

```bash
cd app
php artisan medios:refresh-roots            # publica la cache
php artisan medios:refresh-roots --dry-run  # el informe, sin escribir
```

Está en dos lugares, porque no todos los hosts corren el scheduler de
Laravel:

- `Schedule::command('medios:refresh-roots')->everyFifteenMinutes()` en
  `routes/console.php`;
- un cron del sistema: `/www/server/cron/tcloud_medios_refresh_roots.sh`
  (cada 15 min, como `www`).

**Los N+1 que se corrigieron** (467 consultas → 10):

- `resolveTarget()` consultaba `findByNormalizedPath()` por cada outlet
  (158 consultas). Ahora usa el índice de storages por ruta, que se arma una
  vez. El índice es EQUIVALENTE a `findByNormalizedPath()`: mismo `kind`,
  mismo filtro de `duplicate_of_storage_id` y, cuando hay varios storages
  con la misma ruta, gana el de MENOR `id`. **Sin el `orderBy` el
  resultado dependía del plan de PostgreSQL** (AGENTS.md, invariante de
  `files.owner_id`).
- `StorageProvider::find()` dentro de bucles (294 consultas) → un mapa de
  storages por id.
- `declaredTargets()` se llamaba 14 veces por carga → se memoiza.

**El nombre propuesto de un outlet ya declarado no se recalcula.** Saliría
de leer un archivo del canal (el prefijo del nombre: `06_blu_medellin`), que
es un recorrido de disco; si el outlet ya está declarado, el nombre está en
la base de datos y se usa ese.

**Declarar un medio NO invalida la cache.** El escaneo es lo que hay en
DISCO, no lo que está declarado; los pendientes se calculan frescos. Antes
esa invalidación obligaba a reescanar tras cada declaración.

### Comandos

```bash
cd app
php artisan medios:bootstrap              # informe de los canales planos (TV, radio y prensa)
php artisan medios:bootstrap --apply --yes
php artisan medios:remapear --storage=37  # informe de un contenedor
php artisan medios:remapear --todos --apply --yes
```

### Verificación

```bash
cd app
php tests/harness_catalogo_medios_prensa.php   # detección, blindaje, raíces y pantalla
php tests/harness_solicitud_puntual.php        # el flujo del cliente sigue igual
php tests/harness_route_contract.php
php tests/tailwind_coverage_check.php
```

### Lo que NO cubre este change

- **La entrega de prensa al cliente**: es otro change (modo día completo).
- **La variante `corto`** (`Disco_B/television/corto/Canal_Rcn_C`): graba con
  `_YYMMDD_HHMMSS` a 5 min, nomenclatura que el parser de slots no entiende.
- **Los storages duplicados**: hay 5 rutas con dos filas de
  `storage_providers` (4 de radio y 1 de `Aplicaciones`), preexisting desde
  2026-11-18. Cada una tiene dos medios con nombres distintos para el mismo
  material físico. Se resuelven con el merge (`duplicate_of_storage_id`), no
  con este change.
- **La región de los medios de radio**: hay 8 radios con `region = 'Bogotá'`
  que en realidad son regionales (Tropicana Pasto, Popayan, Pereira…).
## Módulo de Soporte y Tiempos de Respuesta (`soporte-tiempos-respuesta`, 2026-11-26)

Módulo `/soporte` (cliente) + `/admin/soporte` (asignaciones). Mide **cuánto se tarda
en entregar el material** de una novedad reportada por WhatsApp, con evidencia
auditable de Tcloud.

### La costura: espejo, no proxy

```
Sistema_ticket_Tcloud (192.168.0.118:8080, FastAPI + SQLite)
        │  GET /api/v1/*  con X-API-Key   (SOLO LECTURA)
        ▼
soporte:sync  ──►  tablas tk_* en PostgreSQL  ──►  /soporte (todas las pantallas)
```

**Regla**: ningún request del módulo habla con el microservicio. La única excepción
es `GET /soporte/sync-status`, que sólo un admin puede pedir.

### Comandos

```bash
cd app
php artisan soporte:sync                    # incremental por huella (~1,2 s sin cambios)
php artisan soporte:sync --full             # ignora la huella (~8,5 s medidos)
php artisan soporte:sync --dry-run          # informa sin escribir
php artisan soporte:recompute-clocks        # recalcula los 3 relojes
php artisan soporte:recompute-clocks --client=punto-cardinal --from=2026-11-01
```

Scheduler: `soporte:sync` cada 15 min (`routes/console.php`), `withoutOverlapping(14)`.

### Botón «Actualizar datos» del tablero (recálculo manual, solo admin)

El cron hace `soporte:sync` cada 15 min pero **NO** recalcula relojes
(`soporte:recompute-clocks` es manual). El tablero del admin tiene un botón
**«Actualizar datos»** (junto al rango de fechas, `x-show="isAdmin"`) que
encadena ambas cosas en el servidor, en background:

```
POST /soporte/recompute            → 202 {runId}   (admin + throttle:10,1)
GET  /soporte/recompute/{runId}    → polling cada 2 s → done | error | running
```

- El comando lanzado es `soporte:sync [--full] ; soporte:recompute-clocks`,
  con `;` y no `&&`: el recálculo trabaja sobre el espejo LOCAL, así que con
  el origen caído sigue siendo válido. El marcador `ok` se escribe sólo si
  `recompute-clocks` salió 0 (señal de `done`); con `end` del wrapper y sin
  `ok` el run cierra en `error`. Ambos marcadores llevan el runId
  (`[soporte-recompute:<runId>] …`), así que corridas concurrentes no se
  confunden.
- El polling cierra el run leyendo esos dos logs
  (`storage/logs/soporte-recompute.log` y `/tmp/kilo_artisan_bg.log`), sin
  proceso que monitorear. Un runId desconocido responde 404.
- Al terminar `done`, la UI recarga el tablero (y reportes/bandeja/sync si
  ya estaban abiertos): la mediana de entrega se lee de `tk_ticket_clock` en
  el request (sin cache), y los agregados de reportes se invalidan con
  `last_ok_at` del espejo.
- Doble guarda: middleware `admin` + `isAdmin()` dentro del controller
  (patrón de `/soporte/control`).

**Por qué el operador lo pide**: la mediana de entrega puede quedar
inflada si los relojes se calcularon antes de que existieran tokens/mapeos
nuevos; este botón permite forzar el recálculo sin entrar a la terminal.
La evidencia sigue mandando: un ticket sin enlace citado queda con
`delivery_at = null` («sin evidencia»), nunca entra en la mediana.

### Pulso del período: el veredicto en una tarjeta

`App\Services\Soporte\MonthPulseService::compute($from, $to, $codes)` — la
primera tarjeta del tablero (`dashboard.pulse`): semáforo (good/warn/bad/none)
+ 6 señales con su variación vs. la ventana anterior inmediata de MISMA
longitud en días + lectura en una frase. Responde «¿cómo estuvo?» sin leer
la minucia.

- Siempre **sin avisos de prensa**; la efectividad usa la misma base que los
  reportes (`total − informativo`); los estados **particionan** el total.
- La ventana anterior sólo es comparable si cabe **entera en la cobertura
  registrada** (`prev_available=false` + deltas `null` si no; nunca inventa
  una comparación contra datos que no existen).
- Toda mediana declara su cobertura junto al número; `null` = sin medición.
- Cache con clave por `last_ok_at` (TTL 300 s): un sync o el botón
  «Actualizar datos» la invalidan.
- Umbrales del semáforo: **rojo** si efectividad < 70 %, o sin solución >
  15 %, o en revisión > 10 %; **verde** si efectividad ≥ 90 % y sin
  «en revisión» y sin solución ≤ 5 %; resto **ámbar**.

Verificación: sección 9 de `tests/harness_soporte_module.php` (12
aserciones: shape, partición de estados, coherencia con los totales,
período vacío, segmento de cliente y el guarda de cobertura).

### Los tres relojes, y por qué sólo uno sirve

| Reloj | Fuente | Confianza | Uso |
|---|---|---|---|
| Acuse | 2.º mensaje del hilo | **baja** | Se muestra rotulado "estimado". Nunca es el indicador. |
| **Entrega** | `shares.created_at` del enlace citado en el chat | **alta** | **Indicador principal** del módulo. |
| Cierre | `tk_changes` → estado terminal | media | Mide **curación**, no atención. `closed_is_batch` lo señala. |

**Por qué no se usa `tickets.first_response_seconds` del origen**: verificado sobre
sus datos — 925 tickets lo tienen con CERO mensajes salientes; 439 de 1.854
"outbound" son eco del inbound (mismo texto, mismo minuto); `messages.sender` es
nulo en las 14.242 filas. Se muestra, pero rotulado como valor del sistema de
origen.

**Cobertura medida**: 99 de 1.686 tickets tienen entrega verificable (5,9 %). No es
un bug: los enlaces se crean fuera de Tcloud y sólo 145 de 384 tokens citados
existen en `shares`. La cifra agregada **siempre** declara su cobertura.

### Habilitación = mapeo (`tk_client_user`)

No hay flag de módulo en `users`. La existencia de una fila con `enabled=true` **es**
el acceso.

```
user_id  → users.id      identidad (rename-safe)
remote_code → 'punto-cardinal'   string estable, NO el id numérico del SQLite
enabled  → true/false
note     → obligatoria al crear
```

**El nombre visible es `users.username`**, no `tk_clients.name`. Renombrar un usuario
no rompe su acceso ni sus tickets.

**Bypass de admin: deliberado.** `EnsureMisAvisosEnabled` NO lo tiene, y por eso
`santiago` (admin con `enabled=0`) hoy queda fuera de Mis Avisos. `EnsureSoporteEnabled`
sí lo tiene: un admin necesita `/admin/soporte` para configurar el módulo de los demás.

### Muro de tenant vs lente de canal

| | Qué es | Puede vaciar el listado |
|---|---|---|
| **Muro** (`TenantScopeService`) | `user_id → remote_code → chats → tickets` | **No** (es el alcance, siempre aplica) |
| **Lente** (`ChannelLensService`) | `medio → storage → user_storages` | **No**: un medio sin vínculo sigue visible |

Un `?client=` ajeno responde **403**, nunca una lista vacía (una lista vacía oculta
el intento y hace imposible diagnosticar un mapeo mal declarado).

### Trampas conocidas

- **`/admin/chats` NO devuelve `client_id`** (8 de 8 en `None`). El mapeo chat→cliente
  sale de **`/catalog.consultas`**. Usar `/admin/chats` deja todos los tickets sin dueño.
- **`tk_chats.press_dominant` está mal medido**: "Punto solicitudes" lo tiene en `true`
  pero sólo 3 de sus 526 tickets son avisos de prensa. Excluir el chat completo borraba
  523 tickets legítimos. Se excluye **`tk_tickets.is_press_notice`** (por ticket).
- **`clients.code` NO es editable** por su API (`admin.py:93` sólo permite name/description/color).
  El nombre se iguala con la etiqueta (`users.username`), no renombrando el remoto.
- **`tk_changes` no expone id**: se compone una clave sintética de 15 hex del hash
  `(ticket_id, field, created_at, new_value)`. 16 hex desborda a float y PostgreSQL
  rechaza la representación científica.
- **Los 127 tickets semilla** (`chat_id IS NULL`, mar–ago) son sólo de admin.
- **Índice `users_username_lower_unique`**: `users.username` es la etiqueta canónica del
  cliente; el índice case-sensitive permitía `'Punto'` y `'punto'` y el login
  (`LOWER(username) = ?` sin `ORDER BY`) elegía uno al azar.

### Cortes de período y "testigo" de cobertura

El tablero y los reportes comparten **cinco cortes** (`config/soporte.period_presets`):
`1m`, `3m`, `6m`, `12m`, `all`. Son **meses calendario**, no días móviles:
"últimos 3 meses" empieza el día 1 del mes de hace 3.

**Prioridad**: `from`/`to` explícitos > `preset` > preset por defecto (`3m`).

**El rango se ajusta a la cobertura real del alcance.** Si el cliente sólo tiene
6 meses de datos y se pide `12m`, el servidor devuelve esos 6 meses y marca
`period.clamped = true`; la interfaz muestra *"se ajustó al inicio del registro"*.
Un botón que pide más historia de la que existe se marca con un punto, pero **no
se deshabilita**: informar es mejor que bloquear.

**El testigo** (`coverageFor()`) dice desde cuándo hay registro para ESE alcance,
no para el rango pedido:

```
Registro disponible: 26/06/2026 → 26/11/2026 · 6 meses de registro · Mostrando: Últimos 3 meses
```

Sin ese dato, un botón de "último año" sobre un cliente de 2 meses parece roto
en vez de vacío.

`coverageFor()` acepta `?array $codes` y `['*']` es admin. La cobertura por
cliente (`per_client`) sólo se calcula para admin: es la vista global.

### Orden de los encabezados (listado de tickets)

El orden va al **servidor** (`?sort=&dir=`), no al navegador: la lista está
paginada, así que ordenar sólo la página visible repetiría y omitiría filas al
cambiar de página.

| Regla | Por qué |
|---|---|
| `sort` es una **clave de lista blanca** (`code`, `fecha`, `medium`, `client`, `state`, `delivery`), validada con `in:` | aceptar el nombre de columna del cliente sería inyección SQL por otra vía |
| **Desempate por `t.id`** siempre | sin clave única, dos filas con la misma fecha se intercambian entre páginas |
| **`NULLS LAST`** en todos los campos | PostgreSQL pone NULL *primero* en DESC: sin esto, ordenar por fecha descendente mostraba los 7 tickets sin fecha arriba |
| Al reordenar, volver a la página 1 | la fila que estabas viendo ya no está en el mismo lugar |
| **«Entrega» ordena por `delivery_at - fecha`** (duración), NO por `delivery_at` | la columna muestra "cuánto se demoró"; ordenar por fecha absoluta ponía arriba los enlaces más recientes (~2 h) y dejaba abajo los más lentos (140 h). DESC = más demorado primero |

Verificado con 1.686 tickets: ascendente y descendente cubren el mismo
conjunto, sin duplicados.

### Segmentación por cliente (sólo admin)

El admin ve el **global** por defecto y puede **segmentar** por cliente en las
tres pestañas. Un cliente común nunca ve el selector: su alcance ya está
acotado en el servidor y pedir otro cliente le da **403**.

| Pestaña | Endpoint | Parámetro | Efecto |
|---|---|---|---|
| Tablero | `/soporte/tablero` | `?client=` | totales, `by_client`, `by_channel` acotados |
| Tickets | `/soporte/tickets` | `?client=` y `?preset=` | listado y corte acotados |
| Reportes | `/soporte/reportes` | `?client=` y `?preset=` | serie, tendencia, mezcla, medios y margen acotados |

`onClientChange()` en la vista recarga las tres: el operador elige el cliente
**una vez**. `period.client` declara el segmento activo, y el testigo de
cobertura se recalcula para ese cliente (un cliente con 1 día de datos y un
botón "último año" muestra su único día, no un año vacío).

**Throttle**: las rutas de lectura del módulo están en 120 req/min. El harness
usa una IP propia por corrida (`REMOTE_ADDR` sintética) porque el throttle de
Laravel agrupa por IP y dos ejecuciones seguidas agotaban la ventana.

### Gráficos y reportes

Los gráficos son **SVG generados en el servidor** (`App\Services\Soporte\Charts\SvgCharts`),
no una librería JS. El proyecto no tiene Chart.js/ApexCharts y no hace falta: el
servidor ya tiene los datos agregados y emite ~15 KB de SVG contra 200-400 KB de
JS que el navegador parsearía en cada carga. El microservicio original hace lo
mismo (`app/web/charts.py`).

`GET /soporte/reportes` calcula todo **localmente**. No se proxya a
`/api/v1/metrics/*` porque:

| | Origen | Local |
|---|---|---|
| Latencia | 876-939 ms | **7 ms** en cache caliente, 76 ms frío |
| Reloj | `first_response_seconds` (heurística de texto) | **entrega verificada** por `shares` |
| Filtro por canal | no | sí |
| Origen caído | no funciona | sí |

**Trampa corregida**: la etiqueta del total sobre cada barra debe usar `base`
(tickets de soporte), no `total` (que incluye avisos de prensa). Con `total`, en
2026-11 la etiqueta decía 228 mientras la barra sumaba 185.

**Trampa de SQL**: `whereIn(DB::raw("to_char(fecha, 'YYYY-MM')"), ...)` impide
usar el índice de `fecha`. Usar `whereBetween('fecha', [...])` con el rango de
los meses.

**Escapado obligatorio**: los nombres de medio y los textos vienen del chat de
WhatsApp. `SvgCharts::e()` los escapa; el harness verifica que no haya XSS.

Base del margen de pérdida: `config('soporte.channels_total')` (250),
`capture_hours` (24) y `capture_interval_minutes` (15). Son **configuración**,
no datos medidos, y replican lo que el origen lee de `settings.channels_total`.

### Verificación

```bash
cd app
php tests/harness_soporte_module.php      # 180 aserciones: scope, espejo, relojes, gráficos, presets, segmentación, corrección, orden, HTTP
php tests/harness_route_contract.php      # ninguna ruta huérfana
php tests/harness_shares_module.php       # el módulo de compartidos sigue igual
php tests/tailwind_coverage_check.php     # clases nuevas en el CSS compilado
```

### Rollback

```bash
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2
git revert <commit>
cd app && php artisan migrate:rollback --step=3   # tk_*, tk_client_user, índice LOWER(username)
systemctl reload php84-php-fpm
```

Todas las migraciones son aditivas. El espejo se puede reconstruir con
`soporte:sync --full` en ~9 s. La API key `mct_...` se revoca desde el panel del
microservicio sin afectar a Tcloud.

## Extractor con IA de Grabación a demanda (`grabacion-ia-extractor`, 2026-12-18)

Capa de IA sobre el análisis de URLs de Grabación a demanda. El cliente pega la página
del medio; cuando el patrón y el HTML no bastan, un LLM (gateway LiteLLM) extrae el
stream — con Chrome headless si el player lo arma por JS — y guarda un **skill** de esa
plataforma: la próxima emisora del mismo sitio se resuelve SIN llamar al gateway.

### Cadena y archivos

```
pegar URL ─▶ SkillExtractor::analizar()
   ├─ 1. SKILL (grabacion_ia_skills, SkillExecutor en PHP puro)   ← tokens 0
   ├─ 2. DETERMINISTA (StreamResolver: directa/icecast/HTML)       ← tokens 0
   └─ 3. IA (LiteLLMClient → gateway LiteLLM; Chrome via BrowserStrategy)
          └─ éxito ⇒ upsert del skill (ejecutar → validar → corregir → actualizar)
```

| Pieza | Rol |
|---|---|
| `app/Services/GrabacionDemanda/Ia/LiteLLMClient.php` | `POST /v1/chat/completions` (Bearer), `GET /v1/models`, `probarConexion`, parseo JSON robusto (`extraerJson`), fallback al modelo secundario. La key va SIEMPRE en header, jamás en logs/respuestas. |
| `app/Services/GrabacionDemanda/Ia/ExtractionPrompt.php` | Prompt con HTML como DATO no confiable (anti prompt-injection), schema JSON cerrado, validación de `stream_url` (SSRF) y de `skill_propuesto` (vocabulario cerrado). |
| `app/Services/GrabacionDemanda/Ia/SkillRepository.php` | Memoria: `buscar` (3 niveles: path exacto → host-wide → plantilla `/{cc}/{slug}/`), `upsertPropuesta` (guarda `ultima_plantilla_previa`), `registrarAcierto/Fallo` (umbral → `revision`), `desactivar`, `pedirReentrenamiento`. Auditoría `grabacion.ia.skill.*` en laravel.log. |
| `app/Services/GrabacionDemanda/Ia/SkillExecutor.php` | Ejecuta plantillas SIN red: `regex`, `css` (subset→XPath), `json_path`, `url_pattern` (slug/host). Devuelve `{ok,candidate,error}`, nunca excepciones. |
| `app/Services/GrabacionDemanda/Ia/BrowserStrategy.php` | Sidecar: `exec()` de `app/scripts/ia/renderizar_pagina.py` como `www` con `timeout 35s`. Comando custom configurable; sin runner → se salta con motivo. |
| `app/scripts/ia/renderizar_pagina.py` | Playwright + `/usr/bin/google-chrome` (`--no-sandbox`), `wait_until="commit"`, hace CLICK en los botones de play para disparar el stream, intercepta requests de red y devuelve `{html, encontre}` JSON. Guard SSRF propio (DNS + hosts privados; candidatos filtrados al final). |
| `app/Services/GrabacionDemanda/Ia/SkillExtractor.php` | Orquestador: skill → determinista → IA; si la IA pide navegador, segundo pase con HTML renderizado + `candidatos_detectados` + `streams_interceptados`; RESCATE determinista post-render (sondea los candidatos literales, audio primero) si el modelo no elige. |
| `app/Services/GrabacionDemanda/Ia/GrabacionIaSettings.php` | Settings en `system_settings` (`grabacion.ia.*`), key cifrada con app key, `enmascarar()` para la UI, `guardar()` que NO pisa la key si llega vacía o enmascarada. |
| `app/Services/GrabacionDemanda/Ia/IaUso.php` | Telemetría `grabacion_ia_uso` (tecnica/resuelto_por/tokens/duracion/host_norm) y `resumen()` (pct_skill) para la pestaña. |

### Configuración (pestaña "Configuración del módulo", SOLO admin)

Endpoints con guard doble (middleware `admin` + `isAdmin()`):
`GET/POST /grabacion-a-demanda/config`, `GET /config/modelos`, `POST /config/probar`,
`GET /skills`, `POST /skills/{host}/desactivar`, `POST /skills/{host}/re-entrenar`.
La key viaja enmascarada (`sk-Ffct…hpxng`); guardarla vacía la conserva. Defaults:
`model_primary=opencode_go/deepseek-v4.1-flash`, `model_fallback=opencode_go/glm-5.3-flash`,
`ia_activa=1`, `tecnologias=[html,playwright,selenium]`, `max_tokens_input=120000`,
`skill_umbral_fallos=3`.

- **Carga al abrir la pestaña**: el botón de Configuración SIEMPRE llama `loadConfig()` y
  `cargarNodos()` (antes `if (!iaConfig)` nunca ejecutaba porque `{}` es truthy y la UI se
  veía vacía). `GrabacionIaSettings::paraUI()` agrega `actualizado_at` (max `updated_at` de
  `system_settings` con prefijo `grabacion.ia.%`) y la vista muestra «Última configuración
  guardada» + botón «Recargar guardada»; la tabla de patrones aprendidos se llena con
  `GET /config` (`skills`).
- **Nodos del pool**: tabla (`Nodo · Tipo · Rol · Estado · Link · Ruta · Última reserva ·
  Acciones`) con búsqueda `nodoSearch` (`nodosFiltrados()`) y paginación de 9 por página
  (`nodosPorPagina`, `nodosPaginas`, `nodoPaginaActualNumero`, `nodosPaginaActual`,
  `pageNumbersNodos`), contador «X de Y nodos» y pager «‹ ›».

### Trampas conocidas

- **La IA es el ÚLTIMO recurso, no el primero**: skill y determinista no gastan tokens.
  El modelo no inventa URLs (regla del prompt) y todo stream pasa por sonda (ffprobe) antes
  de aceptarse; el veredicto lo da la sonda, no el modelo.
- **El gateway es de RAZONAMIENTO**: con `max_tokens` muy bajo devuelve `content:""` y
  quema los tokens en `reasoning_content` (mínimo razonable para probar: 256).
- **Http::fake() ACUMULA stubs** (no reemplaza): en harness/harnesses, resetear con
  `Http::swap(new Factory())` antes de cada fake o un stub viejo atiende el request
  siguiente. Ver `tests/harness_grabacion_ia.php` (`h_http_fake`).
- **onlineradiobox**: el stream real vive en el atributo `stream` del botón
  `button.station_play` (el .m3u8 de minutemedia es un VIDEO PUBLICITARIO). El skill
  aprendido es `css: button.station_play @ stream`; el rescate determinista puntúa
  audio > `/stream` > m3u8 > video para no elegir el anuncio.
- **Hosts de prueba en harness**: usar IP pública literal (`93.184.216.x`); un dominio
  `.test` no resuelve y el guard SSRF lo rechaza antes de llegar a la capa que se prueba.
- **Deploy del sidecar**: requiere `python3` + `playwright` (ya instalados) y Chrome del
  sistema; no necesita `playwright install` (usa `executable_path`).
- **Redirect a la portada = slug inexistente**: si el enlace original tenía ruta y la
  descarga termina en `/` (`StreamResolver::descargarPublicaConFinal` expone la URL final),
  se responde `no_grabable` con motivo claro ANTES de skill/IA (0 tokens). Caso real:
  `onlineradiobox.com/co/localiente1330` (mal escrito) redirige a `/`; la página válida es
  `co/lacaliente1330`.
- **El skill extrajo candidato y la sonda lo rechazó**: NO se escala a IA ni se penaliza el
  skill. La IA vería el mismo HTML y propondría el mismo stream; se corta con el motivo de
  la sonda (`skill_candidato_no_grabable`). Solo un candidato inválido (SSRF) o un
  `sin_match` del executor cuentan como fallo del skill.
- **La sonda `probar-url` también falla si el upstream responde 502**: `live.voltajedigital.com`
  (stream de La Caliente 1330) respondió HTTP 502 desde este host/grabador; el mensaje "no
  pudo leer ese origen" es real, no un bug de extracción.

### Verificación

```bash
cd app
php tests/harness_grabacion_ia.php          # 60+ aserciones con gateway FAKED (cero tokens)
php vendor/bin/phpunit tests/Unit/LiteLLMClientTest.php tests/Unit/SkillExecutorTest.php --no-coverage
php tests/harness_route_contract.php        # 361 rutas, 0 huérfanas
php tests/harness_grabacion_demanda.php     # el flujo del cliente sigue igual
php tests/tailwind_coverage_check.php
```

Prueba real (hecha 2026-12-18, consumos en `grabacion_ia_uso`):
`onlineradiobox.com/co/potencialatina` → IA + Playwright → stream
`radiohd.streaminghd.co:7132/stream` + skill creado; segunda emisora
(`co/super`) resuelta por SKILL con `tokens_in=0`.

### Rollback

`git revert` + `php artisan migrate:rollback --step=1` (dropea skills/uso y borra los
settings `grabacion.ia.*`). El análisis vuelve al comportamiento determinista puro.

## Grabación a demanda (`grabacion-a-demanda`, 2026-12-17)

Módulo `/grabacion-a-demanda` (cliente, **abierto a todo usuario autenticado sin flag ni
middleware**: la entrada está en el sidebar inmediatamente después de "Solicitud Puntual").
El cliente pega la **página donde se emite** un medio (no el link del stream), el sistema
extrae el stream, dice si es grabable, reserva una franja horaria en un slot del grabador
y entrega enlaces de solo lectura del **rango pedido**, con 3 días de vigencia.

Es el hermano de Solicitud Puntual con otra fuente: Solicitud Puntual entrega material que
el catálogo 24/7 ya grabó; Grabación a demanda graba una emisión que **no está** cubierta.

### Flujo (4 pasos)

```
1. pegar URL ──▶ StreamResolver (SSRF-guard) ──▶ SondaRemotaService (ffprobe en el grabador)
2. fecha + franja ──▶ PoolSlotsService::disponibilidad (slots libres/ocupados sin identidad)
3. confirmar ──▶ ReservaService::crear (slot auto-asignado + EXCLUDE gist en BD)
4. entrega ──▶ grabacion:tick (enciende/apaga canal) ──▶ EntregaService (shares por bloque)
```

### Piezas

| Archivo | Rol |
|---|---|
| `app/Services/GrabacionDemanda/StreamResolver.php` | URL → stream + nombre + tipo. Capas: proveedor conocido / extensión / icecast / parseo HTML (og:audio, `<audio>`, player JS, `.m3u8` en sueltos). Guard SSRF en cada salto de redirect. |
| `app/Services/GrabacionDemanda/SondaRemotaService.php` | `POST {grabador.base_url}/probar-url` (fail-closed: sin sonda no se reserva). |
| `app/Services/GrabacionDemanda/PoolSlotsService.php` | Pool = `canales` con `pool='demanda'` (`pool_rol='base'` permanentes + `'extra'` reutilizables + temporales). Disponibilidad por ventana, alternativas, auto-asignación, slot temporal. |
| `app/Services/GrabacionDemanda/ReservaService.php` | Dominio: analizar (cache 10 min), crear (rechaza ventana pasada, idempotente en doble clic), ampliar (atrás = más material grabado; adelante = revalida slot), revocar, historial, payload. |
| `app/Services/GrabacionDemanda/ProgramadorVentana.php` | Bordes de ventana: `inicio − pre_roll` configura+activa el canal (deteniendo ffmpeg previo), envía `detalle` (cliente + `motivo` del paso 3) y arranque manual; `fin + post_roll` entrega material; radio permanece activa (LRU 6) y TV sigue 3 h extra antes de apagar. `programada → grabando → lista/parcial/liberada`. |
| `app/Services/GrabacionDemanda/EntregaService.php` | Materializa la carpeta-día vía `StorageSyncService::syncFolder` (Mis Archivos es el único escritor de `files`), parsea `codigo_DDMMYYYY_HHMMSS.ext`, tolerancia de borde 60 s, un share read-only por bloque, snapshot en `grabacion_reserva_items`. |
| `app/Services/GrabacionDemanda/ReporteDemandaService.php` | "Control por cliente" (admin): ventana 45 días por defecto, presets, totales exactos, detalle acotado, TXT sin límite. Mismo patrón que `PuntualReportService`. |
| `app/Services/GrabacionDemanda/GrabacionSettings.php` | Override en caliente por `system_settings`: `grabacion.link_days`, `grabacion.pre_roll_minutes`, `grabacion.post_roll_minutes`, `grabacion.max_temporales`, `grabacion.auto_slot`. |
| `app/Http/Controllers/GrabacionDemandaController.php` | HTTP + `session('user_id')`; control con guard admin doble (middleware + controller). |
| `app/Console/Commands/GrabacionTickCommand.php` | `grabacion:tick` (cada minuto; cron del host `/www/server/cron/tcloud_grabacion_tick.sh` — el scheduler de Laravel está comentado en este host). |
| `app/Console/Commands/GrabacionBootstrapPoolCommand.php` | `grabacion:bootstrap-pool` — siembra/adopta slots base (`pool_rol='base'`; informe por defecto; `--apply --yes`). |
| `app/Console/Commands/GrabacionAdoptarSolicitudesCommand.php` | `grabacion:adoptar-solicitudes [--base-radio=6] [--apply --yes]` — toma posesión de `Solicitudes_*` como pool (6 base + resto extra), retira `Demand_RAD_*` y marca `Demand_TV_*` como base. |
| `app/resources/views/grabacion_demanda/index.blade.php` | Vista Alpine (4 pasos + historial + control admin + tour `startGrabacionTour`). |

### Modelo de datos

`grabacion_reservas` (la solicitud es la fuente de verdad, no el share) +
`grabacion_reserva_items` (snapshot de cada bloque; `file_id`/`share_id` ON DELETE SET NULL) +
`canales.pool`/`canales.temporal`.

**Exclusividad**: `EXCLUDE USING gist (canal_id WITH =, tstzrange(inicio, fin, '[)') WITH &&)
WHERE status IN ('programada','grabando')` (requiere `btree_gist`). Un slot ocupado solo
bloquea su TRAMO: fuera de esa franja vuelve a estar libre. Unique parcial
`idx_grabacion_reservas_unique_live` para idempotencia del doble clic (23505 → devuelve
la reserva existente; 23P01 → 409 `slot_ocupado`).

**Estados**: `programada → grabando → lista | parcial → liberada`; `revocada`, `fallida`.
`expired`/`expirada` se deriva de `link_expires_at` (no se guarda).

### Pool de slots

El módulo **adoptó los `Solicitudes_01..08`** de radio (antes manuales) con
`grabacion:adoptar-solicitudes --apply --yes`, preservando su configuración
(`duracion_grabacion`, `formato_salida`, etc.):

- `Solicitudes_01..06` → `pool='demanda'`, `pool_rol='base'`: permanentes en el pool.
- `Solicitudes_07..08` → `pool='demanda'`, `pool_rol='extra'`: reutilizables on-demand
  (se activan/actualizan por reserva; al terminar se apagan pero NO se borran).
- `Demand_RAD_*` y `Demand_TV_*` (placeholders viejos) se borraron local + remoto.
- TV usa el mismo prefijo `Solicitudes_TV_01..03` (`pool_rol='base'`, formato `.mp4`,
  00:21:00), creados con `grabacion:bootstrap-pool --tv=3 --apply --yes`; los canales de prueba
  `tv_Siglo_01..10` (y su remoto `tv_siglo_01`) se eliminaron.

Capacidad por tipo: `base + extras`, donde extras cuenta (`temporal=true` +
`pool_rol='extra'`) y tope = `grabacion.max_temporales` (default 4).
Radio por defecto: 6 base + 4 extras = **10 simultáneos**; TV: 3 base + 4 extras = 7.
Si excede, `grabacion.auto_slot` crea un temporal (`Dem_RAD_xx`/`Dem_TV_xx`) que se
libera con `PoolSlotsService::liberarTemporal()` al terminar su última reserva (borra remoto
y desvincula local). `grabacion:bootstrap-pool` crea/usa `pool_rol='base'` y cuenta
solo base; `TcloudApiService::crearCanal` respeta `$canal->activo`.

**Grabación permanente de radio (6 últimos) y cola de 3 h en TV**

- `canales.pool_ultimo_uso_at` / `canales.pool_mantener_hasta` (migración
  `2026_12_19_180000_add_pool_tracking_to_canales`) ordenan la vida después de la reserva.
- **Radio**: al cerrar una reserva de un canal no temporal no se apaga; queda grabando el
  último stream con `activo=1`. `PoolSlotsService::mantenerRadioActivos()` mantiene como
  máximo `grabacion.radio_activos_permanentes` (default **6**) los nodos usados más
  recientemente (LRU); apaga los idles más viejos (no toca canales con reserva viva). No se
  vuelve al link inicial: el siguiente cliente reasigna el nodo y queda grabando el nuevo.
- **TV**: al cerrar la reserva se entrega el material en `fin + post_roll` normal (25 min)
  pero el canal sigue grabando hasta `fin + grabacion.post_roll_tv_minutes` (default
  **180 min**); el tick lo apaga al vencer (salvo reserva viva) y libera si era temporal.
- Al reutilizar un nodo activo (fondo de radio o cola TV), `ProgramadorVentana::encender()`
  detiene el ffmpeg previo (`TcloudApiService::detenerGrabacion`) antes de cambiar link y
  arrancar, para no grabar el stream viejo hasta terminar el bloque. Si hay otra reserva
  viva en el canal, el tick posterga el encendido hasta que termine.
- `Configuración → Nodos del pool` (solo admin) lista estado/link/ruta/última reserva y
  permite activar/desactivar manualmente (`POST /config/nodos/{canal}/{activar|desactivar}`);
  los nodos de TV con link puesto pueden activarse a mano (indefinido hasta desactivar o
  nueva reserva). `PoolSlotsService::activarBaseRadio()` activa los 6 base iniciales.

### Latencia de análisis y sonda

- `SondaRemotaService::sondear()` cachea el resultado en Redis por
  `(base_url grabador, url_stream)` durante `grabacion.sonda.cache_ttl` (default 120 s;
  `0` desactiva). Un ffprobe de HLS tarda ~2.5-3 s; el segundo sondeo del mismo stream es
  ~1 ms. Solo se cachea `disponible=true` (fallo de red no se cachea; `grabable=false` solo
  15 s).
- Referencia medida: análisis fresco determinista de TV (colombia.com/Gamarra) ~4.3 s
  (fetch página ~0.4 s + sonda ~2.5 s); reutilización de registro + sonda cacheada ~0.15 s;
  carga de `/grabacion-a-demanda` ~0.43 s.
- El 429 del preview (`PreviewProxyService`) era por el cupo viejo de 8 MB: con HLS de TV
  el token se agotaba y hls.js quedaba reintentando/spinner. Subido a 64 MB/token y
  256 MB/usuario.

### Grabador (cross-repo)

`POST /api/probar-url` en `Sistema_Grabador_Tcloud/app.py` (T5.1): ffprobe de solo lectura
con allowlist de esquemas (`http/https`; bloquea `file:`, `concat:`, `subpipe:`, etc.) y
rechazo de destinos privados por DNS. **El servicio `tcloud-grabador.service` necesita
restart** tras desplegar ese endpoint (hecho el 2026-12-17).

Depuración: fila `configuraciones_depuracion` "Grabación a demanda" sobre
`.../Puntual_conf/demanda`, retención **6 días** (> 3 de vigencia de enlaces). La regla
"Puntual Siglo" (6 días sobre `Puntual_conf/`) también la cubre.

### Verificación

```bash
cd app
php tests/harness_grabacion_demanda.php          # 40+ aserciones (PG + disco + HTTP)
php tests/harness_route_contract.php             # 354 rutas, 0 huérfanas
php tests/harness_shares_module.php              # guard de compartidos
php vendor/bin/phpunit tests/Unit/StreamResolverTest.php --no-coverage
php tests/tailwind_coverage_check.php
php artisan grabacion:tick --dry-run
```

### Operación y rollback

- `php artisan grabacion:tick` cada minuto (cron del host + `routes/console.php`).
- `grabacion:bootstrap-pool [--apply --yes]` crea/adopta slots; `--radio=N --tv=N`.
- Health del pool y reservas fallidas: pestaña "Control por cliente" (admin).
- Rollback: `git revert` + `php artisan migrate:rollback --step=2` (el `down` saca los
  slots del pool y suelta tablas/columnas; los slots remotos se limpian con
  `eliminarCanal` si se desea). Los enlaces ya creados vencen solos a los 3 días.

### Caveats

- **Sonda obligatoria (fail-closed)**: si `POST /api/probar-url` no está desplegado o el
  grabador no responde, el análisis devuelve `no_grabable` con motivo; no se reserva.
- **Cobertura por bloques**: el cron del grabador en este host corre cada 14/15 min con
  bloques de 21 min. La confirmación muestra la cobertura estimada (`inicio−5` a
  `fin+25`); los bloques pueden empezar antes/terminar después, y la entrega selecciona
  los que solapan con el rango con tolerancia de 60 s.
- **El depurador borra a los 6 días**; un enlace sigue vivo hasta 3 días — margen de 3 días
  para descargar. Si se sube `grabacion.link_days` por encima de 6, subir también la
  retención del depurador.
- **No hay headless**: páginas cuyo player se arma 100 % con JavaScript responden
  `sin_stream` (no grabable por ahora).
- **Progreso en vivo del análisis**: `POST /grabacion-a-demanda/analizar-progreso`
  responde NDJSON (`{type:'paso', id, estado, texto}` y al final
  `{type:'resultado', analisis}`). `SkillExtractor::analizar()` recibe un callback de
  progreso (`sitio → patrón/HTML/IA/navegador → sonda → listo`); la UI lee el stream con
  `fetch` + `ReadableStream` y pinta los pasos debajo del formulario. El endpoint síncrono
  `/analizar` se conserva para compatibilidad. `X-Accel-Buffering: no` evita que nginx
  acumule los chunks.
- **Play real con navegador antes de rendirse (0 tokens)**: si el candidato de skill/HTML no
  pasa la sonda, `SkillExtractor::intentarConNavegador()` abre la página con Playwright
  (bloqueando hosts de publicidad), pulsa play (`button.station_play` primero), espera hasta
  5 s a que cargue el media y valida los requests `<audio>/<video>` reales (`media`). Si solo
  hay m3u8 de anuncios, no se elige. Si la señal no carga, responde `no_grabable` con «se
  cayó / valida el enlace» sin llamar a la IA. El script devuelve `media`, `media_status` y
  `reproducido`; `BrowserStrategy::renderizar()` los propaga.
- **Visibilidad del link detectado**: en el paso 1 el bloque «Link de streaming detectado» (y el
  campo «Tipo») se renderiza SOLO para admin (`@if($esAdmin)`). Para admin el link sale **plegado**
  por defecto (`verLinkStream=false`) con un botón chevron que despliega/oculta la URL; se vuelve a
  plegar al analizar o resetear. El cliente ve únicamente el
  campo editable «Nombre del medio» (prellenado con `nombre_sugerido` y personalizable; ese
  valor es el que queda como `nombre_medio`) más el mini player/confirmación. El
  `analisis.url_stream` sigue en el payload porque el `<audio>` lo necesita para reproducir.
- **URL del stream nunca llega al cliente (PreviewProxyService)**: el payload de
  `/analizar` y `/analizar-progreso` se sanea por rol. Admin conserva `url_stream`,
  `candidatos`, `veredicto_detalle`, `skill`. Cliente NO recibe `url_stream` ni
  `candidatos` ni `url_pagina`; recibe `preview_url` opaco (`/grabacion-a-demanda/
  preview/{token}`) y `es_hls`. `reservas/{store,historial}` tampoco exponen
  `url_stream`/`url_pagina`. El `<audio>`/hls.js usa `preview_url`; en DevTools solo se
  ven URLs de Tcloud. Para HLS el proxy reescribe variants/segmentos/keys a ids hijos
  opacos; fail-closed si un URI no se puede proxear. Token aleatorio ligado a
  `user_id`, TTL 900 s, reutilizado por (usuario, stream) mientras no esté casi agotado
  (>=90% del cupo emite token nuevo), cupo atómico de bytes por token (**64 MB**) y por
  usuario (**256 MB**), tope de 300 s, SSRF con ip pública + pin
  `CURLOPT_RESOLVE`, hosts restringidos al dominio base del stream raíz, y
  Content-Type allowlist + `nosniff`. El proxy además envía a cada request upstream
  `Referer` = página original y `User-Agent` de navegador (playlists, segmentos, keys y
  redirects), para proveedores que validan encabezados. La extracción con Playwright usa
  headers/cookies reales del navegador. **Pendiente**: la sonda `/api/probar-url` y el ffmpeg
  de grabación todavía no reciben headers del sitio (el grabador soporta
  `ffmpeg_args_pre` con `-user_agent`/`-headers`), así que si un medio exige `Referer` para
  grabar hay que agregarlo en `SondaRemotaService`, `/api/probar-url` y `ProgramadorVentana`.
  Nota: un audio que suena se puede capturar de la salida del equipo; esto protege la URL y
  encarece el abuso, no es DRM.
- **Historial de búsquedas + registro de dominios (paso 1)**: `grabacion_busquedas` (por
  usuario, URL + hash únicos, `veces`, `ultima_busqueda_at` con microsegundos, `veredicto`,
  `media_kind`, `tecnica`, y `url_stream` **solo server-side**) registra TODAS las búsquedas
  (reservables o no; también cache hit) vía `GrabacionBusquedaService`. Retención 1 año.
  `grabacion_dominios` guarda una guía global por host (`host_norm` único, nombre, última URL,
  veces/aciertos), tope 3000 dominios y retención 1 año (purga oportunista 1/hora). Re-analizar
  la MISMA URL del usuario reutiliza la extracción guardada durante **36 h** (`url_stream_at`,
  `GRABACION_DEMANDA_REUSO_HORAS` / `grabacion.registro.reuso_horas`) y solo revalida la sonda
  (`SkillExtractor::reutilizarRegistro`, `tecnica='registro'`, 0 IA, 0 fetch); pasada la ventana
  se vuelve a extraer (skill/HTML/IA) para actualizar el link. Si la sonda falla cae a la
  extracción normal. Para otro path del mismo dominio sigue mandando el skill
  (`patron`: «Este dominio ya existe en el registro…»). `GET /grabacion-a-demanda/busquedas`
  devuelve las últimas 30 del usuario; si es admin agrega `dominios` (últimos 30 dominios guía).
  El paso 1 usa un grid de 2 columnas en `xl` (`minmax(0,1fr) 380px`): a la derecha queda
  **siempre desplegado** el panel **Historial de búsquedas** (`xl:sticky xl:top-4`, scroll
  interno, botón de refrescar), cargado en `init()` y refrescado tras cada análisis; incluye
  filtro de categoría **Todos/Radio/TV** (`histCategoria`, `historialFiltrado()`,
  `dominiosFiltrados()`) y badge Radio/TV al inicio de cada tarjeta; cada tarjeta muestra
  nombre, URL, veredicto/técnica y al hacer click rellena la URL y re-analiza.
  Migraciones: `2026_12_18_191000_create_grabacion_busquedas_table`,
  `2026_12_19_160000_extend_grabacion_busquedas_and_create_dominios_table`.
- **Sugerencia de cobertura por LINK DE STREAMING (Solicitud Puntual)**:
  `PuntualLinkService::sugerir()` cruza el `url_stream` extraído con los canales reales del
  grabador (`GET {base_url}/canales`: `link_origen` ↔ `ruta_descarga`) y mapea `ruta_descarga`
  contra la ruta física de `medios` (`storage_providers.base_path + medios.subpath`). NO usa
  nombre/slug para sugerir. Para `api.mediaserver.com.co/<codigo>` resuelve el `Location` final
  (ej. `BG_Tropicana` → `TROPICANAAAC.aac`) y lo cachea 6 h; el índice completo se cachea 5 min
  (`grabacion:puntual:coverage_stream_index:v1`). Match por URL canónica (host+path+query sin
  tracking), host+path y claves de proveedor (`mdstrm` id, `streamtheworld` código). Devuelve
  `puntual_sugerencia` en la respuesta de análisis (`coincidencias[]` con name/region/storage/
  asignado/url_destino/via). Un mismo stream grabado en dos medios devuelve ambos; Tropicana
  Bogotá devuelve solo `TROPICANA` (no las variantes regionales). La UI muestra el banner azul
  tarjeta llamativa (gradiente azul/índigo, icono con `animate-ping`, CTA blanco con
  `animate-pulse`) que dice exactamente: «No es necesario que pidas grabación a demanda: este
  medio lo tenemos dentro de nuestra cobertura, lo puedes pedir en Solicitud Puntual.»; el CTA
  enlaza a `/solicitud-puntual?q=<nombre>&kind=<tipo>` (o `/files` si ya está asignado). La
  vista de Solicitud Puntual lee `?q=&kind=` en `init()`
  para preferir la búsqueda. Si el grabador no responde, no hay sugerencia (no se inventa por
  nombre).
- **Fecha personalizada con calendario (paso 2)**: el paso 2 muestra un panel «Fecha y franja
  horaria» con `<input type="date" x-model="fechaPicker" :min="hoyIso()">` + botón calendario
  que llama `showPicker()`; `form.fecha` sigue en `dd/mm/yyyy` para la API y se sincroniza con
  `fechaPicker` (ISO) al elegir en el calendario o en los botones Hoy/Mañana/Pasado mañana
  (activos con `esFechaRapida`). `cargarDisponibilidad()` envía `form.fecha` directo (no
  re-convertir con `toDisplay`, bug que rompía la carga de slots).
- **Solo ventanas futuras + duración (radio y TV)**: con fecha = hoy, el mínimo de «Desde» es
  el siguiente bloque de 5 min en hora Bogotá (`ahoraBogota()`/`minHoraHoy()`); si el usuario
  escribe una hora anterior, `cambioDesde()` la **ajusta a ese mínimo** y muestra toast «No se
  puede seleccionar una hora anterior a la actual…». El rango inválido muestra `ventanaError()`
  y deshabilita «Ver y confirmar». Si hoy ya no quedan horas válidas pasa a mañana. El backend
  también rechaza `disponibilidad` con `inicio <= now()` (`ventana_pasada`, 422) además de
  `crear`. Botones de duración 1/2/3 horas (`duracionSeleccionada`, default **60 min**,
  `aplicarDuracion()`): al cambiarlos se recalcula «Hasta»; al cambiar «Desde» se conserva la
  duración seleccionada (`cambioDesde()`/`cambioHasta()`).
- **Arranque manual del grabador al iniciar ventana**: `ProgramadorVentana::encender()` (tick
  cada minuto al entrar en `inicio - pre_roll`) configura el canal, lo activa (`activo=1`) y
  llama `TcloudApiService::iniciarGrabacion()` → `POST /api/grabador/iniciar {canal_id}`. El
  cron automático del grabador corre cada ~14-15 min; sin este POST una ventana que empieza
  antes del próximo ciclo se perdía/arrancaba tarde. Si el arranque manual falla se loguea
  `grabacion.tick.inicio_manual_fallo` y el cron automático retoma el canal activo.
- **Slot libre auto-asignado (paso 2)**: el backend sigue eligiendo el primer slot libre
  (`disponibilidad.asignado`, orden por `canales.id`). La UI resalta esa tarjeta con borde/ring
  verde y badge «Asignado auto»; el aviso verde nombra el slot. Si no hay libres y
  `puede_crear_temporal`, avisa que se creará un slot temporal automáticamente.
- **Nombre del medio desde la estación**: `StreamResolver::nombreDesdeHtml()` prioriza
  `radioName`/`data-radio-name`/`stationName` (si es único), JSON-LD `RadioStation`, `og:title`
  / `twitter:title`, `<title>`, `<h1>` y al final `og:site_name`/host. Evita que una ficha de
  OnlineRadioBox quede como «OnlineRadioBox.com» cuando `radioName="El Sol"` está en el botón.
  El prompt de IA también pide nombre de estación (no site_name).
- **Mini player + confirmación de señal (paso 1)**: tras el análisis grabable, la UI muestra
  un `<audio>` con `analisis.url_stream` y botones "Sí, se escucha" / "No se escucha". Para
  `media_kind='tv'` usa un `<video>` pequeño `max-w-[320px] aspect-video` (16:9, 320×180),
  `preload="none"`, con botones "Sí, se ve" / "No se ve" (`esTv()`, `mediaEl()`); hls.js se
  adjunta al elemento activo. Ambos elementos se renderizan con `x-show` (NO `x-if`) para que
  `$refs.previewVideo`/`$refs.previewAudio` existan cuando corre `prepararReproductorHls()`
  (con `x-if` el ref no estaba listo y el video quedaba cargando sin hls.js). Si el
  stream es HLS (`.m3u8`, ej. `onlineradiobox.com/co/elsol1054` → `mdstrm.com/.../live.m3u8`),
  se usa **hls.js** vendorizado en `public/js/hls.light.min.js` (fallback nativo en Safari):
  el `<audio>` no reproduce m3u8 por sí solo en Chrome. `prepararReproductorHls()` se invoca
  al recibir el análisis y al volver del paso 2; `destruirHls()` libera el player al avanzar
  o resetear. Debajo del player hay un aviso visible: «el 80 % de los medios se reproducen en
  el navegador; si aquí no se reproduce no hay problema: el grabador ya validó que el
  streaming tiene contenido; si confías, puedes continuar». **«Continuar» está habilitado
  para todo análisis reservable** aunque no se escuche/vea: la confirmación Sí/No es solo
  humana; "No" detiene el audio pero NO bloquea (muestra que el grabador ya validó la señal).
  `paso2()` solo exige `analisis.reservable`. En Blade usar `x-on:error`/`x-on:playing` en el
  `<audio>`/`<video>`: `@error` es directiva de validación de Blade y rompe el render con HTTP
  500.
- **Estándar visual compartido con Solicitud Puntual**: «Mis grabaciones» usa la misma tabla
  que «Mis solicitudes» (Fecha/Medio/Horario/Archivos/Tamaño/Estado/Acciones, búsqueda,
  filtro estado, paginación, copiar línea de gestión con `lineaGestionReserva()` y botones
  Ver/Ampliar/Revocar). «Control por cliente» replica el diseño de Puntual: cabecera con
  período/preset (`ctlPreset`), fechas, estado, cliente y Exportar TXT; testigo de cobertura
  con `ventana.etiqueta` + `registro_*_legible`; 5 tarjetas de totales; tarjetas por cliente
  con detalle y acciones Ver/Revocar/copiar. `ReporteDemandaService` expone `linea_gestion`,
  `links[]`, `ventana.etiqueta` y fechas legibles; el filtro de fechas envía ISO `Y-m-d`.
- **Detalle de reserva (cliente y admin)**: en «Mis grabaciones» y en «Control por cliente»
  cada reserva tiene botón **Ver** que abre un modal con lo pedido y lo entregado: medio/tipo,
  fecha/horario/duración, slot, motivo, estado, archivos, tamaño, enlaces y vencimiento, con
  botones «Abrir» (mismo patrón que Solicitud Puntual). `ReporteDemandaService::lineaDetalle()`
  ahora incluye `links[]` (URL de share vigente, nombre, inicio, vencimiento, disponible),
  `slot_nombre`, `links_vigentes` y `link_expires_at` (query con `items.share`), y el control
  admin renderiza tarjetas por cliente con la tabla de detalle y chips de enlaces.
- **Visibilidad**: la disponibilidad muestra tramos ocupados, nunca el cliente que los ocupa.
- **Sin `user_storages`**: el acceso al material es solo por los enlaces del módulo, que
  `ShareController::isRequestManaged()` protege (relación `grabacionReservaItem`).

## Extracción de link en Medios Puntuales (`extraer-link-puntuales`, 2026-12-20)

En Editar Canal de Medios Puntuales (`/grabaciones-puntuales/canales/{canal}/edit`) el
cliente puede pegar la página del medio (donde escucha la emisora) en el campo opcional
"Página del medio" y pulsar "Extraer link" (o simplemente pegar: se dispara con debounce).
El sistema resuelve el stream con `POST /grabaciones-puntuales/canales/{canal}/extraer-link`
y muestra una confirmación con el link detectado y el actual. `Link de Origen` NO se
reemplaza automáticamente: el usuario decide con "Actualizar link" o "Mantener el actual"
(y tras aplicar puede "Restaurar link anterior") antes de guardar. Sin guardar el canal, el
pegado directo de la URL del stream en `Link de Origen` sigue funcionando igual que antes
(el guardado/sincronización es el mismo `CanalController::update`).

El listado `/grabaciones-puntuales/canales` incluye una tarjeta destacada "Acompañamiento
con IA para actualizar tus registros" con badge "Apoyo con IA": explica que al editar un
canal se puede pegar la página del medio, que aplica solo para emisoras y que también
existe para televisión (solo canales de TV) con aproximadamente el 80 % de los medios de
streaming que se ven desde Internet, y que siempre se pide confirmación antes de
reemplazar el link actual. Editar Canal muestra el badge "Apoyo con IA" y adapta el texto
de ayuda al `tipo` del grabador (`radio` → solo emisoras; `tv` → solo televisión).

### Piezas

| Pieza | Rol |
|---|---|
| `App\Services\GrabacionesPuntuales\ExtraerLinkService` | Envuelve `SkillExtractor::analizar()` con el grabador del canal. |
| `CanalController::extraerLink` | Auth dueño/admin, throttle 30/min, NDJSON (`paso` → `resultado`/`error`); si `Accept` no es `application/x-ndjson` responde JSON `{success, resultado}` / `422`. |
| `SkillExtractor::analizar($url, $userId, $reserva, $onProgreso, ?Grabador $grabador)` | Quinto parámetro opcional: si es null usa `grabadorSonda()`. La rama de stream directo se evalúa antes de descargar HTML. |
| `resources/views/grabaciones_puntuales/canales/edit.blade.php` | Campo paralelo + botón + progreso inline; confirmación antes de reemplazar `link_origen` (Actualizar / Mantener / Restaurar anterior); `detalle` solo si vacío. |

### Centralización

No hay configuración IA ni extractor propios: `SkillExtractor` usa `GrabacionIaSettings`
(`grabacion.ia.*`) y los skills globales (`grabacion_ia_skills`). Cambiar modelo/key/ia_activa
en Grabación a demanda aplica a la siguiente extracción de Puntuales. Las extracciones de
Puntuales NO insertan filas en `grabacion_busquedas` (el historial de Grabación a demanda
queda limpio); sí registran `grabacion_ia_uso` y alimentan skills.

### Verificación

```bash
cd app
php tests/harness_puntual_extraer_link.php   # vista, auth, directo, HTML, skill, error, SSRF
php tests/harness_grabacion_ia.php
php tests/harness_grabacion_demanda.php
php tests/harness_canales_cupo.php
php tests/harness_route_contract.php
php tests/tailwind_coverage_check.php
```

### Rollback

`git revert` del cambio. Sin migración. El cambio en `SkillExtractor` (grabador opcional y
stream directo antes de descargar) es compatible hacia atrás; revertirlo junto con el resto
deja Grabación a demanda como antes.

## Narración de la guía del dashboard (`guia-plataforma-narracion`, 2026-12-20)

La guía interactiva del dashboard (`guia-plataforma-interactiva`) narra cada punto con voz
pregrabada en ElevenLabs. **No es síntesis del navegador**: la ronda anterior retiró
`speechSynthesis` porque «cambia muy feo, muy agresivo, se ve muy cortado, muy acelerado».
El audio es un mp3 estático servido por nginx, como las capturas.

### Las tres piezas

| Pieza | Rol |
|---|---|
| `app/config/guia_narracion.php` | El **guion**: un `voice` por punto, emparejado por **título exacto** del paso. Voz, modelo, key, ritmo y rutas de destino. |
| `app/public/audio/guia-plataforma/<modulo>/<NN>-<slug>.mp3` | 78 archivos (18,2 MB · 19:51 de narración). Estáticos, sin endpoint ni BD. |
| `app/scripts/guia-narracion-generar.php` | El generador. Reanudable, valida el cupo antes de gastar y mide con `ffprobe`. |

`GuiaPlataformaService::audioDelPaso()` resuelve la ruta pública **solo si el archivo existe
en disco**; si no, devuelve `null` y la interfaz no muestra reproductor. Así el guion puede
afinarse antes de tener audio.

### Regla: el guion no viaja al navegador

El payload de `/dashboard` lleva `audio` (ruta del mp3) y **nunca** `voice` (el texto). El
texto es el insumo del generador y vive en el servidor. `harness_guia_plataforma.php` lo
verifica (`el payload del navegador NO incluye el guion`).

### Regla: el emparejamiento es por título, no por posición

Los pasos se filtran por capacidad (`capability`, `admin_only`, `requires`), así que el índice
del paso visible **no** coincide con el índice del catálogo. Un título que cambia deja de
emparejar de forma ruidosa (el harness reporta el paso sin guion), nunca como audio equivocado
sobre otra captura.

**Si renombras un paso en `config/guia_plataforma.php`, hay que actualizar su `for` en
`config/guia_narracion.php`** o el punto pierde su narración.

### Ritmo: la narración manda (ya no son 16 s planos)

| Caso | Comportamiento |
|---|---|
| Avance manual (default) | El usuario pulsa «Siguiente punto». La narración suena al mostrar el punto, pero **no avanza sola**. |
| Modo automático, con mp3 | Avanza al `ended` del audio + `cola_ms` (1500 ms para que el ojo descanse). |
| Modo automático, sin mp3 o silenciado | Cae a `autoplay_ms` / `fallback_ms` (16 000 ms). |
| Audio que no carga | `error` rearma el temporizador: el recorrido **nunca** queda colgado en un punto. |

Tecla `m` silencia. «Repetir narración» relanza el punto actual. `Esc` / «Finalizar» detienen
el audio: cerrar la guía no deja narrando de fondo.

### Costo real medido (cuenta del proyecto, plan Starter)

| Métrica | Valor |
|---|---|
| Caracteres de los 78 guiones | 19.056 |
| **Créditos descontados por el barrido** | **7.209** (≈ **0,38 créditos/char**, no 1) |
| Cupo | 40.000/mes, reset el 19 → el barrido completo es **18 %**, no 48 % |
| Voz | David `dQ0C8BEdKF2odmELvNee` · acento latinoamericano · `eleven_multilingual_v2` |
| Tasa de habla medida | **2,83 palabras/s** (el ratio del doc, 2,5, era conservador) |
| Duración total | 19:51 · 18,2 MB (media 234 KB por mp3) |

La key **nunca** va en el repo: vive `ELEVENLABS_API_KEY` en `app/.env` (gitignored).
`app/.env.example` solo declara el nombre de la variable. El harness barre los archivos
rastreados buscando `sk_[A-Za-z0-9]{20,}`.

### Comandos

```bash
cd app

# Cuánto cuesta y cuánto dura, sin tocar la API (no consume créditos):
php scripts/guia-narracion-generar.php --informe
php scripts/guia-narracion-generar.php --informe --modulo=archivos

# Leer el guion corrido:
php -r '…' # o el informe por módulo; la fuente legible es config/guia_narracion.php

# Generar (reanudable: un punto con mp3 se salta, cada re-roll paga créditos):
php scripts/guia-narracion-generar.php --piloto=1        # validar el conducto con 1 punto
php scripts/guia-narracion-generar.php --modulo=archivos # un módulo
php scripts/guia-narracion-generar.php                   # los 78 puntos
php scripts/guia-narracion-generar.php --forzar          # re-grabar (gasta otra vez)
```

**Invariantes del generador**: valida `GET /v1/user/subscription` antes de lanzar y aborta si
el lote excede el cupo restante; corta el lote en el **primer 4xx** (un `output_format` o
`model_id` inválido es sistemático: girar 78 llamadas no lo arregla); `output_format` es
`mp3_44100_128` (**no** `mp3_128_44100` — ese devuelve HTTP 403 y cuesta descubrirlo); la key
no se imprime ni se loguea.

Tras generar: `chown -R www:www app/public/audio` y `chmod 0644` los mp3 (si el comando corrió
como root, nginx sirve igual pero los deploys futuros como `www` no pueden reescribir).

### Verificación

```bash
cd app
php tests/harness_guia_plataforma.php        # sección 8: guion, cobertura 78/78, ritmo, key
php tests/harness_dashboard_partials.php
php tests/harness_route_contract.php
php tests/tailwind_coverage_check.php
npm run build                                # si se tocó el markup del bloque de narración
python3 tests/playwright_guia_plataforma.py  # E2E: decodifica, suena, avanza por audio, apaga
```

El E2E verifica con **Chrome real**: que el mp3 decodifique (`readyState`/`duration`), que
`currentTime` avance (suena de verdad), que cambiar de punto traiga su propio mp3, que en modo
automático el punto avance al terminar la narración, y que cerrar apague el audio.

### Caveats

- **El cupo de sesiones de `prueba` es 6** y las corridas E2E repetidas lo agotan: el login
  pasa 30 s sin responder y el síntoma se parece a un fallo de la guía. El script ahora hace
  `POST /logout` al terminar. Para limpiar manualmente, solo las sesiones de la corrida y por
  `SessionService::killSession()` — **nunca** `Redis::connection('cache')` (ver la regla
  crítica del inicio de este archivo).
- La key restringida solo-`text_to_speech` **no puede leer** `GET /v1/user/subscription`
  (401 `missing_permissions: user_read`). Para validar presupuesto hace falta una key con
  `user_read`, o el generador aborta antes de generar.
- Nadie automatiza la verificación de que se *escuche* bien: el harness valida decodificación,
  duración y que no sea silencio truncado, pero la prosodia la juzga una persona. Al afinar un
  texto, regenerar solo ese punto (`--modulo=` + borrar su mp3), no el lote.
- `elevenlabs-api-voz.md` (raíz del repo) es la guía de la API; este bloque es el estado del
  proyecto. El doc decía «1 crédito/char»: medido en esta cuenta, son **0,38**.

### Rollback

```bash
cd /www/wwwroot/cloud.mediaserver.com.co/Tcloud_v2
git revert <commit>                      # sin migración: config + JS + partial + generador
rm -rf app/public/audio/guia-plataforma  # opcional: sin mp3 la guía ya se comportaba como antes
php artisan config:cache
systemctl reload php84-php-fpm
```

No hay estado persistente que limpiar (el mp3 es archivo estático y el ritmo es configuración).
Freno **sin deploy**: borra `app/public/audio/guia-plataforma/` — `audioDelPaso()` devuelve
`null`, desaparece el bloque de narración y la guía vuelve a ser texto + capturas con avance
manual, exactamente el estado de la ronda anterior.

<!-- ODD:BEGIN -->
## Organic Driven Development (ODD)

This project uses ODD. ODD corre en cada request; no hace falta pedir un workflow, un plan ni task tracking.

Protocolo: autorizar (solo lectura salvo que se autorice implementar) -> explorar (leer el código y los requisitos existentes primero) -> resolver incertidumbre (investigación o una sola pregunta de producto, solo si hay una decisión real abierta) -> clasificar (chico vs grande por el test de reanudación) -> registrar antes de la primera escritura (documento de feature) -> implementar tarea por tarea (commits por unidad de trabajo, tests y docs junto al comportamiento) -> cerrar (reportar el resultado verificado, los checks fallidos o pendientes y el próximo paso).

Clasificación: una tarea es chica solo si el resultado está entendido, el riesgo está contenido y se podría retomar desde el pedido original más `git diff` solamente. Es grande solo si ese test de reanudación falla. Los conteos de archivos, comandos, tests o líneas nunca deciden el tamaño.

El trabajo grande autorizado crea exactamente un documento de feature en `odd/tasks/<feature-name>.md` con las secciones `Specs` (S1..Sn), `Tasks` (T1..Tn), `Acceptance Criteria`, `Verification`, `Progress`, `Next Step` y `Log` (L1..). Mantenlo actualizado con ediciones puntuales; nunca reescribas el archivo entero para cambiar una línea de tarea.

Tareas: una línea por tarea, IDs estables, `S#` enlazado, ruta (inline o delegated), estado, commit y evidencia observada. Un checkbox exige prueba observada. Registra el commit que contiene cada tarea.

Ítems de alto riesgo: 1) datos o efectos irreversibles que no se pueden reconstruir, 2) seguridad, 3) cambiar o quitar contratos que otros ya consumen, 4) concurrencia, 5) entrega o entorno, 6) ningún test detectaría una regresión. Cerrá cada cambio de código con `Risk: item N (motivo)` o `Risk: none`. Un ítem de alto riesgo exige un verificador independiente antes de cerrar.

TDD: resolvé on/off desde la configuración del proyecto o una elección explícita del usuario. TDD habilitado exige un RED observado antes de implementar, luego GREEN, luego REFACTOR. TDD deshabilitado igual exige verificaciones funcionales. La presencia de tests no habilita TDD.

Entrega: las unidades de trabajo se commitean en porciones revisables de unas 400 líneas modificadas en la branch de la feature, con tests y docs junto al comportamiento. La estrategia de entrega de la feature decide qué pasa cuando el acumulado supera el presupuesto: `ask-on-risk` (por defecto), `auto-chain`, `single-pr` o `exception-ok`. Elegir una forma nunca autoriza push, creación de PR ni merge.

Recuperación: escribí primero el progreso local, después el espejo, y leé ambos de vuelta. Si el espejo no está disponible, marcalo explícitamente como pendiente; nunca afirmes un éxito que no ocurrió.

Herramientas: `odd status` muestra el progreso, `odd validate` revisa el documento de feature, `odd mirror` escribe la copia de recuperación, `odd lines` informa el conteo de líneas modificadas, `odd new` genera un documento de feature.
<!-- ODD:END -->
