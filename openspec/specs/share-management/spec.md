# share-management Specification

## Purpose
Definir una administración de enlaces compartidos que permita consultar, ordenar, filtrar y depurar grandes conjuntos de shares sin cargar toda la colección en el navegador ni ejecutar borrados no autorizados.

## Requirements

### Requirement: Listado server-side de shares

El sistema SHALL ofrecer un listado paginado de los shares del usuario autenticado. SHALL aceptar filtros combinables por texto de recurso, permiso, estado de expiración, estado de disponibilidad, storage, fecha de creación, fecha de expiración y fecha de último acceso. SHALL aceptar ordenamiento por nombre, fecha de creación, fecha de expiración, accesos, tamaño, **permiso y estado de expiración**, con dirección ascendente o descendente. **El orden por permiso SHALL agrupar por nivel (Lectura → Escritura/Subida → Completo), no por orden alfabético de la cadena almacenada. El orden por estado de expiración SHALL agrupar por Sin vencimiento, Activo y Expirado, no por valor crudo de `expires_at`.**

El servidor SHALL reconocer un vocabulario cerrado y explícito de parámetros de filtro, de modo que ningún filtro enviado por la interfaz quede sin efecto. El estado de expiración sin vencimiento SHALL ser seleccionable con el valor `never`; el estado de expiración SHALL ser seleccionable con `active` y `expired`; la disponibilidad SHALL ser seleccionable con `available`, `missing` y `unknown`; los rangos de fechas SHALL ser seleccionables con `created_from`, `created_to`, `expires_from` y `expires_to`. Un parámetro de filtro con valor no reconocido SHALL ser rechazado, no ignorado.

El listado SHALL entregar un contrato de respuesta estable consumible por la interfaz: cada share SHALL incluir `id`, `token`, `public_url`, `permissions`, `expires_at`, `created_at`, `is_expired`, `expiry_status` con valores `never`, `active` o `expired`, `has_password` y `access_logs_count`; el recurso asociado SHALL incluir `id`, `name`, `path`, `size`, `mime_type`, `is_folder`, `storage_provider_id` y `availability_state` con valores `available`, `missing` o `unknown`. El servidor SHALL calcular los contadores de administración con consultas agregadas y SHALL NOT hidratar la colección completa de shares para contarlos.

#### Scenario: Listado inicial acotado

- **WHEN** el usuario abre la vista de compartidos sin filtros
- **THEN** el servidor devuelve una primera página con metadatos de paginación y no serializa `password_hash`

#### Scenario: Filtros combinados

- **WHEN** el usuario combina estado expirado, permiso de lectura y un rango de fecha de creación
- **THEN** el servidor devuelve únicamente shares que cumplen todas las condiciones y los contadores reflejan el resultado filtrado

#### Scenario: Filtro de sin vencimiento

- **WHEN** el usuario selecciona el estado sin vencimiento
- **THEN** el servidor devuelve únicamente shares sin fecha de expiración
- **AND** SHALL NOT devolver shares con fecha de expiración presente

#### Scenario: Filtro de disponibilidad

- **WHEN** el usuario selecciona la disponibilidad `missing`
- **THEN** el servidor devuelve únicamente shares cuyo recurso está confirmado como ausente
- **AND** SHALL NOT incluir shares con recurso en estado `unknown`

#### Scenario: Rango de fechas de expiración

- **WHEN** el usuario define un rango de fechas de expiración
- **THEN** el servidor devuelve únicamente shares cuya fecha de expiración cae dentro del rango
- **AND** los enlaces sin vencimiento SHALL quedar fuera del resultado

#### Scenario: Ordenamiento inválido

- **WHEN** la petición solicita un campo de ordenamiento o dirección no permitidos
- **THEN** el servidor rechaza la petición con `422` y no ejecuta una columna arbitraria como SQL

#### Scenario: Alcance por propietario

- **WHEN** un usuario solicita el listado de compartidos
- **THEN** nunca recibe shares creados por otro usuario, salvo una operación explícitamente autorizada para administrador

#### Scenario: Orden por nivel de permiso

- **WHEN** el usuario solicita ordenamiento por `permission` ascendente
- **THEN** el servidor devuelve primero los shares de Lectura, luego Escritura y Subida (mismo nivel) y al final los de Completo

#### Scenario: Orden por estado de expiración

- **WHEN** el usuario solicita ordenamiento por `status` ascendente
- **THEN** el servidor agrupa primero los shares Sin vencimiento, luego los Activos y al final los Expirados

#### Scenario: Cada share expone su estado de expiración

- **WHEN** el servidor devuelve la página de shares
- **THEN** cada share incluye `expiry_status` con valor `never`, `active` o `expired` coherente con su `expires_at`
- **AND** ningún share aparece como "no verificado" por falta de ese campo

#### Scenario: Contadores de administración consistentes

- **WHEN** el servidor devuelve la página de shares
- **THEN** los contadores `total`, `expired`, `permanent`, `missing` y `unknown` reflejan el conjunto del usuario y el estado de expiración y de disponibilidad de cada recurso
- **AND** el contador `missing` cuenta recursos confirmados ausentes, no shares sin recurso asociado

### Requirement: Controles visuales de búsqueda y ordenamiento

La interfaz de compartidos SHALL mostrar búsqueda, filtros rápidos, rango de fechas, control de limpiar filtros y encabezados clickeables para invertir el orden, **incluyendo los encabezados de Permiso y Estado de expiración**. SHALL conservar la selección, el estado de carga y los errores de forma coherente cuando cambia de página o filtro.

#### Scenario: Orden ascendente y descendente
- **WHEN** el usuario hace click en el mismo encabezado dos veces
- **THEN** el primer click ordena ascendentemente y el segundo invierte a descendente con un indicador visual

#### Scenario: Orden por Permiso
- **WHEN** el usuario hace click en el encabezado "Permiso"
- **THEN** el servidor ordena por nivel de permiso y la columna muestra el indicador visual de orden activo

#### Scenario: Orden por Estado
- **WHEN** el usuario hace click en el encabezado "Estado"
- **THEN** el servidor agrupa por Sin vencimiento, Activo y Expirado y la columna muestra el indicador visual de orden activo

#### Scenario: Limpiar filtros
- **WHEN** el usuario pulsa "Limpiar filtros"
- **THEN** se eliminan búsqueda, fechas, estados y permisos, se restablece el orden por defecto y se solicita la primera página

#### Scenario: Error de consulta
- **WHEN** el listado server-side falla
- **THEN** la interfaz muestra un estado de error accionable y no presenta los datos anteriores como si fueran actuales

### Requirement: Previsualización de depuración bulk

El sistema SHALL permitir previsualizar una operación bulk usando IDs seleccionados o el conjunto definido por los filtros actuales. La previsualización SHALL devolver la cantidad afectada y un resumen por estado, permiso y disponibilidad sin modificar datos. **Cuando el alcance son todos los resultados filtrados, la operación SHALL respetar el orden visible (`sort` + `direction`) del usuario y SHALL poder paginarse usando un cursor estable por id sin perder ni duplicar filas.**

La previsualización SHALL estar disponible como endpoint propio y SHALL responder con éxito ante cualquier solicitud válida del usuario autenticado. La respuesta SHALL exponer la forma `count` y `summary`, y `summary` SHALL contener las claves `expired`, `permanent`, `missing`, `unknown` y `permissions`. Un parámetro de filtro o de alcance no reconocido SHALL ser rechazado con error de validación, no con error de servidor.

#### Scenario: Previsualización de expirados

- **WHEN** el usuario solicita previsualizar la eliminación de todos los shares expirados de su listado
- **THEN** recibe el total y el desglose de candidatos, y la base de datos permanece sin cambios

#### Scenario: Filtros sin coincidencias

- **WHEN** una previsualización no encuentra shares autorizados
- **THEN** devuelve cantidad cero y la interfaz deshabilita la confirmación de borrado

#### Scenario: El resumen distingue las dimensiones del estado

- **WHEN** el usuario previsualiza un conjunto que mezcla estados y permisos
- **THEN** la respuesta desglosa expirados, sin vencimiento, no disponibles, no verificados y la distribución por permiso

### Requirement: Depuración bulk autorizada

El sistema SHALL ejecutar la eliminación bulk mediante una operación server-side que vuelva a aplicar el alcance del usuario y los filtros recibidos. SHALL eliminar únicamente shares y sus logs asociados; nunca SHALL eliminar el `File`, su archivo físico ni transcripciones. La respuesta SHALL incluir cantidades eliminadas, omitidas y fallidas.

La operación SHALL estar disponible como endpoint propio y SHALL responder con éxito ante cualquier solicitud válida del usuario autenticado. La respuesta SHALL exponer las formas `deleted_count`, `omitted_count` y `failed_count`, además de los identificadores omitidos. Cuando el conjunto a eliminar haya cambiado entre la previsualización y la confirmación, el servidor SHALL rechazar la operación con conflicto y SHALL NOT eliminar nada.

#### Scenario: Eliminación de varios shares

- **WHEN** el usuario confirma una previsualización con varios enlaces autorizados
- **THEN** los enlaces quedan revocados, sus logs se eliminan por la relación existente y la respuesta informa el total eliminado

#### Scenario: Share fuera del alcance

- **WHEN** el payload incluye un ID que no pertenece al usuario
- **THEN** ese ID no se elimina y la respuesta lo reporta como omitido o no autorizado

#### Scenario: Falla parcial

- **WHEN** una parte de la operación bulk no puede completarse
- **THEN** el servidor devuelve un resumen explícito y la interfaz no elimina visualmente los elementos cuya eliminación no fue confirmada

#### Scenario: La revocación invalida el acceso público

- **WHEN** el usuario revoca un enlace, individual o en bloque
- **THEN** el token deja de resolver y una petición pública posterior recibe `404`
- **AND** el recurso del enlace nunca se elimina del disco

### Requirement: Verificación bulk completa de disponibilidad

El sistema SHALL permitir al usuario verificar la disponibilidad de los archivos asociados a sus shares sobre el conjunto definido por los filtros actuales. SHALL recorrer el conjunto completo en lotes server-side, **garantizando que cada share que cumple los filtros es verificado exactamente una vez**. SHALL devolver un cursor estable (`next_cursor`) y un indicador (`has_more`) que permita al cliente iterar sin heurísticas. **Cuando el usuario ha definido un orden visible (sort + direction), SHALL preservarlo al paginar.**

La verificación SHALL estar disponible como endpoint propio y SHALL responder con éxito ante cualquier solicitud válida del usuario autenticado. La respuesta SHALL exponer las formas `checked`, `available`, `missing`, `unknown`, `has_more` y `next_cursor`, de modo que la suma de `checked` al terminar sea igual al total del conjunto filtrado.

#### Scenario: Verificación completa sobre filtro con más resultados que un lote

- **WHEN** el usuario pulsa "Verificar disponibilidad" sobre un conjunto filtrado mayor que el batch size
- **THEN** el cliente itera hasta que `has_more === false` y la suma de `checked` es igual al total filtrado

#### Scenario: Último lote menor que batch size por efecto del filtro

- **WHEN** el último lote devuelve menos filas que el batch size porque el filtro acota el resultado (no porque se acabó el dataset)
- **THEN** el cliente continúa usando `next_cursor` hasta recibir `has_more === false`

#### Scenario: Orden visible preservado durante la verificación

- **WHEN** el usuario tiene un orden visible definido (por ejemplo `permission asc`) y dispara la verificación bulk
- **THEN** la query server-side respeta ese orden y los IDs procesados avanzan monotónicamente por id como tiebreaker

#### Scenario: Cancelación implícita por cambio de filtro

- **WHEN** el usuario aplica un nuevo filtro o limpia los filtros durante un barrido en curso
- **THEN** el siguiente batch que retorne el cliente pertenece al nuevo conjunto filtrado y la cuenta total reinicia desde cero

### Requirement: Contrato de respuesta de los endpoints de depuración

Los endpoints de previsualización, depuración y verificación de compartidos SHALL exponer una forma de respuesta estable que la interfaz pueda consumir sin transformaciones ad-hoc. La previsualización SHALL exponer `count` y `summary`; la depuración SHALL exponer `deleted_count`, `omitted_count` y `failed_count`; la verificación SHALL exponer `checked`, `available`, `missing`, `unknown`, `has_more` y `next_cursor`. Ninguno de estos endpoints SHALL responder con error de servidor ante una solicitud válida de un usuario autenticado.

#### Scenario: La interfaz consume la forma publicada

- **WHEN** la interfaz lee la respuesta de cualquiera de los tres endpoints
- **THEN** las claves que consume existen en la respuesta
- **AND** la ausencia de una clave no se manifiesta como un valor indefinido en pantalla

#### Scenario: Solicitud válida nunca degrada a error de servidor

- **WHEN** un usuario autenticado envía a cualquiera de los tres endpoints una solicitud que cumple el contrato
- **THEN** el servidor responde con un código de éxito o un error de validación o autorización
- **AND** SHALL NOT responder con error de servidor

### Requirement: Los enlaces gestionados por un flujo de solicitud están protegidos

Un enlace compartido que pertenece a una solicitud gestionada por un flujo de entrega (solicitud de backup de producción o solicitud puntual de TV y Radio) SHALL NOT ser modificable ni eliminable desde el módulo de compartidos.

La protección SHALL aplicarse a la edición del enlace, al borrado individual y a la depuración masiva. La depuración masiva SHALL excluir los enlaces gestionados del conjunto a eliminar y SHALL reportar cuántos fueron excluidos y cuáles fueron.

El enlace SHALL seguir siendo accesible por su URL pública mientras la solicitud que lo respalda esté vigente, y SHALL dejar de servir el material cuando la solicitud se revoque.

#### Scenario: Edición de un enlace gestionado

- **WHEN** el propietario intenta cambiar la fecha de vencimiento de un enlace que pertenece a una solicitud gestionada
- **THEN** el sistema rechaza la operación e informa que el enlace pertenece a una solicitud y que debe revocarse desde el módulo que la originó

#### Scenario: Borrado de un enlace gestionado

- **WHEN** el propietario intenta eliminar un enlace que pertenece a una solicitud gestionada
- **THEN** el sistema rechaza la operación y el enlace conserva su vigencia original

#### Scenario: Depuración masiva con enlaces gestionados

- **WHEN** una depuración masiva incluye enlaces gestionados y no gestionados
- **THEN** el sistema elimina solo los no gestionados
- **AND** la respuesta reporta el conteo y los identificadores de los enlaces protegidos

#### Scenario: El enlace sigue sirviendo mientras la solicitud está vigente

- **WHEN** el titular abre la URL pública de un enlace gestionado por una solicitud viva
- **THEN** el enlace sirve el material correctamente

### Requirement: El conteo de la previsualización es el que se confirma

La previsualización de la depuración masiva SHALL devolver como `count` el número de enlaces que la operación va a eliminar, es decir, la selección menos los enlaces gestionados por un flujo de solicitud, y SHALL reportar aparte cuántos quedan protegidos en `protected_count`.

La depuración masiva SHALL comparar el `confirm_count` recibido contra ese mismo número, y SHALL rechazar la operación con `409` si no coinciden. El valor que confirma la interfaz es el `count` de la previsualización.

#### Scenario: Previsualización con enlaces protegidos

- **WHEN** la selección incluye 3 enlaces gestionados por una solicitud y 7 normales
- **THEN** la previsualización devuelve `count` 7 y `protected_count` 3

#### Scenario: Confirmación con el conteo de la previsualización

- **WHEN** el cliente confirma la depuración con `confirm_count` 7
- **THEN** la operación elimina los 7 enlaces no gestionados, deja intactos los 3 protegidos y los reporta en `protected_count` y `protected_ids`

#### Scenario: Conteo desactualizado

- **WHEN** el cliente confirma con un `confirm_count` que no corresponde a la previsualización
- **THEN** el servidor responde `409` y no borra nada
