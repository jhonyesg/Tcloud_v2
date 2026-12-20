## MODIFIED Requirements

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
