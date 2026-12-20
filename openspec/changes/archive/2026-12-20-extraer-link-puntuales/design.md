## Context

Medios Puntuales (`grabaciones-puntuales/canales`) edita canales de cliente con
`CanalController::edit/update`; el dueño (o admin) ya ve y edita `link_origen` y
guarda con `TcloudApiService::actualizarCanal`. Grabación a demanda ya tiene la
cadena de extracción `App\Services\GrabacionDemanda\Ia\SkillExtractor::analizar()`
(skill por host → determinista → IA vía LiteLLM/Playwright → sonda del grabador),
configurada con `GrabacionIaSettings` (`system_settings` clave `grabacion.ia.*`) y
skills globales en `grabacion_ia_skills`. Ver `proposal.md` y las specs del cambio.

## Goals / Non-Goals

**Goals:**
- Exponer la extracción de stream desde una página en la pantalla Editar Canal
  para dueño y admin, sin configuración IA nueva ni lógica duplicada.
- Sondear contra el grabador del canal.
- Progreso visible (NDJSON) y resultado que llena `Link de Origen` sin guardar.

**Non-Goals:**
- No tocar `ReservaService`, reservas, pool ni la privacidad de Grabación a
  demanda (allí el cliente sigue sin ver `url_stream`).
- No modificar `create.blade.php`, cupos, ni el guardado/sincronización.

## Decisions

### D1 — Reutilizar `SkillExtractor::analizar()` directamente

`ExtraerLinkService` (GrabacionesPuntuales) inyecta `SkillExtractor` y llama
`analizar($url, $userId, null, $onProgreso, $canal->grabador)`. No se usa
`ReservaService::analizar()` porque ese servicio cachea por usuario, reutiliza
`grabacion_busquedas` y registra la búsqueda en el historial de Grabación a
demanda; este módulo no debe ensuciar ese historial. `SkillExtractor` ya registra
skills, `grabacion_ia_uso` y lee `GrabacionIaSettings` en cada ejecución, así que
la configuración IA queda centralizada. Alternativa descartada: endpoint nuevo
con resolución propia (duplicaría capas y configuración).

### D2 — Grabador de la sonda opcional en `SkillExtractor`

`SkillExtractor::analizar()` recibe un quinto parámetro opcional
`?Grabador $grabador = null`; si es null usa `SondaRemotaService::grabadorSonda()`
(comportamiento actual de Grabación a demanda). Puntuales pasa el grabador del
canal para que el ffprobe valide contra el grabador que realmente grabará. Es
compatible hacia atrás.

### D3 — Stream directo no se descarga como HTML

En `SkillExtractor::analizar()` la rama `StreamResolver::esStreamDirecto($url)`
se evalúa antes de `descargarSeguro()`. Antes, una URL directa (mp3/icecast) se
descargaba como si fuera página (riesgo de colgarse en un stream infinito). La
rama hace exactamente la misma validación/salida `tecnica=determinista`. Sirve a
ambos módulos.

### D4 — Endpoint NDJSON con el mismo patrón que `analizarProgreso`

`POST /grabaciones-puntuales/canales/{canal}/extraer-link` (auth, throttle 30/min)
autoriza dueño/admin (comparación `(int)`), valida `url` (string, max 1000) y
responde `application/x-ndjson` con eventos `paso` (callback del extractor) y un
`resultado` final `{success, url_stream, nombre_sugerido, media_kind, veredicto,
motivo, tecnica, reservable}`; en fallo emite `error` con el motivo. Los textos de
pasos y errores pasan por `PreviewProxyService::redactarUrls`; el `url_stream`
exitoso viaja explícito porque la pantalla de edición ya lo muestra al dueño.
Alternativa descartada: JSON síncrono (peor UX en extracciones con navegador/IA).

### D5 — UI en `edit.blade.php` sin dependencias nuevas

Caja opcional bajo Link de Origen con `<input type="text">` sin `name` (no se
envía ni participa en validación HTML5 del form), botón `type="button"`, lista de
pasos y mensajes inline. Dispara al click, Enter o `paste` (debounce ~60 ms) con
un flag de extracción en curso.

La extracción NO modifica el formulario: al obtener el stream muestra una caja de
confirmación con el link detectado y el link actual, con botones "Actualizar
link" y "Mantener el actual". Solo "Actualizar link" escribe
`[name=link_origen]` (y `detalle` si está vacío con `nombre_sugerido`) y ofrece
"Restaurar link anterior" mientras el canal no se haya guardado. Editar a mano
`link_origen` cancela la confirmación pendiente. No toca el submit existente.
El listado del módulo muestra una nota de alcance (solo emisoras; también TV con
~80 % de streams visibles desde Internet) y el texto de ayuda de Editar Canal se
adapta al `tipo` del grabador (`radio` vs `tv`).

### D6 — Sin migración ni cambio de contrato de guardado

No hay tablas/columnas nuevas. El cliente sigue guardando con
"Guardar y Sincronizar"; `update()` y `TcloudApiService` quedan intactos.

## Risks / Trade-offs

- [El cliente habilitado puede resolver URLs de páginas arbitrarias y ver el
  stream] → es el comportamiento pedido y consistente con que Editar Canal ya
  muestra `link_origen` al dueño; el endpoint exige dueño/admin, throttle y el
  guard SSRF de `SkillExtractor`/`StreamResolver`.
- [La extracción IA puede tardar o gastar tokens en dominios nuevos] → skills
  globales por host abaratan repeticiones a 0 tokens; la sonda falla explícita y
  el usuario siempre puede pegar el stream manualmente.
- [El callback de `analizar()` emite eventos ya redactados en Grabación a
  demanda; aquí se redactan igual] → se aplica la misma redacción en el
  controller antes de emitir.
- [Cambiar el orden de la rama de stream directo en `SkillExtractor` podría
  afectar Grabación a demanda] → la rama es idéntica y se cubre con el harness
  existente `harness_grabacion_ia.php` más el nuevo harness.

## Migration Plan

Sin migración. Deploy normal de PHP; opcode cache se refresca con
`systemctl reload php84-php-fpm`. Rollback: `git revert` del commit del change;
no queda estado persistente (los skills/uso generados son globales y benignos).

## Open Questions

Ninguna.
