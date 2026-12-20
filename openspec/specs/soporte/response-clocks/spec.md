# soporte/response-clocks Specification

## Purpose
Define los tres relojes con los que el módulo mide un ticket —acuse, entrega y cierre—, qué evidencia respalda cada uno, qué confianza merece cada cifra y cuándo un reloj debe mostrarse como no disponible en lugar de como un número.

## Requirements

### Requirement: Cada ticket expone tres relojes con evidencia declarada

El sistema SHALL calcular y exponer por ticket tres intervalos distintos: acuse (desde la creación del ticket hasta la primera respuesta detectada en el chat), entrega (desde la creación del ticket hasta el primer enlace de archivo creado en Tcloud que corresponda al material del ticket) y cierre (desde la creación del ticket hasta el primer cambio de estado a un valor terminal). Cada reloj SHALL declarar su fuente de evidencia y su nivel de confianza.

#### Scenario: El detalle del ticket muestra los tres relojes por separado
- **WHEN** un ticket tiene los tres valores calculables y el usuario abre su detalle
- **THEN** ve tres intervalos rotulados con su fuente, no un único "tiempo de respuesta" agregado

#### Scenario: Un reloj sin evidencia se muestra como no disponible
- **WHEN** un ticket no tiene ningún enlace de archivo asociado en Tcloud
- **THEN** el reloj de entrega se muestra como "sin evidencia", nunca como cero ni como el valor de otro reloj

#### Scenario: Los relojes no se suman entre sí
- **WHEN** la interfaz presenta los tres relojes
- **THEN** no presenta una cifra total que sume acuse + entrega + cierre, porque los intervalos se solapan y no son aditivos

### Requirement: El reloj de entrega es el indicador principal y se apoya en evidencia de Tcloud

El reloj de entrega SHALL calcularse como la diferencia entre la creación del ticket y el instante de creación en Tcloud de un enlace de archivo cuyo contenido corresponda al ticket, y SHALL vincularse mediante la evidencia disponible en Tcloud (el token del enlace presente en los mensajes del ticket y la ubicación física del archivo). Este reloj SHALL ser el que el módulo use como indicador principal de tiempo de respuesta, y SHALL identificarse en la interfaz como verificado.

#### Scenario: Enlace del operador presente en el chat se vincula al ticket
- **WHEN** un ticket contiene en sus mensajes un enlace a un archivo de Tcloud y ese enlace existe en los registros de enlaces de Tcloud con su instante de creación
- **THEN** el reloj de entrega se calcula con ese instante y se atribuye al usuario que creó el enlace

#### Scenario: El enlace se resuelve a un archivo, no sólo a un token
- **WHEN** el sistema vincula un enlace a un ticket
- **THEN** registra además el archivo, su almacenamiento y su ruta, de modo que la evidencia sea auditable y no sólo un identificador

#### Scenario: Enlaces previos al ticket no cuentan como entrega
- **WHEN** un enlace citado en el chat fue creado antes de la fecha del ticket
- **THEN** no se usa como evidencia de entrega de ese ticket y el reloj se marca como no verificado para ese registro

#### Scenario: Un ticket puede tener varias entregas y se reporta la primera
- **WHEN** un ticket acumula varios enlaces válidos creados en instantes distintos
- **THEN** el reloj de entrega usa el primero posterior a la creación del ticket y el detalle conserva la lista completa

### Requirement: El reloj de acuse se marca como de confianza baja

El reloj de acuse SHALL calcularse a partir del primer mensaje del hilo que pueda atribuirse a una respuesta del operador, y SHALL marcarse explícitamente como de confianza baja en toda la interfaz y en toda exportación. El sistema SHALL NOT presentarlo como indicador principal ni SHALL incluirlo en promedios de tiempo de respuesta sin distinguirlo del reloj de entrega.

#### Scenario: El acuse siempre se rotula como estimado
- **WHEN** la interfaz muestra el reloj de acuse de un ticket
- **THEN** lo rotula como estimado o de confianza baja, nunca como un valor verificado

#### Scenario: Chats de prensa excluidos del acuse
- **WHEN** el chat está marcado como de prensa, donde los mensajes salientes son avisos de publicación y no respuestas a un requerimiento
- **THEN** el reloj de acuse no se calcula para esos tickets y se reporta como no aplicable

#### Scenario: Los mensajes sin marca de autor no se adivinan
- **WHEN** un hilo no permite atribuir con certeza el primer mensaje de respuesta
- **THEN** el acuse queda como no disponible en lugar de estimarse por aproximación silenciosa

### Requirement: El reloj de cierre mide el proceso de curación y se distingue de la operación

El reloj de cierre SHALL calcularse desde el primer cambio de estado del ticket a un valor terminal registrado en la bitácora. Cuando los cierres se produzcan en procesos de consolidación por lote, el sistema SHALL señalar que el valor refleja la cadencia de curación y no el tiempo de atención al cliente, y SHALL NOT usarlo como indicador de servicio sin esa advertencia.

#### Scenario: Cierre por consolidación en lote se señala
- **WHEN** el cambio a estado terminal de un ticket ocurre en una corrida de consolidación que afecta a muchos tickets en el mismo instante
- **THEN** la interfaz advierte que ese cierre mide la curación y no la atención

#### Scenario: El cierre se toma del primer cambio terminal
- **WHEN** un ticket pasa por varios estados intermedios antes de llegar al terminal
- **THEN** el reloj de cierre usa el primer cambio a un estado terminal y no el último cambio de cualquier campo

#### Scenario: Ticket sin cierre no inventa un valor
- **WHEN** un ticket no tiene ningún cambio registrado a estado terminal
- **THEN** el reloj de cierre se reporta como abierto o no disponible, nunca como la antigüedad del ticket disfrazada de tiempo de resolución

### Requirement: Las métricas agregadas declaran su denominador

Toda cifra agregada de tiempos SHALL declarar sobre cuántos tickets se calculó y cuántos quedaron fuera por falta de evidencia. Cuando una serie tenga una porción de tickets sin evidencia superior a un umbral configurable, el sistema SHALL mostrar la cifra acompañada de esa proporción, para que no se lea como representativa del total.

#### Scenario: Mediana con cobertura parcial se acompaña de la cobertura
- **WHEN** el tablero muestra una mediana de entrega calculada sobre una fracción de los tickets del período
- **THEN** junto a la cifra muestra cuántos tickets la componen y cuántos no tienen evidencia

#### Scenario: Cobertura insuficiente degrada la presentación
- **WHEN** la proporción de tickets con evidencia de entrega cae por debajo del umbral configurado
- **THEN** la cifra se presenta con una advertencia de representatividad en lugar de como un valor consolidado

#### Scenario: El usuario puede excluir la prensa de las series
- **WHEN** el usuario consulta métricas agregadas
- **THEN** puede excluir explícitamente los tickets de prensa de las series de tiempo, y el estado por defecto de esa exclusión queda declarado en la interfaz

### Requirement: Los tiempos del sistema de origen no se importan como propios

El sistema SHALL NOT reutilizar como propios los campos de tiempo de respuesta y resolución que el microservicio calcula por reglas de texto. Cuando muestre un valor comparable, SHALL rotularlo explícitamente como proveniente del sistema de origen y SHALL mantenerlo separado de los relojes calculados por el módulo.

#### Scenario: El valor del origen es visible pero etiquetado
- **WHEN** el detalle de un ticket incluye el tiempo de respuesta reportado por el microservicio
- **THEN** aparece rotulado como valor del sistema de origen, visualmente distinto de los relojes del módulo

#### Scenario: Los promedios propios no mezclan valores del origen
- **WHEN** el tablero calcula un promedio de tiempo de respuesta
- **THEN** ese promedio usa únicamente relojes calculados por el módulo y no incorpora los valores precalculados del origen
