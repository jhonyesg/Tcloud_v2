# soporte/tenant-scope Specification

## Purpose
Define quién puede ver el módulo de soporte y qué tickets ve: el muro de tenant que impide que un cliente acceda a tickets de otro, la habilitación por usuario derivada del mapeo al cliente remoto, y el panel de administración donde el operador declara ese mapeo.

## Requirements

### Requirement: La habilitación del módulo es el mapeo, no un flag separado

El sistema SHALL considerar que un usuario tiene acceso al módulo de soporte si y solo si existe una fila en `tk_client_user` con `enabled=true` para su `user_id`, o si el usuario tiene `role='admin'`. No SHALL existir una columna o tabla de habilitación independiente que pueda desincronizarse del mapeo. Un usuario sin fila habilitada SHALL tratar el módulo como inexistente: la entrada del sidebar no se renderiza y las rutas responden `403`.

#### Scenario: Cliente con fila habilitada ve el módulo y sus datos
- **WHEN** el usuario `Punto` (id 4) tiene `tk_client_user(user_id=4, remote_code='punto-cardinal', enabled=true)` y abre `/soporte`
- **THEN** ve la entrada del sidebar, el módulo carga y el listado contiene exactamente los tickets de los chats del cliente `punto-cardinal`

#### Scenario: Usuario sin fila no ve el módulo ni puede forzar la ruta
- **WHEN** el usuario `ACR` (id 6) no tiene fila en `tk_client_user` y solicita `GET /soporte` o `GET /soporte/tickets`
- **THEN** la entrada no aparece en su sidebar y ambas rutas responden `403` (no una lista vacía)

#### Scenario: Fila deshabilitada conserva la traza pero cierra el acceso
- **WHEN** una fila existe con `enabled=false`
- **THEN** la fila permanece visible en el panel de administración con su `note`, y el usuario no tiene acceso al módulo

#### Scenario: El administrador siempre tiene acceso, incluso sin fila
- **WHEN** el usuario `santiago` (`role='admin'`, sin fila en `tk_client_user`) abre `/soporte`
- **THEN** accede y ve el universo completo: los 1.685 tickets más los 127 tickets sin chat

### Requirement: El mapeo usa `user_id` como identidad y el username como etiqueta visible

La tabla `tk_client_user` SHALL identificar al usuario por `user_id` (FK a `users.id`, `ON DELETE CASCADE`) y SHALL almacenar el cliente remoto como `remote_code` (string que referencia `tk_clients.code`), nunca como `client_id` numérico del sistema remoto. El nombre visible en todas las pantallas del módulo SHALL ser `users.username`; el sistema SHALL NOT mostrar `tk_clients.name` como nombre del usuario en ninguna vista de cliente.

#### Scenario: Renombrar un usuario no rompe su acceso ni sus datos
- **WHEN** el administrador cambia `users.username` de `Punto` a `PuntoCardinal`
- **THEN** el usuario conserva el acceso al módulo, sus tickets siguen visibles, y la interfaz muestra el nombre nuevo sin ninguna migración de datos en las tablas del espejo

#### Scenario: La etiqueta visible es el username de Tcloud
- **WHEN** el cliente `remote_code='siglo-data'` está mapeado al usuario `sigloprensa` y ese usuario abre el tablero
- **THEN** el encabezado y los filtros muestran `sigloprensa`, no `Siglo Data` ni `sigloprensa (Siglo Data)`

#### Scenario: Una fila por usuario, varios clientes permitidos
- **WHEN** el administrador asigna dos `remote_code` distintos al mismo `user_id`
- **THEN** el usuario ve la unión de los tickets de ambos clientes remotos, y el panel lo muestra como dos filas o una fila con dos códigos

### Requirement: El acceso a tickets de otro cliente responde 403, no una lista vacía

Toda ruta del módulo que acepte un identificador de cliente o de ticket SHALL resolver el conjunto permitido del usuario en el servidor antes de consultar, y SHALL responder `403` cuando el recurso solicitado no pertenece a ningún cliente habilitado del usuario. El sistema SHALL NOT devolver una colección vacía con status `200` ante un acceso indebido, porque una lista vacía oculta el intento.

#### Scenario: Parámetro de cliente ajeno
- **WHEN** el usuario `Punto` solicita `GET /soporte/tickets?client_id=<id de siglo-hallon>`
- **THEN** la respuesta es `403`, no una lista vacía

#### Scenario: Ticket individual ajeno
- **WHEN** el usuario `Punto` solicita `GET /soporte/tickets/{id}` de un ticket cuyo chat pertenece a `siglo-hallon`
- **THEN** la respuesta es `403` y el cuerpo no incluye ningún atributo del ticket

#### Scenario: El filtro se aplica en el servidor, no en el navegador
- **WHEN** un usuario manipula el DOM o ejecuta la petición con `curl` usando su propia sesión
- **THEN** el conjunto devuelto sigue limitado a sus clientes habilitados

### Requirement: La pertenencia de un ticket a un cliente se deriva del chat

El sistema SHALL resolver el cliente de cada ticket a partir de `tk_chats.client_id` (el chat al que pertenece la conversación), y SHALL NOT confiar en el campo `client_id` del ticket remoto, que el origen devuelve siempre nulo. Los tickets sin chat SHALL considerarse sin cliente y SHALL ser visibles únicamente para administradores.

#### Scenario: Ticket con chat se atribuye al cliente del chat
- **WHEN** un ticket pertenece al chat `chat_df40f52b820d8fd20540` y ese chat tiene `client_id` de `stakeholder-prensa`
- **THEN** el ticket es visible para el usuario mapeado a `stakeholder-prensa` y para ningún otro cliente

#### Scenario: Los tickets sin chat son solo de administración
- **WHEN** un ticket tiene `chat_id` nulo (los 127 registros de la tabla consolidada, marzo–agosto)
- **THEN** un usuario cliente no lo ve en ningún listado ni puede alcanzarlo por id; un administrador sí

#### Scenario: La columna del ticket remoto no se usa como verdad
- **WHEN** el espejo se sincroniza y el origen devuelve `client_id` nulo en todos los tickets
- **THEN** la atribución por cliente sigue funcionando completa porque se resuelve por chat

### Requirement: El panel de administración declara el mapeo con ayuda pero sin autoescritura

El sistema SHALL exponer un panel en `/admin/soporte` que liste todos los usuarios con `role='user'` y los clientes remotos disponibles, permita crear, habilitar, deshabilitar y borrar filas de `tk_client_user` con una `note`, y muestre por fila el conteo de tickets alcanzables. El panel SHALL ofrecer sugerencias de emparejamiento por similitud de nombre como texto informativo y SHALL NOT escribir un mapeo sin una acción explícita del administrador.

#### Scenario: Sugerencia informativa que no se aplica sola
- **WHEN** el administrador abre `/admin/soporte` y el nombre del cliente remoto `multiarchivo` coincide con el username `Multiarchivo`
- **THEN** la fila muestra la sugerencia "nombre idéntico" y el mapeo permanece sin crear hasta que el administrador confirme

#### Scenario: Fila con cero tickets se explica, no se oculta
- **WHEN** un usuario está mapeado a un cliente cuyos chats tienen cero mensajes sincronizados
- **THEN** el panel muestra la fila con estado "sin datos" y el motivo (chat sin sincronizar), en vez de omitirla

#### Scenario: El panel advierte el solapamiento de catálogo físico
- **WHEN** dos usuarios mapeados a clientes distintos tienen acceso al mismo árbol de archivos en `Mis Archivos`
- **THEN** el panel lo señala como observación informativa, sin impedir el mapeo, porque los tickets de cada cliente son disjuntos

#### Scenario: El conteo por fila es la verificación de que el mapeo sirve
- **WHEN** el administrador guarda un mapeo
- **THEN** la fila muestra cuántos tickets quedan alcanzables por ese usuario, para detectar de inmediato un mapeo a un cliente vacío
