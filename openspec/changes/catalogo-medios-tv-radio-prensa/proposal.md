# Catálogo de medios: TV, Radio y Prensa

## Why

El módulo de administración del catálogo de medios (`/admin/medios`) hoy cubre **solo TV y Radio**, y lo cubre a medias:

- **La prensa no existe en el catálogo.** Hay 13 outlets de prensa en disco (`Disco_C/Prensa`: Espectador, El País, Nación, Opinión, Portafolio, Publimetros, Revista, Tiempo, QHB Manizales, Patria, QHB Cali, Revista/…, Revistas_2/…) más uno en `Disco_I/Impresos 02` (QHB Medellín). Todos tienen storage —o deberían— y **ninguno** está declarado como medio. La causa es doble: el tipo de medio se deduce de la extensión de un archivo de audio/video (`MedioCatalogService::bootstrapProposals()` descarta lo que no sea `mp4`/`mp3`), y el árbol de prensa vive en `Disco_C/Prensa`, cuyo storage (`Diarios`, id 37) está declarado como `folder_layout = flat`, no como contenedor.
- **La prensa tiene tres layouts físicos distintos** y el detector actual solo reconoce uno. `Espectador/20261120/{imagenes, pdf_paginas_ocr}` tiene carpeta-día; `El_Pais/20261115/` + `Pais - 20261115.pdf` tiene carpeta-día *y* PDF suelto; `Opinion/Opinion_20261118.pdf` no tiene carpeta-día y pone el día en el nombre del archivo. La prueba estructural `hasDayFolders()` no ve el tercer layout.
- **La sección "Contenedores por mapear" solo lista los 5 contenedores de radio.** Las raíces de TV (`Disco_A|television`, `Disco_B|television`, `Disco_C/television`, `Disco_I/television`) y la raíz de prensa no aparecen, así que el administrador no tiene forma de saber que le falta mapear.
- **Hay 3 canales de TV huérfanos en Disco_I** (`Canal_Congreso`, `Telemedillin`, `tv_Siglo_01`) que no tienen storage propio y por lo tanto no existen para el catálogo ni para Mis Archivos.
- **El filtro de tipo es un desplegable `<select>`** ("Todos los tipos / TV / Radio"), mientras que el módulo de Solicitud Puntual ya usa botones por tipo. El operador pidió la misma interacción y un nombre de módulo más explícito.

## What Changes

- **El tipo de medio admite `prensa`.** `Medio::KINDS` pasa a `['tv', 'radio', 'prensa']` y una migración reversible rehace el `CHECK` de `medios.media_kind` (`('tv','radio')` → `('tv','radio','prensa')`).
- **Detección de outlets de prensa.** Una nueva regla reconoce un outlet de prensa por su contenido documental (`pdf|jpg|jpeg|png|txt|doc|docx`) y por la fecha `DDMMYYYY` que aparece en el nombre del archivo o en la carpeta-día. El muestreo de extensión baja un nivel más que hoy, porque en el layout de prensa el archivo cuelga del día (`Espectador/20261120/pdf_paginas_ocr/01.pdf`) o cuelga directo del outlet sin carpeta-día (`Opinion/Opinion_20261118.pdf`).
- **Blindaje: la prensa no es solicitable.** `MedioCatalogService::availableFor()` deja de devolver los medios de prensa. El módulo de Solicitud Puntual arma una grilla de slots a partir del instante del nombre del archivo (`_DDMMYYYY_HHMMSS`); un PDF de prensa es atómico (día completo o nada) y no tiene esa estructura. Es la razón por la que `prensa` es un tipo de catálogo y no un tipo de entrega.
- **La sección de raíces por mapear cubre las tres familias.** Las raíces de prensa (`Disco_C/Prensa`, `Disco_C/Prensa/Revista`, `Disco_C/Prensa/Revistas_2`, `Disco_I/Impresos 02`) se convierten en contenedores declarados; las raíces de TV se derivan de los storages planos agrupados por directorio padre, sin crear un storage nuevo sobre el árbol (ver `design.md` D3).
- **Regla anti-duplicidad al escanear.** Al recorrer un contenedor se salta toda subárbol cuyo path físico sea el `base_path` de otro storage: ese subárbol lo cubre el escaneo de ese storage. Sin esto, `Revista/Portafolio` se declararía dos veces (sobre `Diarios` y sobre `Revistas`).
- **Los 3 canales TV huérfanos se reportan**, no se crean solos: aparecen listados como "requiere storage" con el path exacto. Los permisos de un storage nuevo son una decisión de negocio, no del catálogo.
- **Interfaz.** El `<select>` de tipos se reemplaza por botones (Todos · TV · Radio · Prensa) que filtran las dos secciones de la pantalla a la vez. El módulo se renombra a **"Catálogo de medios"** en el panel izquierdo, en el título de la pantalla y en el encabezado del catálogo.

## Capabilities

### Modified Capabilities

- `media-catalog`: el catálogo pasa a cubrir tres familias de medio (TV, Radio, Prensa); se agrega la detección del layout documental de prensa, la regla anti-duplicidad de escaneo, el blindaje que separa "catalogado" de "solicitable", y las raíces de TV y prensa en la sección de mapeo.
- `puntual-request-workflow`: el catálogo que el cliente puede pedir queda explícitamente limitado a TV y Radio; la prensa queda fuera por su estructura atómica.

### Affected (sin cambio de contrato)

- `share-management`, `share-link-lifecycle`: sin cambios. La prensa no genera enlaces en este change.

## Non-goals

- **No se entrega prensa al cliente.** No hay solicitudes de prensa, ni franjas, ni enlaces. `prensa` es un tipo de catálogo; hacerlo solicitable es otro change (modo día completo).
- **No se crean storages para los canales TV huérfanos.** El catálogo los reporta; crearlos (y decidir quién los ve) es una operación de negocio en `/admin/storages`.
- **No se declara la variante `corto`.** `Disco_B/television/corto/Canal_Rcn_C` graba con otra nomenclatura (`RCN_191126_000001.mp4`, cadencia 5 min) que el parser de slots no entiende. Queda fuera del catálogo.
- **No se tocan `files` ni el sync.** El medio sigue siendo un índice sobre `(storage_id, subpath)`. No se crean, mueven ni duplican filas de `files`.
- **No se renombra la ruta `/admin/medios`.** Cambia la etiqueta visible, no la URL: la ruta es el ancla del `data-nav-path` del panel y de los marcadores existentes.
- **No se migra el `region` de los medios ya declarados.** Hay 8 radios con `region = 'Bogotá'` que en realidad son regionales (Tropicana Pasto, Popayan, Pereira…), pero corregir eso es un change aparte.

## Impact

- **Migración**: `2026_11_20_120000_allow_prensa_media_kind_in_medios` (reversible; solo rehace el `CHECK`).
- **Modelos**: `Medio` (`KIND_PRENSA`, `KINDS`, scope `solicitables()`).
- **Servicios**: `MedioCatalogService` (detección de prensa, anti-duplicidad, raíces, blindaje en `availableFor()`).
- **Controladores**: `Admin\MedioController` (raíces por tipo, propuesta de alta de outlet sin storage).
- **Vistas**: `resources/views/admin/medios.blade.php` (botones de tipo, badge PRENSA, bloque de huérfanos), `resources/views/layouts/app.blade.php` (etiqueta del panel).
- **Comandos**: `medios:bootstrap` y `medios:remapear` heredan la detección nueva sin cambio de firma.
- **Datos**: `storage_providers.folder_layout` de `Diarios` (37) y `Revistas` (46) a `grouped_by_subfolder`; alta de `Disco_C/Prensa/Revistas_2` y `Disco_I/Impresos 02` como contenedores.
- **Riesgo alto**: item 2 (seguridad — el blindaje decide qué medios puede pedir el cliente) e item 3 (el contrato `Medio::KINDS` y el `CHECK` de `medios.media_kind` los consumen `MedioController`, `SolicitudPuntualController` y `PuntualReportService`). Exige verificador independiente antes de cerrar.
- **Harness nuevo**: `tests/harness_catalogo_medios_prensa.php`; se extiende `harness_solicitud_puntual.php` con la aserción de blindaje.
