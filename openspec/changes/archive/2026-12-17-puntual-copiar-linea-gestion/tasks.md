## 1. Formateador en el servidor

- [x] 1.1 Crear `PuntualReportService::lineaGestion(SolicitudPuntual $s): string` con el formato canónico: nombre sin prefijo numérico, etiqueta `TV`/`Radio`, horas `HH` o `HH:MM` sin segundos, `del <día> de <mes en español>` sin año, y omisión del rango en modo día
- [x] 1.2 Exponer `linea_gestion` en `PuntualReportService::detalleDe()` (detalle de Control por cliente)

## 2. Historial del cliente

- [x] 2.1 Exponer `linea_gestion` en `PuntualRequestService::payload()` reutilizando el mismo formateador

## 3. Botón de copiar en la interfaz

- [x] 3.1 Agregar `copiarLineaGestion(texto)` en el componente Alpine de `solicitud-puntual/index.blade.php` (`navigator.clipboard.writeText` + `showToast` de éxito y de error en `catch`)
- [x] 3.2 Insertar el icono de copiar al frente de la celda **Medio** del detalle de Control por cliente (fila `d`), con `title`/`aria-label` y sin renderizar la línea como texto visible
- [x] 3.3 Insertar el mismo botón en la celda **Medio** del historial de Mis solicitudes (fila `s`), usando `s.linea_gestion`

## 4. Verificación

- [x] 4.1 Añadir aserciones en `tests/harness_solicitud_puntual.php`: franja en punto, franja con minutos, prefijo numérico, día completo sin rango, mes en español sin año, y `linea_gestion` presente en ambos payloads sin contener tokens/URLs/rutas
- [x] 4.2 Correr `cd app && php tests/harness_solicitud_puntual.php` y `php tests/harness_route_contract.php` (sin rutas nuevas)
- [x] 4.3 Correr `php tests/tailwind_coverage_check.php` (clases nuevas del botón) y `npm run build` si el escáner detecta clases nuevas
- [x] 4.4 Verificación manual: copiar una fila en Control por cliente y confirmar que el portapapeles contiene exactamente una línea; probar el fallback de error del portapapeles
