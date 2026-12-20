<?php

namespace App\Services\GrabacionDemanda;

use App\Models\Grabador;
use App\Models\Medio;
use App\Models\User;
use App\Services\MisArchivos\MedioCatalogService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Valida si el LINK DE STREAMING extraído ya está siendo grabado dentro de
 * la cobertura (Solicitud Puntual), cruzando:
 *
 *   1. los canales reales del grabador (`/api/canales`: link_origen ↔
 *      ruta_descarga), y
 *   2. la ruta_descarga contra la ruta física de `medios`
 *      (`storage_providers.base_path + medios.subpath`).
 *
 * El cruce es por stream, NO por nombre: un mismo nombre ("Tropicana") puede
 * tener varios medios, pero solo uno comparte el link de streaming. Para
 * `api.mediaserver.com.co/<codigo>` (redirect interno del grabador) se
 * resuelve el `Location` final para poder comparar contra el link público.
 *
 * Índice cacheado 5 min (el grabador tiene ~140 canales; consultarlo en cada
 * análisis sería costoso). Si el grabador no responde, no hay sugerencia
 * (nunca se inventa un match por nombre).
 */
class PuntualLinkService
{
    private const CACHE_KEY = 'grabacion:puntual:coverage_stream_index:v1';

    private const CACHE_TTL = 300;

    private const REDIRECT_TTL = 21600;

    /** Hosts de redirect interno que deben resolverse para comparar links. */
    private const HOSTS_REDIRECT = ['api.mediaserver.com.co'];

    /** Parámetros de query que no identifican al stream (tracking/CDN). */
    private const QUERY_IGNORADAS = [
        'dist', 'dev', 'csegid', 'try', 'played', 'cs', 'c', 'nocache', 'rand',
        '_', 'fbclid', 'gclid', 'utm_source', 'utm_medium', 'utm_campaign',
        'utm_term', 'utm_content',
    ];

    public function __construct(private readonly MedioCatalogService $catalog) {}

    /**
     * @param  array<string,mixed>  $analisis
     * @return array{coincidencias:list<array<string,mixed>>,mejor:array<string,mixed>}|null
     */
    public function sugerir(User $user, array $analisis, string $urlPagina): ?array
    {
        $streamUrl = trim((string) ($analisis['url_stream'] ?? ''));

        if ($streamUrl === '' || $streamUrl === '0') {
            return null;
        }

        $entradas = $this->indice();

        if ($entradas === []) {
            return null;
        }

        $matches = $this->buscarCoincidencias($entradas, $streamUrl);

        if ($matches === []) {
            return null;
        }

        $assignedPaths = $user->isAdmin() ? [] : $this->catalog->assignedBasePaths($user);
        $porMedio = [];

        foreach ($matches as $match) {
            $entrada = $match['entrada'];
            $medioId = (int) $entrada['medio_id'];

            if (isset($porMedio[$medioId])) {
                if ($match['score'] > $porMedio[$medioId]['score']) {
                    $porMedio[$medioId]['score'] = $match['score'];
                    $porMedio[$medioId]['via'] = $match['via'];
                }

                continue;
            }

            $asignado = false;

            if (! $user->isAdmin()) {
                $medio = Medio::find($medioId);
                $asignado = $medio !== null && $this->catalog->isAssignedTo($medio, $assignedPaths);
            }

            $porMedio[$medioId] = [
                'medio_id' => $medioId,
                'name' => (string) $entrada['name'],
                'media_kind' => (string) $entrada['media_kind'],
                'region' => $entrada['region'] ?? null,
                'storage' => (string) ($entrada['storage'] ?? ''),
                'score' => $match['score'],
                'via' => $match['via'],
                'asignado' => $asignado,
                'url_destino' => $asignado
                    ? '/files'
                    : '/solicitud-puntual?' . http_build_query([
                        'q' => (string) $entrada['name'],
                        'kind' => (string) $entrada['media_kind'],
                    ]),
            ];
        }

        $coincidencias = array_values($porMedio);
        usort($coincidencias, fn (array $a, array $b) => ($b['score'] <=> $a['score']) ?: strcmp($a['name'], $b['name']));
        $top = array_slice($coincidencias, 0, 3);

        return [
            'coincidencias' => $top,
            'mejor' => $top[0],
            'por_stream' => true,
        ];
    }

    /**
     * Índice de canales en cobertura con su(s) link(s) de streaming.
     *
     * @return list<array<string,mixed>>
     */
    private function indice(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached) && array_key_exists('entradas', $cached)) {
            return $cached['entradas'];
        }

        $entradas = $this->construirIndice();
        Cache::put(self::CACHE_KEY, ['entradas' => $entradas], $entradas === [] ? 60 : self::CACHE_TTL);

        return $entradas;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function construirIndice(): array
    {
        $mediosPorRuta = $this->mediosPorRuta();

        if ($mediosPorRuta === []) {
            return [];
        }

        $canales = $this->canalesRemotos();

        if ($canales === []) {
            return [];
        }

        $entradas = [];
        $vistos = [];

        foreach ($canales as $canal) {
            if (($canal['activo'] ?? true) === false) {
                continue;
            }

            $link = trim((string) ($canal['link_origen'] ?? ''));
            $ruta = trim((string) ($canal['ruta_descarga'] ?? ''));

            if ($link === '' || $ruta === '') {
                continue;
            }

            $esquema = strtolower((string) (parse_url($link, PHP_URL_SCHEME) ?? ''));

            if (! in_array($esquema, ['http', 'https'], true)) {
                continue; // rtmp/flv internos de TV: no son links de páginas web
            }

            $rutaNorm = $this->normalizarRuta($ruta);
            $medio = $mediosPorRuta[$rutaNorm] ?? null;

            if ($medio === null) {
                continue; // pool demanda, pruebas, Puntual_conf, etc.
            }

            $linkFinal = $this->resolverRedirect($link);
            $clave = $medio['medio_id'] . '|' . $link . '|' . $linkFinal;

            if (isset($vistos[$clave])) {
                continue;
            }

            $vistos[$clave] = true;

            $entradas[] = [
                'medio_id' => $medio['medio_id'],
                'name' => $medio['name'],
                'media_kind' => $medio['media_kind'],
                'region' => $medio['region'],
                'storage' => $medio['storage'],
                'canal_id' => $canal['id'] ?? null,
                'canal_nombre' => (string) ($canal['nombre'] ?? ''),
                'link' => $link,
                'link_final' => $linkFinal !== $link ? $linkFinal : null,
            ];
        }

        return $entradas;
    }

    /**
     * @return array<string,array{medio_id:int,name:string,media_kind:string,region:?string,storage:string}>
     */
    private function mediosPorRuta(): array
    {
        $mapa = [];

        $medios = Medio::query()->with('storage')->solicitables()->where('activo', true)->get();

        foreach ($medios as $medio) {
            if ($medio->storage !== null && $this->catalog->isProductionTree($medio->storage)) {
                continue;
            }

            $ruta = $this->normalizarRuta($medio->physicalPath());

            if ($ruta === '') {
                continue;
            }

            $mapa[$ruta] = [
                'medio_id' => (int) $medio->id,
                'name' => (string) $medio->name,
                'media_kind' => (string) $medio->media_kind,
                'region' => $medio->region,
                'storage' => (string) ($medio->storage?->name ?? ''),
            ];
        }

        return $mapa;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function canalesRemotos(): array
    {
        try {
            $grabadores = Grabador::query()->where('activo', true)->orderBy('id')->get();
        } catch (\Throwable $e) {
            Log::warning('grabacion.puntual.cobertura_grabadores_fallo', ['error' => $e->getMessage()]);

            return [];
        }

        $porBase = [];

        foreach ($grabadores as $grabador) {
            $base = rtrim((string) $grabador->base_url, '/');

            if ($base === '' || isset($porBase[$base])) {
                continue;
            }

            $porBase[$base] = null;
        }

        $canales = [];

        foreach (array_keys($porBase) as $base) {
            try {
                $resp = Http::timeout(6)
                    ->withHeaders(['Accept' => 'application/json'])
                    ->get($base . '/canales');

                if (! $resp->successful()) {
                    Log::warning('grabacion.puntual.cobertura_canales_http', ['base' => $base, 'status' => $resp->status()]);

                    continue;
                }

                $data = $resp->json('data');

                if (is_array($data)) {
                    foreach ($data as $canal) {
                        if (is_array($canal)) {
                            $canales[] = $canal;
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('grabacion.puntual.cobertura_canales_fallo', ['base' => $base, 'error' => $e->getMessage()]);
            }
        }

        return $canales;
    }

    /**
     * @param  list<array<string,mixed>>  $entradas
     * @return list<array{entrada:array<string,mixed>,score:int,via:string}>
     */
    private function buscarCoincidencias(array $entradas, string $streamUrl): array
    {
        $streamUrl = trim($streamUrl);

        if ($streamUrl === '' || ! preg_match('~^https?://~i', $streamUrl)) {
            return [];
        }

        $targetCanon = $this->canonical($streamUrl);
        $targetHp = $this->hostPath($streamUrl);
        $targetCodes = $this->codigos($streamUrl);

        $candidatos = [];

        foreach ($entradas as $entrada) {
            $urls = array_values(array_unique(array_filter([
                (string) ($entrada['link'] ?? ''),
                (string) ($entrada['link_final'] ?? ''),
            ])));

            $score = 0;
            $via = '';

            foreach ($urls as $url) {
                if ($targetCanon !== '' && $this->canonical($url) === $targetCanon) {
                    $score = max($score, 100);
                    $via = 'url';
                    break;
                }

                if ($targetHp !== '' && $this->hostPath($url) === $targetHp) {
                    $score = max($score, 95);
                    $via = $via ?: 'host_path';
                }

                if ($targetCodes !== []) {
                    $codigosEntrada = $this->codigos($url);
                    $inter = array_intersect($targetCodes, $codigosEntrada);

                    if ($inter !== []) {
                        $score = max($score, 90);
                        $via = $via ?: 'stream_id';
                    }
                }
            }

            if ($score > 0) {
                $candidatos[] = ['entrada' => $entrada, 'score' => $score, 'via' => $via];
            }
        }

        // Si hay match exacto de URL canónica, descartar los más laxos.
        $exactos = array_values(array_filter($candidatos, fn ($c) => $c['score'] === 100));

        if ($exactos !== []) {
            return $exactos;
        }

        return $candidatos;
    }

    /**
     * Identidad exacta del stream: host (sin www) + path normalizado + query
     * sin parámetros de tracking, ordenada. Ignora scheme (http/https) y
     * puerto por defecto.
     */
    private function canonical(string $url): string
    {
        $p = parse_url($url);

        if (! is_array($p) || empty($p['host'])) {
            return '';
        }

        $host = $this->normalizarHost((string) $p['host']);
        $port = isset($p['port']) && ! in_array((int) $p['port'], [80, 443], true) ? ':' . $p['port'] : '';
        $path = $this->normalizarPath((string) ($p['path'] ?? ''));
        $query = [];

        foreach (explode('&', (string) ($p['query'] ?? '')) as $par) {
            if ($par === '') {
                continue;
            }

            [$k, $v] = array_pad(explode('=', $par, 2), 2, '');
            $kl = strtolower(rawurldecode($k));

            if (in_array($kl, self::QUERY_IGNORADAS, true)) {
                continue;
            }

            $query[$kl] = rawurldecode($v);
        }

        ksort($query);
        $qs = http_build_query($query);

        return $host . $port . $path . ($qs !== '' ? '?' . $qs : '');
    }

    private function hostPath(string $url): string
    {
        $p = parse_url($url);

        if (! is_array($p) || empty($p['host'])) {
            return '';
        }

        $host = $this->normalizarHost((string) $p['host']);
        $port = isset($p['port']) && ! in_array((int) $p['port'], [80, 443], true) ? ':' . $p['port'] : '';

        return $host . $port . $this->normalizarPath((string) ($p['path'] ?? ''));
    }

    /**
     * Claves específicas del proveedor para el mismo stream aunque cambie
     * de host/path:
     *  - mdstrm: /audio/{id}/... y /video/{id}/... comparten id
     *  - streamtheworld: mismo código (TROPICANAAAC, TR_...) en distintos hosts
     *
     * @return list<string>
     */
    private function codigos(string $url): array
    {
        $codigos = [];
        $p = parse_url($url);

        if (! is_array($p) || empty($p['host'])) {
            return [];
        }

        $host = $this->normalizarHost((string) $p['host']);
        $path = $this->normalizarPath((string) ($p['path'] ?? ''));

        if (str_contains($host, 'mdstrm.com')
            && preg_match('~/(?:audio|video)/([a-z0-9]{10,40})~i', $path, $m) === 1) {
            $codigos[] = 'mdstrm:' . strtolower($m[1]);
        }

        if (str_contains($host, 'streamtheworld.com')) {
            $partes = array_values(array_filter(explode('/', $path), fn ($s) => $s !== ''));
            $ultimo = $partes !== [] ? end($partes) : '';
            $ultimo = (string) preg_replace('~\.(?:aac|mp3|m3u8|pls|m3u)$~i', '', (string) $ultimo);
            $ultimo = strtoupper((string) $ultimo);
            $ultimo = (string) preg_replace('~_(?:SC|ADP)$~i', '', $ultimo);

            if (strlen($ultimo) >= 3) {
                $codigos[] = 'stw:' . $ultimo;
            }
        }

        return array_values(array_unique($codigos));
    }

    private function resolverRedirect(string $url): string
    {
        $host = $this->normalizarHost((string) (parse_url($url, PHP_URL_HOST) ?? ''));

        if (! in_array($host, self::HOSTS_REDIRECT, true)) {
            return $url;
        }

        $cacheKey = 'grabacion:puntual:redirect:' . sha1($url);
        $cached = Cache::get($cacheKey);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $actual = $url;
        $headers = ['User-Agent' => 'Mozilla/5.0 Chrome/120', 'Accept' => '*/*'];

        for ($i = 0; $i < 3; $i++) {
            try {
                $resp = Http::withoutRedirecting()
                    ->withOptions(['stream' => true])
                    ->timeout(4)
                    ->withHeaders($headers)
                    ->get($actual);
            } catch (\Throwable) {
                break;
            }

            $status = (int) $resp->status();
            $location = (string) ($resp->header('Location') ?? '');

            try {
                $resp->toPsrResponse()->getBody()->close();
            } catch (\Throwable) {
            }

            if ($status < 300 || $status >= 400 || $location === '') {
                break;
            }

            $siguiente = $this->resolverRelativa($actual, $location);

            if ($siguiente === null || ! preg_match('~^https?://~i', $siguiente)) {
                break;
            }

            $actual = $siguiente;
        }

        Cache::put($cacheKey, $actual, self::REDIRECT_TTL);

        return $actual;
    }

    private function resolverRelativa(string $base, string $relativa): ?string
    {
        if (preg_match('~^https?://~i', $relativa)) {
            return $relativa;
        }

        $p = parse_url($base);

        if (! is_array($p) || empty($p['host'])) {
            return null;
        }

        $scheme = $p['scheme'] ?? 'https';

        if (str_starts_with($relativa, '//')) {
            return $scheme . ':' . $relativa;
        }

        if (str_starts_with($relativa, '/')) {
            return $scheme . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . $relativa;
        }

        $dir = rtrim(dirname((string) ($p['path'] ?? '/')), '/');

        return $scheme . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . $dir . '/' . $relativa;
    }

    private function normalizarHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = (string) preg_replace('/^www\./', '', $host);

        return $host;
    }

    private function normalizarPath(string $path): string
    {
        $path = strtolower(str_replace('\\', '/', trim($path)));
        $path = (string) preg_replace('~/+~', '/', $path);
        $path = rtrim($path, '/');

        return $path === '' ? '/' : $path;
    }

    private function normalizarRuta(string $ruta): string
    {
        $ruta = strtolower(str_replace('\\', '/', trim($ruta)));
        $ruta = (string) preg_replace('~/+~', '/', $ruta);

        return rtrim($ruta, '/');
    }
}
