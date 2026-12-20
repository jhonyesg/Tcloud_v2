## Why

La extracción actual de links de streaming (`StreamResolver`, del change
`grabacion-a-demanda`) es determinista: patrones de proveedor + parseo de HTML.
Funciona con emisoras simples, pero falla en plataformas agregadoras (caso real:
`https://onlineradiobox.com/co/potencialatina/?cs=co.potencialatina`, donde el
mismo patrón de captura aplica a todas las emisoras de esa plataforma) y en
sitios donde el player se arma con JavaScript.

Se necesita un extractor con **comportamiento Hermes**: la IA analiza la página,
decide qué técnica usar (HTML, Playwright, Selenium), extrae el stream y guarda
un **skill/patrón** de esa plataforma. En la siguiente ejecución del mismo
proveedor se reutiliza el patrón (ejecutar → validar → corregir → actualizar)
en vez de pagar otro viaje al modelo. El costo marginal baja con cada repetición.

Todo se configura desde una pestaña **"Configuración del módulo"** dentro de
Grabación a demanda, **solo administradores** (igual que Control por cliente),
con el gateway LiteLLM ya entregado por el operador.

## What Changes

- Extractor con IA vía **LiteLLM OpenAI-compatible** (`POST /v1/chat/completions`):
  gateway URL, virtual key, modelo principal y modelo fallback configurables
  desde la UI de administración.
- Cadena de decisiones: **skill guardado → IA (con herramienta de navegador
  cuando el HTML no basta) → validación de stream → veredicto**. La IA elige
  entre: HTML crudo, Playwright (primera opción de navegador) y Selenium
  (segunda), o declara `no_grabable` con motivo.
- **Memoria de skills**: tabla de patrones por plataforma/proveedor con
  `host_norm`, `strategy`, `selector/regex/json_path`, `confidence`,
  `usos`, `aciertos`, `fallos`, `ultima_validacion`, `activo`. Reutilización
  con validación; un patrón que falla N veces entra en revisión y se re-entrena
  con IA. Instrucciones de estilo Hermes: `ejecutar → validar → corregir →
  actualizar`.
- Pestaña **"Configuración del módulo"** (admin) en la vista de Grabación a
  demanda: gateway URL/key, lista desplegable de modelos (`GET /v1/models`),
  modelo principal/fallback, tecnologías habilitadas y orden, parámetros de
  timeout, y tabla de skills con sus estadísticas.
- Guard de admin doble (middleware `admin` + `isAdmin()` en el controller),
  el mismo patrón que `control` de este módulo.
- **BREAKING**: ninguno. El `StreamResolver` determinista queda como primera
  capa barata (skip de IA cuando ya hay stream directo obvio).

## Capabilities

### New Capabilities
- `grabacion-ia-extraction`: contrato del extractor asistido por IA: decisión
  de técnica, salida estructurada, veredicto grabable/no grabable, y ciclo de
  vida del skill (crear, reutilizar, validar, corregir, actualizar, retirar).
- `grabacion-ia-admin-config`: contrato de la superficie de configuración:
  solo administradores, gateway/modelos/tecnologías editables, prueba de
  conexión al gateway y observabilidad de skills.

### Modified Capabilities
- `on-demand-recording-request`: el análisis de URL pasa por el extractor
  asistido por IA cuando el parseo determinista no alcanza. El vocabulario
  de veredicto y la sonda del grabador NO cambian.

## Impact

- Migración nueva (aditiva, reversible): `grabacion_ia_skills`,
  `grabacion_ia_settings` (o reutilizar `system_settings` con prefijo
  `grabacion.ia.*`), y columnas de auditoría en la reserva.
- Servicios nuevos: `App\Services\GrabacionDemanda\Ia\LiteLLMClient`,
  `SkillExtractor`, `SkillRepository`, `BrowserStrategy` (Playwright/Selenium).
- Controller: nuevos endpoints `admin/config`, `admin/config/save`,
  `admin/config/models`, `admin/config/test`, `admin/skills`.
- Vista `grabacion_demanda/index.blade.php`: cuarta pestaña (admin) con
  configuración y tabla de skills.
- Sidecar de navegador: dependencia nueva (Playwright/Selenium) en el host
  del grabador o proceso separado; ver design.md para la decisión.
- Seguridad: el virtual key NUNCA se expone al cliente ni se devuelve en JSON;
  solo se muestra enmascarado al admin y se guarda cifrado.

## Non-goals

- No cambiar el contrato de compartidos ni el de la sonda del grabador.
- No otorgar acceso de configuración a usuarios no admin.
- No eliminar `StreamResolver`: sigue siendo la capa rápida sin costo.
- No resolver DRM ni geo-bloqueo: el veredicto `no_grabable` se mantiene.
