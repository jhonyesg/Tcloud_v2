## Why

El administrador cobra y reporta las solicitudes puntuales revisando la tabla de **Control por cliente**, y necesita pasarle a cada cliente (o a quien corresponda) el detalle de lo gestionado en un formato corto y legible por fila (p. ej. `Institucional TV de 18 a 19 del 20 de noviembre`). Hoy esa línea no existe: el operador transcribe a mano medio, rango horario y fecha desde las columnas de la fila. Un botón de copiar al frente del **Medio** que ponga ese resumen en el portapapeles —sin mostrarlo como columna— elimina la transcripción manual y respeta que cada solicitud es un registro único.

## What Changes

- Nueva **línea de gestión** por solicitud, generada en el servidor (`PuntualReportService::lineaGestion()`), con un formato canónico:
  - `<Nombre del medio sin prefijo numérico> <TV|Radio> de <hora inicio> a <hora fin> del <día> de <mes>`.
  - Ejemplo: `Institucional TV de 18 a 19 del 20 de noviembre`.
  - Horas en formato `HH` cuando son en punto (`18:00` → `18`) y `HH:MM` cuando no (`18:30`).
  - Mes en español, sin año.
  - Modo día (`00:00`–`23:59`) omite el rango horario: `<Medio> <KIND> del <día> de <mes>`.
  - Se expone en el payload como `linea_gestion` (campo nuevo, aditivo) tanto en el detalle de `PorCliente` como en el `payload()` de cada solicitud.
- Botón de **copiar** (solo icono, sin texto visible) al frente del **Medio** en cada fila de solicitudes, tanto en el detalle de **Control por cliente** (admin) como en la pestaña **Mis solicitudes** (cliente). Copia `linea_gestion` al portapapeles y muestra el toast existente.
- Sin migración, sin cambios en rutas ni en la forma de los campos existentes.

## Capabilities

### New Capabilities
- `puntual-linea-gestion-copiable`: formato canónico de la línea de gestión de una solicitud, su exposición en los payloads y el botón de copiar por fila en el módulo de Solicitud Puntual.

### Modified Capabilities

## Impact

- `app/app/Services/MisArchivos/PuntualReportService.php` — método `lineaGestion()` y campo `linea_gestion` en `detalleDe()`.
- `app/app/Services/MisArchivos/PuntualRequestService.php` — campo `linea_gestion` en `payload()`.
- `app/resources/views/solicitud-puntual/index.blade.php` — botón de copiar en la columna Medio de las tablas de detalle (control admin) e historial (cliente).
- `app/tests/harness_solicitud_puntual.php` — aserciones sobre el formato de `linea_gestion` (horas en punto, fecha, prefijo, modo día) y presencia del campo en ambos payloads.
- Sin cambios de esquema. Sin dependencias nuevas (usa `navigator.clipboard` ya disponible bajo HTTPS).
