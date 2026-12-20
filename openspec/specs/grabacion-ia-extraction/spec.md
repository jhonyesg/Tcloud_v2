# grabacion-ia-extraction Specification

## Purpose
Define el extractor asistido por IA del módulo Grabación a demanda: la cadena de
decisión (skill guardado → capa determinista → IA con herramienta de navegador),
la salida estructurada del modelo, el ciclo de vida del skill (Hermes: ejecutar →
validar → corregir → actualizar) y el uso del gateway LiteLLM. El objetivo de
negocio es que el costo marginal de cada análisis caiga con la repetición del
mismo proveedor.

## Requirements

### Requirement: Cadena de decisión del extractor
Al analizar una URL, el extractor SHALL evaluar las capas en este orden: (1)
skill guardado y activo para la plataforma, (2) capa determinista
(`StreamResolver`), (3) IA con salida estructurada. Cada capa SHALL producir el
mismo contrato de salida (url_stream, nombre sugerido, técnica usada) y la
primera capa que produzca un stream válido SHALL ganar. La capa determinista
SHALL ganar sin llamar al gateway cuando detecte un stream directo u otro
patrón conocido, para no gastar tokens.

#### Scenario: Skill conocido gana sin tokens
- **WHEN** llega una URL de una plataforma con skill activo y la ejecución del
  patrón produce un stream que la sonda del grabador valida
- **THEN** el extractor devuelve el stream con `técnica = skill` y NO llama al gateway

#### Scenario: Página simple resuelta por la capa determinista
- **WHEN** la página expone el stream en HTML (og:audio, `<audio>`, player JS)
- **THEN** el extractor devuelve el stream con `técnica = determinista` sin llamar al gateway

#### Scenario: Página compleja escala a IA
- **WHEN** ni el skill ni la capa determinista producen stream
- **THEN** el extractor consulta el gateway y devuelve el resultado con la técnica que el modelo usó

### Requirement: Salida estructurada de la IA
El modelo SHALL responder JSON estructurado con: `stream_url` (link de
streaming candidate), `nombre_medio`, `tipo_sugerido` (`radio`|`tv`|null),
`tecnica_usada` (`html`|`playwright`|`selenium`|`no_stream`), `skill_propuesto`
(objeto de patrón reutilizable) y `motivo` cuando no encuentra stream. Una
respuesta inválida del modelo SHALL disparar el fallback configurado antes de
fallar la solicitud.

#### Scenario: Extracción con navegador cuando el HTML no basta
- **WHEN** el modelo declara que necesita ejecutar JavaScript y Playwright está
  habilitado en la configuración
- **THEN** el extractor renderiza la página, entrega el HTML renderizado al
  modelo si se requiere un segundo pase, y devuelve el stream con
  `tecnica_usada = playwright` (o `selenium` si Playwright falló)

#### Scenario: Modelo inválido y fallback
- **WHEN** el modelo principal falla (gateway caído, JSON inválido, timeout)
- **THEN** el extractor reintenta con el modelo fallback y, si ambos fallan,
  responde error explícito sin veredicto ambiguo

### Requirement: Ciclo de vida del skill (Hermes)
Cada extracción exitosa con IA SHALL proponer un skill: un patrón reutilizable
por plataforma (`host_norm` + `path_patron`) con `strategy`, `plantilla`
(regex/selectores/pasos), `confidence` y `origen`. La próxima URL del mismo
plataforma SHALL ejecutar el skill y validar su salida contra la sonda. Un
skill con salida válida SHALL incrementar `usos` y `aciertos`; uno con salida
inválida SHALL incrementar `fallos`, y al acumular N fallos consecutivos SHALL
entrar en `revision` y disparar un re-entrenamiento con IA la próxima vez.
La corrección SHALL actualizar la plantilla y resetear el contador.

#### Scenario: Primera visita crea el skill
- **WHEN** la IA resuelve una plataforma sin skill previo
- **THEN** el skill queda guardado con `usos=0` y activo

#### Scenario: Repetición reutiliza y valida
- **WHEN** llega la segunda URL de esa plataforma
- **THEN** se ejecuta el skill, la salida se valida y los contadores se actualizan

#### Scenario: Skill desactualizado entra en revisión
- **WHEN** el skill acumula N fallos consecutivos (plataforma cambió su player)
- **THEN** pasa a `revision`, la siguiente ejecución usa IA completa, y la
  nueva plantilla reemplaza a la vieja

#### Scenario: Drift detectado por cambio de HTML
- **WHEN** el skill viejo no matchea el HTML actual pero una versión nueva del
  mismo platform sí
- **THEN** el skill se actualiza in-place con la nueva plantilla y queda registrado en auditoría

### Requirement: Costo y presupuesto de tokens
El extractor SHALL registrar por llamada: `capa que resolvió`, `tokens_in`,
`tokens_out`, `modelo`, `duracion_ms`. Un skill válido SHALL evitar la llamada
al gateway por completo. El panel de administración SHALL mostrar el consumo
agregado por día y por plataforma.

#### Scenario: Llamada sin skill y con skill se distinguen
- **WHEN** el admin consulta el consumo en la pestaña de configuración
- **THEN** ve llamadas de IA separadas por si usaron skill o no, y el total de tokens del período

### Requirement: Seguridad de la extracción con IA
La URL pegada por el cliente SHALL pasar el guard SSRF existente antes de
tocar el gateway o el navegador. El virtual key del gateway SHALL guardarse
cifrado y NUNCA aparecerá en respuestas JSON, logs ni el markup; el admin solo
lo ve enmascarado. El navegador headless SHALL correr solo contra hosts
públicos (http/https), sin cookies de sesión del admin y sin acceso a la red
interna.

#### Scenario: URL interna no llega al gateway
- **WHEN** el cliente pega una URL interna
- **THEN** el extractor la rechaza antes de gastar tokens ni abrir navegador

#### Scenario: El key no se filtra
- **WHEN** el admin carga la pestaña de configuración
- **THEN** ve el virtual key enmascarado (`sk-Ffct…hpxng`), no el valor completo
