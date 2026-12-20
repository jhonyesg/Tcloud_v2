# grabacion-ia-admin-config Specification

## Purpose
Contrato de la superficie de administración de la extracción con IA dentro de
Grabación a demanda: una pestaña "Configuración del módulo" visible SOLO para
administradores, donde se configuran el gateway LiteLLM, los modelos (principal
y fallback), las tecnologías de extracción (HTML, Playwright, Selenium) y se
supervisan los skills y el consumo de tokens.

## Requirements

### Requirement: Acceso solo de administrador
La pestaña "Configuración del módulo" y sus endpoints (leer, guardar, listar
modelos, probar conexión, listar skills) SHALL estar restringidos a usuarios
con rol admin, con guard doble: middleware `admin` en las rutas y verificación
`isAdmin()` dentro del controller. Un usuario no admin que invoque cualquiera
de esos endpoints SHALL recibir 403. En la interfaz, la pestaña SHALL estar
oculta para los usuarios no admin.

#### Scenario: Cliente abre el módulo
- **WHEN** un cliente no admin entra a `/grabacion-a-demanda`
- **THEN** no ve la pestaña "Configuración del módulo"

#### Scenario: Cliente llama al endpoint de configuración
- **WHEN** un cliente no admin invoca `GET /grabacion-a-demanda/config`
- **THEN** el sistema responde 403

#### Scenario: Admin guarda la configuración
- **WHEN** un admin cambia el modelo principal y guarda
- **THEN** la configuración persiste y se efectiviza en el siguiente análisis

### Requirement: Configuración del gateway LiteLLM
La configuración SHALL incluir: URL base del gateway, virtual key, modelo
principal, modelo fallback, timeout de llamada y un interruptor general
(`ia_activa`). La virtual key SHALL guardarse cifrada y NUNCA devolverse en
claro en respuestas JSON ni en el markup: el admin la ve enmascarada. Guardar
la configuración SHALL validar la URL del gateway (http/https) y dejar constancia
del cambio en el log de auditoría (sin el valor de la key).

#### Scenario: Key enmascarada al admin
- **WHEN** el admin consulta la configuración guardada
- **THEN** recibe la virtual key enmascarada (prefijo + sufijo), nunca el valor completo

#### Scenario: Guardar con key vacía conserva la existente
- **WHEN** el admin guarda la configuración dejando la key sin cambios
- **THEN** la key guardada se conserva

### Requirement: Lista de modelos del gateway
La vista de configuración SHALL ofrecer los modelos disponibles desde
`GET {gateway}/v1/models` con la virtual key guardada, y el admin SHALL poder
elegir modelo principal y fallback desde una lista desplegable. Si el gateway
no responde, la pantalla SHALL mostrar el error y permitir guardar un modelo
escrito a mano.

#### Scenario: Modelos cargados desde el gateway
- **WHEN** el admin abre la pestaña de configuración con una key válida
- **THEN** el selector de modelos contiene los ids devueltos por `/v1/models`

#### Scenario: Gateway caído al listar
- **WHEN** el gateway no responde
- **THEN** la pantalla muestra el motivo y el admin conserva lo guardado

### Requirement: Prueba de conexión al gateway
La superficie SHALL ofrecer una prueba de conexión que haga una llamada mínima
al gateway con el modelo principal configurado y devuelva si respondió, el
modelo usado y la latencia, sin registrar el contenido de la respuesta.
La prueba SHALL estar rate-limited y ser solo para admins.

#### Scenario: Gateway sano
- **WHEN** el admin pulsa "Probar conexión"
- **THEN** la respuesta indica éxito, modelo y latencia

#### Scenario: Gateway caído
- **WHEN** el admin pulsa "Probar conexión" con el gateway caído
- **THEN** la respuesta indica fallo con el motivo (timeout/conexión), sin 500 opaco

### Requirement: Tecnologías de extracción configurables
La configuración SHALL permitir habilitar y ordenar las tecnologías de
extracción: HTML crudo (IA sobre el HTML), Playwright y Selenium; y declarar el
comando o endpoint de cada navegador headless. Si una tecnología no está
habilitada o instalada, el extractor SHALL saltarla y registrar el motivo en la
bitácora de la extracción, en vez de fallar toda la solicitud.

#### Scenario: Playwright habilitado primero
- **WHEN** las tres tecnologías están habilitadas con orden HTML → Playwright → Selenium
- **THEN** el extractor las intenta en ese orden y devuelve la primera que produce un stream válido

#### Scenario: Navegador no instalado
- **WHEN** Playwright está habilitado en la configuración pero el runner no está disponible
- **THEN** el extractor lo salta, registra el motivo y usa la siguiente tecnología

### Requirement: Observabilidad de skills y consumo
La pestaña SHALL mostrar la tabla de skills: plataforma (`host_norm`), estrategia,
plantilla resumida, estado (`activo`/`revision`/`retirado`), usos, aciertos,
fallos, última validación; y SHALL permitir desactivar o pedir re-entrenamiento
de un skill. También SHALL mostrar el consumo agregado de tokens por período con
la separación de llamadas con skill vs. sin skill.

#### Scenario: Admin desactiva un skill
- **WHEN** el admin desactiva un skill
- **THEN** la siguiente URL de esa plataforma vuelve a pasar por la IA y el skill
  queda marcado inactivo

#### Scenario: Admin ve el consumo
- **WHEN** el admin consulta la observabilidad de consumo
- **THEN** ve tokens de entrada/salida por día y el ratio de extracciones resueltas por skill
