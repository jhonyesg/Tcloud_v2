# soporte-metric-parity Specification

## Purpose

Alinear el espejo y las métricas del módulo de Soporte con la taxonomía y los
filtros del sistema de origen: clasificación canónica replicada, poda de
registros eliminados en el origen, filtro de tickets de soporte idéntico a la
plataforma y exposición de los tiempos de primera respuesta y cierre calculados
por el origen.

## Requirements

### Requirement: El espejo replica la taxonomía canónica del origen y la refresca ante reclasificaciones

El espejo SHALL almacenar la clasificación canónica del ticket (`case_class`,
`novelty`, `started_by`, `ended_by`, `analyzed_at`) y la huella del sync SHALL
incluir la revisión del origen (`max(updated_at)` de tickets y versión activa de
la taxonomía), de modo que una reclasificación en sitio o un cambio de
taxonomía fuerce la descarga.

#### Scenario: Reclasificación detectada aunque los conteos no cambien
- **WHEN** el origen reclasifica un ticket existente sin crear mensajes ni tickets nuevos
- **THEN** la huella cambia por la revisión y `soporte:sync` descarga y actualiza `case_class` y los demás campos del ticket

#### Scenario: Campos de taxonomía disponibles en el espejo
- **WHEN** el sync termina correctamente
- **THEN** `tk_tickets.case_class` coincide con la clasificación del origen para cada ticket

### Requirement: El espejo elimina registros que ya no existen en el origen

Cuando una descarga completa de una entidad termina correctamente, el sync
SHALL eliminar las filas del espejo cuyo identificador ya no existe en el
origen, junto con sus derivados (relojes, vínculos ticket-mensaje y bitácora).
Si la paginación queda incompleta, NO SHALL podar.

#### Scenario: Ticket eliminado en el origen desaparece del espejo
- **WHEN** el origen elimina un ticket y el sync descarga la lista completa
- **THEN** la fila de `tk_tickets` y sus filas en `tk_ticket_clock`, `tk_ticket_messages` y `tk_changes` se eliminan y los totales coinciden con el origen

#### Scenario: Vocabulario retirado se elimina
- **WHEN** el catálogo del origen deja de publicar un estado o tipo
- **THEN** `tk_vocabulary` deja de exponer ese valor

### Requirement: Las métricas del módulo aplican el mismo filtro de soporte que la plataforma

Toda cifra agregada de tickets, efectividad, tiempos y margen SHALL calcularse
sobre tickets de soporte: `is_press_notice = false` y
`case_class IS NULL OR case_class = 'reporte_real'`, replicando
`support_ticket_filter()` del origen.

#### Scenario: Ruido informativo excluido de las métricas
- **WHEN** un ticket está clasificado como `ruido_informativo`
- **THEN** no suma en los totales, la efectividad ni los tiempos del tablero, pulso y reportes, aunque siga visible en la bandeja

#### Scenario: Conteo y efectividad comparables
- **WHEN** se compara el total de tickets de soporte y la efectividad con `/api/v1/metrics/effectiveness` del origen para el mismo período
- **THEN** los valores coinciden

### Requirement: El tablero expone los tiempos comparables del sistema de origen

Sin reemplazar el reloj de entrega verificado por `shares`, el tablero SHALL
exponer la mediana y el P90 de la primera respuesta y del cierre calculados por
el sistema de origen sobre tickets de soporte, rotulados explícitamente como
valores del origen.

#### Scenario: Comparación directa con la plataforma
- **WHEN** el operador abre el tablero de un período
- **THEN** ve la 1ª respuesta y el cierre (mediana y P90) del origen junto al reloj verificado de entrega, sin mezclarlos en una sola cifra
