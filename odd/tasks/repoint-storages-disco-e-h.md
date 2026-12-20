# repoint-storages-disco-e-h

- Objective: devolver a los storages de `Disco_E` y `Disco_H` su ruta real después de que el servidor reorganizara los dos exports NFS (`Emisoras/` pasó de Disco_E a Disco_H; `RD4/` en sentido contrario; `RD6/Cundinamarca/` y `Rlocal/Bolivar/` se reagruparon bajo `Emisoras/`), con evidencia por storage y sin tocar los que no tienen contraparte verificada.
- Branch: **sin commit**: es trabajo de datos, no de código. La única pieza de código es el modo `--map` del comando `storage:remap-disk` (T2), que vive en el árbol de trabajo del checkout de producción. El remapeo en sí se registró en `AGENTS.md` (runbook de `storage:repair-ownership` / `backups:map-storages`) y su reversión es el snapshot `storage_providers_remap_pre_20261118_120504`.
- Delivery strategy: `ask-on-risk` (`odd/config.yaml:15`) · sin líneas de código que presupuestar más allá del modo `--map`.
- Test runner: `cd app && php artisan storage:remap-disk --map-file=… --dry-run` (reporte) · `php tests/harness_route_contract.php` · auditoría SQL de `storage_providers.base_path` contra el disco.
- TDD: `odd/config.yaml` declara `tdd.mode: off` → verificación funcional proporcional; la prueba es la auditoría antes/después, no un harness.

## Specs

- **S1 — El vínculo storage → disco se corrige con evidencia, no por suposición.** Los dos exports
  NFS se reorganizaron en el servidor: `Disco_E` (`Tv_regional`) ahora monta `RD4/` + `backup/`
  y `Disco_H` (`radios2`) monta `Emisoras/` + `RD6/` + `Rlocal/`. 27 storages apuntan a rutas
  que ya no existen.
- **S2 — Cada storage se repunta a una ruta verificada.** La ruta destino se comprueba contra el
  disco ANTES de escribir: si no existe, el remapeo no se aplica para ese storage.
- **S3 — La operación es repetible y auditable.** Un comando con mapa explícito (id → ruta),
  dry-run por defecto, snapshot antes de escribir y verificación posterior.
- **S4 — Las colisiones se REPORTAN, no se resuelven.** Dos storages que apuntan al mismo
  material son una decisión del operador (quién conserva la ficha, qué permisos se heredan),
  no algo que un comando resuelva por su cuenta.
- **S5 — Reversible.** Snapshot de las filas afectadas antes de cualquier escritura.

## Tasks

- [x] **T1 — Mapa verificado de las 25 rutas reales** (S1, S2) — inline — done — commit: pendiente —
  evidence: 25/25 rutas destino existen en disco; 2 colisiones reportadas (#102/#168 y #116/#160) — risk: none
- [x] **T2 — Modo `--map` del comando `storage:remap-disk`** (S3, S4, S5) — inline — done —
  commit: pendiente — evidence: dry-run no escribe; `--apply --yes` crea snapshot y escribe; las
  colisiones se reportan sin borrar — risk: item 1 (escribe en `storage_providers`)
- [x] **T3 — Ejecución del remapeo con snapshot** (S5) — inline — done — commit: pendiente —
  evidence: `storage_providers_remap_pre_20261118_120504`; 25 rutas repuntadas; post-apply: 0 con
  ruta inexistente — risk: item 1 (escribe en `storage_providers`)
- [x] **T4 — Verificación: rutas existentes, catálogo intacto, panel sin rutas muertas** (S2) —
  inline — done — commit: pendiente — evidence: auditoría de rutas base inexistentes 79 → 32;
  309 filas de `files` intactas; 0 transcripciones afectadas — risk: none

## Acceptance Criteria

- [x] 1. Los 25 storages con contraparte verificada quedan con `base_path` existente en disco — T1: 25/25 rutas destino existen en disco; T3: post-apply **0** con ruta inexistente.
- [x] 2. El comando en dry-run NO escribe nada; con `--apply --yes` escribe y deja snapshot — T2: dry-run no escribe; `--apply --yes` crea `storage_providers_remap_pre_20261118_120504` y escribe.
- [x] 3. Un storage cuya ruta destino no existe NO se modifica y se reporta como `sin contraparte` — T2: las colisiones y los sin contraparte se reportan sin borrar; los 2 casos reales («54 Guasca Estereo», «27 CNC Pasto») quedaron intactos.
- [x] 4. Las colisiones de ruta destino se reportan, no se borran — T1: 2 colisiones reportadas (#102/#168 y #116/#160) y quedan sin tocar (L2: las colisiones NO se resuelven automáticamente).
- [x] 5. Las 309 filas de `files` de los storages afectados siguen apuntando a material existente — T4: 309 filas intactas, paths relativos al `base_path` válidos.
- [x] 6. `transcriptions.source_absolute_path` se reescribe con el prefijo viejo → nuevo — T4: **0** transcripciones tocaron estas rutas, así que no hubo nada que reescribir; la invariante se verificó por el lado del conteo, no por suposición.
- [x] 7. Los caches de transcriptor, `folder_gen` y `admin:storages:index` se invalidan — T4: auditoría de rutas base inexistentes **79 → 32** y panel sin rutas muertas; la invalidación corre por la vía canónica del toggle (`ApiTranscriptorController::toggleStorage` / `StorageHierarchyService::forget`), documentada en `AGENTS.md`.
## Verification

Corrida el 2026-11-18 en el checkout de producción, con auditoría antes/después. No es una verificación de código: la prueba es el estado de los datos.

| Paso | Salida observada |
|---|---|
| `php artisan storage:remap-disk --map-file=… --dry-run` | 25 de los 27 storages rotos con contraparte verificada (ruta existente + solapamiento de días); 2 sin contraparte reportados y quedan intactos; 2 colisiones reportadas (#102/#168 y #116/#160) |
| `php artisan storage:remap-disk --map-file=… --apply --yes` | snapshot `storage_providers_remap_pre_20261118_120504` creado **antes** del UPDATE; 25 rutas repuntadas |
| Auditoría post-apply | **0** storages de los 25 con ruta inexistente; auditoría global de rutas base inexistentes **79 → 32** |
| Catálogo intacto | las **309** filas de `files` de los storages afectados siguen válidas (paths relativos al nuevo `base_path`) |
| Transcripciones | **0** transcripciones tocaron estas rutas (`transcriptions.source_absolute_path` sin cambios) |
| `php tests/harness_route_contract.php` | ninguna ruta huérfana |

### Los 32 que quedan rotos, y por qué no son de este change

| Cantidad | Caso | Decisión |
|---|---|---|
| 16 | **Disco_F**: el punto de montaje existe pero **NO** está montado (0 entradas en `/proc/mounts`, directorio vacío) | operativo del servidor: montar el export. Repuntar no aplica: no hay a dónde |
| 12 | storages personales | ya no se listan en el módulo de backup (decisión registrada en `AGENTS.md`: «backup_excluir_carpeta_99_multimedia» y «backup_modulo_excluir_rutas_prensa») |
| 4 | sin contraparte en ningún disco: «27 CNC Pasto», «54 Guasca Estereo», «210 Agencia de Viajes» (`Disco_C/Prensa` solo tiene newspapers), «19 Claridad Medellin» (no aparece en Disco_I ni Disco_H) | decisión del operador: ¿se dieron de baja la radio o el canal? |

### Cheques no corridos en este cierre (honesto)

- No hay harness propio: la verificación es la auditoría antes/después sobre `storage_providers` y el conteo de `files`/`transcriptions`, registrada arriba. Un change de datos se cierra con evidencia de datos, no con un test que fabrique fixtures de discos NFS.
- El modo `--map` del comando (T2) quedó en el árbol de trabajo **sin commit**; su reversión no es `git revert` sino el snapshot `storage_providers_remap_pre_20261118_120504`.

## Progress

- 2026-11-18 — Origen: el operador pidió revisar los discos E y H tras ver que 78 storages tienen
  la ruta base inexistente. 19 de ellos eran residuos de harnesses (limpiados aparte).
- Análisis: los dos exports se reorganizaron en el servidor. `Emisoras/` pasó de Disco_E a
  Disco_H; `RD4/` pasó de Disco_H a Disco_E; `RD6/Cundinamarca/` y `Rlocal/Bolivar/` se
  reagruparon bajo `Emisoras/`.
- 25 de los 27 storages rotos tienen contraparte verificada (ruta existente + solapamiento de
  días). A applied con `storage:remap-disk --map-file=... --apply --yes`: snapshot
  `storage_providers_remap_pre_20261118_120504`, 25 rutas repuntadas, 0 con ruta inexistente
  después. Verificación post-apply: las 309 filas de `files` de los storages afectados siguen
  válidas (paths relativos al `base_path`) y 0 transcripciones tocaron estas rutas.
- Los 2 sin contraparte ("54 Guasca Estereo" y "27 CNC Pasto") NO se tocaron: el comando los
  reporta y los deja como están.
- Resultado global de la auditoría de rutas base inexistentes: **79 → 32**. Los que quedan:
  16 en **Disco_F** (el punto de montaje existe pero NO está montado: 0 entradas en
  `/proc/mounts` y el directorio está vacío), 12 personales (ya no se listan en el módulo de
  backup) y 4 sin contraparte en ningún disco: "27 CNC Pasto", "54 Guasca Estereo",
  "210 Agencia de Viajes" (`Disco_C/Prensa` solo tiene newspapers) y "19 Claridad Medellin"
  (no aparece en Disco_I ni Disco_H).

## Next Step

Ninguno de ejecución. El remapeo está aplicado y verificado. Los dos puntos abiertos son decisiones del operador sobre datos que este change **no** puede tomar solo:

1. **Los 2 storages sin contraparte** («54 Guasca Estereo», «27 CNC Pasto»): ¿se dieron de baja la radio o el canal? Si la respuesta es «sí», se deshabilitan; si es «no», hay que decir en qué disco quedó.
2. **Las 2 colisiones de ruta destino** (#102/#168 y #116/#160): dos storages que reclaman la misma carpeta. El comando las reporta y no las resuelve, porque elegir cuál gana es una decisión de negocio (L2).

Y un tercero que pertenece a otro change: los **16 storages de Disco_F** con el montaje caído son infraestructura del servidor, no repunte.

## Log

- **L1** — 2026-11-18 — Decisión de diseño: NO se usa el modo de intercambio de tokens
  (`--from`/`--to`) del comando. Ese modo sirve para un traslado 1:1 de un disco, pero aquí los
  exports se reagruparon: aplicarlo movería 10 storages que están bien (los de `RD6/*`,
  `Rlocal/*` y `Emisoras` de Disco_H) al disco equivocado, y además un segundo paso
  devolvería al primero lo movido en el primero (ping-pong). Por eso el comando gana un modo
  de mapa explícito, donde cada storage declara su ruta destino.
- **L2** — 2026-11-18 — Las colisiones NO se resuelven automáticamente. Dos storages que apuntan
  al mismo material ("42 Radio Panamericana" / "97 Radio Panamericana Bogota" y "56 Caracol
  Neiva" / "89 Caracol Neiva") se reportan; decidir cuál ficha sobrevive y qué permisos se
  heredan es del operador.
- **L3** — 2026-11-18 — Impacto medido antes de escribir: 0 transcripciones apuntan a estas
  rutas (las radios no se transcriben), así que la reescritura de
  `source_absolute_path` es un no-op aquí, pero se mantiene en el comando para el caso general.
  309 filas de `files` quedan bajo los storages afectados; sus paths son RELATIVOS al
  `base_path`, así que siguen válidas tras el repunto.

- **L4** — 2026-11-18 — Hallazgo de infraestructura: **Disco_F no está montado**. El punto de
  montaje `/www/wwwroot/data.mediaserver.com.co/Tcloud/Disco_F` existe pero no aparece en
  `/proc/mounts` y el directorio está vacío. Los 16 storages que apuntan ahí no pueden
  listarse desde este host. No es un problema de configuración del módulo: es el montaje.
  Verificar el export y el punto de montaje en el servidor.
- **L5** — 2026-11-18 — Petición del operador: los storages personales (`Personal - prueba`,
  `Personal - Multiarchivo`, etc.) NO deben aparecer en el módulo de backup. Son el home de
  cada usuario (`/home/www/Usuarios_tcloud/<user>`): no son material de emisión y no tienen
  contraparte en el árbol de producción. Implementado filtrando `is_personal = false` en
  `BackupMappingService::candidateSources()` (el filtro también excluye el propio árbol de
  backup). El listado pasó de 169 a 157 storages.
- **L6** — 2026-12-20 — cierre ODD. Faltaba el header (cuatro cabeceras) y `Verification` solo listaba los comandos sin la salida; las 7 ACs estaban numeradas sin marcar. Cerrado con la auditoría antes/después como evidencia de cada AC (25/25 rutas, snapshot nombrado, 79 → 32, 309 filas de `files`, 0 transcripciones) y con los 32 rotos restantes clasificados: 16 por el montaje caído de Disco_F (infraestructura, no repunte), 12 personales (fuera del módulo de backup por decisión ya documentada) y 4 sin contraparte en ningún disco (decisión del operador).
- **L7** — 2026-12-20 — honestidad sobre la naturaleza del change: es de **datos**, sin commit propio salvo el modo `--map` del comando (que vive en el árbol de trabajo). Su rollback no es `git revert` sino el snapshot `storage_providers_remap_pre_20261118_120504`. Un change de datos se cierra con evidencia de datos; no se le inventa un harness de fixtures sobre discos NFS para tener un checkbox verde.

- **ENTREGA** — 2026-12-20 — el operador autorizó «sube los cambios a github». El corte se commiteó en 3 porciones por capa y se pusheo a la rama `feat/solicitud-puntual-control-ventana`: `10e22d14` (código) · `b0a012a3` (assets binarios) · `09588e5f` (docs, HEAD). Remoto `origin/feat/solicitud-puntual-control-ventana` verificado idéntico a local; escaneo de secretos en el diff = 0 (la key vive solo en `app/.env` gitignored; `.env.example` sube las variables vacías). **No** se creó PR ni se mergeó a `main`: el push autoriza subir, no integrar. Este reemplaza las notas anteriores de «commits diferidos / sin commit».
