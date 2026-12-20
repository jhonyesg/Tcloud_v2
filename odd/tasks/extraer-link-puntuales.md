# extraer-link-puntuales

- Objective: en la pantalla Editar Canal de Medios Puntuales, el cliente pega el link de la página donde se escucha la emisora y el sistema extrae el link del streaming y lo copia en `Link de Origen`, reutilizando la cadena y la configuración IA de Grabación a demanda. El pegado directo del stream sigue funcionando igual.
- Branch: sin branch nueva (trabajo en el worktree actual; no se pidió commit)
- Delivery strategy: `ask-on-risk` (config `odd/config.yaml`)
- Test runner: `cd app && php tests/harness_puntual_extraer_link.php` · `php tests/harness_grabacion_ia.php` · `php tests/harness_grabacion_demanda.php` · `php tests/harness_route_contract.php` · `php tests/tailwind_coverage_check.php`
- Forecast authored changed lines: `~420` (SkillExtractor, controller + servicio, vista, ruta, harness, docs)

## Specs

- **S1 — Campo paralelo en Editar Canal que extrae el stream desde la página del medio**
  - Requirement (cita textual): "lo único que yo necesito es que encontré editar como se ve opciones hay espacio este paralelo de que extrae el link de streaming usando vía pega el link del sitio donde se escuchaste la emisora y nosotros encargamos de extraer el link pum va a hacer la navegación lo extrae lo pega en el campo si el cliente pega el link y lo hace como extraer si no si el cliente pega el link directamente pues lo puede pegar directamente así como lo hace actualmente"
  - Acceptance: `edit.blade.php` tiene el campo "Página del medio" + botón "Extraer link"; al extraer con éxito el JS copia `url_stream` en `[name=link_origen]` (y `detalle` si está vacío) sin guardar; el submit actual sigue haciendo `PUT /grabaciones-puntuales/canales/{canal}`.
  - Check: `harness_puntual_extraer_link.php` + `tailwind_coverage_check.php`.

- **S2 — Usa la cadena y la configuración IA de Grabación a demanda (centralizado)**
  - Requirement (cita textual): "lo ideal es que esté de grabaciones a demanda de modo así que si yo cambio la IA pues automáticamente se aplica acá y pues tenemos todo centralizado"
  - Acceptance: el endpoint llama a `SkillExtractor::analizar()` (skill → determinista → IA/Playwright) con `GrabacionIaSettings` (`grabacion.ia.*`) y skills globales; no hay settings ni extractor nuevos; no se inserta en `grabacion_busquedas`.
  - Check: `harness_puntual_extraer_link.php` — skill activo resuelve con `tecnica=skill` y 0 llamadas al gateway; `grabacion_busquedas` sin filas nuevas.

- **S3 — Autorización, sonda del grabador del canal y errores legibles**
  - Requirement (cita textual): "necesito que los clientes, tanto incluido como Lami, que lo tenga habilitado, tenga la opción de" (dueño del canal o admin; el dueño ya está autorizado en `CanalController::edit/update`).
  - Acceptance: dueño/admin 200; usuario ajeno 403; la sonda usa el grabador del canal; URL interna rechazada por SSRF; fallo emite `error` sin sobrescribir `link_origen`.
  - Check: `harness_puntual_extraer_link.php` + `harness_route_contract.php`.

- **S4 — Confirmación antes de reemplazar el link actual (no automático y reversible)**
  - Requirement (cita textual): "Me gusta pero que les traigo el link, pongo el link de streaming y antes de me lo coloque como creo que en un paralelo y que me dé como una pequeña confirmación que si quiero actualizar el link actual al nuevo y que no lo actualicen automático porque en ocasiones hay clientes que nada más quieren consultar y cambian la decisión o sea reversa."
  - Acceptance: la extracción muestra una caja de confirmación con el link detectado y el actual; `link_origen` NO cambia hasta pulsar "Actualizar link"; "Mantener el actual" conserva el valor previo; tras aplicar existe "Restaurar link anterior" mientras no se guarde el formulario.
  - Check: `harness_puntual_extraer_link.php` + `tailwind_coverage_check.php` + `node --check` del JS.

- **S5 — Subtexto de alcance en el módulo (emisoras y TV ~80 % en Internet)**
  - Requirement (cita textual): "En el módulo pongo no sé como un subtexto algo mencionando ahora, este módulo tiene acompañamiento, apoyo o vía. Cuando le das a editar y vas a tal opción, puedes colocar el link del sitio donde hayas escuchado la emisora, aplica nada más para emisoras y te ayuda a actualizar los registros. También de presente que también existe para televisión, pero solamente aplica para los de TV, para medios de streaming en un ochenta por ciento, que se vean desde Internet."
  - Acceptance: el listado muestra una tarjeta visualmente destacada "Acompañamiento con IA para actualizar tus registros" + badge "Apoyo con IA", con aplica solo para emisoras y también TV (~80 % de medios de streaming visibles desde Internet); Editar Canal muestra el badge "Apoyo con IA" y adapta el texto de ayuda al tipo de grabador (radio/TV).
  - Check: `harness_puntual_extraer_link.php` (24 aserciones) + `tailwind_coverage_check.php`.

## Tasks

- [x] **T1 — `SkillExtractor`: grabador opcional y stream directo sin descarga** (S2) — inline — done — commit: - (sin commit) — evidence: `harness_grabacion_ia.php` verde; `harness_puntual_extraer_link.php` sección 3 sin HTTP para stream directo — risk: none
- [x] **T2 — `ExtraerLinkService` + `CanalController::extraerLink` + ruta NDJSON** (S2, S3) — inline — done — commit: - (sin commit) — evidence: `harness_puntual_extraer_link.php` secciones 2-6 verdes; `harness_route_contract.php` 368 rutas, 0 huérfanas — risk: item 2 (autorización y SSRF en endpoint nuevo)
- [x] **T3 — UI Editar Canal: campo paralelo, botón, progreso y autollenado** (S1) — inline — done — commit: - (sin commit) — evidence: `harness_puntual_extraer_link.php` sección 1; `tailwind_coverage_check.php` 35223 clases, 0 faltantes — risk: none
- [x] **T4 — Harness de regresión y corridas de verificación** (S1, S2, S3) — inline — done — commit: - (sin commit) — evidence: ver sección Verification — risk: none
- [x] **T5 — Documentación (`AGENTS.md` + este archivo)** (S1) — inline — done — commit: - (sin commit) — evidence: sección "Extracción de link en Medios Puntuales" en AGENTS.md + este documento — risk: none
- [x] **T6 — Confirmación antes de reemplazar el link en `edit.blade.php`** (S4) — inline — done — commit: - (sin commit) — evidence: panel `extraer-link-confirmar` con "Actualizar link", "Mantener el actual" y "Restaurar link anterior"; `node --check` exit 0 — risk: none
- [x] **T7 — Actualizar specs/design/harness/docs y verificar** (S4) — inline — done — commit: - (sin commit) — evidence: `harness_puntual_extraer_link.php` (21 aserciones) + `tailwind_coverage_check.php` verdes — risk: none
- [x] **T8 — Subtexto de alcance en listado y en Editar Canal** (S5) — inline — done — commit: - (sin commit) — evidence: tarjeta destacada "Acompañamiento con IA" + badge "Apoyo con IA" en `index.blade.php` y `edit.blade.php`; texto condicional radio/TV; harness (24 aserciones) + build/coverage verdes — risk: none

## Acceptance Criteria

1. En Editar Canal aparece el campo opcional "Página del medio" y el botón "Extraer link"; `Link de Origen` sigue aceptando pegado directo y el guardado actual no cambia.
2. Al pegar o pulsar "Extraer link" con una página resoluble se muestran pasos de progreso y una confirmación con el link detectado; `Link de Origen` NO se llena hasta confirmar, y se puede mantener el actual o restaurar el anterior; no se persiste el canal hasta guardar.
3. Si `Detalle` está vacío se propone `nombre_sugerido`; si tiene contenido no se sobrescribe.
4. La extracción usa `SkillExtractor` y la configuración `grabacion.ia.*` de Grabación a demanda; un skill activo resuelve con 0 llamadas al gateway y no se crea fila en `grabacion_busquedas`.
5. Dueño y admin pueden extraer; un usuario ajeno recibe 403; una URL interna es rechazada por el guard SSRF.
6. La sonda usa el grabador del canal; si falla se muestra el motivo y se conserva el valor previo de `Link de Origen`.
7. `php tests/harness_puntual_extraer_link.php`, `harness_grabacion_ia.php`, `harness_grabacion_demanda.php`, `harness_route_contract.php` y `tailwind_coverage_check.php` en verde.

## Verification

Salida real (2026-12-20):

```bash
cd app
php tests/harness_puntual_extraer_link.php   # ✓ todas las aserciones pasaron (24 ✓, exit 0)
php tests/harness_grabacion_ia.php           # ✓ Harness grabacion-ia-extractor: todas las aserciones pasaron (exit 0)
php tests/harness_grabacion_demanda.php      # ✓ Harness grabación a demanda: todas las aserciones pasaron (exit 0)
php tests/harness_canales_cupo.php           # RESULTADO: OK (exit 0)
php tests/harness_route_contract.php         # OK: 368 rutas verificadas, 0 huerfanas (exit 0)
php tests/tailwind_coverage_check.php        # ✓ Todas las clases estáticas del markup existen en el CSS compilado (exit 0)
npm run build                                # Done in 5126ms, public/css/app.css 96.3 KB
openspec validate extraer-link-puntuales     # Change 'extraer-link-puntuales' is valid
```

Nota de cobertura: el harness ejercita el endpoint por HTTP con `Accept: application/json`
(rama JSON); la rama NDJSON que consume la vista replica el patrón de
`GrabacionDemandaController::analizarProgreso` y su wiring en la vista está verificado por
contenido (`application/x-ndjson`, URL del endpoint, autollenado y `paste`).

## Progress

- T1..T5 done. Feature implementada y verificada. Sin commit (no se pidió).
- Archivos tocados:
  - `app/app/Services/GrabacionDemanda/Ia/SkillExtractor.php` (grabador opcional + stream directo antes de descargar)
  - `app/app/Services/GrabacionesPuntuales/ExtraerLinkService.php` (nuevo)
  - `app/app/Http/Controllers/GrabacionesPuntuales/CanalController.php` (`extraerLink`)
  - `app/routes/web.php` (ruta `canales.extraer-link`)
  - `app/resources/views/grabaciones_puntuales/canales/edit.blade.php` (campo, botón, JS)
  - `app/tests/harness_puntual_extraer_link.php` (nuevo, 20 aserciones)
  - `app/public/css/app.css` (build de Tailwind)
  - `openspec/changes/extraer-link-puntuales/` (proposal, design, tasks, specs)
  - `AGENTS.md`, `odd/tasks/extraer-link-puntuales.md`

## Next Step

Feature completa. Próximo paso opcional: probar la extracción real en la UI con un canal
de prueba (la sonda y extracción reales dependen del grabador y del gateway configurados).

## Log

- **L1** — 2026-12-20 — Pedido original del usuario (textual): "el módulo de grabación a demanda él utiliza un lMM para inspeccionar un sitio y agregar un slot, que eso se hace a demanda. Hay un módulo que es similar a grabación a demanda, pero con la diferencia que el cliente ya paga un fijo por tenerlos y poderles agregar los para 10 slots y ellos pueden ahí editarlos y agregarlos que desea. Actualmente eso tiene la siguiente lista.  ¿Qué necesito? En el módulo que acabo de juntar ahí en la pantalla, necesito que los clientes, tanto incluido como Lami, que lo tenga habilitado, tenga la opción de. De editar, ahí en la parte que navega o sea busca el link, lo quiero tener de este modo, de modo que si voy a actualizar un link actual, como le pego el link automáticamente se inserta. También la quiero insertarlo para pararle al cliente más facilidad."
- **L2** — 2026-12-20 — Clarificación del usuario (textual): "está genial lo único que yo necesito es que encontré editar como se ve opciones hay espacio este paralelo de que extrae el link de streaming usando vía pega el link del sitio donde se escuchaste la emisora y nosotros encargamos de extraer el link pum va a hacer la navegación lo extrae lo pega en el campo si el cliente pega el link y lo hace como extraer si no si el cliente pega el link directamente pues lo puede pegar directamente así como lo hace actualmente lo único que se necesita es agregar esa opción que lo más importante lo ideal es que esté de grabaciones a demanda de modo así que si yo cambio la IA pues automáticamente se aplica acá y pues tenemos todo centralizado"
- **L3** — 2026-12-20 — Se crea la propuesta OpenSpec (`openspec/changes/extraer-link-puntuales/`) con proposal, specs (`puntual-link-extraction` nueva + delta de `grabaciones-puntuales`), design y tasks. Decisión: reutilizar `SkillExtractor` (no `ReservaService`, para no mezclar el historial de búsquedas de Grabación a demanda) y agregar un `?Grabador` opcional para sondear contra el grabador del canal.
- **L4** — 2026-12-20 — T1: `SkillExtractor::analizar()` acepta `?Grabador $grabador = null`; la rama `StreamResolver::esStreamDirecto()` se movió antes de `descargarSeguro()` (una URL de stream directo no se descarga como HTML). `harness_grabacion_ia.php` verde.
- **L5** — 2026-12-20 — T2/T3: `ExtraerLinkService`, `CanalController::extraerLink` (NDJSON `paso`/`resultado`/`error` y JSON cuando `Accept` no es `application/x-ndjson`), ruta `canales.extraer-link` con `throttle:30,1`; vista `edit.blade.php` con campo "Página del medio", botón "Extraer link", progreso inline, autollenado de `link_origen` y `detalle` si está vacío, auto al pegar con debounce. `npm run build` + `tailwind_coverage_check.php` verdes.
- **L6** — 2026-12-20 — T4/T5: harness nuevo `tests/harness_puntual_extraer_link.php` en verde (20 aserciones); `harness_grabacion_ia`, `harness_grabacion_demanda`, `harness_canales_cupo`, `harness_route_contract` y `tailwind_coverage_check` en verde. Sin commit (no se pidió). `AGENTS.md` y este documento actualizados.
- **L7** — 2026-12-20 — Corrección del usuario (S4, textual): "Me gusta pero que les traigo el link, pongo el link de streaming y antes de me lo coloque como creo que en un paralelo y que me dé como una pequeña confirmación que si quiero actualizar el link actual al nuevo y que no lo actualicen automático porque en ocasiones hay clientes que nada más quieren consultar y cambian la decisión o sea reversa." Se cambia el autollenado por una confirmación con "Actualizar link" / "Mantener el actual" y "Restaurar link anterior"; el handler de resultado ya no toca `link_origen`.
- **L8** — 2026-12-20 — Verificación S4: `npm run build`, `tailwind_coverage_check` (35261 clases, 0 faltantes), `harness_puntual_extraer_link.php` (21 aserciones) y `node --check` del JS extraído en verde. Specs, design, tasks, proposal, AGENTS.md y este documento actualizados.
- **L9** — 2026-12-20 — Pedido del usuario (S5, textual): "En el módulo pongo no sé como un subtexto algo mencionando ahora, este módulo tiene acompañamiento, apoyo o vía. Cuando le das a editar y vas a tal opción, puedes colocar el link del sitio donde hayas escuchado la emisora, aplica nada más para emisoras y te ayuda a actualizar los registros. También de presente que también existe para televisión, pero solamente aplica para los de TV, para medios de streaming en un ochenta por ciento, que se vean desde Internet." Se agrega la nota en el listado y el texto de ayuda condicional radio/TV en Editar Canal; harness (24 aserciones), build y coverage verdes.
- **L10** — 2026-12-20 — Ajuste del usuario (textual): "Está genial, pero esa aclaración que haya apoyo con IA o LlM y hacerlo visualmente agradable y fácil de leer para que cualquier cliente que ingrese lo vea y sepa que tiene un apoyo." Se reemplaza la nota plana por tarjeta destacada con gradiente, icono, badge "Apoyo con IA", texto con confirmación y chips de alcance (emisoras / TV ~80 %); se agrega el badge también en Editar Canal. Harness (24 aserciones), `npm run build` y `tailwind_coverage_check` verdes.

## Rollback

`git revert` de los archivos del change. Sin migración. El cambio en `SkillExtractor` es compatible hacia atrás (parámetro opcional); revertirlo junto con el resto deja ambos módulos como antes.
