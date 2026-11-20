## Purpose

Precisar el alcance del catálogo que el cliente puede pedir en el módulo de Solicitud Puntual: el catálogo de medios crece a tres familias (televisión, radio y prensa), pero la entrega por franja horaria sigue siendo un affair de televisión y radio.

## MODIFIED Requirements

### Requirement: El módulo lista únicamente los medios no asignados

El módulo de solicitud puntual SHALL listar solo los medios que el solicitante **no** tiene asignados **y** cuyo tipo sea `tv` o `radio`. Un medio se considera asignado cuando el solicitante tiene permiso de lectura sobre el storage que lo contiene o sobre cualquier storage ancestro cuya ruta física contenga la ruta interna del medio.

Los medios que el solicitante ya tiene asignados SHALL NOT aparecer en el listado del módulo, con independencia de que el material exista o no en disco. Los medios de tipo `prensa` SHALL NOT aparecer en el listado del módulo en ningún caso, porque el material de prensa es atómico —un PDF fechado o una carpeta de día— y no tiene la estructura de grilla de slots sobre la que se valida una franja horaria. El listado SHALL ofrecer búsqueda por nombre y filtro por tipo de medio.

#### Scenario: El medio asignado no aparece

- **WHEN** el solicitante tiene permiso de lectura sobre el storage `01 Caracol Tv`
- **THEN** ese medio no aparece en el listado del módulo

#### Scenario: El medio no asignado aparece

- **WHEN** el solicitante no tiene permiso de lectura sobre ningún storage que contenga el medio `18 Canal Trece`
- **THEN** ese medio aparece en el listado del módulo

#### Scenario: Un medio dentro de un storage asignado no aparece

- **WHEN** el solicitante tiene permiso de lectura sobre el storage contenedor `02 Emisoras 01 Reg`
- **THEN** los sub-canales de ese contenedor no aparecen en el listado del módulo

#### Scenario: Un medio de prensa no aparece

- **WHEN** el solicitante no tiene permiso de lectura sobre ningún storage que contenga el medio de prensa `Espectador`
- **THEN** ese medio no aparece en el listado del módulo

#### Scenario: El filtro de tipo solo ofrece televisión y radio

- **WHEN** el solicitante abre el filtro de tipo del listado
- **THEN** las únicas opciones de tipo son televisión y radio

## ADDED Requirements

### Requirement: Una solicitud sobre un medio de prensa es rechazada

El sistema SHALL rechazar la creación de una solicitud cuyo medio sea de tipo `prensa`, aunque se alcance por una vía que no pase por el listado. El rechazo SHALL explicar que la entrega de prensa no está habilitada en este módulo y SHALL NOT crear ningún enlace ni ningún registro de entrega.

El motivo SHALL quedar explícito en el contrato: la cobertura de un medio se valida contra una grilla de slots derivados del instante registrado en el nombre del archivo (`_DDMMYYYY_HHMMSS`), y el material de prensa se fecha a nivel de día, no de intervalo.

#### Scenario: La API rechaza un medio de prensa

- **WHEN** se envía una solicitud de creación sobre el medio de prensa `Espectador`
- **THEN** la API responde con un error que nombra la restricción
- **AND** no se crea ningún enlace ni ningún registro de entrega

#### Scenario: El administrador ve la prensa en el catálogo de medios

- **WHEN** el administrador abre el catálogo de medios en administración
- **THEN** los medios de prensa aparecen declarados, aunque no sean solicitables
