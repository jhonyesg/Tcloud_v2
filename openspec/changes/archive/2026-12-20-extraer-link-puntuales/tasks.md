## 1. Núcleo compartido

- [x] 1.1 `SkillExtractor::analizar()` acepta `?Grabador $grabador = null` y lo usa para la sonda (default `SondaRemotaService::grabadorSonda()`).
- [x] 1.2 Mover la rama `StreamResolver::esStreamDirecto()` antes de `descargarSeguro()` en `SkillExtractor::analizar()`, conservando la misma salida `tecnica=determinista`.

## 2. Servicio y endpoint de extracción

- [x] 2.1 Crear `App\Services\GrabacionesPuntuales\ExtraerLinkService` que inyecta `SkillExtractor` y expone `extraer(Canal, User, string $url, ?callable $onProgreso)` con el shape de resultado.
- [x] 2.2 `CanalController::extraerLink(Request, Canal)` con auth dueño/admin, validación de `url`, stream NDJSON (`paso`/`resultado`/`error`) y redacción de URLs en mensajes.
- [x] 2.3 Ruta `POST /grabaciones-puntuales/canales/{canal}/extraer-link` con `throttle:30,1` y nombre `canales.extraer-link`.

## 3. Vista Editar Canal

- [x] 3.1 Agregar en `edit.blade.php` el campo paralelo "Página del medio", botón "Extraer link", lista de pasos y mensajes inline.
- [x] 3.2 JS: llamada `fetch` NDJSON al endpoint, extracción automática al pegar (debounce) y con Enter, llenado de `link_origen` y `detalle` solo si está vacío, manejo de error sin perder el link previo.
- [x] 3.3 Recompilar CSS (`npm run build`) si hacen falta clases nuevas y pasar `tailwind_coverage_check.php`.

## 4. Verificación y documentación

- [x] 4.1 Crear `app/tests/harness_puntual_extraer_link.php`: vista, autorización (dueño/admin/ajeno), stream directo, HTML determinista, skill con IA 0 llamadas, error legible, sin persistencia y sin filas en búsquedas de Grabación a demanda.
- [x] 4.2 Correr harness nuevo, `harness_grabacion_ia.php`, `harness_grabacion_demanda.php`, `harness_canales_cupo.php`, `harness_route_contract.php` y `tailwind_coverage_check.php`.
- [x] 4.3 Actualizar `AGENTS.md` y el documento ODD `odd/tasks/extraer-link-puntuales.md` con el resultado y la evidencia.

## 5. Confirmación antes de reemplazar el link

- [x] 5.1 Actualizar specs y design: la extracción muestra confirmación y no modifica `Link de Origen` hasta confirmar; ofrecer mantener el actual y restaurar el anterior.
- [x] 5.2 `edit.blade.php`: panel de confirmación con link detectado, botones "Actualizar link" / "Mantener el actual" y "Restaurar link anterior"; el handler de resultado ya no asigna el campo.
- [x] 5.3 Recompilar CSS y actualizar/ejecutar `harness_puntual_extraer_link.php` + `tailwind_coverage_check.php`.
- [x] 5.4 Actualizar `AGENTS.md` y `odd/tasks/extraer-link-puntuales.md`.

## 6. Subtexto de alcance en el módulo

- [x] 6.1 Agregar en el listado de Medios Puntuales la nota "Acompañamiento para actualizar tus registros" (aplica solo para emisoras; también TV con ~80 % de medios de streaming visibles desde Internet).
- [x] 6.2 Ajustar en Editar Canal el texto de ayuda según el tipo de grabador (emisora vs TV).
- [x] 6.3 Actualizar harness/specs/design/`AGENTS.md`/ODD y verificar build + coverage.
- [x] 6.4 Presentar la aclaración como tarjeta destacada "Acompañamiento con IA" + badge "Apoyo con IA" en el listado y en Editar Canal, fácil de leer para cualquier cliente.
