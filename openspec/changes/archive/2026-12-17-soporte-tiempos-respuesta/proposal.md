## Why

Los tickets de soporte que hoy viven en el microservicio `Sistema_ticket_Tcloud` (`192.168.0.118:8080`, FastAPI + SQLite) no están integrados a Tcloud: cada cliente debe entrar a un panel aparte con su propio vocabulario de usuarios, y los tiempos que ese panel reporta como "primera respuesta" se derivan de heurísticas sobre el texto de los mensajes, no de una respuesta real. Tcloud ya tiene la identidad (`users`), la prueba de entrega (`shares.created_at` + `files`) y el scope por cliente (`user_storages`); el módulo de soporte debe leer de ahí, con los usuarios de Tcloud como único espacio de nombres.

## What Changes

- Nuevo módulo **Soporte y Tiempos de Respuesta** en `/soporte` (cliente) con pestañas de administración embebidas, siguiendo el patrón de `solicitud-puntual`.
- **Espejo de solo lectura** en PostgreSQL de `clients`, `chats`, `tickets`, `messages`, `ticket_messages` y `ticket_changes`, sincronizado por comando programado contra la API del microservicio. Sin consultas HTTP en el request.
- Tabla pivote `tk_client_user` que **es a la vez habilitación y mapeo**: `user_id` (identidad) + `remote_code` (string estable) + `enabled` + `note`. El nombre que se muestra es `users.username`.
- Panel de administración `/admin/soporte` para asignar qué usuarios ven el módulo y a qué cliente remoto corresponden.
- Tres relojes por ticket: acuse (débil, del chat), **entrega (fuerte: `shares.created_at` de Tcloud vinculado por token)** y cierre (`ticket_changes`).
- Índice único funcional `LOWER(username)` en `users` para que `users.username` sea etiqueta canónica y el login determinista.
- Sidebar gateado: sin fila habilitada el módulo no existe para el usuario; admin siempre.

## Capabilities

### New Capabilities
- `soporte/tenant-scope`: visibilidad por cliente como muro server-side, gating del módulo por usuario, y panel de asignación administrado.
- `soporte/mirror-sync`: contrato del espejo (tablas, huella de cambio, sync incremental, estado de frescura, degradación sin el servicio remoto).
- `soporte/response-clocks`: definición y cálculo de los tres relojes, con la entrega verificada por evidencia de `shares` de Tcloud.
- `soporte/dashboard`: tablero, bandeja, detalle, control por cliente y exportación.

### Modified Capabilities
_(ninguna: el cambio es aditivo, no altera requisitos existentes)_

## Impact

- **Migraciones nuevas** (7 tablas espejo + pivote + `tk_sync_state` + índice `LOWER(username)`).
- **Nuevo**: `App\Services\Soporte\*` (`MirrorSync`, `TenantScope`, `ResponseClocks`, `MediumLink`), `App\Http\Controllers\SoporteController`, `App\Http\Controllers\Admin\SoporteAdminController`, `App\Console\Commands\SoporteSyncCommand`, `App\Http\Middleware\EnsureSoporteEnabled`, `config/soporte.php`.
- **Modificados**: `routes/web.php`, `routes/console.php`, `bootstrap/app.php` (alias), `layouts/app.blade.php` (entrada condicional), `app/Providers/AppServiceProvider.php` (flag del sidebar).
- **Dependencia externa nueva**: `GET /api/v1/*` del microservicio en `192.168.0.118:8080` con `X-API-Key` dedicada. No se modifica el microservicio ni su base.
- **No breaking**: ningún contrato existente de Tcloud cambia.

## Non-goals

- No se reescribe el segmentador ni la ingesta: el microservicio sigue siendo el único que habla con el scraper.
- No se toca `Mis Archivos`, `Compartidos` ni `Solicitud Puntual`; el marcado explícito de ticket al crear un share queda para un change posterior.
- No se implementa escritura hacia el microservicio (ni `PATCH`, ni `bulk`, ni re-segmentación).
- No se corrigen los tiempos que el panel remoto ya publica: se documenta su naturaleza y se calculan los propios con evidencia.
