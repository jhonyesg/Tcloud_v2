# Tasks: Catálogo de medios (TV, Radio y Prensa)

> Cada tarea se cierra con su check focused en verde, su evidencia observada y un commit de unidad de trabajo.
> El seguimiento vivo (estado, commits, riesgos) está en `odd/tasks/catalogo-medios-tv-radio-prensa.md`.

## 1. Esquema y modelo

- [ ] **1.1** Migración `2026_11_20_120000_allow_prensa_media_kind_in_medios`: `down()` del `CHECK` `medios_media_kind_check` (`('tv','radio')`) y `up()` que lo rehace con `('tv','radio','prensa')`. Sin tocar filas. Reversible.
- [ ] **1.2** `Medio`: `KIND_PRENSA = 'prensa'`, `KINDS = [tv, radio, prensa]`, scope `solicitables()` = `whereIn('media_kind', [tv, radio])`, y `esPrensa()`.
- [ ] **1.3** `MedioCatalogService::declare()`: la guarda `! $storage->enabled` deja de bloquear un contenedor de catálogo declarado `enabled = false` (los contenedores nuevos no deben indexarse, pero sí poder declarar medios).

## 2. Detección de prensa

- [ ] **2.1** `MedioCatalogService::detectKind()`: clasificar por extensión con tres familias —video → `tv`, audio → `radio`, documental (`pdf|jpg|jpeg|png|txt|doc|docx`) → `prensa`. Lo que no sea audio/video/documental deja de ser medio (hoy `bootstrapProposals()` lo descarta).
- [ ] **2.2** `sampleExtension()`: muestreo en tres niveles (archivos del outlet → archivos del día → archivos un nivel dentro del día), con tope de 3 carpetas-día por outlet.
- [ ] **2.3** `hasDayFolders()`: aceptar el layout documental — una carpeta sin carpetas-día es outlet si sus archivos (directos o en subcarpetas de día) son documentos fechados.
- [ ] **2.4** `proposeName()`: para un outlet de prensa la `region` queda en `null` (la carpeta padre es una categoría editorial, no una región).

## 3. Destino del medio y anti-duplicidad

- [ ] **3.1** `MedioCatalogService`: resolver el conjunto de `base_path` de otros storages (una consulta) y saltar en `collectChannels()` toda subcarpeta cuyo path físico sea el `base_path` de otro storage.
- [ ] **3.2** `resolveTarget()`: mantener la resolución al storage propio cuando el outlet tiene uno, y anclar en el contenedor con `subpath` cuando no lo tiene (`Patria` → `(37, 'Patria')`).

## 4. Blindaje: la prensa no es solicitable

- [ ] **4.1** `MedioCatalogService::availableFor()`: aplicar `scopeSolicitables()`. La prensa no llega al catálogo del cliente.
- [ ] **4.2** `PuntualRequestService::create()`: rechazar un medio de tipo `prensa` con un error que nombre la restricción, sin crear enlace ni registro.
- [ ] **4.3** `SolicitudPuntualController`: el filtro de tipo del catálogo del cliente solo ofrece `tv` y `radio`.

## 5. Raíces por mapear

- [ ] **5.1** `MedioCatalogService::containerRoots()`: raíces de contenedor (storages `grouped_by_subfolder`) con su conteo de outlets detectados y pendientes.
- [ ] **5.2** `MedioCatalogService::derivedRoots()`: raíces de TV derivadas — agrupar los storages planos de tipo TV por directorio padre — con los outlets huérfanos (carpeta con material y sin storage) reportados con su path exacto.
- [ ] **5.3** `Admin\MedioController::index()` / `indexJson()`: exponer las raíces agrupadas por tipo, con el conteo de outlets pendientes y la lista de huérfanos.

## 6. Datos de la raíz de prensa

- [ ] **6.1** `storage_providers.folder_layout` de `Diarios` (37) y `Revistas` (46) → `grouped_by_subfolder`.
- [ ] **6.2** Alta de los contenedores `Revistas 2` (`Disco_C/Prensa/Revistas_2`) e `Impresos 02` (`Disco_I/Impresos 02`), con `enabled = false` y sin `user_storages` (no son material navegable).
- [ ] **6.3** Declarar los outlets de prensa de `Disco_C/Prensa` y `Disco_I/Impresos 02` (alcance aprobado por el operador el 2026-11-20): `Espectador`, `El País`, `Nación`, `Opinión`, `Portafolio`, `Publimetros`, `Tiempo`, `QHB Manizales`, `Revista/{Portafolio, Semana, Summa, Prensario Tila, Report Colombia, Tecnología del Plástico}`, `Revistas_2/Agencia de Viajes`, `Patria`, `QHB Cali`, `QHB Medellín`.

## 7. Interfaz

- [ ] **7.1** `resources/views/admin/medios.blade.php`: sustituir el `<select>` de tipos por un grupo de botones (Todos · TV · Radio · Prensa) que filtre a la vez el bloque de raíces y la tabla de medios.
- [ ] **7.2** Tarjetas de familia con el conteo de medios declarados y de raíces; badge `PRENSA` en la tabla.
- [ ] **7.3** Bloque de huérfanos: lista de canales con material y sin storage, con el path exacto.
- [ ] **7.4** Acción de alta manual (storage + subpath + nombre + tipo), con las mismas validaciones que el remapeo.
- [ ] **7.5** `resources/views/layouts/app.blade.php`: etiqueta del panel "Medios" → "Catálogo de medios". La ruta `/admin/medios` no cambia.
- [ ] **7.6** Título de la pantalla y encabezado a "Catálogo de medios".
- [ ] **7.7** `npm run build` + `php tests/tailwind_coverage_check.php`.

## 8. Verificación

- [ ] **8.1** `tests/harness_catalogo_medios_prensa.php`: los 3 layouts de prensa se detectan y clasifican como `prensa`; un MP4 sigue siendo `tv` y un MP3 `radio`; una carpeta de configuración no es outlet.
- [ ] **8.2** Anti-duplicidad: escanear `Diarios` y `Revistas` no produce dos medios para la misma ruta física; ningún medio declarado comparte `physicalPath()` con otro.
- [ ] **8.3** Blindaje: `availableFor()` no devuelve ningún medio de prensa; `PuntualRequestService::create()` rechaza un medio de prensa sin crear enlace.
- [ ] **8.4** Raíces: las tres familias aparecen con su conteo; los 3 canales huérfanos de `Disco_I/television` se reportan y no se crea ningún storage.
- [ ] **8.5** El remapeo no altera el conteo de `files` ni crea storages (extensión de `harness_solicitud_puntual.php`).
- [ ] **8.6** `php tests/harness_route_contract.php` · `php tests/harness_solicitud_puntual.php` · `php tests/harness_solicitud_puntual.php` en verde.
- [ ] **8.7** Revisión independiente (riesgo alto: item 2 seguridad y item 3 contrato). El verificador comprueba que ningún medio de prensa es alcanzable desde el flujo del cliente.
- [ ] **8.8** Documentar el contrato del módulo en `AGENTS.md` (sección nueva) y cerrar el change en OpenSpec.
