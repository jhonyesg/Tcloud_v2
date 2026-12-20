# soporte/mirror-sync Specification

## Purpose
Define cómo el contenido del microservicio de tickets llega a PostgreSQL local como espejo de solo lectura, cómo se detecta que hay cambios sin pagar una descarga completa, cómo se reporta la frescura y qué pasa cuando el servicio remoto no está disponible.

## Requirements

### Requirement: El request nunca consulta el servicio remoto

Todas las pantallas del módulo SHALL servir sus datos exclusivamente desde las tablas del espejo en PostgreSQL local. Ninguna ruta HTTP del módulo SHALL emitir una petición al microservicio durante el ciclo de vida del request, salvo los endpoints administrativos que consultan explícitamente el estado de sincronización.

#### Scenario: Tablero servido con el servicio remoto caído
- **WHEN** el microservicio en `192.168.0.118:8080` no responde y un cliente abre `/soporte`
- **THEN** el módulo carga con los datos del último sync exitoso y muestra el aviso de frescura, sin error 5xx

#### Scenario: Latencia del listado independiente del origen
- **WHEN** se mide `GET /soporte/tickets` con el espejo poblado
- **THEN** la respuesta se obtiene en el orden de milisegundos y no incluye ninguna llamada HTTP saliente

#### Scenario: El origen sólo se consulta desde el comando de sync y el panel de estado
- **WHEN** se inspecciona el código del módulo
- **THEN** las únicas llamadas al servicio remoto viven en el servicio de sincronización y en el endpoint administrativo de estado

### Requirement: El espejo replica seis entidades del origen con claves estables

El espejo SHALL almacenar `tk_clients`, `tk_chats`, `tk_tickets`, `tk_messages`, `tk_ticket_messages` y `tk_changes`, cada una con la clave natural del origen (el `code` del cliente, el `chat_id` del chat, el `id` del ticket y el `message_id` del mensaje) y sin depender de los ids autoincrementales del SQLite remoto como identificador de negocio. El sistema SHALL NOT escribir en el origen.

#### Scenario: Reconstrucción del origen sin romper el espejo
- **WHEN** la base del microservicio se reconstruye y sus ids autoincrementales cambian
- **THEN** el espejo se re-sincroniza por clave natural y el mapeo de usuarios sigue válido porque referencia `code`, no ids

#### Scenario: El espejo es de solo lectura hacia el origen
- **WHEN** se audita el código del módulo
- **THEN** no existe ninguna llamada de escritura (`POST`, `PATCH`, `PUT`, `DELETE`) hacia la API del microservicio

#### Scenario: La relación ticket-mensaje se preserva
- **WHEN** se sincroniza un ticket con sus mensajes
- **THEN** el espejo conserva el orden de los mensajes dentro del ticket tal como lo entrega el origen, y el detalle puede reconstruir el hilo

### Requirement: La sincronización usa una huella barata para evitar descargas innecesarias

El comando de sincronización SHALL consultar primero el estado de cobertura del origen (un endpoint que reporta totales de mensajes, tickets y estado por chat) y SHALL comparar esa huella con la última almacenada. Si la huella no cambió, el comando SHALL terminar sin descargar tickets, mensajes ni bitácora, y SHALL registrar la corrida como "sin cambios".

#### Scenario: Corrida sin cambios no descarga nada
- **WHEN** el comando corre y la huella del origen es idéntica a la guardada
- **THEN** no se emite ninguna petición de listado paginado y el log registra cero cambios

#### Scenario: Corrida con cambios descarga lo necesario
- **WHEN** la huella difiere (nuevos mensajes, nuevos tickets o un chat cambió de estado)
- **THEN** el comando descarga los tickets, mensajes y bitácora y actualiza las tablas del espejo

#### Scenario: Corrida completa medida
- **WHEN** el espejo está vacío y se ejecuta una sincronización completa contra el origen con 1.685 tickets y 14.235 mensajes
- **THEN** la descarga completa termina en el orden de segundos y deja el espejo íntegro, incluyendo las 4.699 entradas de bitácora

#### Scenario: Falla del origen no borra el espejo
- **WHEN** el origen responde error o no responde durante una sincronización
- **THEN** las filas existentes del espejo permanecen intactas, la corrida se marca como fallida y el módulo sigue sirviendo el último estado bueno

### Requirement: El módulo reporta la frescura de los datos

El sistema SHALL almacenar el instante de la última sincronización exitosa y SHALL exponerlo en la interfaz del módulo como un indicador de frescura ("actualizado hace X"). Cuando la última sincronización exitosa supere un umbral configurable, el sistema SHALL mostrar un aviso visible de datos posiblemente desactualizados, sin impedir el uso del módulo.

#### Scenario: Datos frescos no muestran aviso
- **WHEN** la última sincronización exitosa ocurrió dentro del umbral configurado
- **THEN** la interfaz muestra el instante de actualización sin aviso de desactualización

#### Scenario: Datos viejos muestran aviso, no un error
- **WHEN** la última sincronización exitosa superó el umbral
- **THEN** la interfaz muestra un aviso de datos posiblemente desactualizados con el instante de la última corrida buena, y el módulo sigue funcionando

#### Scenario: El estado del sync es visible para el administrador
- **WHEN** el administrador abre la pestaña de sincronización
- **THEN** ve la huella actual, la última corrida, su duración, el resultado (sin cambios / actualizado / fallido) y el motivo del fallo si lo hubo

### Requirement: La sincronización se ejecuta fuera del ciclo de request

El sistema SHALL ejecutar la sincronización mediante un comando programado y SHALL NOT bloquear ninguna petición de usuario esperando la descarga. El comando SHALL poder ejecutarse manualmente desde la línea de comandos y SHALL soportar un modo de simulación que reporte qué se descargaría sin escribir en el espejo.

#### Scenario: El scheduler corre el sync sin intervención
- **WHEN** el scheduler de Tcloud dispara la tarea programada
- **THEN** el comando se ejecuta en background y ningún usuario percibe latencia adicional

#### Scenario: Ejecución manual con simulación
- **WHEN** el operador ejecuta el comando en modo simulación
- **THEN** obtiene un informe de la huella, los cambios detectados y las entidades que se actualizarían, sin modificar ninguna fila

#### Scenario: Dos corridas no se solapan
- **WHEN** el scheduler dispara mientras una corrida anterior sigue en curso
- **THEN** la segunda corrida no arranca en paralelo y queda registrada como omitida
