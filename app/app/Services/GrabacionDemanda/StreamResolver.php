<?php

namespace App\Services\GrabacionDemanda;

use App\Exceptions\GrabacionDemandaException;
use Illuminate\Support\Facades\Http;

/**
 * Resolvedor de medios a partir de la página donde se emiten.
 *
 * El cliente NO tiene por qué saber dónde vive el stream: pega la URL de la
 * página (la emisora, el canal) y este servicio produce tres cosas:
 *  1. el link de streaming (el que el grabador va a grabar),
 *  2. un nombre sugerido para el medio (el cliente lo puede ajustar),
 *  3. la URL candidata que la sonda del grabador va a sondear.
 *
 * Estrategia por capas (sin navegador headless en v1, ver design.md D5):
 *  - `directa`: la URL ya es un stream (icecast / HLS / radiocast) o casa
 *    con un patrón de proveedor conocido (streamtheworld, paulatina, tikast,
 *    letio, zeno, surfernetwork, soundstream...).
 *  - `html`: la página expone el player → `<meta og:audio`, `<audio src>`,
 *    `<source>`, `data-stream`, y patrones JS (`file: "..."`, `.m3u8`...).
 *
 * SEGURIDAD (SSRF): la URL del cliente toca la red ANTES de la sonda. Toda
 * petición de este servicio pasa por `assertUrlPublica()` — esquema
 * http/https, bloqueo de RFC1918/loopback/link-local/metadata y bloqueo de
 * hosts internos por nombre. No seguir redirections sin revalidar el
 * destino: es la ventana clásica de SSRF con redirect.
 */
class StreamResolver
{
    private const TAMANO_HTML = 400 * 1024;

    private const TIMEOUT_SEGUNDOS = 8;

    /** Patrones de proveedor: URLs que YA son stream aunque no suenen a archivo. */
    private const PATRONES_PROVEEDOR = [
        '#streamtheworld\.com#i',
        '#(?:sonic\.paulatina|paulatina)\.co#i',
        '#tikast\.com#i',
        '#letio\.com#i',
        '#zeno(?:\.fm|-a\.fm)#i',
        '#surfernetwork\.com#i',
        '#soundstream\.lat#i',
        '#tupanel\.info#i',
        '#cloudoledgo\.com#i',
        '#sensem\.com\.co#i',
        '#radiosenlinea\.com\.ar#i',
        '#mdstrm\.com#i',
        '#playerservices\.streamtheworld#i',
    ];

    /** Extensiones que en el PATH denotan stream directo. */
    private const PATRON_STREAM_ARCHIVO = '#\.(m3u8|mpd|mp3|aac|m4a|mka|ogg|oga|opus|wma|wmv|mp4|ts|m3u)(?:[?\#]|$)#i';

    /** Rutas que denotan icecast/shoutcast o el endpoint de un playout. */
    private const PATRON_STREAM_RUTA = '#(?:/|&|=)(?:stream|streams|listen|live/radio|radio\.mp3|live\.mp3|live\.aac)(?:[?\#/]|$)#i';

    public function __construct()
    {
    }

    /**
     * Resuelve la página pegada por el cliente.
     *
     * @return array{
     *     url_pagina:string,
     *     url_stream:string,
     *     nombre_sugerido:string,
     *     tipo_sugerido:string|null,
     *     origen:string,
     *     candidatos:list<string>
     * }
     *
     * @throws GrabacionDemandaException
     */
    public function resolver(string $url): array
    {
        $url = trim($url);

        if ($url === '') {
            throw new GrabacionDemandaException('url_invalida', 'Pega la página donde se emite el medio.');
        }

        if (! str_starts_with(strtolower($url), 'http://') && ! str_starts_with(strtolower($url), 'https://')) {
            $url = 'https://' . $url;
        }

        $this->assertUrlPublica($url);

        if (self::esStreamDirecto($url)) {
            return self::resultadoDirecto($url);
        }

        return $this->resolverConHtml($url, $this->descargar($url)['html']);
    }

    /**
     * Resuelve candidates del HTML ya descargado (evita un segundo fetch
     * cuando el llamador —`SkillExtractor`— ya lo tiene en mano).
     *
     * @return array<string,mixed>
     *
     * @throws GrabacionDemandaException
     */
    public function resolverConHtml(string $url, string $html): array
    {
        $candidatos = self::extraerCandidatos($html, $url);

        if ($candidatos === []) {
            throw new GrabacionDemandaException(
                'sin_stream',
                'Encontré la página, pero no pidió ningún stream en ella. Puede que el player lo entregue con JavaScript: por ahora ese caso no es grabable.',
                404,
            );
        }

        return [
            'url_pagina' => $url,
            'url_stream' => $candidatos[0],
            'nombre_sugerido' => self::nombreDesdeHtml($html, $url),
            'tipo_sugerido' => self::tipoDesdeUrl($candidatos[0]),
            'origen' => 'html',
            'candidatos' => $candidatos,
        ];
    }

    /**
     * Descarga la página del cliente con la guarda SSRF (para quien solo
     * necesita el HTML, como el extractor con IA).
     *
     * @throws GrabacionDemandaException
     */
    public function descargarPublica(string $url): string
    {
        return $this->descargarPublicaConFinal($url)['html'];
    }

    /**
     * Descarga la página y devuelve también la URL FINAL tras redirecciones.
     * El llamador puede así distinguir una ficha real de una redirección a la
     * portada del sitio (slug inexistente, enlace mal escrito).
     *
     * @return array{html:string,url_final:string}
     *
     * @throws GrabacionDemandaException
     */
    public function descargarPublicaConFinal(string $url): array
    {
        $url = trim($url);

        if (! str_starts_with(strtolower($url), 'http://') && ! str_starts_with(strtolower($url), 'https://')) {
            $url = 'https://' . $url;
        }

        $this->assertUrlPublica($url);

        return $this->descargar($url);
    }

    /**
     * Resultado de una URL que YA es stream directo.
     *
     * @return array<string,mixed>
     */
    public static function resultadoDirecto(string $url): array
    {
        return [
            'url_pagina' => $url,
            'url_stream' => $url,
            'nombre_sugerido' => self::nombreDesdeUrl($url),
            'tipo_sugerido' => self::tipoDesdeUrl($url),
            'origen' => 'directa',
            'candidatos' => [$url],
        ];
    }

    // ------------------------------------------------------------------
    // Descarga de la página (con guarda de SSRF en cada salto)
    // ------------------------------------------------------------------

    /**
     * @return array{html:string,url_final:string}
     */
    private function descargar(string $url): array
    {
        $actual = $url;

        for ($i = 0; $i < 3; $i++) {
            $this->assertUrlPublica($actual);

            try {
                $response = Http::withoutRedirecting()
                    ->timeout(self::TIMEOUT_SEGUNDOS)
                    ->withHeaders(['User-Agent' => 'TcloudGrabacion/1.0'])
                    ->get($actual);
            } catch (\Throwable $e) {
                throw new GrabacionDemandaException(
                    'pagina_no_accesible',
                    'No se pudo abrir la página: ' . $e->getMessage(),
                    400,
                );
            }

            // Guzzle PSR-7 no tiene redirectStatus(): se miran 3xx + Location.
            $location = (string) ($response->header('Location') ?? '');
            $status = (int) $response->status();

            if ($status >= 300 && $status < 400 && $location !== '') {
                if (! str_starts_with($location, 'http')) {
                    $base = parse_url($actual);

                    $location = ($base['scheme'] ?? 'https') . '://' . ($base['host'] ?? '') . $location;
                }

                $actual = $location;
                continue;
            }

            return [
                'html' => mb_substr($response->body(), 0, self::TAMANO_HTML),
                'url_final' => $actual,
            ];
        }

        throw new GrabacionDemandaException(
            'pagina_no_accesible',
            'La página redirige en bucle y no se alcanzó el player.',
            400,
        );
    }

    // ------------------------------------------------------------------
    // Guarda SSRF
    // ------------------------------------------------------------------

    /**
     * @throws GrabacionDemandaException
     */
    public function assertUrlPublica(string $url): void
    {
        if (! self::urlPublica($url)) {
            throw new GrabacionDemandaException(
                'url_no_permitida',
                'La URL apunta a una dirección interna o no es válida. Solo se aceptan http/https hacia hosts públicos.',
            );
        }
    }

    /**
     * ¿Es una URL que podemos tocar sin abrir la red interna del servidor?
     *
     * Dos capas: el nombre del host (localhost, *.local, *.internal...) y
     * los IPs que resuelve (RFC1918, loopback, link-local, metadata).
     *
     * Caveat documentado: es un chequeo en v1. La TOCTOU del DNS rebinding
     * (el host resuelve a IP pública en el chequeo y a privada al momento de
     * la conexión) queda mitigada por el hecho de que TODO consumo real lo
     * hace la sonda del grabador (un host distinto), nunca PHP-FPM. No se
     * abre un segundo socket con la respuesta aquí.
     */
    public static function urlPublica(string $url): bool
    {
        $partes = @parse_url(trim($url));

        if ($partes === false || empty($partes['scheme']) || empty($partes['host'])) {
            return false;
        }

        if (! in_array(strtolower($partes['scheme']), ['http', 'https'], true)) {
            return false;
        }

        $host = strtolower(trim((string) $partes['host']));

        if ($host === '' || strlen($host) > 253) {
            return false;
        }

        if (preg_match('/^(localhost|localhost\.localdomain|.*\.local|.*\.localhost|.*\.internal|metadata\..*)$/', $host)) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::ipPublica($host);
        }

        $ips = @gethostbynamel($host);

        if ($ips === false || $ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            if (! self::ipPublica($ip)) {
                return false;
            }
        }

        return true;
    }

    /**
     * RECURSIVO no; los rangos provados, de loopback y de metadata van fuera.
     */
    public static function ipPublica(string $ip): bool
    {
        if (! filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        )) {
            return false;
        }

        if (str_contains($ip, ':')) {
            $bajo = strtolower($ip);

            if ($bajo === '::' || $bajo === '::1'
                || str_starts_with($bajo, 'fe80:')
                || str_starts_with($bajo, 'fc')
                || str_starts_with($bajo, 'fd')) {
                return false;
            }

            return true;
        }

        // Rangos IPv4 que PHP no marca como "reservados" pero no son
        // destinos públicos válidos (CGNAT, TEST-NET, multicast, etc.).
        $octetos = array_map('intval', explode('.', $ip));

        if (count($octetos) !== 4) {
            return false;
        }

        [$a, $b, $c] = $octetos;

        if ($a === 0 || $a >= 224) {
            return false;
        }

        if ($a === 100 && $b >= 64 && $b <= 127) {
            return false;
        }

        if ($a === 169 && $b === 254) {
            return false;
        }

        if ($a === 192 && $b === 0 && ($c === 0 || $c === 2)) {
            return false;
        }

        if ($a === 198 && ($b === 18 || $b === 19)) {
            return false;
        }

        return true;
    }

    // ------------------------------------------------------------------
    // Detección de stream directo
    // ------------------------------------------------------------------

    public static function esStreamDirecto(string $url): bool
    {
        foreach (self::PATRONES_PROVEEDOR as $patron) {
            if (preg_match($patron, $url) === 1) {
                return true;
            }
        }

        if (preg_match(self::PATRON_STREAM_ARCHIVO, $url) === 1) {
            return true;
        }

        if (preg_match(self::PATRON_STREAM_RUTA, $url) === 1) {
            return true;
        }

        // Icecast clásico: puerto non-HTTP con ruta (http://host:8000/stream)
        if (preg_match('#https?://[^/]+:\d{2,5}/[\w\-\.]+$#i', $url) === 1) {
            return true;
        }

        return false;
    }

    // ------------------------------------------------------------------
    // Parseo del HTML del player
    // ------------------------------------------------------------------

    /**
     * Extrae candidatos de stream de un HTML, en orden de prioridad.
     *
     * @return list<string>
     */
    public static function extraerCandidatos(string $html, string $urlBase): array
    {
        $candidatos = [];
        $agregar = function (string $valor) use (&$candidatos, $urlBase) {
            $valor = self::absolutizar($urlBase, trim($valor, " \t\"'\\"));

            if ($valor === '' || ! preg_match('#^https?://#i', $valor)) {
                return;
            }

            $candidatos[] = $valor;
        };

        // 1) og:audio / og:video
        if (preg_match_all('/<meta[^>]+property=["\']og:(audio|video)[^>]+content=["\']([^"\']+)["\']/i', $html, $m)) {
            foreach ($m[2] as $valor) {
                $agregar(html_entity_decode($valor, ENT_QUOTES | ENT_HTML5));
            }
        }

        // 2) <audio src> / <source src> / <audio> con data-stream
        if (preg_match_all('/<(?:audio|source)\b[^>]+(?:src|data-stream|data-src)=["\']([^"\']+)["\']/i', $html, $m)) {
            foreach ($m[1] as $valor) {
                $agregar(html_entity_decode($valor, ENT_QUOTES | ENT_HTML5));
            }
        }

        // 3) Player JS: file / src / stream declarados como strings
        if (preg_match_all('/["\'](?:file|src|url|stream|feed)["\']\s*[:=]\s*["\']((?:https?:)?\/\/[^"\']{10,400})["\']/i', $html, $m)) {
            foreach ($m[1] as $valor) {
                $agregar(html_entity_decode($valor, ENT_QUOTES | ENT_HTML5));
            }
        }

        // 4) URLs con extensión de stream en sueltos (config JSON, scripts)
        if (preg_match_all('/https?:\/\/[a-zA-Z0-9\-\._~:\/\?#\[\]@!\$&\'\(\)\*\+,;=%]+\.(?:m3u8|mpd|aac|mp3|m4a|mp4|ogg|oga|opus)(?:\?[^\s"\'<>]*)?/i', $html, $m)) {
            foreach ($m[0] as $valor) {
                $agregar($valor);
            }
        }

        // 5) `mountpoint` genéricas (radio en el mismo dominio). El patrón
        //    NO tiene grupo de captura: se lee $m[0] (leer $m[1] dispara
        //    "Undefined array key" y un warning de PHP).
        if (preg_match_all('/["\'](?:\/(?:stream|listen|live)\/?[^"\']{0,80})["\']/i', $html, $m)) {
            foreach ($m[0] as $valor) {
                $agregar(html_entity_decode($valor, ENT_QUOTES | ENT_HTML5));
            }
        }

        $candidatos = array_values(array_unique($candidatos));

        // Preferencia: los candidates con pistas de AUDIO primero, porque
        // típicamente una emisora en una página de radio. La sonda decide
        // igualmente el tipo real.
        usort($candidatos, function (string $a, string $b) {
            return self::scoreCandidato($b) <=> self::scoreCandidato($a);
        });

        return array_slice($candidatos, 0, 12);
    }

    /**
     * Puntaje de preferencia: audio claro > HLS > resto.
     */
    private static function scoreCandidato(string $url): int
    {
        $bajo = strtolower($url);
        $score = 0;

        if (preg_match('#\.(mp3|aac|m4a|ogg|oga|opus)(\?|$)#', $bajo)) {
            $score += 3;
        }

        if (str_contains($bajo, '.m3u8')) {
            $score += 2;
        }

        if (str_contains($bajo, 'stream')) {
            $score += 1;
        }

        return $score;
    }

    /**
     * Composa un sub-path respecto a la URL base.
     */
    private static function absolutizar(string $urlBase, string $valor): string
    {
        if ($valor === '' || $valor === '/') {
            return '';
        }

        if (str_starts_with($valor, 'https://') || str_starts_with($valor, 'http://')) {
            return $valor;
        }

        if (str_starts_with($valor, '//')) {
            return 'https:' . $valor;
        }

        if (str_starts_with($valor, '/')) {
            $base = parse_url($urlBase);

            return ($base['scheme'] ?? 'https') . '://' . ($base['host'] ?? '') . $valor;
        }

        return '';
    }

    // ------------------------------------------------------------------
    // Nombre del medio
    // ------------------------------------------------------------------

    /**
     * Nombre sugerido del MEDIO (no de la plataforma): radioName/stationName,
     * JSON-LD RadioStation, og:title/twitter:title, <title>, <h1> y, al final,
     * og:site_name/host. Evita quedar con "OnlineRadioBox.com" cuando la
     * página sí trae el nombre de la emisora.
     */
    public static function nombreDesdeHtml(string $html, string $urlFallback): string
    {
        $titulo = self::nombreEstacionAtributo($html);

        if ($titulo === null && preg_match('/"@type"\s*:\s*"RadioStation"[^}]{0,1500}?"name"\s*:\s*"([^"]{2,120})"/is', $html, $m)) {
            $titulo = $m[1];
        }

        if ($titulo === null) {
            $titulo = self::metaContenido($html, ['og:title', 'twitter:title']);
        }

        if ($titulo === null && preg_match('/<title[^>]*>(.{2,160})<\/title>/is', $html, $m)) {
            $titulo = trim($m[1]);
        }

        if ($titulo === null && preg_match('/<h1[^>]*>(.{2,160})<\/h1>/is', $html, $m)) {
            $titulo = trim(strip_tags($m[1]));
        }

        if ($titulo === null) {
            $titulo = self::metaContenido($html, ['og:site_name', 'application-name', 'author']);
        }

        if ($titulo === null || trim($titulo) === '') {
            return self::nombreDesdeUrl($urlFallback);
        }

        $titulo = html_entity_decode($titulo, ENT_QUOTES | ENT_HTML5);

        // Los <title> largos meten "| Emisoras Colombianas" o similares:
        // conservamos la parte principal.
        $titulo = preg_split('/\s+[-|—·]\s+/', $titulo)[0] ?? $titulo;

        return self::normalizarNombre($titulo);
    }

    private static function nombreEstacionAtributo(string $html): ?string
    {
        if (preg_match_all('/\b(?:radioName|data-radio-name|stationName|data-station-name)=["\']([^"\']{2,120})["\']/i', $html, $m) === 0) {
            return null;
        }

        $nombres = [];

        foreach ($m[1] as $valor) {
            $valor = trim(html_entity_decode($valor, ENT_QUOTES | ENT_HTML5));

            if ($valor !== '') {
                $nombres[$valor] = true;
            }
        }

        $nombres = array_keys($nombres);

        return count($nombres) === 1 ? (string) $nombres[0] : null;
    }

    /**
     * @param  list<string>  $claves  en orden de prioridad
     */
    private static function metaContenido(string $html, array $claves): ?string
    {
        if (preg_match_all('/<meta\b[^>]*>/i', $html, $tags) === 0) {
            return null;
        }

        foreach ($claves as $buscada) {
            foreach ($tags[0] as $tag) {
                if (preg_match('/\b(?:property|name)=["\']([^"\']+)["\']/i', $tag, $k) !== 1) {
                    continue;
                }

                if (strtolower(trim($k[1])) !== $buscada) {
                    continue;
                }

                if (preg_match('/\bcontent=["\']([^"\']{2,160})["\']/i', $tag, $c) === 1) {
                    $valor = trim(html_entity_decode($c[1], ENT_QUOTES | ENT_HTML5));

                    if ($valor !== '') {
                        return $valor;
                    }
                }
            }
        }

        return null;
    }

    public static function nombreDesdeUrl(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host === '') {
            return 'Medio sin nombre';
        }

        // Radiocandelaria.com → Radiocandelaria
        $host = preg_replace('/^(www\d?|m|radio|player|live|stream|www2)\./', '', $host) ?? $host;
        $host = preg_split('/[.:]/', $host)[0] ?? $host;

        return self::normalizarNombre(ucwords(strtr($host, ['-' => ' ', '_' => ' '])));
    }

    /**
     * Nombre visible del medio: PRESERVA el caso original ("FM", "CNC", "TV"
     * son parte del nombre), recorta a 120 y quita etiquetas/control.
     *
     * La transliteración a minúsculas es SOLO para la ruta (`slug`), no para
     * lo que ve el cliente: un nombre propio no se reescribe.
     */
    public static function normalizarNombre(string $nombre): string
    {
        $nombre = trim($nombre);

        if ($nombre === '') {
            return 'Medio sin nombre';
        }

        $nombre = strip_tags($nombre);
        // Control chars y saltos de línea del <title>/<meta>.
        $nombre = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $nombre) ?? $nombre;
        $nombre = trim(preg_replace('/\s+/', ' ', $nombre) ?? $nombre);

        if ($nombre === '') {
            return 'Medio sin nombre';
        }

        return mb_substr($nombre, 0, 120);
    }

    /**
     * Slug para la ruta del grabador: minusculas, guiones bajos.
     */
    public static function slug(string $nombre): string
    {
        $mapa = ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n'];
        $slug = strtolower(strtr($nombre, $mapa));
        $slug = preg_replace('/[\W\s]+/', '_', $slug) ?? '';
        $slug = trim($slug, '_');

        return substr($slug === '' ? 'medio' : $slug, 0, 40);
    }

    /**
     * TV solo cuando la URL es nítidamente video; radio si es audio. Con HLS
     * queda a la sonda: radio y TV la usan igual.
     */
    public static function tipoDesdeUrl(string $url): ?string
    {
        $bajo = strtolower($url);

        if (preg_match('#\.(mp4|ts|mpd|mkv|webm)(\?|$)#', $bajo)) {
            return 'tv';
        }

        if (preg_match('#\.(mp3|aac|m4a|ogg|oga|opus|wma)(\?|$)#', $bajo)) {
            return 'radio';
        }

        if (str_contains($bajo, 'zeno.fm')) {
            return 'radio';
        }

        return null;
    }

    /**
     * ¿La página está en el dominio del medio pegado o es un agregador?
     */
    public function esDominioAgregador(string $url): bool
    {
        return preg_match('/(emisoras|radios|directv|sintonia|radiofonicas)\w*\.com/i', $url) === 1;
    }
}
