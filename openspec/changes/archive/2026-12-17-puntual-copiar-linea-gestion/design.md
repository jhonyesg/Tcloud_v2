## Context

El módulo de Solicitud Puntual tiene dos tablas donde cada fila es una solicitud: el detalle de **Control por cliente** (admin, `PuntualReportService::detalleDe()`) y el **historial de Mis solicitudes** (cliente, `PuntualRequestService::payload()`). Ambos payloads ya llevan `medio` (`name`/`media_kind`), `fecha`, `hora_inicio`, `hora_fin` y `modo`, pero los nombres en el catálogo traen prefijo numérico (`05 Institucional`) y las horas vienen como `HH:MM:SS`. Ver `proposal.md` para el porqué.

## Goals / Non-Goals

**Goals:**
- Una sola fuente de verdad del formato de la línea de gestión, verificable por el harness PHP.
- Campo aditivo `linea_gestion` en ambos payloads; la UI no arma texto.
- Botón de copiar sin renderizar el texto en la fila.

**Non-Goals:**
- Copiar un bloque con todas las solicitudes de un cliente (descartado: son registros únicos; el TXT exportable ya cubre el bloque).
- Cambiar el formato del TXT exportado (`toTxt()`), la ventana, los filtros o los totales.
- Sugerir cambios en los nombres del catálogo `medios`.

## Decisions

1. **Formateador en el servidor, en `PuntualReportService::lineaGestion(SolicitudPuntual $s): string`.** Se expone como `linea_gestion` en `detalleDe()` y también en `PuntualRequestService::payload()` (reutilizando el mismo método). Alternativa JS-only descartada: duplicaría la lógica entre las dos tablas (que consumen shapes distintas: `d.medio` string vs `s.medio.name`) y no sería verificable por `harness_solicitud_puntual.php` sin navegador.

2. **Normalización del nombre**: se quita solo el prefijo numérico inicial con `preg_replace('/^\d+\s+/', '', name)`. **No se agregan tildes**: el nombre copiado es el mismo que el operador ve en la fila; un diccionario de tildes sería un segundo catálogo de nombres que se desactualiza. Si el operador lo pide, se agrega después como mapa de palabras aislado.

3. **Tipo de medio**: etiquetas cerradas `tv` → `TV`, `radio` → `Radio`. Cualquier otro valor (no debería existir en solicitables) se deja vacío y la línea omite el sufijo.

4. **Horas**: se parsea `HH:MM:SS` con `substr`; si los minutos son `00` se emite `HH`, si no `HH:MM`. Los segundos nunca se muestran. Sin `Carbon` para no depender del formato local.

5. **Fecha**: día sin cero inicial (`int` del día) + mes de un arreglo fijo en español (`enero`…`diciembre`), sin año. Arreglo fijo en vez de `translatedFormat()` para no depender de que el locale de Carbon esté en español.

6. **Modo día**: cuando `modo === 'dia'`, la línea omite `de X a Y` y queda `<Medio> <KIND> del <D> de <mes>`. Los rangos `00:00`–`23:59` no se muestran como si fueran una franja.

7. **Botón de copiar**: método Alpine único `copiarLineaGestion(texto)` que usa `navigator.clipboard.writeText`, muestra el toast existente (`showToast`) y en `catch` muestra error. Va como icono `fa-copy` dentro de la celda **Medio**, antes del nombre, con `title`/`aria-label="Copiar resumen"`. La línea no se pinta en ningún nodo visible. Alternativa de `<input readonly>` oculto descartada: contradice "no se pueda visualizar" y ensucia la tabla.

## Risks / Trade-offs

- [Portapapeles requiere contexto seguro (HTTPS) y permiso] → El sitio opera bajo HTTPS; si el navegador rechaza, el catch muestra error visible (spec).
- [El nombre en BD no lleva tildes (`Bogota`, `Telemedellin`, `Policia nacional`)] → Aceptado y explícito: se copia el nombre tal cual aparece en la tabla. Un mapa de tildes queda como posible mejora cosmética.
- [El TXT exportable no usa este formato] → Fuera de alcance; el spec no lo pide. Si se quisiera unificar, el método `lineaGestion()` ya es reutilizable.

## Migration Plan

Sin migración ni cambios de esquema/rutas. Deploy: publicar código (`systemctl reload php84-php-fpm` para liberar opcode). Rollback: `git revert` del commit; el campo `linea_gestion` desaparece y el botón deja de existir. No hay estado persistente.
