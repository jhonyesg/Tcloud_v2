## Why

En Medios Puntuales (`/grabaciones-puntuales/canales`), el cliente que ya paga sus
slots fijos solo puede pegar la URL cruda del stream en "Link de Origen"; no puede
pegar la página donde escucha la emisora y dejar que el sistema resuelva el stream
como en Grabación a demanda. Eso obliga al cliente a buscar el stream por su cuenta
y hace que el campo se use con URLs de página que no graban.

## What Changes

- Nuevo endpoint `POST /grabaciones-puntuales/canales/{canal}/extraer-link` (dueño
  del canal o admin, con throttle) que resuelve una URL de página pegada por el
  cliente usando la **misma cadena centralizada de Grabación a demanda**
  (skill por dominio → determinista → IA/Playwright) y la sonda del grabador del
  canal. Emite progreso NDJSON y un resultado final con `url_stream`,
  `nombre_sugerido`, `media_kind`, `veredicto` y `tecnica`.
- La vista `Editar Canal` suma un campo paralelo opcional "Página del medio" +
  botón "Extraer link" (y extracción automática al pegar, con debounce). Al
  detectar el stream NO reemplaza el campo: muestra una confirmación con el link
  detectado y el actual, con "Actualizar link" / "Mantener el actual" y, tras
  aplicar, "Restaurar link anterior". `Link de Origen` conserva intacto el pegado
  directo actual.
- La detección reutiliza la configuración IA (`grabacion.ia.*`), los skills y la
  telemetría de Grabación a demanda: cambiar el modelo, la key o `ia_activa` allí
  aplica aquí sin configuración nueva. Los skills por dominio son globales.
- **BREAKING**: ninguno. Sin migración.

## Capabilities

### New Capabilities
- `puntual-link-extraction`: contrato de la extracción de stream desde una página
  en la edición de canales de Medios Puntuales: autorización, cadena
  compartida, sonda con el grabador del canal, progreso y resultado.

### Modified Capabilities
- `grabaciones-puntuales`: la edición de canal incorpora la extracción opcional
  desde la página del medio sin reemplazar el pegado manual del stream.

## Impact

- Ruta `POST /grabaciones-puntuales/canales/{canal}/extraer-link` en
  `app/routes/web.php`.
- `CanalController` + servicio nuevo `App\Services\GrabacionesPuntuales\ExtraerLinkService`;
  `SkillExtractor::analizar()` acepta un grabador opcional para sondear contra el
  grabador del canal (compatible con el llamador actual de Grabación a demanda) y
  resuelve streams directos antes de descargar la página.
- Vista `app/resources/views/grabaciones_puntuales/canales/edit.blade.php`.
- Sin migraciones. Sin cambios en reservas, pool de grabación a demanda ni
  `TcloudApiService`: el guardado sigue usando el flujo actual de `update()`.

## Non-goals

- No cambia el flujo, la privacidad ni la configuración de Grabación a demanda.
- No cambia cupos, creación de slots (`create`) ni la lógica de sincronización
  con el grabador; guardar sigue siendo el botón "Guardar y Sincronizar".
- No agrega configuración IA nueva ni reemplaza el pegado directo de la URL del
  stream en `Link de Origen`.
- No registra las búsquedas en el historial de Grabación a demanda.
