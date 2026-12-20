# soporte/dashboard Specification

## Purpose
Define las pantallas del módulo de soporte: el tablero de tiempos, la bandeja de tickets, el detalle con hilo y evidencia, el control por cliente para el administrador y la exportación, con las reglas de visibilidad y privacidad que cada una respeta.

## Requirements

### Requirement: El tablero responde cuánto se tarda en entregar, por cliente y por canal

El tablero SHALL mostrar, para el período seleccionado, la distribución del reloj de entrega —mediana, percentil alto y cobertura— desglosada por cliente y por canal, y SHALL mostrar el volumen de tickets por estado. El tablero SHALL NOT mostrar un único número agregado de "tiempo de respuesta" sin su cobertura.

#### Scenario: Vista inicial del cliente
- **WHEN** un cliente con el módulo habilitado abre `/soporte`
- **THEN** ve el tablero con sus propios tickets, la mediana y el percentil alto del reloj de entrega, la cobertura, y el desglose por canal

#### Scenario: El período por defecto está declarado
- **WHEN** el tablero carga sin parámetros
- **THEN** aplica un período por defecto y lo indica en pantalla, de modo que la cifra no se lea como histórica total

#### Scenario: Canal sin entregas no se disfraza de canal rápido
- **WHEN** un canal tiene tickets pero ninguno con evidencia de entrega
- **THEN** aparece con su conteo y sin mediana, señalado como sin evidencia, en lugar de con un cero

### Requirement: La bandeja lista tickets con su reloj y filtra por los criterios del origen

La bandeja SHALL listar los tickets del alcance del usuario con filtros por estado, tipo de requerimiento, naturaleza, canal, chat y rango de fechas, y SHALL mostrar por ticket su reloj de entrega cuando exista. Los filtros SHALL usar el vocabulario que provee el sistema de origen y SHALL rechazar valores fuera de ese vocabulario en lugar de ignorarlos silenciosamente.

#### Scenario: Filtro por estado con valor válido
- **WHEN** el usuario filtra por un estado presente en el vocabulario del origen
- **THEN** la lista muestra sólo los tickets de ese estado dentro de su alcance

#### Scenario: Filtro con valor inválido es rechazado
- **WHEN** el usuario envía un valor de filtro que no existe en el vocabulario
- **THEN** la respuesta es un error de validación, no una lista sin filtrar

#### Scenario: El alcance del usuario prevalece sobre los filtros
- **WHEN** el usuario aplica cualquier combinación de filtros
- **THEN** el resultado nunca incluye tickets fuera de los clientes habilitados para él

#### Scenario: Paginación estable
- **WHEN** el usuario recorre la bandeja página por página mientras llegan datos nuevos
- **THEN** el ordenamiento es determinista y no repite ni omite registros por efecto de la paginación

### Requirement: El detalle muestra el hilo, los enlaces y la bitácora, con la atribución de autor que los datos permiten

El detalle de un ticket SHALL mostrar los mensajes del hilo en su orden, los enlaces de archivo vinculados con su evidencia, la bitácora de cambios y los tres relojes. Cuando el origen no provea el autor de un mensaje, el sistema SHALL mostrar el mensaje sin atribución y SHALL NOT inventar un autor; cuando la atribución provenga de una reconstrucción, SHALL rotularla como tal.

#### Scenario: Hilo sin autores disponibles
- **WHEN** el origen no provee el campo de remitente en los mensajes del ticket
- **THEN** el detalle muestra los mensajes sin nombre de autor y sin atribución inventada

#### Scenario: Enlace con evidencia auditable
- **WHEN** el detalle muestra un enlace vinculado como evidencia de entrega
- **THEN** permite ver el instante de creación del enlace, quién lo creó en Tcloud y el archivo al que corresponde

#### Scenario: La bitácora explica por qué el estado es el que es
- **WHEN** el detalle muestra el estado actual del ticket
- **THEN** la bitácora permite ver los cambios de estado con su actor, su instante y su nota

#### Scenario: El valor del origen no se presenta como propio
- **WHEN** el detalle incluye el tiempo de respuesta calculado por el sistema de origen
- **THEN** aparece rotulado como tal y separado de los relojes del módulo

### Requirement: El control por cliente es exclusivo del administrador y exportable

El sistema SHALL ofrecer una vista de control que agregue, por cliente, el volumen de tickets, la distribución de estados y los relojes con su cobertura, y SHALL permitir exportar ese reporte en texto plano. La vista SHALL ser accesible sólo para administradores, con la verificación repetida en el controlador además del middleware.

#### Scenario: El cliente no ve el control
- **WHEN** un usuario cliente con el módulo habilitado abre la pestaña de control o solicita su endpoint
- **THEN** la pestaña no existe en su interfaz y el endpoint responde `403`

#### Scenario: El administrador ve la demanda por cliente y por canal
- **WHEN** el administrador abre el control
- **THEN** ve por cliente el volumen, los estados y los relojes, y la demanda agregada por canal

#### Scenario: Exportación del reporte
- **WHEN** el administrador solicita la exportación del control
- **THEN** recibe un archivo de texto con el reporte del período y filtros aplicados, sin exponer datos de usuarios fuera del alcance administrativo

#### Scenario: El control es de solo lectura
- **WHEN** el administrador usa la vista de control
- **THEN** ninguna acción de esa vista modifica tickets, mapeos ni datos del espejo

### Requirement: La interfaz declara la naturaleza de los datos que muestra

Toda pantalla del módulo SHALL indicar el instante de la última sincronización exitosa, y SHALL distinguir visualmente entre datos verificados con evidencia de Tcloud y datos estimados a partir del chat. Cuando una cifra no sea representativa por falta de evidencia, la interfaz SHALL decirlo junto a la cifra.

#### Scenario: Frescura visible en todas las pantallas
- **WHEN** el usuario navega entre tablero, bandeja y detalle
- **THEN** el instante de última sincronización está disponible en todas ellas

#### Scenario: Distinción visual entre verificado y estimado
- **WHEN** una pantalla muestra a la vez el reloj de entrega y el de acuse
- **THEN** los presenta con tratamiento visual distinto, de modo que no se confundan

#### Scenario: Cifra no representativa se advierte
- **WHEN** una cifra agregada se calcula sobre una porción pequeña de los tickets del período
- **THEN** la advertencia aparece junto a la cifra, no en un pie de página lejano

### Requirement: El módulo respeta el alcance de almacenamiento en los filtros de canal

El sistema SHALL ofrecer un filtro por canal restringido a los canales que el usuario alcanza según sus permisos de almacenamiento, y SHALL tratar ese filtro como una lente opcional que nunca reduce el conjunto de tickets por debajo de lo que el mapeo de cliente autoriza. Un canal sin vínculo declarado con un almacenamiento SHALL seguir siendo visible en los listados.

#### Scenario: El filtro de canal no esconde tickets del cliente
- **WHEN** un canal de los tickets del usuario no tiene vínculo declarado con un almacenamiento
- **THEN** ese canal aparece igual en los filtros y en los listados, señalado como sin vínculo

#### Scenario: El filtro de canal está limitado a los almacenamientos del usuario
- **WHEN** el usuario abre el selector de canal
- **THEN** sólo se ofrecen canales vinculados a almacenamientos sobre los que tiene permiso, más los canales sin vínculo

#### Scenario: Un vínculo de canal incompleto no produce un listado vacío
- **WHEN** el usuario aplica el filtro de canal y el vínculo está incompleto
- **THEN** el resultado sigue conteniendo los tickets del cliente que correspondan, en lugar de vaciarse
