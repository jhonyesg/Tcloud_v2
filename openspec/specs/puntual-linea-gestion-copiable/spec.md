# puntual-linea-gestion-copiable Specification

## Purpose
Define la línea de gestión de una solicitud puntual: un resumen corto, legible y copiable de una sola solicitud (medio, rango horario y fecha) que el operador puede pegar en un correo o mensaje sin transcribir las columnas de la fila ni exponer datos internos.

## Requirements

### Requirement: La línea de gestión tiene un formato canónico

Cada solicitud puntual SHALL tener una línea de gestión con el formato
`<nombre del medio> <TV|Radio> de <hora inicio> a <hora fin> del <día> de <mes>`.

Reglas de formato:

- El nombre del medio SHALL ser el nombre del catálogo **sin el prefijo numérico** inicial (`05 Institucional` → `Institucional`). El resto del nombre se conserva tal como está declarado.
- El tipo de medio SHALL ir después del nombre, con las etiquetas cerradas `TV` para `tv` y `Radio` para `radio`.
- Las horas SHALL expresarse en 24 horas, **sin segundos**, y SHALL omitir los minutos cuando la hora es en punto (`18:00` → `18`, `18:30` → `18:30`, `19:00` → `19`).
- La fecha SHALL expresarse como `del <día sin cero inicial> de <mes en español en minúsculas>` y SHALL NOT incluir el año.
- Una solicitud en modo **día completo** SHALL omitir el rango horario: `<nombre del medio> <TV|Radio> del <día> de <mes>`.

#### Scenario: Franja de una hora en TV

- **WHEN** la solicitud es `05 Institucional` (`tv`) del 20/11/2026 de 18:00 a 19:00 en modo franja
- **THEN** su línea de gestión es `Institucional TV de 18 a 19 del 20 de noviembre`

#### Scenario: Franja con minutos y tipo radio

- **WHEN** la solicitud es `11 Javeriana Bogota` (`radio`) del 18/11/2026 de 18:00 a 19:00 en modo franja
- **THEN** su línea de gestión es `Javeriana Bogota Radio de 18 a 19 del 18 de noviembre`

#### Scenario: Franja con media hora

- **WHEN** la solicitud es `05 Institucional` (`tv`) del 19/11/2026 de 18:30 a 19:00 en modo franja
- **THEN** su línea de gestión es `Institucional TV de 18:30 a 19 del 19 de noviembre`

#### Scenario: Día completo

- **WHEN** la solicitud es `16 Telemedellin` (`tv`) del 23/11/2026 en modo día
- **THEN** su línea de gestión es `Telemedellin TV del 23 de noviembre`
- **AND** no contiene ningún rango horario

#### Scenario: Meses en español y sin año

- **WHEN** la solicitud es del 03/12/2026 de 19:30 a 20:00
- **THEN** su línea de gestión contiene `del 3 de diciembre` y no contiene `2026`

### Requirement: La línea de gestión se expone en los listados de solicitudes

La línea de gestión SHALL estar disponible, como campo de solo lectura, en el detalle de cada solicitud del **Control por cliente** (administrador) y en el **historial de Mis solicitudes** (cliente). El campo SHALL derivarse de los datos de la propia solicitud y SHALL NOT requerir una petición adicional.

#### Scenario: Control por cliente

- **WHEN** el administrador carga el reporte de control de un cliente
- **THEN** cada fila del detalle incluye la línea de gestión de esa solicitud

#### Scenario: Historial del cliente

- **WHEN** el cliente abre la pestaña Mis solicitudes
- **THEN** cada fila del historial incluye la línea de gestión de esa solicitud

#### Scenario: Estados no entregados

- **WHEN** una solicitud está revocada, expirada o sin material
- **THEN** la fila sigue incluyendo su línea de gestión, sin filtrar por estado

### Requirement: Cada fila ofrece un botón para copiar su propia línea

En las tablas de solicitudes del módulo SHALL existir, al frente de la columna **Medio**, un botón por fila que copie al portapapeles **únicamente** la línea de gestión de esa solicitud. El texto de la línea SHALL NOT mostrarse en la fila ni en una columna propia: la única forma de obtenerlo desde la interfaz es el botón de copiar.

El botón SHALL NOT modificar la solicitud, SHALL NOT navegar y SHALL confirmar la acción con una notificación no bloqueante. Un fallo del portapapeles SHALL mostrarse como error y SHALL NOT dejar la fila en silencio.

#### Scenario: Copiar una fila

- **WHEN** el operador pulsa el botón de copiar de la fila de `Institucional TV de 18 a 19 del 20 de noviembre`
- **THEN** el portapapeles contiene exactamente `Institucional TV de 18 a 19 del 20 de noviembre`
- **AND** se muestra una confirmación de copiado

#### Scenario: Una fila, un registro

- **WHEN** el operador pulsa el botón de copiar habiendo varias filas visibles
- **THEN** el portapapeles contiene una sola línea, la de la fila pulsada
- **AND** no contiene las líneas de las demás solicitudes ni totales del cliente

#### Scenario: El texto no se muestra en la tabla

- **WHEN** el operador observa la tabla sin pulsar el botón
- **THEN** la línea de gestión no aparece como texto visible en ninguna celda

#### Scenario: Falla del portapapeles

- **WHEN** el navegador rechaza la escritura en el portapapeles
- **THEN** se muestra un error visible y la solicitud permanece sin cambios

### Requirement: La línea de gestión no expone datos internos

La línea de gestión SHALL contener exclusivamente el nombre del medio, el tipo de medio, el rango horario y la fecha. SHALL NOT incluir rutas físicas, tokens de enlaces, identificadores, correos, nombres de usuario, bytes, número de archivos ni estado de la solicitud.

#### Scenario: Contenido acotado

- **WHEN** se copia la línea de una solicitud que tiene enlaces, archivos y un motivo registrado
- **THEN** el texto copiado no contiene ninguna URL, token, ruta, motivo ni dato del solicitante
