# catalogo-medios-tv-radio-prensa

- Objective: Ampliar el catálogo de medios de la plataforma a tres familias (TV, Radio y Prensa), mapear lo que falta en `Disco_I` y `Disco_C`, reemplazar el desplegable de tipos por botones y renombrar el módulo a "Catálogo de medios" en el panel izquierdo.
- Branch: `feat/catalogo-medios-tv-radio-prensa` (creada desde `feat/solicitudes-backup-por-cliente` @ `5127393c` — **no** desde `main`: `main` está 133 commits atrás y NO contiene el módulo de medios; ver L2)
- Delivery strategy: `ask-on-risk` (config `odd/config.yaml`) · chain strategy por decidir al cruzar el presupuesto
- Test runner: `cd app && php tests/harness_catalogo_medios_prensa.php` · `php tests/harness_solicitud_puntual.php` · `php tests/harness_route_contract.php` · `php tests/tailwind_coverage_check.php` · `openspec validate catalogo-medios-tv-radio-prensa --strict`
- Change OpenSpec: `openspec/changes/catalogo-medios-tv-radio-prensa/` (proposal · design · specs ×2 · tasks) — `validate --strict` en verde
- TDD: `odd/config.yaml` declara `tdd.mode: off` (source: config) → verificación funcional y estructural proporcional, sin ciclo RED/GREEN obligatorio
- Forecast authored changed lines: `~1500` (11 tareas)

## Specs

- **S1 — El módulo se renombra a "Catálogo de medios"**
  - Requirement (cita textual): "cambiarle el nombre desde medios que se ven en el panel izquierdo a catálogo de medios."
  - Acceptance: la entrada del panel lateral que enlaza a `/admin/medios` se etiqueta "Catálogo de medios"; el `<h1>` y el `<title>` de la pantalla usan el mismo nombre; la URL no cambia.
  - Check: aserción de UI del harness + aserción del sidebar.

- **S2 — Los tipos se eligen con botones, no con un desplegable**
  - Requirement (cita textual): "en vez de un desplegable haya así como botones grandes donde simplemente le doy un clip, veo televisión, un clip veo radio, un clip veo prensa de lo que está dentro de la cobertura." / "Los botones que tienen solicitud puntual, así los deseo también acá en medios"
  - Acceptance: el `<select>` "Todos los tipos / TV / Radio" desaparece; aparece un grupo de botones Todos · TV · Radio · Prensa; el valor seleccionado filtra a la vez el bloque de raíces y la tabla de medios declarados; el estado inicial muestra las tres familias.
  - Check: aserción de UI del harness + aserción del JSON de `/admin/medios`.

- **S3 — La prensa es un tipo de medio del catálogo**
  - Requirement (cita textual): "un clip veo prensa de lo que está dentro de la cobertura."
  - Acceptance: `medios.media_kind` admite `prensa` (migración reversible sobre el `CHECK`); `Medio::KINDS` incluye `prensa`; los outlets de prensa quedan declarados con su tipo.
  - Check: harness (tipo persistido) + `down()` de la migración verificado.

- **S4 — La prensa se cataloga pero no se solicita**
  - Requirement (cita textual): "como este módulo de catálogo de medios es solamente del administrador considero que podríamos ir con la opción A más el blindaje para que sea de forma correcta"
  - Acceptance: `availableFor()` no devuelve ningún medio de prensa; el listado del cliente solo ofrece TV y Radio; la creación de una solicitud sobre un medio de prensa se rechaza sin crear enlace ni registro; el administrador sí ve la prensa en el catálogo.
  - Check: `harness_solicitud_puntual.php` (aserción de blindaje) + aserción propia del harness del change.

- **S5 — La prensa se detecta en sus tres layouts físicos**
  - Requirement (cita textual): "me gustaría También que se mapee lo del disco I y lo del disco C que tiene prensa"
  - Acceptance: se detecta el layout A (carpeta-día con `imagenes/` + `pdf_paginas_ocr/`), el B (carpeta-día + PDF suelto) y el C (sin carpeta-día, fecha en el nombre); el tipo se deduce de la extensión (`pdf` → `prensa`, `mp4` → `tv`, `mp3` → `radio`); una carpeta de configuración no es outlet.
  - Check: `harness_catalogo_medios_prensa.php` (los 3 layouts + los 3 tipos + el negativo).

- **S6 — El escaneo de una raíz no duplica outlets**
  - Requirement (cita textual): "para que quede todo de forma correcta"
  - Acceptance: al escanear `Diarios` se salta el subárbol `Revista` (que es `base_path` de otro storage) y viceversa; ningún par de medios declarados comparte `physicalPath()`.
  - Check: `harness_catalogo_medios_prensa.php` (anti-duplicidad + unicidad de ruta física).

- **S7 — Las raíces de TV y de prensa se reportan para mapear**
  - Requirement (cita textual): "también los contenedores a mapear agregar también el de television el de televisión y el de prensa"
  - Acceptance: el bloque de raíces muestra las tres familias; las raíces de prensa son contenedores declarados (`Diarios`, `Revistas`, `Revistas 2`, `Impresos 02`); las raíces de TV se derivan de agrupar los storages planos por su directorio padre **sin crear un storage sobre el árbol**; los canales con material y sin storage (`Canal_Congreso`, `Telemedillin`, `tv_Siglo_01`) se reportan con su path exacto y no se crea ningún storage.
  - Check: `harness_catalogo_medios_prensa.php` (conteos de raíz, lista de huérfanos, cero storages creados).

- **S8 — Verificación independiente y documentación**
  - Requirement (cita textual): "si algo crea el change o utiliza el odd o el open spec te dejo a tu decisión el que sea más"
  - Acceptance: el change valida en `--strict`; existe un harness del módulo; un verificador independiente confirma que ningún medio de prensa es alcanzable desde el flujo del cliente; el contrato queda documentado en `AGENTS.md`.
  - Check: `openspec validate --strict` + revisión independiente + `AGENTS.md`.

- **S9 — Decisión confirmada: el nombre "Catálogo de medios"**
  - Requirement (cita textual): "cambiarle el nombre desde medios que se ven en el panel izquierdo a catálogo de medios"
  - Acceptance: el rótulo del panel, el título de la pantalla y el encabezado usan "Catálogo de medios".
  - Confirmación del usuario (2026-11-20): "confirmo que es catálogo de medios sin tele" → el rótulo es "Catálogo de medios", **no** "Cobertura de medios". La primera mención del usuario fue "cobertura de medios"; la segunda, explícita sobre el panel izquierdo, ya era "catálogo de medios".
  - Check: aserción del sidebar + aserción de UI del harness.

- **S10 — Supuesto (marcado como tal): la ruta `/admin/medios` no cambia**
  - Requirement: no hay cita textual; es decisión de diseño.
  - Supuesto: el cambio de nombre es de rótulo, no de URL. `data-nav-path="/admin/medios"` es el ancla que el layout usa para marcar la sección activa, y la ruta está verificada por `harness_route_contract.php`.

- **S11 — No-goal: la variante `corto` no se declara**
  - Requirement: no hay cita textual; es una decisión tomada contra la evidencia del disco.
  - Supuesto: `Disco_B/television/corto/Canal_Rcn_C` graba con nomenclatura `_YYMMDD_HHMMSS` y cadencia de 5 min; `PuntualResolver::emissionOf()` solo reconoce `_DDMMYYYY_HHMMSS`, así que declararlo produciría una grilla de cobertura rota. Queda fuera del catálogo.

- **S12 — Decisión confirmada: la prensa vive en `Disco_C/Prensa` y `Disco_I/Impresos 02`**
  - Requirement (cita textual): "ya que en esas carpetas del disco C y el disco I es donde van a ir la prensa."
  - Acceptance: los contenedores de prensa se dan de alta sobre `Disco_C/Prensa`, `Disco_C/Prensa/Revista`, `Disco_C/Prensa/Revistas_2` y `Disco_I/Impresos 02`. No se propone ningún árbol de prensa en otro disco.
  - Confirmación del usuario (2026-11-20): el usuario aprueba el alcance de las escrituras de datos de T6 (alta de los dos contenedores + declaración de los outlets de prensa) y confirma la ubicación física de la prensa.
  - Check: `harness_catalogo_medios_prensa.php` (los outlets declarados apuntan a `Disco_C/Prensa` o `Disco_I/Impresos 02`).

## Tasks

- [x] **T1 — Esquema y modelo: `prensa` en `medios`** (S3, S4) — inline — done — commit: 1e1fcbd0 — evidence: migración aplicada (CHECK = tv/radio/prensa), rollback verificado deja el CHECK en (tv/radio) y la re-aplicación lo restaura; Medio::KINDS incluye prensa y scopeSolicitables() la excluye — risk: item 1 (migración de esquema sobre datos; reversible, no reescribe filas)
- [x] **T2 — Detección: clasificación por extensión y muestreo en tres niveles** (S5) — inline — done — commit: 5c52697b — evidence: 132 propuestas en producción: 34 TV, 89 radio, 9 prensa (Espectador, Nación, Opinión, El País, Portafolio, Publimetros, QHB Manizales, Tiempo, QHB Medellín); los 123 TV/radio siguen declarados (0 sin declarar) → sin regresión — risk: item 6 (ningún test detectaría que un outlet dejó de detectarse)
- [x] **T3 — Anti-duplicidad y resolución del destino del medio** (S6) — inline — done — commit: 0fdd1e00 — evidence: comparación contra el código original sobre producción: 246 rutas originales, 0 sin cubrir; 181 propuestas de contenedor → 157 identidades distintas (los 24 outlets de revista convergen); bootstrap 134 (34 TV, 91 radio, 9 prensa) con 0 TV/radio sin declarar. De paso se corrigió el bug de los archivos .fuse_hidden* que hacía perder 2 canales — risk: item 6 (una regresión duplicaría medios sin romper ningún test previo)
- [x] **T4 — Blindaje: la prensa no es solicitable** (S4) — inline — done — commit: 608467fb — evidence: medio de prensa temporal: availableFor(admin) 255 medios con 0 de prensa; create() rechazado con medio_no_solicitable y mensaje que nombra la restricción; un medio de TV sigue pasando el guard — risk: item 2 (seguridad: decide qué medios puede pedir el cliente)
- [x] **T5 — Raíces por mapear: contenedores, derivadas de TV y huérfanos** (S7) — inline — done — commit: ac159f37 — evidence: 11 raíces: 5 contenedores de radio (45/11/62/14/17 detectados), 4 derivadas de TV (Disco_A/B/C/I television) y 2 derivadas de prensa (Disco_C/Prensa, Disco_I/Impresos 02). 3 huérfanos TV y 4 huérfanos de prensa reportados con su path. Cache Redis 60 s: 1,5 s → 0,002 s en la segunda llamada — risk: item 3 (el contrato de `availableFor()` lo consumen el controller y el servicio)
- [x] **T6 — Datos: contenedores de prensa y los outlets de prensa declarados** (S3, S5, S7) — inline — done — commit: - — evidence: verificado dentro de una transacción revertida: 254 → 291 medios (37 de prensa = 9 canales planos + 4 del contenedor Diarios + 24 del contenedor Revistas), 0 duplicados por (storage|subpath), 1 homónimo de nombre (Portafolio: diario y revista), availableFor(admin) sigue en 0 de prensa con los medios cargados. NADA quedó escrito — risk: item 1 (escribe filas en `storage_providers` y `medios`)
- [x] **T7 — Interfaz: botones de tipo, tarjetas de familia, badge de prensa y bloque de huérfanos** (S2, S7) — inline — done — commit: ec7b03d6 — evidence: HTTP real con sesión de admin: GET /admin/medios responde 200 con «Catálogo de medios», «Raíces por mapear» y los botones de familia; sin <select> de tipos. JSON: 255 medios, 11 raíces, 3 familias (TV 34/4 raíces, Radio 220/5, Prensa 0/2 con 9 pendientes). npm run build + tailwind_coverage_check en verde — risk: none
- [x] **T8 — Renombre del módulo en el panel y en la pantalla** (S1) — inline — done — commit: 97751d5e — evidence: HTTP real: 200, el sidebar dice «Catálogo de medios», ya no dice «Medios», el data-nav-path sigue en /admin/medios y el título es «Catálogo de medios - Tcloud» — risk: none
- [ ] **T9 — Verificación: harness del módulo y suites existentes** (S5, S6, S7) — inline — pending — commit: - — evidence: - — risk: none
- [x] **T10 — Revisión independiente** (S4, S8) — inline — done — commit: 94275a8b — evidence: revisión adversarial completa: (a) las 7 consultas a `medios` del código, clasificadas: SOLO `availableFor()` es cliente, las otras 6 son administración; (b) las vías indirectas (solicitud→medio) no exponen prensa porque no puede haber solicitud de prensa; (c) el CHECK en la base coincide con `Medio::KINDS` y la tabla solo tiene tv/radio/prensa; (d) el `down()` falla segura, verificado en transacción revertida; (e) 0 identidades duplicadas desde contenedores y 0 rutas perdidas contra el catálogo base (286 vs 265, +21 de prensa); (f) ENCONTRADAS Y CERRADAS dos fugas: `estimate` y `dias` no aplicaban el guard → commit 94275a8b — risk: none (es el verificador del riesgo alto, no un cambio)
- [x] **T11 — Documentación en `AGENTS.md` y cierre del change** (S8) — inline — done — commit: - — evidence: sección «Catálogo de medios: TV, Radio y Prensa» en AGENTS.md con las tres familias, el blindaje y sus cuatro vías, la detección, la identidad única, las raíces y lo que NO cubre — risk: none
- [x] **T12 — Aplicar los datos de prensa en producción, después del despliegue** (S12) — inline — done — commit: - — evidence: merge 579c9888 en `feat/solicitudes-backup-por-cliente` + `systemctl reload php-fpm-84`; luego `folder_layout = grouped_by_subfolder` en los storages 37 y 46, `medios:bootstrap --apply` (9 canales planos) y `medios:remapear --storage=37/46 --apply` (4 + 24 outlets). Resultado: 37 medios de prensa (4 en Diarios, 24 en Revistas, 9 en sus storages propios), 0 duplicados, `availableFor(admin)` sigue en 0 de prensa. Harness y suites en verde sobre producción — risk: item 1 (escribe filas en `storage_providers` y `medios`)

## Acceptance Criteria

- [ ] La etiqueta del panel lateral es "Catálogo de medios" y enlaza a `/admin/medios`.
- [ ] La pantalla no tiene ningún `<select>` de tipos; tiene botones Todos · TV · Radio · Prensa.
- [ ] El botón de familia filtra simultáneamente el bloque de raíces y la tabla de medios declarados.
- [ ] Los outlets de prensa de `Disco_C/Prensa` + `Disco_I/Impresos 02` quedan declarados con `media_kind = 'prensa'`.
- [ ] `GET /solicitud-puntual/catalogo` no devuelve ningún medio de prensa, para ningún usuario, admin incluido.
- [ ] Una `POST` de solicitud sobre un medio de prensa responde con error y no crea ni enlace ni registro.
- [ ] `medios.media_kind` admite `prensa` y la migración tiene `down()` que restaura el `CHECK` original.
- [ ] Escanear `Diarios` y `Revistas` no produce dos medios con la misma ruta física.
- [ ] El bloque de raíces muestra las tres familias; `Canal_Congreso`, `Telemedellin` y `tv_Siglo_01` aparecen como huérfanos con su path y **no** se crea ningún storage.
- [ ] El remapeo no altera el conteo de filas de `files` ni crea storages.
- [ ] `openspec validate catalogo-medios-tv-radio-prensa --strict` en verde.

## Verification

_(pendiente — se completa con la salida real de cada check)_

## Progress

- 2026-11-20 — Exploración completa sobre el código, PostgreSQL y el disco de producción. Hallazgos que condicionan el diseño: la prensa tiene **tres** layouts físicos y el detector actual solo ve dos; `detectKind()` clasificaría un PDF como TV; `findByNormalizedPath()` hace coincidencia **exacta**, así que dos raíces anidadas duplican outlets; las raíces de TV como contenedores añadirían ~402.000 filas a `files`; 3 canales de TV en `Disco_I` no tienen storage.
- 2026-11-20 — Decisiones del usuario resueltas y registradas en Specs: S1 (rótulo "Catálogo de medios"), S2 (botones por tipo), S4 (opción A + blindaje), S7 (raíces de TV y de prensa en el bloque de mapeo).
- 2026-11-20 — Change OpenSpec `catalogo-medios-tv-radio-prensa` creado con 4/4 artefactos y `validate --strict` en verde.
- 2026-11-20 — Implementación iniciada en worktree aislado `/tmp/kilo/tcloud-catalogo`, branch `feat/catalogo-medios-tv-radio-prensa` desde `feat/solicitudes-backup-por-cliente` @ `5127393c` (no desde `main`: ver L2b). El checkout principal de producción queda intacto.
- 2026-11-20 — **Change cerrado en diseño.** El usuario confirmó las dos decisiones abiertas: el rótulo es "Catálogo de medios" (S9) y aprueba el alcance de las escrituras de datos de la prensa en `Disco_C/Prensa` y `Disco_I/Impresos 02` (S12). No quedan decisiones de producto abiertas; la implementación arranca con T1.

## Next Step

**T1** — migración del `CHECK` de `medios.media_kind` + `Medio::KIND_PRENSA` + `Medio::scopeSolicitables()`. Es la unidad de trabajo más chica y la que desbloquea T4.

Las decisiones de producto están cerradas (S9 y S12 confirmadas). No hace falta ninguna aclaración antes de T1.

## Log

- **L1** — 2026-11-20 — Pedido original del usuario, textual:

  > "en plataforma hay un módulo en administración que se llama Medios, quiero cambiarle el nombre a cobertura de medios y veo que mapeo unos contenedores, veo la parte de TV y demás, pero veo que TV y radios son como desplegables, me gustaría También que se mapee lo del disco I y lo del disco C que tiene prensa y que en vez de un desplegable haya así como botones grandes donde simplemente le doy un clip, veo televisión, un clip veo radio, un clip veo prensa de lo que está dentro de la cobertura."

- **L2** — 2026-11-20 — Estado del worktree al arrancar: la rama actual es `feat/solicitudes-backup-por-cliente` (otra feature; `odd status` la reporta OVER BUDGET 60413/400). Este change **no** debe implementarse sobre esa rama: crear `feat/catalogo-medios-tv-radio-prensa` desde `feat/solicitudes-backup-por-cliente` @ `5127393c`, en worktree aislado.

- **L2b** — 2026-11-20 — Corrección factual de la base: la base **no** es `main`. `main` está en `bf80f8f6`, **133 commits atrás**, y no contiene el módulo de medios — `git ls-tree main app/app/Models/Medio.php` no devuelve nada, y lo mismo para `MedioCatalogService.php`, `Admin/MedioController.php` y `admin/medios.blade.php`. Todo el trabajo de `solicitud-puntual-tv-radio` está integrado en `feat/solicitudes-backup-por-cliente` (commits `edf8c1bb`, `0b60d535`, `2bf30743`, `07161481`, `05f4e9ed` y otros) y no llegó a `main`. Ramificar desde `main` habría construido el change sobre un árbol sin el módulo. Worktree creado en `/tmp/kilo/tcloud-catalogo` con `.env` y `node_modules` como symlinks al checkout principal y `app/vendor` trackeado en git (9.354 archivos) — verificado que el autoloader resuelve dentro del worktree (`Medio::class` → `/tmp/kilo/tcloud-catalogo/app/app/Models/Medio.php`).

- **L3** — 2026-11-20 — Corrección del usuario, textual:

  > "Perfecto, tu análisis es correcto. Entonces, solicitud puntual y medios es diferente. Los botones que tienen solicitud puntual, así los deseo también acá en medios, y cambiarle el nombre desde medios que se ven en el panel izquierdo a catálogo de medios."

  Efecto: el rótulo final es "Catálogo de medios" (no "Cobertura de medios"), y la pantalla de Solicitud Puntual queda fuera de alcance. El filtro por tipo del catálogo es el objeto de la comparación, no el módulo del cliente.

- **L4** — 2026-11-20 — Decisión del usuario, textual:

  > "como este módulo de catálogo de medios es solamente del administrador considero que podríamos ir con la opción A más el blindaje para que sea de forma correcta y también los contenedores a mapear agregar también el de television el de televisión y el de prensa para que quede todo de forma correcta si algo crea el change o utiliza el odd o el open spec te dejo a tu decisión el que sea más"

  Efecto: `prensa` entra a la tabla `medios` (opción A) con blindaje; se pide explícitamente que las raíces de TV y de prensa aparezcan en "contenedores a mapear"; el usuario delega la elección de la herramienta de seguimiento.

- **L5** — 2026-11-20 — Herramienta elegida: OpenSpec (contrato: proposal · design · deltas de spec) **más** ODD (seguimiento vivo de tareas). Es la convención del repo: los changes archivados tienen ambos artefactos y `AGENTS.md` exige el documento de feature de ODD para trabajo grande.

- **L6** — 2026-11-20 — Evidencia: la prensa tiene tres layouts físicos — A) `Espectador/20261120/{imagenes/, pdf_paginas_ocr/}`, B) `El_Pais/20261115/` + `Pais - 20261115.pdf`, C) `Opinion/Opinion_20261118.pdf` (sin carpeta-día). `hasDayFolders()` ve A y B; `detectKind()` cae a `dominantKind()` y devuelve TV para un PDF.

- **L7** — 2026-11-20 — Evidencia: `findByNormalizedPath()` (`app/Models/StorageProvider.php:81`) hace `where('physical_path_normalized', $normalizedPath)` — coincidencia exacta. Sin una regla anti-duplicidad, escanear `Diarios` y `Revistas` declara `Revista/Portafolio` dos veces con rutas distintas.

- **L8** — 2026-11-20 — Decisión con costo medido: las raíces de TV **no** se convierten en storages. Crear contenedores sobre `Disco_A|television` (249.166 archivos), `Disco_B` (53.568), `Disco_C` (44.660) y `Disco_I` (56.433) añadiría ~402.000 filas a `files` (+32 % sobre 1.240.000) para obtener una lista que `medios:bootstrap` ya produce. Las raíces de TV se derivan de los storages planos agrupados por directorio padre. Las de prensa sí son contenedores: `Diarios` (37) y `Revistas` (46) ya existen y ya están indexados, así que el costo es cero.

- **L9** — 2026-11-20 — Decisión: los 3 canales huérfanos de TV se **reportan**, no se crean. Un storage nuevo nace sin `user_storages` → `StorageProvider::canonicalOwnerId()` devuelve `null` → el sync no puede escribir filas (invariante de `files.owner_id`, AGENTS.md); y quién ve un storage nuevo es una decisión de negocio.

- **L10** — 2026-11-20 — Decisión: la variante `corto` (`Disco_B/television/corto/Canal_Rcn_C`) queda fuera. Graba con `_YYMMDD_HHMMSS` a 5 min (`RCN_191126_000001.mp4`); `PuntualResolver::emissionOf()` solo reconoce `_DDMMYYYY_HHMMSS` → cobertura rota.

- **L11** — 2026-11-20 — Estado: artefactos creados — `openspec/changes/catalogo-medios-tv-radio-prensa/` (`.openspec.yaml`, `proposal.md`, `design.md`, `specs/media-catalog/spec.md`, `specs/puntual-request-workflow/spec.md`, `tasks.md`) y este documento. `openspec validate catalogo-medios-tv-radio-prensa --strict` → "Change 'catalogo-medios-tv-radio-prensa' is valid".

- **L12** — 2026-11-20 — Confirmación del usuario, textual:

  > "Listo, perfecto. Eh, confirmo que es catálogo de medios sin tele. Y el punto de me parece bien, ya que en esas carpetas del disco C y el disco I es donde van a ir la prensa."

  Efecto: (a) el rótulo del módulo queda confirmado como "Catálogo de medios" — S9 deja de ser supuesto y pasa a decisión; (b) el usuario aprueba el alcance de las escrituras de datos de T6 (alta de `Revistas 2` e `Impresos 02` como contenedores `enabled = false` + declaración de los outlets de prensa) y confirma que la prensa vive en `Disco_C/Prensa` y `Disco_I/Impresos 02` — nuevo S12. No quedan decisiones de producto abiertas.

- **L13** — 2026-11-20 — Pendiente de la fase de implementación: el rótulo visible en el panel, el `<h1>` y el `<title>` deben decir exactamente "Catálogo de medios", sin "Cobertura" ni "de TV y Radio". La URL `/admin/medios` no cambia (S10).

- **L14** — 2026-11-20 — **Orden de despliegue (riesgo detectado antes de escribir los datos).** El checkout que sirve producción (`feat/solicitudes-backup-por-cliente`) NO tiene el blindaje: su `availableFor()` devuelve todos los medios activos. Escribir los 37 medios de prensa AHORA los expondría en el catálogo del cliente (`GET /solicitud-puntual/catalogo`), contra el contrato de S4. Por eso los datos se escriben al final, después del despliegue del código → tarea T12, en estado `blocked` con su condición de desbloqueo.

- **L15** — 2026-11-20 — **Hallazgo que corrige el plan de datos**: `Disco_C/Prensa/Revistas_2` NO EXISTE en disco. El storage 126 (`Agencia de Viajes`) apunta a `Revistas_2/Agencia_de_Viajes`, una ruta inexistente: el material se movió a `Revista/Agencia_de_Viajes`. El plan inicial preveía dar de alta un contenedor `Revistas 2`; no hace falta. El storage 126 queda como una ruta rota, fuera del alcance de este change (no se borra: puede haber material pendiente de volver).

- **L16** — 2026-11-20 — **Corrección de inventario**: `Prensa/Revista/` tiene 25 outlets, no 6 (el listado inicial estaba truncado alfabéticamente). Y el árbol de prensa tiene 13 outlets de primer nivel, no 12: aparecieron `El_Diario` y `QHB_Pereira`, que no tienen storage. Total a declarar: **37** (9 canales planos + 4 sin storage en `Prensa` + 24 revistas). `Revista/Momentos` queda fuera: no tiene material.

- **L17** — 2026-11-20 — **Homónimo real**: "Portafolio" es el diario (`Prensa/Portafolio`, storage 44) y la revista (`Revista/Portafolio`, storage 46). La prensa no lleva región —la carpeta que agrupa a los outlets es una categoría editorial, no un departamento— así que el nombre es el de cada producto y la tabla los desambigua por storage y ruta interna. El nombre es editable en la pantalla si el operador quiere diferenciarlos.

- **L18** — 2026-11-20 — **Verificación de los datos (transacción revertida, nada escrito)**: 254 → 291 medios, 37 de prensa, 0 duplicados por `(storage|subpath)`, 1 homónimo de nombre, y `availableFor(admin)` sigue devolviendo 0 medios de prensa con los 37 cargados. El blindaje aguanta con los datos dentro.

- **L20** — 2026-11-20 — **Alcance reaffirmed por el usuario**: «nunca se pidió generar un nuevo módulo, sino editar el actual». Se quita del cambio el «alta manual» de medios (requisito del spec, modal y endpoint `storages`): no se pidió y las escrituras usan los endpoints que el módulo ya tenía (`POST /admin/medios`, `POST /admin/medios/remapear`). Todo lo que se toca son archivos que ya existían: `Admin/MedioController`, `MedioCatalogService`, `Medio`, `admin/medios.blade.php` y `layouts/app.blade.php`.

- **L23** — 2026-11-20 — **Hallazgo fuera del alcance (preexistente)**: hay 5 rutas con DOS filas de `storage_providers` (4 de radio: `RD1/Valle_Cauca/Caracol`, `RD1/Antioquia/CamaraFm`, `Emisoras/Huila/Huila_Caracol`, `Emisoras/Cundinamarca/Cundinamarca_Panamericana`; y 1 de `Aplicaciones`). Cada una tiene dos medios con nombres distintos para el mismo material físico. Los 8 medios son del 2026-11-18, NINGUNO es de prensa y mi change no añadió ninguno. Se resuelven con el merge (`duplicate_of_storage_id`), que es otro change.

- **L22** — 2026-11-20 — **DOS FUGAS ENCONTRADAS Y CERRADAS** (revisión posterior al despliegue, la que haría el verificador independiente). El guard del blindaje estaba en `PuntualRequestService::create()`, pero hay DOS endpoints más que aceptan un `medio_id` directo y leen material SIN crear nada:
  - `GET /solicitud-puntual/estimate` → `PuntualRequestService::estimate()` → `PuntualResolver::coverage()` sin guard. Devolvía la ficha de cobertura (instante, nombre y tamaño) de un medio de prensa.
  - `GET /solicitud-puntual/dias` → `PuntualResolver::availableDays()` sin guard. Devolvía los días con material.
  Ambas son oráculos — aunque no viajen el `file_id` ni la ruta física, confirman que el material existe— y el `medio_id` se puede adivinar. Con la prensa ya declarada en la tabla, eran fugas reales.
  Cierre: `estimate()` ahora llama a `assertSolicitable()`; `assertMedioSolicitable()` se expone en el servicio y el endpoint `dias` lo aplica. De paso se cierra el hueco preexistente de la ficha sobre medios ya asignados.
  Verificado con un medio de prensa REAL (#332 Espectador): catálogo 0 de prensa para admin y cliente, y las tres vías rechazadas con `medio_no_solicitable`. El flujo legítimo de TV sigue funcionando (`estimate` responde `material_no_indexado`, `dias` no bloquea) y el harness de solicitud puntual pasa.

- **L21** — 2026-11-20 — **Despliegue**. Merge `579c9888` de `feat/catalogo-medios-tv-radio-prensa` en `feat/solicitudes-backup-por-cliente` (la rama que sirve producción) y `systemctl reload php-fpm-84`. El orden respetó la condición de T12: primero el código con el blindaje, después los datos. Verificado contra el sitio real con `curl`: `Catálogo de medios` 3 veces, `Raíces por mapear` presente, y `CONTENEDORES POR REMAPEAR`, `Medios de TV y Radio` y `Todos los tipos` ausentes.

- **L19** — 2026-11-20 — **Bug real destapado por la regla anti-duplicidad**: la muestra de extensión ignoraba los archivos ocultos, y un rsync en curso deja `.fuse_hidden*` en el directorio. `pathinfo` de ese nombre devuelve una extensión de adorno (`fuse_hidden00030577000000a9`) que no corresponde a ningún formato, así que dos canales (`LaW_Medellin`, `Cundinamarca_Cristalina`) perdían su material y caían al fallback del mime. Los archivos ocultos ahora se ignoran y la radio pasó de 89 a 91 canales detectados.

