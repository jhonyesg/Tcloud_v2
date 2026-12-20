# on-demand-recording-request Specification

## Purpose
Permite a cualquier cliente autenticado grabar bajo demanda una emisión de radio o TV a partir de la página web donde se transmite, reservar una ventana horaria exclusiva en un slot del grabador y recibir enlaces de solo lectura únicamente del rango pedido, con control administrativo por cliente.

## Requirements

### Requirement: Acceso abierto del módulo
El módulo "Grabación a demanda" SHALL estar disponible para todo usuario autenticado sin flag, mapa de habilitación ni invitación previa. La entrada SHALL aparecer en el panel lateral inmediatamente después de "Solicitud Puntual". Un cliente SHALL ver únicamente sus propias solicitudes; un administrador SHALL ver todas.

#### Scenario: Cliente nuevo entra por primera vez
- **WHEN** un usuario autenticado sin configuraciones previas abre `/grabacion-a-demanda`
- **THEN** el módulo carga con el formulario de enlace y su historial vacío

#### Scenario: Aislamiento entre clientes
- **WHEN** un cliente consulta su historial
- **THEN** solo aparecen reservas cuyo `user_id` corresponde a su sesión

### Requirement: Análisis de URL con veredicto de grababilidad
Al recibir una URL pegada por el cliente, el sistema SHALL resolver el medio por la cadena de extracción (skill guardado → capa determinista → IA con salida estructurada que puede usar HTML, Playwright o Selenium) y responder: nombre sugerido, tipo (`radio` o `tv`), link de streaming extraído, técnica usada y estado de grababilidad en el vocabulario cerrado `grabable` | `grabable_con_transcodificacion` | `no_grabable` con motivo. Una URL inválida, no soportada o inalcanzable SHALL responder con error explícito, nunca con un veredicto ambiguo. Mientras el estado sea `no_grabable`, la reserva SHALL quedar bloqueada.

#### Scenario: Emisora con stream directo MP3
- **WHEN** el cliente pega una página de radio cuyo reproductor expone un stream MP3
- **THEN** el sistema responde nombre sugerido, tipo `radio`, stream extraído y estado `grabable`

#### Scenario: Canal de TV HLS
- **WHEN** el cliente pega una página de TV cuyo stream es HLS con AAC
- **THEN** el sistema responde tipo `tv` y estado `grabable_con_transcodificacion` con el formato de salida esperado

#### Scenario: Plataforma agregadora resuelta por skill
- **WHEN** el cliente pega la URL de una plataforma con skill activo (ej. `onlineradiobox.com`)
- **THEN** el sistema ejecuta el skill, valida la salida contra la sonda y responde con la técnica `skill` sin llamar al gateway

#### Scenario: Página compleja resuelta por IA
- **WHEN** ni el skill ni la capa determinista producen stream
- **THEN** el sistema consulta el gateway de IA y responde con el veredicto correspondiente y la técnica que el modelo usó

#### Scenario: Origen no grabable
- **WHEN** el origen usa DRM o no entrega stream alcanzable
- **THEN** el sistema responde `no_grabable` con el motivo y no permite continuar a la reserva

#### Scenario: URL pegada por el cliente hacia la red interna
- **WHEN** la URL apunta a una dirección privada, localhost o metadata de nube, o usa un esquema distinto de http/https
- **THEN** el sistema rechaza la solicitud sin contactar el destino, sin llamar al gateway y sin abrir navegador

### Requirement: Reserva de ventana con slot asignado automáticamente
El cliente SHALL elegir fecha y franja horaria; el sistema SHALL asignar automáticamente un slot libre del tipo correspondiente. Si ningún slot del tipo está libre para la franja, SHALL ofrecer la siguiente franja disponible o la creación de un slot temporal. La reserva SHALL registrarse con snapshot de nombre, tipo, URL, stream resuelto, slot y ventana, y SHALL quedar en estado `programada`.

#### Scenario: Slot libre asignado
- **WHEN** el cliente confirma una franja con al menos un slot libre del tipo del medio
- **THEN** el sistema crea la reserva en estado `programada` apuntando al primer slot libre

#### Scenario: Sin slots libres
- **WHEN** todos los slots del tipo están ocupados por solapes en la franja pedida
- **THEN** el sistema no crea la reserva y ofrece franjas alternativas o slot temporal

### Requirement: Entrega de enlaces acotada al rango pedido
Al completarse la grabación, el cliente SHALL recibir enlaces de solo lectura para los bloques de grabación que cubren la franja solicitada, con vigencia de 3 días. El cliente SHALL ver únicamente material de sus solicitudes. La solicitud SHALL ser la fuente de verdad: si el material fue purgado, el ítem SHALL reportarse como no disponible en lugar de producir un enlace roto.

#### Scenario: Grabación completada
- **WHEN** la reserva terminó y el material fue materializado en el catálogo
- **THEN** el cliente ve los enlaces de los bloques del rango y su vigencia restante

#### Scenario: Material purgado
- **WHEN** el material asociado a una solicitud ya no existe en disco
- **THEN** la solicitud permanece visible y reporta el material como no disponible

### Requirement: Ampliación del rango sobre la misma grabación
El cliente SHALL poder ampliar una grabación en dos modalidades: retroactiva (más material ya grabado del mismo día) y hacia adelante (extender la ventana). La ampliación retroactiva SHALL entregar enlaces de los bloques adicionales mientras el material exista. La ampliación hacia adelante SHALL quedar sujeta a la disponibilidad del slot en la franja extendida y SHALL rechazarse con motivo si otro cliente la ocupa.

#### Scenario: Ampliación retroactiva con material disponible
- **WHEN** el cliente pide extender su rango a bloques ya grabados y existentes en disco
- **THEN** el sistema entrega los enlaces adicionales de la misma solicitud

#### Scenario: Ampliación hacia adelante con slot ocupado
- **WHEN** el cliente intenta extender su ventana y otro cliente tiene reservada esa franja en el mismo slot
- **THEN** el sistema rechaza la extensión y ofrece la siguiente franja libre

### Requirement: Revocación de la solicitud
El cliente SHALL poder revocar una solicitud propia. Tras la revocación, los enlaces asociados SHALL dejar de permitir acceso.

#### Scenario: Cliente revoca su solicitud
- **WHEN** el cliente revoca una solicitud lista
- **THEN** la solicitud pasa a estado revocado y sus enlaces responden sin acceso

### Requirement: Control administrativo por cliente
Solo un administrador SHALL ver el reporte "Control por cliente": totales, desglose por cliente y exportación TXT sobre una ventana de fechas configurable (45 días por defecto). Un cliente no administrador que solicite estas rutas SHALL recibir 403.

#### Scenario: Admin consulta el reporte
- **WHEN** un administrador abre el control por cliente
- **THEN** ve totales y filas por cliente con su exportación TXT

#### Scenario: Cliente intenta abrir el control
- **WHEN** un usuario no administrador pide la ruta de control
- **THEN** el sistema responde 403

### Requirement: Aislamiento de acceso al material
El cliente SHALL acceder al material exclusivamente mediante los enlaces temporales que gestiona el módulo. El módulo SHALL NOT crear filas en `user_storages` para el cliente sobre el storage del material, y los enlaces creados por el módulo SHALL quedar protegidos frente a edición, borrado o cambio de vigencia desde el módulo de compartidos.

#### Scenario: Cliente intenta modificar la vigencia del enlace en Compartidos
- **WHEN** el cliente intenta editar o eliminar un enlace de una solicitud de grabación desde `/shares`
- **THEN** el sistema rechaza la operación
