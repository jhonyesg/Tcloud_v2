## 1. Datos y configuración base

- [x] 1.1 Migración aditiva: `grabacion_ia_skills` (PK `host_norm`+`path_patron`, strategy/plantilla/confidence/usos/aciertos/fallos/estado/origen/ultima_validacion/ultima_plantilla_previa) + `grabacion_ia_uso` (modelo, tecnica, resuelto_por, tokens, duracion, host_norm, url_hash, reserva_id); índices y constraints; Down reversible
- [x] 1.2 Seed de `system_settings` con defaults D7: `grabacion.ia.gateway_url=https://base.mediaserver.com.co`, `virtual_key` cifrado, `model_primary=opencode_go/deepseek-v4.1-flash`, `model_fallback=opencode_go/glm-5.3-flash`, `ia_activa=1`, `tecnologias` JSON, `max_tokens_input=120000`, `skill_umbral_fallos=3`
- [x] 1.3 `GrabacionIaSettings`: lectura/escritura de las claves con cifrado de key y `todos()` para la UI; overwrite guarda solo campos explícitos (key vacía conserva la anterior)

## 2. Cliente LiteLLM y salida estructurada

- [x] 2.1 `App\Services\GrabacionDemanda\Ia\LiteLLMClient`: POST `/v1/chat/completions` con Bearer, `response_format=json_object`, timeout configurable, parseo robusto de JSON, telemetría de tokens; fallback al modelo secundario
- [x] 2.2 `modelosDisponibles()`: GET `{gateway}/v1/models` con la key; lista de ids para el selector (sin exponer la key)
- [x] 2.3 `probarConexion()`: chat mínimo con `max_tokens=8`, devuelve status/modelo/latencia sin guardar contenido
- [x] 2.4 Prompt del extractor: system prompt anti-injection, JSON cerrado `{stream_url,nombre_medio,tipo_sugerido,tecnica_usada,skill_propuesto,motivo}`, HTML como dato truncado a `max_tokens_input`, y validación de `stream_url` contra `urlPublica()` antes de devolverla

## 3. Skills (memoria Hermes)

- [x] 3.1 `SkillRepository`: `find(host_norm, path_patron)`, `upsert(plantilla propuesta)`, `registrarUso`, `registrarFallo` (umbral → `revision`), `desactivar`, `pedirReentrenamiento`, auditoría `grabacion.ia.skill.*`
- [x] 3.2 `SkillExecutor`: ejecuta strategies `regex|css|json_path|url_pattern` sobre el HTML con PHP puro (DOMDocument/preg_match) y devuelve candidates
- [x] 3.3 ciclo ejecutar → validar (urlPublica + sonda del grabador) → corregir (IA re-entrena) → actualizar (reemplaza plantilla, guarda `ultima_plantilla_previa`, resetea fallos)
- [x] 3.4 `grabacion_ia_uso`: registro por capa (skill = tokens 0, IA = tokens reales) y agregados diarios para la pestaña de configuración

## 4. Navegador headless

- [x] 4.1 `app/scripts/ia/renderizar_pagina.py`: Playwright + `/usr/bin/google-chrome` (`--no-sandbox`), JSON a stdout `{html,encontre,status,error}`, intercepta requests de streams, timeout 25 s, guard SSRF interno (hosts privados), perfil efímero en `/tmp`
- [x] 4.2 `BrowserStrategy`: invoca el sidecar como `www` con `exec()` acotado ( escapeshellarg ), parsea JSON, salta tecnologías sin runner y registra motivo; Playwright antes que Selenium
- [x] 4.3 Integración en el prompt: cuando `tecnica_usada ∈ {playwright,selenium}`, la IA recibe el HTML renderizado + streams interceptados en un segundo pase (o el sidecar resuelve directo y se valida por sonda)

## 5. Extractor orquestador

- [x] 5.1 `SkillExtractor::analizar(URL)`: cadena skill → StreamResolver → IA (con tecnologías configuradas), misma shape de salida que `analizar()` actual (`url_stream`, `nombre_sugerido`, `media_kind`, `veredicto`, `tecnica`), SSRF antes de cada salida, sonda para validar
- [x] 5.2 Conectar `ReservaService::analizar()` al extractor sin cambiar el contrato de `crear()` (D10) y manteniendo la caché de análisis de 10 min
- [x] 5.3 Manejo de fallos: `no_grabable` con motivo, `ia_no_disponible` explícito, reserva bloqueada mientras no hay stream válido

## 6. Superficie administrativa

- [x] 6.1 Controller: `GET/POST config`, `GET config/modelos`, `POST config/probar`, `GET skills`, `POST skills/{id}/desactivar`, `POST skills/{id}/re-entrenar`, con guard admin doble (middleware + `isAdmin()`) y throttles
- [x] 6.2 Rutas en `routes/web.php` bajo el bloque de grabación a demanda, declaradas ANTES de comodines y dentro del grupo `auth` + middleware `admin` donde corresponda
- [x] 6.3 Vista: cuarta pestaña "Configuración del módulo" solo admin (gateway URL, key enmascarada, modelos principal/fallback desde `/v1/models`, tecnologías y orden, tiempo límite, botón probar, tabla de skills con usos/aciertos/fallos/estado y botones desactivar/re-entrenar, consumo de tokens del período)
- [x] 6.4 `npm run build` + `php tests/tailwind_coverage_check.php` (clases nuevas)

## 7. Verificación y cierre

- [x] 7.1 `php tests/harness_grabacion_ia.php`: cadena completa con gateway simulado (handler HTTP local, sin tokens reales), skill creado/reutilizado/corregido/retirado, SSRF antes de IA y navegador, fallback de modelo, 403 no-admin en los 6 endpoints, key enmascarada, telemetría
- [x] 7.2 `php tests/harness_route_contract.php` + `php tests/harness_grabacion_demanda.php` + `php tests/harness_shares_module.php`
- [x] 7.3 Unit: `LiteLLMClientTest` (JSON robusto, fallback, tokens) y `SkillExecutorTest` (regex/css/url_pattern sobre HTML fixture)
- [x] 7.4 Prueba real CONTROLADA en producción: una URL de `onlineradiobox.com` (ej. `https://onlineradiobox.com/co/potencialatina/?cs=co.potencialatina`) medida en `grabacion_ia_uso` — verificar que el skill generado sirve para otra emisora de la misma plataforma sin nueva llamada IA
- [x] 7.5 Documentar runbook en AGENTS.md (contrato, configuración, health de skills, rollback) y archivar el change
