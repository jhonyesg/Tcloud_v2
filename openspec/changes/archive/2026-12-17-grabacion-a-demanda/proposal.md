## Why

Solicitud Puntual solo entrega material de medios ya cubiertos por el catálogo 24/7. Cuando un cliente quiere grabar una emisión que NO está ahí, hoy se hace a mano: un admin configura slots `Solicitudes_*` del grabador para un usuario de prueba. Se necesita un módulo **para todos los clientes** que, partiendo de la página donde se emite el medio, extraiga el stream, determine si es grabable, reserve un slot por ventana y entregue los enlaces del rango pedido — con el mismo patrón de control por cliente que Solicitud Puntual.

## What Changes

- Módulo nuevo **"Grabación a demanda"** (cliente, abierto a todos los usuarios autenticados sin flag/middleware): `/grabacion-a-demanda`.
- Flujo cliente: pegar URL → analizar (extrae stream, propone nombre/tipo, veredicto grabable / transcodificar / no grabable) → elegir fecha + franja → ver slots libres (auto-asigna el primero; si no hay, slot temporal auto-creado) → confirmar → ver enlaces por rango → ampliar (retro / adelante) → revocar.
- Exclusividad de slot por ventana (constraint `EXCLUDE gist`: un slot ocupado solo bloquea el solape; liberado al salir de la franja).
- Programación del grabador: configurar/desactivar canal en los bordes de la ventana con pre/post-roll de ~5 min (grilla :00/:20/:40, bloques 21 min).
- Sonda de grababilidad en el host del grabador (endpoint nuevo en Sistema_Grabador_Tcloud, cross-repo) con guard SSRF.
- Entrega reutilizando el motor de Solicitud Puntual: franja → shares de solo lectura con vigencia, snapshot de items (la solicitud es fuente de verdad), control por cliente con ventana y export TXT.
- Alineación de retención: material del slot debe sobrevivir a la vigencia del enlace (hoy el depurador purga a las 01:30).
- Nueva entrada en sidebar tras "Solicitud Puntual" + extensión del tour interactivo.
- **BREAKING**: ninguno; todo aditivo.

## Capabilities

### New Capabilities
- `on-demand-recording-request`: ciclo de vida de la solicitud del cliente: análisis de URL con veredicto de grababilidad, reserva de franja, entrega por rango, ampliación, revocación, y control administrativo por cliente.
- `on-demand-recording-slot-pool`: pool de slots del grabador: disponibilidad, exclusividad por ventana, auto-creación/liberación de slots temporales, programación de bordes de ventana y alineación con la retención del depurador.

### Modified Capabilities

(ninguno — se reutilizan `share-management` y patrones existentes sin cambiar sus requisitos)

## Impact

- Rutas: nuevas bajo `/grabacion-a-demanda` (auth + throttles), `routes/web.php`.
- Nuevo: `GrabacionDemandaController`, `App\Services\GrabacionDemanda\*` (StreamResolver, ReservaService, ReporteDemandaService), modelos `GrabacionReserva`/`GrabacionReservaItem`, vista `grabacion_demanda/index.blade.php`.
- Migraciones: `grabacion_reservas`, `grabacion_reserva_items`, índice de exclusión (`btree_gist`).
- Sidebar `layouts/app.blade.php` (grupo Navegación) + tour `interactive-tour`.
- Cross-repo: endpoint de sonda en Sistema_Grabador_Tcloud (Flask, puerto 5002).
- Hooks existentes sin cambio: `TcloudApiService` (crear/actualizar/eliminar canal), `StorageSyncService::syncFolder`, `ShareController::isRequestManaged`.
- Validación: `harness_route_contract`, harness nuevo del módulo, `tailwind_coverage_check`, tours.
- Mockup visual de referencia: `mockup-grabacion-a-demanda.html` (raíz, fuera de producción).

## Non-goals

- No modifica el comportamiento de Solicitud Puntual ni del módulo legacy "Medios Puntuales" (`grabaciones-puntuales`, queda intacto para usuarios existentes).
- No otorga `user_storages` al cliente: acceso solo por enlace temporal gestionado por el módulo.
- No intenta DRM, geo-bloqueo ni extracción con navegador headless en v1 (direct stream + patrones de proveedor + parseo HTML simple).
- No cambia la cadencia del grabador ni su depurador; solo alinea la retención del material de solicitudes.
- No aprueba/bloquea solicitudes: es autoservicio con exclusividad por ventana.
