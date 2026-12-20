# puntual-link-extraction Specification

## Purpose

Permite al dueño de un canal de Medios Puntuales pegar la página donde se emite
un medio y obtener, mediante la cadena de extracción centralizada de Grabación a
demanda, la URL del stream que se usará en Link de Origen.

## Requirements

### Requirement: Extracción opcional de stream desde la página del medio

La pantalla Editar Canal SHALL ofrecer un campo paralelo opcional "Página del
medio" y un botón "Extraer link", y SHALL conservar `Link de Origen` con el
pegado directo actual. Al extraer con éxito, el sistema SHALL devolver el
`url_stream` resuelto y la vista SHALL mostrar una confirmación con el link
detectado y el link actual, SIN modificar `Link de Origen` todavía. Solo cuando
el usuario confirme explícitamente SHALL copiar el `url_stream` en `Link de
Origen` (y proponer `nombre_sugerido` en `Detalle` solo si ese campo está vacío)
sin persistir el canal; SHALL ofrecer mantener el link actual sin cambios y, tras
aplicar, permitir restaurar el link anterior antes de guardar. El guardado y la
sincronización con el grabador SHALL seguir ocurriendo solo al enviar el
formulario existente.

#### Scenario: El dueño pega la página y extrae el stream

- **WHEN** el dueño de un canal envía a extraer una URL de página pública que la cadena puede resolver
- **THEN** el sistema responde un `url_stream` y la vista muestra una confirmación con el link detectado
- **AND** `Link de Origen` no cambia hasta que el usuario confirma explícitamente
- **AND** al confirmar, la vista llena `Link de Origen` con ese valor sin modificar la fila `canales` hasta que el usuario pulsa "Guardar y Sincronizar"

#### Scenario: El usuario mantiene el link actual

- **WHEN** la confirmación está visible y el usuario pulsa "Mantener el actual"
- **THEN** `Link de Origen` conserva su valor previo y no se guarda nada

#### Scenario: El usuario confirma y puede restaurar el link anterior

- **WHEN** el usuario pulsa "Actualizar link" y luego "Restaurar link anterior"
- **THEN** `Link de Origen` vuelve al valor que tenía antes de la extracción

#### Scenario: El pegado directo del stream sigue funcionando

- **WHEN** el usuario pega la URL cruda del stream en `Link de Origen` y guarda
- **THEN** el flujo actual de `update()` se ejecuta sin cambios

#### Scenario: La extracción falla sin bloquear el formulario

- **WHEN** la URL no es accesible, no tiene stream grabable o la sonda no está disponible
- **THEN** la vista muestra un error explícito y conserva el valor previo de `Link de Origen`
- **AND** el usuario puede seguir pegando la URL del stream manualmente y guardar

#### Scenario: La URL pegada ya es un stream directo

- **WHEN** la URL en el campo paralelo es un stream directo reconocible
- **THEN** la cadena lo valida con la sonda del grabador y devuelve ese mismo `url_stream` sin llamar a IA

### Requirement: Reutilización centralizada de la cadena de extracción y de la configuración IA

La extracción de Medios Puntuales SHALL usar la misma cadena centralizada de
Grabación a demanda (skill guardado → determinista → IA con el gateway
configurado → navegador), la misma configuración `grabacion.ia.*` y el mismo
repositorio global de skills. SHALL NO crear configuración IA propia ni copiar
lógica de extracción. Un cambio en la configuración IA administrada en Grabación
a demanda SHALL aplicar a la siguiente extracción sin deploy. Las ejecuciones
SHALL alimentar skills y telemetría de uso globales; las búsquedas de Medios
Puntuales NO SHALL registrarse en el historial de búsquedas de Grabación a
demanda.

#### Scenario: Skill existente resuelve sin consumir IA

- **WHEN** se extrae una página de un dominio con skill activo
- **THEN** el resultado usa `tecnica = skill` y no se llama al gateway

#### Scenario: La configuración IA es la de Grabación a demanda

- **WHEN** el admin cambia el modelo, la key o `ia_activa` en la configuración de Grabación a demanda
- **THEN** la siguiente extracción de Medios Puntuales usa esa configuración sin cambios de código

#### Scenario: Una extracción de Puntuales no ensucia el historial de Grabación a demanda

- **WHEN** un cliente extrae un link desde Editar Canal
- **THEN** no se inserta una fila en las búsquedas de Grabación a demanda para ese usuario

### Requirement: Autorización y alcance de la extracción

El endpoint de extracción SHALL exigir sesión autenticada y SHALL autorizar solo
al dueño del canal (`canales.usuario_id`) o a un administrador; un tercero SHALL
recibir 403. SHALL estar sujeto a rate limit. La validación SSRF de la cadena
SHALL rechazar URLs internas o esquemas distintos de http/https.

#### Scenario: Dueño del canal autorizado

- **WHEN** el usuario dueño del canal llama al endpoint de extracción de su canal
- **THEN** la extracción se ejecuta

#### Scenario: Admin autorizado

- **WHEN** un administrador llama al endpoint de extracción de cualquier canal
- **THEN** la extracción se ejecuta

#### Scenario: Usuario ajeno rechazado

- **WHEN** un usuario autenticado que no es dueño ni administrador llama al endpoint
- **THEN** el endpoint responde 403 y no ejecuta la extracción

#### Scenario: URL interna rechazada

- **WHEN** el usuario pega `http://127.0.0.1/...` o un esquema no http/https
- **THEN** la extracción responde error de URL no permitida sin acceder al destino

### Requirement: Sonda con el grabador del canal y notificación de progreso

La validación del stream candidato SHALL sondearse contra el grabador del canal
(`canales.grabador_id`) cuando exista; si no hay grabador disponible SHALL fallar
de forma explícita sin inventar veredicto. El endpoint SHALL transmitir eventos
de progreso (NDJSON `paso`) y un evento final `resultado` con `url_stream`,
`nombre_sugerido`, `media_kind`, `veredicto`, `reservable` y `tecnica`; en error
SHALL emitir un evento `error` con mensaje legible sin exponer detalles internos.

#### Scenario: Sonda en el grabador del canal

- **WHEN** el canal pertenece a un grabador y el candidato es válido
- **THEN** la sonda se ejecuta contra la URL base de ese grabador

#### Scenario: Progreso emitido y resultado final

- **WHEN** la vista inicia la extracción
- **THEN** recibe eventos `paso` que actualizan la lista de progreso y un evento `resultado` final

#### Scenario: Error legible para el cliente

- **WHEN** la extracción no puede resolverse
- **THEN** la vista muestra el mensaje de error y conserva el formulario editable
