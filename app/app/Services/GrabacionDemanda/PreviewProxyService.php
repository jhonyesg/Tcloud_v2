<?php

namespace App\Services\GrabacionDemanda;

use App\Models\User;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Proxy de vista previa del stream (solo audio/video, nunca el link real).
 *
 * El stream real validado por la sonda NUNCA se manda al cliente en el
 * payload del análisis. En su lugar se registra un token opaco (Redis) ligado
 * al usuario y a ESA url; el `<audio>`/hls.js consume `/grabacion-a-demanda/
 * preview/{token}` desde el mismo origen. Para HLS (.m3u8) el proxy descarga
 * el playlist y reescribe cada URI (variantes, segmentos, keys) a un id hijo
 * opaco bajo el mismo token. El navegador del cliente solo ve URLs de
 * Tcloud; el host/proveedor real nunca aparece en la red del navegador.
 *
 * Seguridad:
 *  - El token es aleatorio, expira y está ligado al `user_id` de la sesión.
 *  - Los ids hijos solo se crean al reescribir un playlist del token raíz;
 *    no aceptan URLs arbitrarias (no es un proxy abierto).
 *  - Hijos y redirects quedan restringidos al mismo dominio registrable del
 *    stream raíz (ej. mdstrm.com y *.mdstrm.com).
 *  - Cada salto valida `StreamResolver::urlPublica` (sin privados, loopback,
 *    CGNAT, metadata) y fija el IP con `CURLOPT_RESOLVE` (anti DNS rebinding).
 *  - Content-Type con allowlist + `X-Content-Type-Options: nosniff` (evita
 *    XSS same-origin si un upstream malicioso devuelve HTML/SVG).
 *  - Tope de bytes por token Y por usuario, con contabilidad atómica por
 *    chunk (concurrencia) y tope de tiempo por request.
 *
 * Nota honesta: cualquier audio que suene en el navegador se puede capturar
 * de la salida de audio o grabar la pantalla. Esto protege la URL/derechos
 * del proveedor y encarece el abuso; no es DRM.
 */
class PreviewProxyService
{
    private const PREFIJO = 'grabacion:preview:';

    private const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36';

    private const MAX_PLAYLIST_BYTES = 1048576;

    public static function esHlsUrl(string $url): bool
    {
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?? ''));

        return str_contains($path, '.m3u8');
    }

    public static function redactarUrls(?string $texto): ?string
    {
        if ($texto === null || $texto === '') {
            return $texto;
        }

        return (string) preg_replace('~https?://[^\s"\'<>]+~i', '[enlace]', $texto);
    }

    /**
     * Registra una vista previa para ese usuario y devuelve la URL opaca
     * (ruta relativa de Tcloud) que consumirá el reproductor.
     */
    public function registrar(User $user, string $streamUrl, string $urlPagina = ''): ?string
    {
        $streamUrl = trim($streamUrl);

        if ($streamUrl === '' || ! StreamResolver::urlPublica($streamUrl)) {
            return null;
        }

        $ttl = $this->ttl();
        $mapKey = self::PREFIJO . 'map:' . (int) $user->id . ':' . hash('sha256', $streamUrl);
        $existente = Cache::get($mapKey);

        if (is_string($existente) && preg_match('/^[a-f0-9]{24,64}$/', $existente) === 1) {
            $root = Cache::get(self::PREFIJO . $existente);
            $maxBytes = max(64 * 1024, (int) config('grabacion.preview.max_bytes', 64 * 1024 * 1024));
            $bytesUsados = (int) Cache::get(self::PREFIJO . $existente . ':bytes', 0);

            if (is_array($root)
                && (int) ($root['user_id'] ?? 0) === (int) $user->id
                && (string) ($root['url'] ?? '') === $streamUrl
                && $bytesUsados < (int) ($maxBytes * 0.9)) {
                // Reutiliza el token vivo: re-analizar no regala un cupo de
                // bytes nuevo para grabar por el proxy (salvo que ya esté
                // casi agotado; ahí se emite uno nuevo).
                return '/grabacion-a-demanda/preview/' . $existente;
            }
        }

        $token = bin2hex(random_bytes(24));

        Cache::put(self::PREFIJO . $token, [
            'user_id' => (int) $user->id,
            'url' => $streamUrl,
            'referer' => $urlPagina,
            'expires_at' => time() + $ttl,
        ], $ttl);
        Cache::put($mapKey, $token, $ttl);

        return '/grabacion-a-demanda/preview/' . $token;
    }

    /**
     * Prepara la respuesta del análisis para el usuario:
     *  - admin: conserva `url_stream`/`candidatos` (ve el link en la UI).
     *  - cliente: quita el link real y candidatos; deja `preview_url` opaco.
     *
     * @param  array<string,mixed>  $analisis
     * @return array<string,mixed>
     */
    public function sanitizarPara(User $user, array $analisis): array
    {
        $urlStream = trim((string) ($analisis['url_stream'] ?? ''));
        $urlPagina = (string) ($analisis['url_pagina'] ?? '');
        $reservable = (bool) ($analisis['reservable'] ?? false);

        $analisis['es_hls'] = $urlStream !== '' && self::esHlsUrl($urlStream);
        $analisis['preview_url'] = ($urlStream !== '' && $reservable)
            ? $this->registrar($user, $urlStream, $urlPagina)
            : null;

        if ($user->isAdmin()) {
            return $analisis;
        }

        // `url_pagina` se omite en cliente: cuando pega un stream directo
        // coincide con `url_stream` y filtraría el link real.
        unset(
            $analisis['url_stream'],
            $analisis['candidatos'],
            $analisis['veredicto_detalle'],
            $analisis['skill'],
            $analisis['url_pagina'],
        );

        if (isset($analisis['veredicto_motivo']) && is_string($analisis['veredicto_motivo'])) {
            $analisis['veredicto_motivo'] = self::redactarUrls($analisis['veredicto_motivo']);
        }

        return $analisis;
    }

    /**
     * Devuelve el contexto del token raíz o del hijo (solo si pertenece al
     * usuario). `null` para token inválido/expirado/de otro usuario.
     *
     * @return array{url:string,referer:string,expires_at:int,root_url:string}|null
     */
    public function resolver(string $token, int $userId, ?string $child = null): ?array
    {
        if (preg_match('/^[a-f0-9]{24,64}$/', $token) !== 1) {
            return null;
        }

        $root = Cache::get(self::PREFIJO . $token);

        if (! is_array($root) || (int) ($root['user_id'] ?? 0) !== $userId) {
            return null;
        }

        $expira = (int) ($root['expires_at'] ?? 0);

        if ($expira <= time()) {
            return null;
        }

        $rootUrl = (string) ($root['url'] ?? '');
        $url = $rootUrl;

        if ($child !== null) {
            if (preg_match('/^[a-f0-9]{32}$/', $child) !== 1) {
                return null;
            }

            $hijo = Cache::get($this->claveHijo($token, $child));

            if (! is_array($hijo) || ($hijo['root'] ?? '') !== $token || ! is_string($hijo['url'] ?? null)) {
                return null;
            }

            $url = $hijo['url'];
        }

        if (! StreamResolver::urlPublica($url) || ! $this->hostPermitido($url, $rootUrl)) {
            return null;
        }

        return [
            'url' => $url,
            'referer' => (string) ($root['referer'] ?? ''),
            'expires_at' => $expira,
            'root_url' => $rootUrl,
        ];
    }

    /**
     * Sirve el contenido del stream a través de Tcloud (directo o HLS con
     * playlists reescritos). Nunca expone la URL real en la respuesta.
     */
    public function proxy(Request $request, User $user, string $token, ?string $child = null): Response
    {
        $ctx = $this->resolver($token, (int) $user->id, $child);

        if ($ctx === null) {
            return $this->respuestaVacia(404);
        }

        $userId = (int) $user->id;
        $maxToken = max(64 * 1024, (int) config('grabacion.preview.max_bytes', 64 * 1024 * 1024));
        $maxUser = max($maxToken, (int) config('grabacion.preview.max_bytes_user', 256 * 1024 * 1024));
        $maxSegundos = max(30, (int) config('grabacion.preview.max_seconds', 300));
        $ttlToken = max(1, $ctx['expires_at'] - time());

        $headers = [
            'User-Agent' => self::USER_AGENT,
            'Accept' => '*/*',
        ];

        if ($ctx['referer'] !== '' && StreamResolver::urlPublica($ctx['referer'])) {
            $headers['Referer'] = $ctx['referer'];
        }

        $range = $request->header('Range');

        if (is_string($range) && $range !== '') {
            $headers['Range'] = $range;
        }

        $fetched = $this->obtener($ctx['url'], $headers, $ctx['root_url']);

        if ($fetched === null) {
            return $this->respuestaVacia(502);
        }

        [$resp, $urlFinal] = $fetched;
        $status = (int) $resp->status();

        if ($status >= 400 || $status === 0) {
            return $this->respuestaVacia(502);
        }

        $psr = $resp->toPsrResponse();
        $ctype = strtolower((string) $resp->header('Content-Type'));
        $esPlaylist = str_contains($ctype, 'mpegurl')
            || str_contains($ctype, 'm3u')
            || self::esHlsUrl($urlFinal);

        if ($esPlaylist) {
            $cuerpo = $this->leerCuerpoLimitado($psr->getBody(), self::MAX_PLAYLIST_BYTES);

            if ($cuerpo === null) {
                return $this->respuestaVacia(502);
            }

            $reescrito = $this->reescribirPlaylist($cuerpo, $urlFinal, $token, $ctx['expires_at']);
            $bytes = strlen($reescrito);

            if ($bytes > 0
                && $this->consumirBytes($token, $userId, $bytes, $ttlToken, $maxToken, $maxUser) < $bytes) {
                return $this->respuestaVacia(429);
            }

            return response($reescrito, 200, [
                'Content-Type' => 'application/vnd.apple.mpegurl; charset=UTF-8',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'X-Accel-Buffering' => 'no',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $respHeaders = [
            'Content-Type' => $this->contentTypeSeguro($resp->header('Content-Type')),
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Accel-Buffering' => 'no',
            'X-Content-Type-Options' => 'nosniff',
        ];

        // No se reenvía Content-Length: el tope de bytes puede cortar el
        // stream antes del total anunciado por el upstream.
        foreach (['Content-Range', 'Accept-Ranges', 'icy-name', 'icy-br', 'icy-description'] as $header) {
            $valor = $resp->header($header);

            if (is_string($valor) && $valor !== '') {
                $respHeaders[$header] = $valor;
            }
        }

        $body = $psr->getBody();

        return response()->stream(function () use ($body, $token, $userId, $ttlToken, $maxToken, $maxUser, $maxSegundos) {
            $inicio = microtime(true);

            while (true) {
                if ((microtime(true) - $inicio) > $maxSegundos) {
                    break;
                }

                try {
                    if ($body->eof()) {
                        break;
                    }

                    $chunk = $body->read(8192);
                } catch (\Throwable) {
                    break;
                }

                if ($chunk === '') {
                    break;
                }

                $originalLen = strlen($chunk);
                $permitido = $this->consumirBytes($token, $userId, $originalLen, $ttlToken, $maxToken, $maxUser);

                if ($permitido <= 0) {
                    break;
                }

                if ($permitido < $originalLen) {
                    $chunk = substr($chunk, 0, $permitido);
                }

                echo $chunk;

                if (ob_get_level() > 0) {
                    @ob_flush();
                }

                flush();

                if ($permitido < $originalLen) {
                    break;
                }
            }
        }, $status, $respHeaders);
    }

    /**
     * Reescribe un playlist HLS: cada URI (variante, segmento, key/map) pasa
     * por el proxy con un id hijo opaco. Fail-closed: si una URI no se puede
     * proxear, se neutraliza en lugar de dejar la URL original. Público para
     * pruebas.
     */
    public function reescribirPlaylist(string $contenido, string $urlBase, string $token, int $expira): string
    {
        $root = Cache::get(self::PREFIJO . $token);
        $rootUrl = is_array($root) ? (string) ($root['url'] ?? '') : '';

        if ($rootUrl === '') {
            return '';
        }

        $salida = '';

        foreach (preg_split('/\r\n|\n|\r/', $contenido) ?: [] as $linea) {
            $trim = trim($linea);

            if ($trim === '') {
                $salida .= "\n";
                continue;
            }

            if (str_starts_with($trim, '#')) {
                $nueva = preg_replace_callback('/URI=(?:"([^"]*)"|\'([^\']*)\'|([^\s,]+))/i', function ($m) use ($urlBase, $token, $expira, $rootUrl) {
                    $raw = ($m[1] ?? '') !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''));

                    if ($raw === '') {
                        return $m[0];
                    }

                    $proxy = $this->proxyPara($urlBase, $raw, $token, $expira, $rootUrl);

                    return $proxy === null ? 'URI=""' : 'URI="' . $proxy . '"';
                }, $trim);

                $salida .= (string) $nueva . "\n";
                continue;
            }

            $proxy = $this->proxyPara($urlBase, $trim, $token, $expira, $rootUrl);

            if ($proxy !== null) {
                $salida .= $proxy . "\n";
            }
        }

        return $salida;
    }

    private function proxyPara(string $urlBase, string $referencia, string $token, int $expira, string $rootUrl): ?string
    {
        $absoluta = preg_match('~^https?://~i', $referencia) === 1
            ? $referencia
            : $this->resolverRelativa($urlBase, $referencia);

        if ($absoluta === null
            || ! StreamResolver::urlPublica($absoluta)
            || ! $this->hostPermitido($absoluta, $rootUrl)) {
            return null;
        }

        $id = substr(hash('sha256', $token . '|' . $absoluta), 0, 32);
        $ttl = max(1, $expira - time());

        Cache::put($this->claveHijo($token, $id), ['url' => $absoluta, 'root' => $token], $ttl);

        return '/grabacion-a-demanda/preview/' . $token . '/' . $id;
    }

    private function hostPermitido(string $url, string $rootUrl): bool
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
        $rootHost = strtolower((string) (parse_url($rootUrl, PHP_URL_HOST) ?? ''));

        if ($host === '' || $rootHost === '') {
            return false;
        }

        if (filter_var($rootHost, FILTER_VALIDATE_IP)) {
            return $host === $rootHost;
        }

        return $this->dominioBaseHost($host) === $this->dominioBaseHost($rootHost);
    }

    private function dominioBaseHost(string $host): string
    {
        $host = strtolower(trim($host, '.'));

        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP)) {
            return $host;
        }

        $partes = explode('.', $host);

        if (count($partes) <= 2) {
            return $host;
        }

        $sufijosDobles = [
            'co.uk', 'org.uk', 'ac.uk', 'gov.uk', 'com.co', 'com.mx', 'com.ar', 'com.br',
            'com.pe', 'com.ec', 'com.ve', 'com.pa', 'com.do', 'com.gt', 'com.cr', 'com.sv',
            'com.ni', 'com.hn', 'com.uy', 'com.py', 'com.bo', 'com.au', 'com.tr', 'com.cn',
            'com.tw', 'com.hk', 'co.jp', 'co.kr', 'com.sg', 'com.my', 'com.ph', 'com.vn',
            'co.in', 'co.za', 'co.ke', 'co.id', 'co.th', 'com.ua', 'com.pl', 'com.es',
            'com.fr', 'com.de', 'com.it', 'com.pt',
        ];

        $ultimos2 = $partes[count($partes) - 2] . '.' . $partes[count($partes) - 1];

        if (in_array($ultimos2, $sufijosDobles, true) && count($partes) >= 3) {
            return $partes[count($partes) - 3] . '.' . $ultimos2;
        }

        return $ultimos2;
    }

    private function resolverRelativa(string $base, string $relativa): ?string
    {
        try {
            return (string) UriResolver::resolve(new Uri($base), new Uri($relativa));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{0:\Illuminate\Http\Client\Response,1:string}|null
     */
    private function obtener(string $url, array $headers, string $rootUrl): ?array
    {
        $actual = $url;
        $max = max(1, (int) config('grabacion.preview.max_redirects', 5));

        for ($i = 0; $i <= $max; $i++) {
            if (! StreamResolver::urlPublica($actual) || ! $this->hostPermitido($actual, $rootUrl)) {
                return null;
            }

            $pin = $this->opcionesPin($actual);

            if ($pin === null) {
                return null;
            }

            // Streams en vivo son infinitos: no poner timeout total. El corte
            // lo da el cliente, el tope de bytes/tiempo o 15 s sin datos
            // suficientes (LOW_SPEED_LIMIT evita un goteo de 1 byte/14s).
            $curl = $pin;

            if (defined('CURLOPT_LOW_SPEED_LIMIT')) {
                $curl[CURLOPT_LOW_SPEED_LIMIT] = 1024;
            }

            if (defined('CURLOPT_LOW_SPEED_TIME')) {
                $curl[CURLOPT_LOW_SPEED_TIME] = 15;
            }

            try {
                $resp = Http::withHeaders($headers)
                    ->withOptions([
                        'stream' => true,
                        'http_errors' => false,
                        'timeout' => 0,
                        'connect_timeout' => 8,
                        'allow_redirects' => false,
                        'curl' => $curl,
                    ])
                    ->get($actual);
            } catch (\Throwable $e) {
                Log::warning('grabacion.preview.fetch_fallo', ['error' => $e->getMessage()]);

                return null;
            }

            $status = (int) $resp->status();

            if ($status >= 300 && $status < 400) {
                $location = (string) ($resp->header('Location') ?? '');

                if ($location === '') {
                    return null;
                }

                $actual = $this->resolverRelativa($actual, $location);

                if ($actual === null
                    || ! StreamResolver::urlPublica($actual)
                    || ! $this->hostPermitido($actual, $rootUrl)) {
                    return null;
                }

                continue;
            }

            return [$resp, $actual];
        }

        return null;
    }

    private function leerCuerpoLimitado($stream, int $maxBytes): ?string
    {
        $salida = '';
        $inicio = microtime(true);

        try {
            while (! $stream->eof()) {
                if (strlen($salida) > $maxBytes || (microtime(true) - $inicio) > 15) {
                    return null;
                }

                $chunk = $stream->read(8192);

                if ($chunk === '') {
                    break;
                }

                $salida .= $chunk;

                if (strlen($salida) > $maxBytes) {
                    return null;
                }
            }
        } catch (\Throwable) {
            return null;
        } finally {
            try {
                $stream->close();
            } catch (\Throwable) {
            }
        }

        return $salida;
    }

    /**
     * Contabilidad atómica de bytes: incrementa token y usuario antes de
     * enviar y devuelve cuántos bytes de este chunk se pueden servir.
     */
    private function consumirBytes(string $token, int $userId, int $len, int $ttl, int $maxToken, int $maxUser): int
    {
        if ($len <= 0) {
            return 0;
        }

        $tokenKey = self::PREFIJO . $token . ':bytes';
        Cache::add($tokenKey, 0, $ttl);
        $totalToken = Cache::increment($tokenKey, $len);

        if ($totalToken === false) {
            Cache::put($tokenKey, $len, $ttl);
            $totalToken = $len;
        }

        $totalToken = (int) $totalToken;
        $permitido = $totalToken > $maxToken ? max(0, $len - ($totalToken - $maxToken)) : $len;

        if ($permitido <= 0) {
            return 0;
        }

        // La ventana del cupo por usuario no depende del TTL restante del
        // token: usa siempre la ventana completa (15 min por defecto).
        $ttlUser = $this->ttl();
        $userKey = self::PREFIJO . 'user:' . $userId . ':bytes';
        Cache::add($userKey, 0, $ttlUser);
        $totalUser = Cache::increment($userKey, $permitido);

        if ($totalUser === false) {
            Cache::put($userKey, $permitido, $ttlUser);
            $totalUser = $permitido;
        }

        $totalUser = (int) $totalUser;

        if ($totalUser > $maxUser) {
            $permitido = max(0, $permitido - ($totalUser - $maxUser));
        }

        return $permitido;
    }

    private function contentTypeSeguro(?string $raw): string
    {
        $ct = strtolower(trim(explode(';', (string) $raw)[0]));

        if ($ct === '') {
            return 'application/octet-stream';
        }

        if (str_starts_with($ct, 'audio/') || str_starts_with($ct, 'video/')) {
            return $ct;
        }

        if (in_array($ct, [
            'application/octet-stream',
            'application/ogg',
            'application/vnd.apple.mpegurl',
            'application/x-mpegurl',
        ], true)) {
            return $ct;
        }

        return 'application/octet-stream';
    }

    private function respuestaVacia(int $status): Response
    {
        return response('', $status, [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Fija el IP público resuelto en cURL para que el host no pueda cambiar
     * entre la validación SSRF y la conexión (DNS rebinding).
     *
     * @return array<int,mixed>|null
     */
    private function opcionesPin(string $url): ?array
    {
        if (! StreamResolver::urlPublica($url)) {
            return null;
        }

        $partes = parse_url($url);
        $host = strtolower((string) ($partes['host'] ?? ''));
        $scheme = strtolower((string) ($partes['scheme'] ?? ''));

        if ($host === '') {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [];
        }

        $ips = @gethostbynamel($host);

        if ($ips === false || $ips === []) {
            return null;
        }

        $port = (int) ($partes['port'] ?? ($scheme === 'https' ? 443 : 80));
        $entries = [];

        foreach ($ips as $ip) {
            if (! StreamResolver::ipPublica($ip)) {
                return null;
            }

            $entries[] = "{$host}:{$port}:{$ip}";
        }

        if (! defined('CURLOPT_RESOLVE')) {
            return [];
        }

        return [CURLOPT_RESOLVE => $entries];
    }

    private function claveHijo(string $token, string $id): string
    {
        return self::PREFIJO . $token . ':c:' . $id;
    }

    private function ttl(): int
    {
        return max(60, min(3600, (int) config('grabacion.preview.token_ttl_seconds', 900)));
    }
}
