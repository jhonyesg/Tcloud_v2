<?php

namespace App\Services\GrabacionDemanda\Ia;

/**
 * Ejecutor de skills: ejecuta una plantilla de extracción sobre el HTML de
 * la página. PHP puro, sin red y sin LLM — es la capa barata que evita
 * gastar tokens cuando el patrón de la plataforma ya se aprendió (T3.2).
 *
 * Estrategias soportadas:
 *
 *  - `regex`:       {"pattern":"https://[^\\\"']+\\.m3u8","flags":"i"} → primer match.
 *  - `css`:         {"selector":"audio","attr":"data-stream"} → atributo/src del nodo.
 *  - `json_path`:   {"pattern":"https://[^\\\"']+\\.json[^\"]*","path":"streams.0.url"}
 *                   → extrae un JSON del HTML con el pattern y aplica la ruta punteada.
 *  - `url_pattern`: {"template":"https://cdn.ej.com/{slug}/stream.mp3"} → deriva del slug/host.
 *
 * La salida SIEMPRE es un array `{ok, candidate?, error?}`. Devolver un
 * candidate NO implica que sea grabable: pasa por validación de sonda.
 */
class SkillExecutor
{
    /**
     * Ejecuta un skill sobre el HTML.
     *
     * @param  array{strategy:string,plantilla:array<string,mixed>}  $skill
     * @return array{ok:bool,candidate:?string,error:?string}
     */
    public function ejecutar(array $skill, string $urlPagina, string $html): array
    {
        $strategy = (string) ($skill['strategy'] ?? '');
        $plantilla = is_array($skill['plantilla'] ?? null) ? $skill['plantilla'] : [];

        try {
            return match ($strategy) {
                'regex' => $this->porRegex($plantilla, $html),
                'css' => $this->porCss($plantilla, $html),
                'json_path' => $this->porJsonPath($plantilla, $html),
                'url_pattern' => $this->porUrlPattern($plantilla, $urlPagina),
                default => ['ok' => false, 'candidate' => null, 'error' => 'strategy_no_soportada'],
            };
        } catch (\Throwable $e) {
            return ['ok' => false, 'candidate' => null, 'error' => 'skill_error: ' . $e->getMessage()];
        }
    }

    // ------------------------------------------------------------------
    // regex
    // ------------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $plantilla
     * @return array{ok:bool,candidate:?string,error:?string}
     */
    private function porRegex(array $plantilla, string $html): array
    {
        $pattern = (string) ($plantilla['pattern'] ?? '');
        $flags = (string) ($plantilla['flags'] ?? 'i');

        if ($pattern === '' || mb_strlen($pattern) > 2000) {
            return ['ok' => false, 'candidate' => null, 'error' => 'plantilla_regex_invalida'];
        }

        $regex = '/' . str_replace('/', '\/', $pattern) . '/' . preg_replace('/[^imsu]/', '', $flags);

        if (@preg_match($regex, '') === false) {
            return ['ok' => false, 'candidate' => null, 'error' => 'regex_invalida'];
        }

        if (preg_match($regex, $html, $m) !== 1) {
            return ['ok' => false, 'candidate' => null, 'error' => 'sin_match'];
        }

        $candidate = $m[1] ?? $m[0];

        return ['ok' => true, 'candidate' => trim($candidate), 'error' => null];
    }

    // ------------------------------------------------------------------
    // css
    // ------------------------------------------------------------------

    /**
     * Selector de un SUBSET de CSS: tag, #id, .clase, [attr], [attr="valor"],
     * combinados (tag.class[attr="x"]). Suficiente para players que exponen
     * el stream en atributos (`data-stream`, `data-src`, `og:audio`, etc.).
     *
     * @param  array<string,mixed>  $plantilla
     * @return array{ok:bool,candidate:?string,error:?string}
     */
    private function porCss(array $plantilla, string $html): array
    {
        $selector = trim((string) ($plantilla['selector'] ?? ''));
        $attr = trim((string) ($plantilla['attr'] ?? ''));

        if ($selector === '') {
            return ['ok' => false, 'candidate' => null, 'error' => 'plantilla_css_invalida'];
        }

        $xpath = $this->cssAXPath($selector);

        if ($xpath === null) {
            return ['ok' => false, 'candidate' => null, 'error' => 'selector_no_soportado'];
        }

        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $cargado = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();

        if (! $cargado) {
            return ['ok' => false, 'candidate' => null, 'error' => 'html_no_parseable'];
        }

        $finder = new \DOMXPath($doc);
        $nodos = @$finder->query($xpath);

        if ($nodos === false || $nodos->length === 0) {
            return ['ok' => false, 'candidate' => null, 'error' => 'sin_match'];
        }

        foreach ($nodos as $nodo) {
            if (! $nodo instanceof \DOMElement) {
                continue;
            }

            $candidate = null;

            if ($attr !== '') {
                $candidate = $nodo->getAttribute($attr);
            }

            if ($candidate === '' || $candidate === null) {
                foreach (['src', 'data-src', 'data-stream', 'data-url', 'content', 'value', 'href'] as $candidata) {
                    $v = $nodo->getAttribute($candidata);

                    if ($v !== '' && preg_match('#^https?://#i', $v) === 1) {
                        $candidate = $v;
                        break;
                    }
                }
            }

            $candidate = trim((string) $candidate);

            if ($candidate !== '' && preg_match('#^https?://#i', $candidate) === 1) {
                return ['ok' => true, 'candidate' => $candidate, 'error' => null];
            }
        }

        return ['ok' => false, 'candidate' => null, 'error' => 'sin_match'];
    }

    /**
     * CSS subset → XPATH.
     */
    private function cssAXPath(string $selector): ?string
    {
        if (mb_strlen($selector) > 200 || strpbrk($selector, '<>' . chr(34) . chr(39) . '{} /' . chr(92)) !== false) {
            return null;
        }

        $pasos = preg_split('/\s+/', $selector) ?: [];
        $xpath = [];

        foreach ($pasos as $paso) {
            $tag = '//*';
            $predicados = [];

            if (preg_match('/^([a-z0-9]+)/i', $paso, $m) === 1) {
                $tag = strtolower($m[1]) . '';
            }

            if (preg_match('/#([a-zA-Z0-9_\-]+)/', $paso, $m) === 1) {
                $predicados[] = "@id='{$m[1]}'";
            }

            if (preg_match_all('/\.([a-zA-Z0-9_\-]+)/', $paso, $ms) >= 1) {
                foreach ($ms[1] as $clase) {
                    $predicados[] = "contains(concat(' ', normalize-space(@class), ' '), ' {$clase} ')";
                }
            }

            if (preg_match_all('/\[([a-zA-Z0-9_\-:\.]+)(?:=(["\']?)([^"\']*)\2)?\]/', $paso, $ms) >= 1) {
                foreach ($ms[1] as $i => $atributo) {
                    $valor = $ms[3][$i] ?? null;

                    $predicados[] = ($valor === null || $valor === '')
                        ? '@' . $atributo
                        : '@' . $atributo . "='" . $valor . "'";
                }
            }

            if ($predicados === [] && $tag === '//*') {
                return null;
            }

            // '//tag' en XPath relativo: el botón del player vive anidado
            // (no es hijo directo de la raíz).
            $xpath[] = '//' . $tag . ($predicados !== [] ? '[' . implode(' and ', $predicados) . ']' : '');
        }

        return implode('', $xpath);
    }

    // ------------------------------------------------------------------
    // json_path
    // ------------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $plantilla
     * @return array{ok:bool,candidate:?string,error:?string}
     */
    private function porJsonPath(array $plantilla, string $html): array
    {
        $pattern = (string) ($plantilla['pattern'] ?? '');
        $ruta = trim((string) ($plantilla['path'] ?? ''), " .");

        if ($pattern === '' || $ruta === '') {
            return ['ok' => false, 'candidate' => null, 'error' => 'plantilla_json_invalida'];
        }

        $regex = '/' . str_replace('/', '\/', $pattern) . '/';

        if (@preg_match($regex, $html, $m) !== 1) {
            return ['ok' => false, 'candidate' => null, 'error' => 'sin_match'];
        }

        $jsonBlob = $m[0];
        $decode = json_decode($jsonBlob, true);

        if (! is_array($decode)) {
            return ['ok' => false, 'candidate' => null, 'error' => 'json_invalido'];
        }

        $actual = $decode;

        foreach (explode('.', $ruta) as $segmento) {
            if (is_int($segmento) || preg_match('/^\d+$/', $segmento) === 1) {
                $actual = is_array($actual) ? ($actual[((int) $segmento)] ?? null) : null;
            } elseif (is_array($actual)) {
                $actual = $actual[$segmento] ?? null;
            } else {
                $actual = null;
            }

            if ($actual === null) {
                return ['ok' => false, 'candidate' => null, 'error' => 'ruta_inexistente'];
            }
        }

        $candidate = is_string($actual) ? trim($actual) : '';

        if ($candidate === '' || preg_match('#^https?://#i', $candidate) !== 1) {
            return ['ok' => false, 'candidate' => null, 'error' => 'sin_match'];
        }

        return ['ok' => true, 'candidate' => $candidate, 'error' => null];
    }

    // ------------------------------------------------------------------
    // url_pattern
    // ------------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $plantilla
     * @return array{ok:bool,candidate:?string,error:?string}
     */
    private function porUrlPattern(array $plantilla, string $urlPagina): array
    {
        $template = (string) ($plantilla['template'] ?? '');

        if ($template === '' || mb_strlen($template) > 500) {
            return ['ok' => false, 'candidate' => null, 'error' => 'plantilla_url_invalida'];
        }

        $partes = parse_url($urlPagina);
        $host = strtolower((string) ($partes['host'] ?? ''));
        $path = rtrim((string) ($partes['path'] ?? ''), '/');
        $segmentos = $path !== '' ? explode('/', $path) : [];
        $slug = end($segmentos) ?: '';

        parse_str((string) ($partes['query'] ?? ''), $query);

        $valores = [
            'slug' => rawurlencode(pathinfo($slug, PATHINFO_FILENAME) ?: $slug),
            'host' => SkillRepository::normalizarHost($host),
            'path' => $path,
            'id' => (string) ($query['cs'] ?? $query['id'] ?? $slug),
        ];

        $candidate = $template;

        foreach ($valores as $clave => $valor) {
            $candidate = str_replace('{' . $clave . '}', $valor, $candidate);
        }

        if (preg_match('#\{[a-z_]+\}#', $candidate) === 1 || preg_match('#^https?://#i', $candidate) !== 1) {
            return ['ok' => false, 'candidate' => null, 'error' => 'sin_match'];
        }

        return ['ok' => true, 'candidate' => $candidate, 'error' => null];
    }
}
