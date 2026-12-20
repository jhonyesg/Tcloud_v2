# on-demand-recording-slot-pool Specification

## Purpose
Define la disponibilidad, exclusividad y ciclo de vida de los slots del grabador usados por Grabación a demanda, de modo que una ventana reservada nunca se solape con otra y los slots temporales se creen y liberen sin intervención del operador.

## Requirements

### Requirement: Disponibilidad de slot por solape de ventana
Un slot SHALL considerarse libre para una franja candidata cuando no exista ninguna reserva viva cuya ventana se solape con ella. Un slot ocupado SHALL bloquear únicamente el tramo solapado: fuera de esa franja SHALL volver a estar libre. El estado de disponibilidad de un slot SHALL ser consultable por cualquier cliente sin revelar la identidad del cliente que lo ocupa.

#### Scenario: Slot ocupado en tramo contiguo
- **WHEN** el slot A tiene una reserva viva de 07:00 a 09:00 y un cliente consulta disponibilidad para 09:00 a 10:00
- **THEN** el slot A aparece libre para esa franja

#### Scenario: Disponibilidad sin revelar el ocupante
- **WHEN** un cliente consulta la disponibilidad de un slot ocupado
- **THEN** ve que está ocupado y el tramo, sin el nombre ni el identificador del otro cliente

### Requirement: Exclusividad garantizada de la ventana
El sistema SHALL garantizar que dos reservas vivas nunca se solapen sobre el mismo slot, independientemente del cliente que las solicite. La garantía SHALL ser verificable por el propio almacén de datos y no depender de una comprobación previa en la aplicación.

#### Scenario: Dos clientes compiten por la misma franja
- **WHEN** dos clientes envían simultáneamente una reserva para la misma franja y el mismo slot
- **THEN** como máximo una reserva queda creada y la otra recibe un conflicto explícito

### Requirement: Aprovisionamiento automático de slots
Cuando no exista ningún slot libre del tipo requerido para una franja, el sistema SHALL poder crear un slot temporal en el grabador, registrarlo en el pool y liberarlo cuando termine su última reserva. La creación y la liberación SHALL ser automáticas y auditables.

#### Scenario: Slot temporal creado
- **WHEN** no hay slots libres del tipo para la franja pedida y el operador ha habilitado el aprovisionamiento automático
- **THEN** el sistema crea un slot temporal, lo registra en el pool y lo marca en uso

#### Scenario: Slot temporal liberado
- **WHEN** termina la última reserva que usaba un slot temporal
- **THEN** el slot queda libre y su registro en el pool refleja que ya no está en uso

### Requirement: Programación del grabador en los bordes de la ventana
El sistema SHALL configurar el slot con el stream resuelto, el nombre del medio y la ruta de destino antes del inicio de la ventana, y SHALL desactivarlo al terminar la ventana si no hay otra reserva viva que lo continúe. Un fallo al configurar SHALL marcar la reserva como fallida y SHALL ser visible para el cliente y para el administrador.

#### Scenario: Ventana programada correctamente
- **WHEN** llega el momento de inicio de una reserva
- **THEN** el canal del grabador queda configurado con el stream y nombre de esa reserva y activo

#### Scenario: El grabador rechaza la configuración
- **WHEN** el grabador rechaza el canal configurado
- **THEN** la reserva queda en estado fallido con el motivo, y el cliente la ve reflejada en su historial

### Requirement: Cobertura por bloques y tolerancia de borde
La grabación se produce en bloques de aproximadamente 20 minutos alineados a la grilla de reloj del grabador. La cobertura real MAY empezar hasta 5 minutos antes de la hora inicial pedida y terminar hasta 5 minutos después de la hora final pedida. La entrega SHALL seleccionar los bloques que cubren el rango pedido con una tolerancia de borde de 60 segundos, y el sistema SHALL mostrar la cobertura real estimada antes de confirmar la reserva.

#### Scenario: Confirmación con cobertura estimada
- **WHEN** el cliente está por confirmar una franja de 07:00 a 09:00
- **THEN** el sistema muestra que la cobertura real estimada es 06:55 a 09:05 y el número de bloques esperado

#### Scenario: Entrega de bloques en el borde
- **WHEN** el rango pedido empieza en medio de un bloque
- **THEN** la entrega incluye ese bloque y la cobertura reportada difiere del rango nominal en menos o igual a 60 segundos

### Requirement: Alineación con la retención del grabador
El material de grabación de una reserva SHALL NOT ser purgado mientras su enlace asociado siga vigente. La configuración de depuración aplicable a los slots de este módulo SHALL respetar la vigencia de los enlaces de las reservas vivas.

#### Scenario: Depurador nocturno con enlace vigente
- **WHEN** el depurador se ejecuta y hay una reserva entregada cuyo enlace sigue vigente
- **THEN** el material de esa reserva se conserva

#### Scenario: Depurador con enlace vencido
- **WHEN** el depurador se ejecuta y ningún enlace de esa reserva sigue vigente
- **THEN** el material puede eliminarse según la retención configurada

### Requirement: Observabilidad del pool
El administrador SHALL ver el estado del pool: slots por tipo, ocupados/libres, slots temporales creados en el período, reservas fallidas y su motivo.

#### Scenario: Vista de salud del pool
- **WHEN** un administrador abre el panel del módulo
- **THEN** ve los totales del pool y las reservas fallidas con su motivo
