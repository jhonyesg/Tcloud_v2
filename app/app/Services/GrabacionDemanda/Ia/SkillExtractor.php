<?php

namespace App\Services\GrabacionDemanda\Ia;

use App\Models\GrabacionReserva;
use App\Models\Grabador;
use App\Services\GrabacionDemanda\SondaRemotaService;
use App\Services\GrabacionDemanda\StreamResolver;
use Illuminate\Support\Facades\Log;

/**
 * Orquestador de la cadena de extracción (T5.1).
 *
 * Orden: SKILL → DETERMINISTA → IA (con navegador como sub-recurso de la IA).
 * El primer nivel que produzca un stream VALIDADO (guard SSRF + sonda del
 * grabador) gana. La IA es el último intento: cada llamada cuesta tokens, y
 * cuando resuelve, deja un skill que vuelve gratis al mismo caso la próxima
 * vez (Hermes: ejecutar → validar → corregir → actualizar).
 *
 * Devuelve la MISMA shape que `ReservaService::analizar()` ya consume, más
 * los campos nuevos `tecnica` y `ia` (observabilidad). El contrato del
 * flujo (veredicto, sondeo, reserva) NO cambia (design.md D10).
 */
class SkillExtractor
{
    public function __construct(
        private readonly StreamResolver $resolver,
        private readonly SondaRemotaService $sonda,
        private readonly SkillRepository $skills,
        private readonly SkillExecutor $ejecutor,
        private readonly LiteLLMClient $llm,
        private readonly ExtractionPrompt $prompt,
        private readonly BrowserStrategy $browser,
    ) {
    }

    /**
     * Analiza una URL pegada por el cliente.
     *
     * @return array<string,mixed> shape de `analizar()` + tecnica + ia
     */
    public function analizar(
        string $url,
        int $userId,
        ?GrabacionReserva $reserva = null,
        ?callable $onProgreso = null,
        ?Grabador $grabador = null,
    ): array {
        $url = trim($url);

        if ($url === '') {
            return $this->fracaso('url_invalida', 'Pega la página donde se emite el medio.');
        }

        if (! str_starts_with(strtolower($url), 'http://') && ! str_starts_with(strtolower($url), 'https://')) {
            $url = 'https://' . $url;
        }

        if (! StreamResolver::urlPublica($url)) {
            return $this->fracaso('url_no_permitida', 'La URL apunta a una dirección interna o no es válida. Solo http/https a hosts públicos.');
        }

        $hostNorm = SkillRepository::hostDeUrl($url);
        $pathPatron = SkillRepository::pathDeUrl($url);
        $urlHash = IaUso::hashUrl($url);
        $grabador = $grabador ?? SondaRemotaService::grabadorSonda();

        // ── Capa 2a: stream directo ─────────────────────────────────
        // Se evalúa ANTES de descargar la página: una URL de streaming
        // directo (mp3, icecast) no es HTML y descargarla colgaría la
        // petición mientras dura la emisión.
        if (StreamResolver::esStreamDirecto($url)) {
            $this->emitir($onProgreso, 'html', 'info', 'La URL ya es un stream directo: comprobando la señal…');
            $this->emitir($onProgreso, 'sonda', 'info', 'Comprobando que la señal en vivo esté activa…');

            $validado = $this->validar($url, $grabador);

            if ($validado['grabable']) {
                $this->emitir($onProgreso, 'sonda', 'ok', 'Streaming activo detectado · acceso correcto');
                $this->emitir($onProgreso, 'listo', 'ok', 'Streaming obtenido');

                IaUso::registrar(['tecnica' => 'determinista', 'resuelto_por' => 'determinista', 'host_norm' => $hostNorm, 'url_hash' => $urlHash, 'reserva_id' => $reserva?->id]);

                return $this->exito(
                    $url,
                    $validado['url'],
                    StreamResolver::nombreDesdeUrl($url),
                    $validado['media_kind'],
                    $validado['formato_salida'],
                    $validado['transcodificar'] ? 'transcodificar' : 'grabable',
                    $validado['sonda'],
                    'determinista',
                    $userId,
                    $urlHash,
                    $hostNorm,
                    $reserva,
                );
            }

            $this->emitir($onProgreso, 'sonda', 'error', (string) ($validado['sonda']['motivo'] ?? $validado['motivo'] ?? 'El origen no responde como streaming activo'));

            IaUso::registrar(['tecnica' => 'determinista', 'resuelto_por' => 'ninguno', 'motivo' => 'sonda:' . $validado['motivo'], 'host_norm' => $hostNorm, 'url_hash' => $urlHash, 'reserva_id' => $reserva?->id]);

            $motivo = (string) ($validado['motivo'] ?? 'no_grabable');
            $sondaMotivo = (string) ($validado['sonda']['motivo'] ?? '');

            if ($motivo === 'sonda_no_disponible') {
                return $this->fracaso('sonda_no_disponible', 'No se pudo verificar el origen con el grabador (sonda no disponible). Intenta de nuevo en unos minutos.');
            }

            if ($motivo === 'sin_grabador') {
                return $this->fracaso('sin_grabador', 'No hay un grabador activo para validar la señal.');
            }

            return $this->fracaso('no_grabable', $sondaMotivo !== '' ? $sondaMotivo : 'El origen no responde como streaming activo.');
        }

        $this->emitir($onProgreso, 'sitio', 'info', 'Yendo al sitio web…');

        // El HTML de la página se descarga UNA sola vez y lo consumen las
        // tres capas. El renderizado (si hace falta) es un segundo HTML.
        $descarga = $this->descargarSeguro($url);

        if ($descarga['ok']) {
            $this->emitir($onProgreso, 'sitio', 'ok', 'Sitio web inspeccionado correctamente');
        } else {
            $this->emitir($onProgreso, 'sitio', 'info', 'No se pudo descargar la página directamente; probando con IA/navegador…');
        }

        // Un slug que no existe suele redirigir a la portada (onlineradiobox,
        // etc.). Sin esta guarda se gasta una llamada completa a IA sobre un
        // HTML huérfano para terminar diciendo "no grabable".
        if ($descarga['ok'] && $this->redirigioAPortada($url, (string) ($descarga['url_final'] ?? ''))) {
            $this->emitir($onProgreso, 'sitio', 'error', 'El enlace redirigió a la página de inicio del sitio');

            IaUso::registrar([
                'tecnica' => 'determinista',
                'resuelto_por' => 'ninguno',
                'motivo' => 'redirigido_a_portada',
                'host_norm' => $hostNorm,
                'url_hash' => $urlHash,
                'reserva_id' => $reserva?->id,
            ]);

            return $this->fracaso(
                'pagina_no_encontrada',
                'El enlace redirigió a la página de inicio del sitio: revisa que la página del medio exista (puede haber un error de escritura en el enlace).',
            );
        }

        // ── Capa 1: SKILL ────────────────────────────────────────────
        $skill = $this->skills->buscar($hostNorm, $pathPatron) ?? $this->skills->buscar($hostNorm, '');

        if ($skill !== null && $descarga['ok']) {
            $this->emitir($onProgreso, 'patron', 'info', 'Este dominio ya existe en el registro: aplicando su script guardado (sin IA)…');
            $t0 = microtime(true);
            $ejecutado = $this->ejecutor->ejecutar($skill, $url, $descarga['html']);

            if ($ejecutado['ok'] && is_string($ejecutado['candidate']) && $ejecutado['candidate'] !== '') {
                $this->emitir($onProgreso, 'patron', 'ok', 'Patrón del dominio aplicado: streaming localizado');
                $this->emitir($onProgreso, 'sonda', 'info', 'Comprobando que la señal en vivo esté activa…');

                $validado = $this->validar($ejecutado['candidate'], $grabador);

                if ($validado['grabable']) {
                    $this->emitir($onProgreso, 'sonda', 'ok', 'Streaming activo detectado · acceso correcto');
                    $this->emitir($onProgreso, 'listo', 'ok', 'Streaming obtenido');

                    $this->skills->registrarAcierto($skill['host_norm'], $skill['path_patron']);
                    $duracion = (int) round((microtime(true) - $t0) * 1000);

                    IaUso::registrar([
                        'tecnica' => 'skill',
                        'resuelto_por' => 'skill',
                        'duracion_ms' => $duracion,
                        'host_norm' => $hostNorm,
                        'url_hash' => $urlHash,
                        'reserva_id' => $reserva?->id,
                    ]);

                    Log::info('grabacion.ia.skill.ok', [
                        'host_norm' => $skill['host_norm'],
                        'path_patron' => $skill['path_patron'],
                        'duracion_ms' => $duracion,
                    ]);

                    return $this->exito(
                        $url,
                        $validado['url'],
                        $this->nombrePara($descarga['html'], $url),
                        $validado['media_kind'],
                        $validado['formato_salida'],
                        $validado['transcodificar'] ? 'transcodificar' : 'grabable',
                        $validado['sonda'],
                        'skill',
                        $userId,
                        $urlHash,
                        $hostNorm,
                        $reserva,
                    );
                }

                // Si el skill SÍ extrajo un candidato y solo rebotó en la
                // sonda (stream caído, timeout) o en un grabador no
                // disponible, la capa estructural funcionó. Antes de rendirse
                // se abre la página en un navegador headless y se pulsa play:
                // algunos sitios solo materializan el stream real al
                // reproducir. Si tampoco carga, se reporta que la señal se cayó
                // y NO se escala a IA (0 tokens).
                if (($validado['motivo'] ?? '') !== 'url_no_permitida') {
                    $motivoSonda = (string) ($validado['sonda']['motivo'] ?? $validado['motivo'] ?? 'no_grabable');
                    $sondaCaida = in_array(($validado['motivo'] ?? ''), ['sonda_no_disponible', 'sin_grabador'], true);

                    $motivoFinal = $motivoSonda;

                    if (! $sondaCaida) {
                        $rescate = $this->intentarConNavegador(
                            $url,
                            $hostNorm,
                            $userId,
                            $urlHash,
                            $grabador,
                            $reserva,
                            $onProgreso,
                            [(string) $ejecutado['candidate']],
                            $this->nombrePara($descarga['html'], $url),
                        );

                        if (is_array($rescate['resultado'] ?? null)) {
                            return $rescate['resultado'];
                        }

                        if (($rescate['bloqueante'] ?? false) && is_string($rescate['motivo'] ?? null) && $rescate['motivo'] !== '') {
                            $motivoFinal = $rescate['motivo'];
                        } else {
                            $this->emitir($onProgreso, 'sonda', 'error', $motivoSonda);
                        }
                    } else {
                        $this->emitir($onProgreso, 'sonda', 'error', 'No se pudo verificar el origen con el grabador');
                    }

                    IaUso::registrar([
                        'tecnica' => 'skill',
                        'resuelto_por' => 'ninguno',
                        'duracion_ms' => (int) round((microtime(true) - $t0) * 1000),
                        'host_norm' => $hostNorm,
                        'url_hash' => $urlHash,
                        'reserva_id' => $reserva?->id,
                        'motivo' => 'skill_candidato_no_grabable:' . ($validado['motivo'] ?? ''),
                    ]);

                    Log::info('grabacion.ia.skill.candidato_no_grabable', [
                        'host_norm' => $skill['host_norm'],
                        'path_patron' => $skill['path_patron'],
                        'motivo' => $validado['motivo'],
                    ]);

                    return $this->fracaso(
                        $sondaCaida ? 'sonda_no_disponible' : 'no_grabable',
                        $sondaCaida
                            ? 'No se pudo verificar el origen con el grabador (sonda no disponible). Intenta de nuevo en unos minutos.'
                            : $motivoFinal,
                    );
                }

                $estado = $this->skills->registrarFallo($skill['host_norm'], $skill['path_patron']);

                IaUso::registrar([
                    'tecnica' => 'skill',
                    'resuelto_por' => 'ninguno',
                    'duracion_ms' => (int) round((microtime(true) - $t0) * 1000),
                    'host_norm' => $hostNorm,
                    'url_hash' => $urlHash,
                    'reserva_id' => $reserva?->id,
                    'motivo' => 'skill_invalido:' . $estado,
                ]);

                Log::info('grabacion.ia.skill.fallo', [
                    'host_norm' => $skill['host_norm'],
                    'path_patron' => $skill['path_patron'],
                    'motivo' => $validado['motivo'],
                ]);
            } else {
                $this->emitir($onProgreso, 'patron', 'error', 'El patrón no encontró el streaming en esta página; intentando otras vías…');

                $estado = $this->skills->registrarFallo($skill['host_norm'], $skill['path_patron']);

                IaUso::registrar([
                    'tecnica' => 'skill',
                    'resuelto_por' => 'ninguno',
                    'host_norm' => $hostNorm,
                    'url_hash' => $urlHash,
                    'reserva_id' => $reserva?->id,
                    'motivo' => 'skill_sin_match:' . ($ejecutado['error'] ?? ''),
                ]);
            }
        }

        // ── Capa 2: DETERMINISTA (HTML) ──────────────────────────────
        if ($descarga['ok']) {
            $this->emitir($onProgreso, 'html', 'info', 'Buscando el streaming en el HTML de la página…');

            try {
                $resuelto = $this->resolver->resolverConHtml($url, $descarga['html']);
                $candidatos = $resuelto['candidatos'] ?? [];

                if ($candidatos !== []) {
                    $this->emitir($onProgreso, 'html', 'ok', 'Streaming candidato localizado en la página');
                }

                foreach ($candidatos as $candidato) {
                    $this->emitir($onProgreso, 'sonda', 'info', 'Comprobando que la señal en vivo esté activa…');

                    $validado = $this->validar((string) $candidato, $grabador);

                    if (($validado['motivo'] ?? '') === 'sonda_no_disponible') {
                        $this->emitir($onProgreso, 'sonda', 'error', 'No se pudo verificar el origen con el grabador');

                        return $this->fracaso(
                            'sonda_no_disponible',
                            'No se pudo verificar el origen con el grabador (sonda no disponible). Intenta de nuevo en unos minutos.',
                        );
                    }

                    if ($validado['grabable']) {
                        $this->emitir($onProgreso, 'sonda', 'ok', 'Streaming activo detectado · acceso correcto');
                        $this->emitir($onProgreso, 'listo', 'ok', 'Streaming obtenido');

                        IaUso::registrar(['tecnica' => 'determinista', 'resuelto_por' => 'determinista', 'host_norm' => $hostNorm, 'url_hash' => $urlHash, 'reserva_id' => $reserva?->id]);

                        return $this->exito(
                            $url,
                            $validado['url'],
                            $resuelto['nombre_sugerido'],
                            $validado['media_kind'],
                            $validado['formato_salida'],
                            $validado['transcodificar'] ? 'transcodificar' : 'grabable',
                            $validado['sonda'],
                            'determinista',
                            $userId,
                            $urlHash,
                            $hostNorm,
                            $reserva,
                        );
                    }
                }

                $probados = array_map(static fn ($c) => (string) $c, $candidatos);
                $rescate = $this->intentarConNavegador(
                    $url,
                    $hostNorm,
                    $userId,
                    $urlHash,
                    $grabador,
                    $reserva,
                    $onProgreso,
                    $probados,
                    is_string($resuelto['nombre_sugerido'] ?? null) ? $resuelto['nombre_sugerido'] : null,
                );

                if (is_array($rescate['resultado'] ?? null)) {
                    return $rescate['resultado'];
                }

                if (($rescate['bloqueante'] ?? false)) {
                    return $this->fracaso('no_grabable', (string) ($rescate['motivo'] ?? 'El streaming no cargó al dar play. Valida el enlace.'));
                }

                $this->emitir($onProgreso, 'sonda', 'error', 'Los candidatos de la página no respondieron como señal activa; probando con IA…');

                // El HTML no dio stream grabable: puede que el modelo lo logre.
                return $this->porIa($url, $descarga['html'], $hostNorm, $pathPatron, $userId, $urlHash, $grabador, $reserva, $onProgreso);
            } catch (\Throwable) {
                $rescate = $this->intentarConNavegador(
                    $url,
                    $hostNorm,
                    $userId,
                    $urlHash,
                    $grabador,
                    $reserva,
                    $onProgreso,
                    [],
                    null,
                );

                if (is_array($rescate['resultado'] ?? null)) {
                    return $rescate['resultado'];
                }

                if (($rescate['bloqueante'] ?? false)) {
                    return $this->fracaso('no_grabable', (string) ($rescate['motivo'] ?? 'El streaming no cargó al dar play. Valida el enlace.'));
                }

                $this->emitir($onProgreso, 'html', 'error', 'No se encontró un streaming en el HTML; probando con IA…');

                return $this->porIa($url, $descarga['html'], $hostNorm, $pathPatron, $userId, $urlHash, $grabador, $reserva, $onProgreso);
            }
        }

        // No se pudo descargar: el navegador aún puede.
        return $this->porIa($url, '', $hostNorm, $pathPatron, $userId, $urlHash, $grabador, $reserva, $onProgreso);
    }

    // ------------------------------------------------------------------
    // Capa IA
    // ------------------------------------------------------------------

    /**
     * IA sobre el HTML; si el modelo declara `playwright`/`selenium`, se
     * renderiza y se le da un segundo pase con el HTML renderizado y los
     * streams interceptados.
     *
     * @return array<string,mixed>
     */
    private function porIa(
        string $url,
        string $html,
        string $hostNorm,
        string $pathPatron,
        int $userId,
        string $urlHash,
        ?\App\Models\Grabador $grabador,
        ?GrabacionReserva $reserva,
        ?callable $onProgreso = null,
    ): array {
        if (! GrabacionIaSettings::activa()) {
            $this->emitir($onProgreso, 'ia', 'error', 'La extracción con IA está desactivada en la configuración');

            return $this->fracaso('sin_stream', 'Ni el patrón ni la página entregaron un stream, y la extracción con IA está desactivada en la configuración.');
        }

        if ($grabador === null) {
            $this->emitir($onProgreso, 'sonda', 'error', 'No hay grabadores activos para verificar el origen');

            return $this->fracaso('no_grabable', 'No hay grabadores activos para verificar el origen.', 'sin_grabador');
        }

        $tecnologias = GrabacionIaSettings::tecnologias();
        $mensajes = $this->prompt->construirMensajes($url, $html, $tecnologias);

        $this->emitir($onProgreso, 'ia', 'info', 'Consultando IA para localizar el streaming…');
        $resultado = $this->llm->completarConFallback($mensajes);
        $tecnicaDeclarada = 'no_stream';

        if (! $resultado['ok']) {
            $this->emitir($onProgreso, 'ia', 'error', 'El servicio de IA no respondió');

            IaUso::registrar([
                'modelo' => $resultado['modelo'] ?? null,
                'tecnica' => 'ia',
                'resuelto_por' => 'ninguno',
                'motivo' => $resultado['error'] ?? 'ia_no_disponible',
                'host_norm' => $hostNorm,
                'url_hash' => $urlHash,
                'reserva_id' => $reserva?->id,
            ]);

            return $this->fracaso('ia_no_disponible', 'El servicio de IA no respondió. Intenta de nuevo en unos minutos.');
        }

        $extraido = $this->prompt->validarRespuesta($resultado['json'] ?? null, $this->nombrePara($html, $url));
        $tecnicaDeclarada = $extraido['tecnica_usada'];

        if ($extraido['stream_url'] !== null) {
            $this->emitir($onProgreso, 'ia', 'ok', 'La IA encontró un streaming candidato');
        } elseif (! in_array($tecnicaDeclarada, ['playwright', 'selenium'], true)) {
            $this->emitir($onProgreso, 'ia', 'info', 'La IA no encontró un stream en el HTML directo');
        }

        IaUso::registrar([
            'modelo' => $resultado['modelo'],
            'tecnica' => 'ia',
            'resuelto_por' => $extraido['stream_url'] !== null ? 'ia' : 'ninguno',
            'tokens_in' => (int) $resultado['tokens_in'],
            'tokens_out' => (int) $resultado['tokens_out'],
            'duracion_ms' => (int) $resultado['duracion_ms'],
            'host_norm' => $hostNorm,
            'url_hash' => $urlHash,
            'reserva_id' => $reserva?->id,
            'motivo' => $extraido['motivo'],
        ]);

        // ── Segundo pase con navegador si el modelo lo pidió ────────
        if ($extraido['stream_url'] === null && in_array($tecnicaDeclarada, ['playwright', 'selenium'], true)) {
            if (in_array($tecnicaDeclarada, $tecnologias, true)) {
                $this->emitir($onProgreso, 'navegador', 'info', 'Renderizando la página con navegador (' . $tecnicaDeclarada . ')…');
                $rendido = $this->browser->renderizar($url, $tecnicaDeclarada);

                if ($rendido['ok']) {
                    $this->emitir($onProgreso, 'navegador', 'ok', 'Página renderizada correctamente');

                    // Evidencia literal del HTML renderizado (atributos del
                    // player + config JS): la IA elige, la sonda valida.
                    $candidatosHtml = [];

                    try {
                        foreach (StreamResolver::extraerCandidatos($rendido['html'], $url) as $c) {
                            $candidatosHtml[] = (string) $c;
                        }
                    } catch (\Throwable) {
                        // sigue con el prompt, sin esta lista
                    }

                    $mensajes2 = $this->prompt->construirMensajesRenderizados(
                        $url,
                        $rendido['html'],
                        $rendido['encontre'],
                        $tecnicaDeclarada,
                        $candidatosHtml,
                    );

                    $this->emitir($onProgreso, 'ia', 'info', 'Analizando el HTML renderizado con IA…');
                    $r2 = $this->llm->completarConFallback($mensajes2);

                    IaUso::registrar([
                        'modelo' => $r2['modelo'] ?? null,
                        'tecnica' => 'ia',
                        'resuelto_por' => ($r2['ok'] && ($r2['json']['stream_url'] ?? null)) ? 'ia' : 'ninguno',
                        'tokens_in' => (int) ($r2['tokens_in'] ?? 0),
                        'tokens_out' => (int) ($r2['tokens_out'] ?? 0),
                        'duracion_ms' => (int) ($r2['duracion_ms'] ?? 0),
                        'host_norm' => $hostNorm,
                        'url_hash' => $urlHash,
                        'reserva_id' => $reserva?->id,
                        'motivo' => $r2['ok'] ? null : $r2['error'],
                    ]);

                    if ($r2['ok']) {
                        $extraido = $this->prompt->validarRespuesta($r2['json'] ?? null, $this->nombrePara($rendido['html'], $url));
                    }

                    // RESCATE determinista: si el modelo no eligió, se
                    // comprueban los candidatos literales contra la sonda
                    // (html renderizado + interceptados por el navegador).
                    if ($extraido['stream_url'] === null) {
                        // Orden de preferencia del rescate: audio primero.
                        // Un .ts/.mp4 es video (anuncio), no la radio.
                        $pool = array_merge($candidatosHtml, $rendido['encontre']);
                        usort($pool, function ($a, $b) {
                            return $this->puntuarCandidato($b) <=> $this->puntuarCandidato($a);
                        });

                        $this->emitir($onProgreso, 'sonda', 'info', 'Comprobando que la señal en vivo esté activa…');

                        foreach ($pool as $candidato) {
                            if ($this->puntuarCandidato((string) $candidato) <= 0) {
                                continue;
                            }

                            $prueba = $this->validar((string) $candidato, $grabador);

                            if ($prueba['grabable']) {
                                $extraido['stream_url'] = $prueba['url'];
                                $extraido['media_kind'] = $prueba['media_kind'];
                                $extraido['tecnica_usada'] = $tecnicaDeclarada;
                                $extraido['motivo'] = null;
                                $extraido['skill_propuesto'] = null;
                                $extraido['valida'] = true;
                                $extraido['sonda'] = $prueba['sonda'];
                                $extraido['formato_salida'] = $prueba['formato_salida'];
                                $extraido['transcodificar'] = $prueba['transcodificar'];

                                $this->emitir($onProgreso, 'ia', 'ok', 'Streaming localizado en el HTML renderizado');
                                $this->emitir($onProgreso, 'sonda', 'ok', 'Streaming activo detectado · acceso correcto');

                                IaUso::registrar([
                                    'tecnica' => 'ia',
                                    'resuelto_por' => 'ia',
                                    'host_norm' => $hostNorm,
                                    'url_hash' => $urlHash,
                                    'reserva_id' => $reserva?->id,
                                    'motivo' => 'rescate_determinista',
                                ]);

                                break;
                            }
                        }
                    }
                } else {
                    $this->emitir($onProgreso, 'navegador', 'error', 'No se pudo renderizar la página con el navegador');
                    $this->browser->log($rendido['error'] ?? 'render_fallo', ['url_hash' => $urlHash]);
                }
            } else {
                $this->emitir($onProgreso, 'navegador', 'error', 'La tecnología ' . $tecnicaDeclarada . ' no está habilitada');
                $this->browser->log('tecnologia_no_habilitada:' . $tecnicaDeclarada, ['url_hash' => $urlHash]);
            }
        }

        if ($extraido['stream_url'] === null) {
            $this->emitir($onProgreso, 'ia', 'error', $extraido['motivo'] ?? 'La IA no encontró un stream grabable en la página.');

            return $this->fracaso('no_grabable', $extraido['motivo'] ?? 'La IA no encontró un stream grabable en la página.');
        }

        if (! isset($extraido['sonda']) || ! is_array($extraido['sonda'])) {
            $this->emitir($onProgreso, 'ia', 'ok', 'La IA encontró un streaming candidato');
            $this->emitir($onProgreso, 'sonda', 'info', 'Comprobando que la señal en vivo esté activa…');
        }

        $validado = isset($extraido['sonda']) && is_array($extraido['sonda'])
            ? [
                'grabable' => true,
                'motivo' => null,
                'url' => (string) $extraido['stream_url'],
                'media_kind' => (string) ($extraido['media_kind'] ?? 'radio'),
                'formato_salida' => (string) ($extraido['formato_salida'] ?? '.mp3'),
                'transcodificar' => (bool) ($extraido['transcodificar'] ?? false),
                'sonda' => $extraido['sonda'],
            ]
            : $this->validar($extraido['stream_url'], $grabador);

        if (! $validado['grabable']) {
            $this->emitir($onProgreso, 'sonda', 'error', (string) ($validado['sonda']['motivo'] ?? $validado['motivo'] ?? 'El grabador rechazó el streaming propuesto'));

            return $this->fracaso('no_grabable', $validado['motivo'] ?? 'La sonda del grabador rechazó el stream propuesto por la IA.');
        }

        $this->emitir($onProgreso, 'sonda', 'ok', 'Streaming activo detectado · acceso correcto');
        $this->emitir($onProgreso, 'listo', 'ok', 'Streaming obtenido');

        // IA exitosa → materializar/actualizar el skill (ciclo Hermes).
        $skillGuardado = null;

        if (is_array($extraido['skill_propuesto'] ?? null)) {
            $propuesto = $extraido['skill_propuesto'];

            if (($propuesto['host_norm'] ?? '') !== '' && ($propuesto['plantilla'] ?? []) !== []) {
                $skillGuardado = $this->skills->upsertPropuesta($propuesto);
            }
        }

        return $this->exito(
            $url,
            $validado['url'],
            $extraido['nombre_medio'] !== '' ? $extraido['nombre_medio'] : $this->nombrePara($html, $url),
            $validado['media_kind'],
            $validado['formato_salida'],
            $validado['transcodificar'] ? 'transcodificar' : 'grabable',
            $validado['sonda'],
            $tecnicaDeclarada === 'html' ? 'ia' : 'ia_' . $tecnicaDeclarada,
            $userId,
            $urlHash,
            $hostNorm,
            $reserva,
            $skillGuardado,
        );
    }

    /**
     * Puntaje de preferencia de un candidato como stream de RADIO:
     * 3 = audio directo (.mp3/.aac/.m4a/.ogg/.opus) · 2 = endpoint /stream
     * 1 = HLS (.m3u8) · 0 = video (.ts/.mp4) → se descarta en el rescate.
     */
    private function puntuarCandidato(string $url): int
    {
        $u = strtolower($url);

        if (preg_match('~\.(mp3|aac|m4a|ogg|oga|opus|flac|wma)(?:[?#]|$)~', $u) === 1) {
            return 3;
        }

        if (preg_match('~/(?:stream|;icecast)(?:[?#]|$)~', $u) === 1) {
            return 2;
        }

        if (str_contains($u, '.m3u8')) {
            return 1;
        }

        return 0;
    }

    /**
     * Rescate con navegador headless (0 tokens): abre la página, pulsa play y
     * espera a que el player cargue la señal. Los requests de media reales
     * capturados se validan con la sonda del grabador.
     *
     * @param  list<string>  $excluir  URLs ya sondeadas y rechazadas
     * @return array{resultado:?array<string,mixed>,motivo:?string,bloqueante:bool}
     */
    private function intentarConNavegador(
        string $url,
        string $hostNorm,
        int $userId,
        string $urlHash,
        ?\App\Models\Grabador $grabador,
        ?GrabacionReserva $reserva,
        ?callable $onProgreso,
        array $excluir = [],
        ?string $nombreSugerido = null,
    ): array {
        if (! in_array('playwright', GrabacionIaSettings::tecnologias(), true)) {
            return ['resultado' => null, 'motivo' => null, 'bloqueante' => false];
        }

        $this->emitir($onProgreso, 'navegador', 'info', 'Abriendo la página con navegador, dando play y esperando la señal en vivo…');
        $rendido = $this->browser->renderizar($url, 'playwright', 2500);

        if (! ($rendido['ok'] ?? false)) {
            $this->emitir($onProgreso, 'navegador', 'error', 'No se pudo abrir la página con el navegador');
            $this->browser->log($rendido['error'] ?? 'render_fallo', ['url_hash' => $urlHash]);

            return ['resultado' => null, 'motivo' => null, 'bloqueante' => false];
        }

        $reproducido = (bool) ($rendido['reproducido'] ?? false);
        $media = array_values(array_unique(array_filter((array) ($rendido['media'] ?? []), 'is_string')));
        $mediaStatus = (array) ($rendido['media_status'] ?? []);

        $this->emitir($onProgreso, 'navegador', 'ok', 'Página abierta en el navegador (play pulsado)');

        if ($reproducido) {
            $this->emitir($onProgreso, 'play', 'ok', 'La señal en vivo cargó al dar play');
        } else {
            $this->emitir($onProgreso, 'play', 'error', 'La señal en vivo no cargó al dar play');
        }

        if ($media !== []) {
            // Hay requests de media reales del <audio>/<video>: son la señal
            // que el player intenta cargar. No se mezclan m3u8 de anuncios
            // (xhr) del resto de la página.
            $candidatos = $media;
        } else {
            $candidatos = [];

            try {
                foreach (StreamResolver::extraerCandidatos((string) ($rendido['html'] ?? ''), $url) as $c) {
                    $candidatos[] = (string) $c;
                }
            } catch (\Throwable) {
                // sigue con los requests capturados
            }

            foreach ((array) ($rendido['encontre'] ?? []) as $c) {
                if (is_string($c)) {
                    $candidatos[] = $c;
                }
            }
        }

        $excluir = array_map(static fn ($u) => trim((string) $u), $excluir);
        $candidatos = array_values(array_unique(array_filter($candidatos, function ($c) use ($excluir) {
            return is_string($c)
                && $c !== ''
                && ! in_array(trim($c), $excluir, true)
                && ! $this->esHostPublicitario($c)
                && $this->puntuarCandidato($c) > 0;
        })));

        usort($candidatos, fn ($a, $b) => $this->puntuarCandidato($b) <=> $this->puntuarCandidato($a));

        if ($candidatos !== []) {
            $this->emitir($onProgreso, 'sonda', 'info', 'Comprobando la señal capturada al dar play…');
        }

        foreach ($candidatos as $candidato) {
            $validado = $this->validar($candidato, $grabador);

            if (($validado['motivo'] ?? '') === 'sonda_no_disponible') {
                $this->emitir($onProgreso, 'sonda', 'error', 'No se pudo verificar el origen con el grabador');

                return [
                    'resultado' => null,
                    'motivo' => 'No se pudo verificar el origen con el grabador (sonda no disponible). Intenta de nuevo en unos minutos.',
                    'bloqueante' => true,
                ];
            }

            if ($validado['grabable']) {
                $this->emitir($onProgreso, 'sonda', 'ok', 'Streaming activo detectado · acceso correcto');
                $this->emitir($onProgreso, 'listo', 'ok', 'Streaming obtenido');

                IaUso::registrar([
                    'tecnica' => 'navegador',
                    'resuelto_por' => 'navegador',
                    'host_norm' => $hostNorm,
                    'url_hash' => $urlHash,
                    'reserva_id' => $reserva?->id,
                ]);

                $nombre = ($nombreSugerido !== null && $nombreSugerido !== '')
                    ? $nombreSugerido
                    : $this->nombrePara((string) ($rendido['html'] ?? ''), $url);

                return [
                    'resultado' => $this->exito(
                        $url,
                        $validado['url'],
                        $nombre,
                        $validado['media_kind'],
                        $validado['formato_salida'],
                        $validado['transcodificar'] ? 'transcodificar' : 'grabable',
                        $validado['sonda'],
                        'navegador',
                        $userId,
                        $urlHash,
                        $hostNorm,
                        $reserva,
                    ),
                    'motivo' => null,
                    'bloqueante' => false,
                ];
            }
        }

        $statusFallo = 0;

        foreach ($mediaStatus as $st) {
            $st = (int) $st;

            if ($st >= 400 || $st === 0) {
                $statusFallo = $st;
                break;
            }
        }

        if (! $reproducido) {
            $motivo = $statusFallo >= 400
                ? "El navegador dio play y el streaming respondió HTTP {$statusFallo}: la señal se cayó. Valida el enlace."
                : 'El navegador dio play, pero el streaming no cargó (la señal se cayó o el enlace no tiene la emisión activa). Valida el enlace.';
        } else {
            $motivo = 'El navegador reprodujo audio, pero no se encontró una señal de streaming que el grabador pueda validar.';
        }

        $this->emitir($onProgreso, 'sonda', 'error', $motivo);

        if ($candidatos === []) {
            $this->emitir($onProgreso, 'play', 'error', $motivo);
        }

        return [
            'resultado' => null,
            'motivo' => $motivo,
            'bloqueante' => $media !== [] || $reproducido,
        ];
    }

    // ------------------------------------------------------------------
    // Helpers de resultado
    // ------------------------------------------------------------------

    /**
     * Valida una URL candidata: guard SSRF + sonda del grabador.
     *
     * @return array{grabable:bool,motivo:?string,url:string,media_kind:string,formato_salida:string,transcodificar:bool,sonda:array<string,mixed>}
     */
    private function validar(string $url, ?\App\Models\Grabador $grabador): array
    {
        if (! StreamResolver::urlPublica($url)) {
            return $this->noGrabable($url, 'url_no_permitida');
        }

        if ($grabador === null) {
            return $this->noGrabable($url, 'sin_grabador');
        }

        $sonda = $this->sonda->sondear($grabador, $url);

        if (! ($sonda['disponible'] ?? false)) {
            return $this->noGrabable($url, 'sonda_no_disponible', $sonda);
        }

        if (! ($sonda['grabable'] ?? false)) {
            return $this->noGrabable($url, $sonda['motivo'] ?? 'no_grabable', $sonda);
        }

        $tipo = (string) ($sonda['tipo'] ?? StreamResolver::tipoDesdeUrl($url) ?? 'radio');

        return [
            'grabable' => true,
            'motivo' => null,
            'url' => $url,
            'media_kind' => in_array($tipo, ['radio', 'tv'], true) ? $tipo : 'radio',
            'formato_salida' => (string) ($sonda['formato_salida'] ?? ($tipo === 'tv' ? '.mp4' : '.mp3')),
            'transcodificar' => (bool) ($sonda['transcodificar'] ?? false),
            'sonda' => $sonda,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function noGrabable(string $url, string $motivo, array $sonda = []): array
    {
        return [
            'grabable' => false,
            'motivo' => $motivo,
            'url' => $url,
            'media_kind' => 'radio',
            'formato_salida' => '.mp3',
            'transcodificar' => false,
            'sonda' => $sonda,
        ];
    }

    /**
     * Shape de éxito — compatible con `ReservaService::analizar()`.
     *
     * @return array<string,mixed>
     */
    private function exito(
        string $url,
        string $stream,
        string $nombre,
        string $tipo,
        string $formato,
        string $veredicto,
        array $sonda,
        string $tecnica,
        int $userId,
        string $urlHash,
        string $hostNorm,
        ?GrabacionReserva $reserva,
        ?array $skill = null,
    ): array {
        return [
            'url_pagina' => $url,
            'url_stream' => $stream,
            'nombre_sugerido' => $nombre,
            'tipo_sugerido' => $tipo,
            'origen' => $tecnica,
            'candidatos' => [$stream],
            'veredicto' => $veredicto === 'transcodificar' ? 'transcodificar' : 'grabable',
            'veredicto_motivo' => null,
            'veredicto_detalle' => ['sonda' => $sonda, 'skill' => $skill],
            'media_kind' => $tipo,
            'formato_salida' => $formato,
            'reservable' => true,
            'tecnica' => $tecnica,
            'skill' => $skill,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function fracaso(string $code, string $mensaje, string $tecnica = 'no_stream'): array
    {
        return [
            'url_pagina' => '',
            'url_stream' => '',
            'nombre_sugerido' => 'Medio sin nombre',
            'tipo_sugerido' => null,
            'origen' => $tecnica,
            'candidatos' => [],
            'veredicto' => 'no_grabable',
            'veredicto_motivo' => $mensaje,
            'veredicto_detalle' => ['code' => $code],
            'media_kind' => 'radio',
            'formato_salida' => '.mp3',
            'reservable' => false,
            'tecnica' => $tecnica,
            'skill' => null,
        ];
    }

    /**
     * Reutiliza una extracción guardada en el registro para la MISMA URL:
     * no descarga la página ni consulta IA; solo revalida que el stream
     * guardado siga activo en la sonda. Si ya no responde, devuelve null para
     * que el llamador haga la extracción normal.
     *
     * @return array<string,mixed>|null
     */
    public function reutilizarRegistro(
        string $urlPagina,
        string $streamUrl,
        string $nombreSugerido,
        int $userId,
        ?callable $onProgreso = null,
    ): ?array {
        $urlPagina = trim($urlPagina);

        if ($urlPagina !== '' && ! preg_match('~^https?://~i', $urlPagina)) {
            $urlPagina = 'https://' . $urlPagina;
        }

        $this->emitir($onProgreso, 'registro', 'info', 'Este medio ya existe en el registro; comprobando si la señal guardada sigue activa…');

        $grabador = SondaRemotaService::grabadorSonda();

        $this->emitir($onProgreso, 'sonda', 'info', 'Comprobando que la señal en vivo esté activa…');
        $validado = $this->validar($streamUrl, $grabador);

        if (! $validado['grabable']) {
            $this->emitir($onProgreso, 'registro', 'error', 'La señal guardada ya no respondió; volviendo a inspeccionar la página…');

            return null;
        }

        $hostNorm = SkillRepository::hostDeUrl($urlPagina);
        $urlHash = IaUso::hashUrl($urlPagina);

        $this->emitir($onProgreso, 'registro', 'ok', 'Medio conocido en el registro: reutilizando la extracción guardada (sin IA)');
        $this->emitir($onProgreso, 'sonda', 'ok', 'Streaming activo detectado · acceso correcto');
        $this->emitir($onProgreso, 'listo', 'ok', 'Streaming obtenido');

        IaUso::registrar([
            'tecnica' => 'registro',
            'resuelto_por' => 'registro',
            'host_norm' => $hostNorm,
            'url_hash' => $urlHash,
        ]);

        $nombre = trim($nombreSugerido) !== '' ? $nombreSugerido : StreamResolver::nombreDesdeUrl($urlPagina);

        return $this->exito(
            $urlPagina,
            $validado['url'],
            $nombre,
            $validado['media_kind'],
            $validado['formato_salida'],
            $validado['transcodificar'] ? 'transcodificar' : 'grabable',
            $validado['sonda'],
            'registro',
            $userId,
            $urlHash,
            $hostNorm,
            null,
        );
    }

    /**
     * Emite un evento de progreso al llamador (si lo hay). El análisis HTTP
     * síncrono lo ignora; el endpoint de streaming lo escribe al vuelo.
     */
    private function emitir(?callable $onProgreso, string $id, string $estado, string $texto): void
    {
        if ($onProgreso !== null) {
            $onProgreso(['id' => $id, 'estado' => $estado, 'texto' => $texto]);
        }
    }

    /**
     * Hosts de anuncios/analítica que el navegador puede solicitar al pulsar
     * play (video-ads en m3u8/mp4). Nunca son la señal del medio.
     */
    private function esHostPublicitario(string $url): bool
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));

        if ($host === '') {
            return true;
        }

        foreach ([
            '2mdn.net', 'googlevideo.com', 'doubleclick.net', 'googlesyndication.com',
            'googleadservices.com', 'scorecardresearch.com', 'yieldmo.com',
            'rubiconproject.com', 'bqstreamer.com', 'analytics.google.com',
            'minutemediaservices.com',
        ] as $bloqueado) {
            if ($host === $bloqueado || str_ends_with($host, '.' . $bloqueado)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Descarga con guard: nunca lanza excepción al llamador.
     *
     * @return array{ok:bool,html:string}
     */
    private function descargarSeguro(string $url): array
    {
        try {
            $r = $this->resolver->descargarPublicaConFinal($url);

            return ['ok' => true, 'html' => $r['html'], 'url_final' => $r['url_final']];
        } catch (\Throwable $e) {
            return ['ok' => false, 'html' => '', 'url_final' => ''];
        }
    }

    /**
     * ¿La petición terminó en la portada del sitio habiendo salido de una
     * página interna? Es la firma de un slug inexistente (ej. un enlace mal
     * escrito en onlineradiobox): la página del medio no existe.
     */
    private function redirigioAPortada(string $urlOriginal, string $urlFinal): bool
    {
        if ($urlFinal === '') {
            return false;
        }

        $rutaOriginal = trim((string) parse_url($urlOriginal, PHP_URL_PATH), '/');

        if ($rutaOriginal === '') {
            return false;
        }

        return trim((string) parse_url($urlFinal, PHP_URL_PATH), '/') === '';
    }

    /**
     * Nombre del medio: HTML si hay, fallback del host si no.
     */
    private function nombrePara(string $html, string $url): string
    {
        if ($html !== '') {
            try {
                return StreamResolver::nombreDesdeHtml($html, $url);
            } catch (\Throwable) {
                // sigue al fallback
            }
        }

        return StreamResolver::nombreDesdeUrl($url);
    }
}
