## ADDED Requirements

### Requirement: Edición de canal permite extraer el stream desde la página del medio

`CanalController::edit` SHALL mostrar en la vista Editar Canal un campo paralelo
opcional para pegar la página del medio y un botón "Extraer link" que llame al
endpoint de extracción del canal. El campo `Link de Origen` SHALL conservar el
pegado manual directo. Una extracción exitosa SHALL mostrar el stream detectado
en una confirmación y solo al confirmarla el usuario SHALL copiar el `url_stream`
en `Link de Origen` (y proponer `Detalle` sólo si está vacío) sin guardar el
canal; SHALL ofrecer mantener el link actual y restaurar el link anterior antes
de guardar. El guardado y la sincronización con el grabador SHALL seguir
ocurriendo únicamente al enviar el formulario existente.

#### Scenario: Editar Canal ofrece el campo paralelo y conserva el campo directo

- **WHEN** un usuario autorizado abre `GET /grabaciones-puntuales/canales/{canal}/edit`
- **THEN** la vista incluye el campo de página del medio y el botón "Extraer link"
- **AND** el campo `link_origen` y el botón de guardar siguen presentes con su comportamiento actual

#### Scenario: Extracción exitosa pide confirmación y rellena Link de Origen sin persistir

- **WHEN** el usuario pega una página resoluble en el campo paralelo y la extracción devuelve un `url_stream`
- **THEN** la vista muestra una confirmación con el link detectado y NO altera `link_origen` todavía
- **AND** al confirmar, el campo `link_origen` se llena con ese stream sin actualizar la fila `canales` hasta que el usuario pulsa "Guardar y Sincronizar"

#### Scenario: El usuario puede mantener o restaurar el link anterior

- **WHEN** el usuario pulsa "Mantener el actual" o, tras aplicar, "Restaurar link anterior"
- **THEN** `link_origen` conserva o recupera el valor previo a la extracción

#### Scenario: Extracción fallida deja el formulario utilizable

- **WHEN** la extracción falla
- **THEN** la vista muestra el motivo y conserva el valor previo de `link_origen`
- **AND** el usuario puede pegar el stream manualmente y guardar como antes

### Requirement: El módulo informa el alcance de la extracción de link

El listado de Medios Puntuales SHALL mostrar una tarjeta visualmente destacada de acompañamiento con IA (con badge "Apoyo con IA") que explique que la extracción de link desde la página del medio está disponible al editar un canal, que aplica solo para emisoras y que también existe para televisión (solo canales de TV) con aproximadamente el 80 % de los medios de streaming visibles desde Internet. La vista Editar Canal SHALL mostrar el badge "Apoyo con IA" y un texto de ayuda acorde al tipo de grabador (emisora o TV).

#### Scenario: El listado muestra la nota de alcance

- **WHEN** un usuario autorizado abre `/grabaciones-puntuales/canales`
- **THEN** la vista muestra la nota de acompañamiento, indicando que aplica solo para emisoras y que también existe para televisión con ~80 % de medios de streaming visibles desde Internet

#### Scenario: Editar Canal aclara el alcance según el tipo

- **WHEN** el usuario abre Editar Canal de un canal de radio o de TV
- **THEN** el texto de ayuda de la extracción dice que aplica solo para emisoras (radio) o solo para televisión con ~80 % de streams visibles desde Internet (TV)
