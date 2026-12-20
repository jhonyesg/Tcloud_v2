<?php

namespace App\Services\GrabacionDemanda;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Historial de búsquedas de Grabación a demanda (por usuario) + registro
 * global de dominios conocidos ("medios guías").
 *
 * - `grabacion_busquedas`: una fila por (usuario, URL). Guarda también, del
 *   lado servidor, la última extracción válida (`url_stream`) para reutilizar
 *   la misma URL más tarde revalidando solo con la sonda (sin IA ni fetch).
 *   Ese campo NUNCA se devuelve al cliente.
 * - `grabacion_dominios`: una fila por host (máx. 3000), con nombre del
 *   medio, última URL, técnica y contadores. Sirve como guía/registro de
 *   dominios ya vistos (visible para admin en el desplegable de búsquedas).
 * - Retención: se purga lo que tenga más de 1 año; el registro de dominios
 *   se recorta a los 3000 más recientes.
 */
class GrabacionBusquedaService
{
    public const LIMITE_DEFAULT = 30;

    private const LIMITE_DOMINIOS = 3000;

    private const PURGA_CACHE_KEY = 'grabacion:registro:purga';

    /**
     * @param  array{url_stream?:?string,veredicto?:?string,media_kind?:?string,tecnica?:?string}  $extra
     */
    public function registrar(User $user, string $url, ?string $nombreMedio = null, array $extra = []): void
    {
        $url = $this->normalizarUrl($url);

        if ($url === '' || ! StreamResolver::urlPublica($url)) {
            return;
        }

        $hash = hash('sha256', mb_strtolower($url));
        $nombre = $this->limpiarTexto($nombreMedio, 150);
        $urlStream = $this->limpiarTexto($extra['url_stream'] ?? null, 2000);
        $urlStreamAt = $urlStream !== null ? now()->format('Y-m-d H:i:s.u') : null;
        $veredicto = $this->limpiarTexto($extra['veredicto'] ?? null, 20);
        $mediaKind = $this->limpiarTexto($extra['media_kind'] ?? null, 10);
        $tecnica = $this->limpiarTexto($extra['tecnica'] ?? null, 30);

        // Microsegundos explícitos: dos búsquedas en el mismo segundo deben
        // ordenarse por cuál fue realmente la última.
        $ahora = now()->format('Y-m-d H:i:s.u');
        $ts = now();

        try {
            DB::statement(
                'INSERT INTO grabacion_busquedas
                    (user_id, url, url_hash, nombre_medio, url_stream, url_stream_at, veredicto, media_kind, tecnica,
                     veces, ultima_busqueda_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
                 ON CONFLICT (user_id, url_hash) DO UPDATE SET
                    url = EXCLUDED.url,
                    nombre_medio = COALESCE(NULLIF(EXCLUDED.nombre_medio, \'\'), grabacion_busquedas.nombre_medio),
                    url_stream = COALESCE(EXCLUDED.url_stream, grabacion_busquedas.url_stream),
                    url_stream_at = COALESCE(EXCLUDED.url_stream_at, grabacion_busquedas.url_stream_at),
                    veredicto = COALESCE(EXCLUDED.veredicto, grabacion_busquedas.veredicto),
                    media_kind = COALESCE(EXCLUDED.media_kind, grabacion_busquedas.media_kind),
                    tecnica = COALESCE(EXCLUDED.tecnica, grabacion_busquedas.tecnica),
                    veces = grabacion_busquedas.veces + 1,
                    ultima_busqueda_at = EXCLUDED.ultima_busqueda_at,
                    updated_at = EXCLUDED.updated_at',
                [(int) $user->id, $url, $hash, $nombre, $urlStream, $urlStreamAt, $veredicto, $mediaKind, $tecnica, $ahora, $ts, $ts]
            );
        } catch (\Throwable $e) {
            // El historial es una comodidad: si la tabla aún no existe o falla
            // la escritura, nunca debe romper el análisis ni la reserva.
            Log::warning('grabacion.busquedas.registrar_fallo', ['error' => $e->getMessage()]);
        }

        $this->purgarSiToca();
    }

    /**
     * Devuelve la extracción guardada para ESTE usuario y ESTA URL exacta
     * (si existe y tiene stream). El llamador debe revalidar con la sonda
     * antes de usarla.
     *
     * @return array{url:string,url_stream:string,nombre_medio:string,media_kind:string,veredicto:string,tecnica:string}|null
     */
    public function buscarReutilizable(User $user, string $url): ?array
    {
        $url = $this->normalizarUrl($url);

        if ($url === '') {
            return null;
        }

        $hash = hash('sha256', mb_strtolower($url));
        $horas = max(1, min(24 * 365, (int) config('grabacion.registro.reuso_horas', 36)));

        try {
            $fila = DB::table('grabacion_busquedas')
                ->where('user_id', (int) $user->id)
                ->where('url_hash', $hash)
                ->whereNotNull('url_stream')
                ->where('url_stream', '<>', '')
                ->whereNotNull('url_stream_at')
                ->where('url_stream_at', '>=', now()->subHours($horas))
                ->first(['url', 'url_stream', 'url_stream_at', 'nombre_medio', 'media_kind', 'veredicto', 'tecnica']);
        } catch (\Throwable $e) {
            Log::warning('grabacion.busquedas.reuso_fallo', ['error' => $e->getMessage()]);

            return null;
        }

        if ($fila === null) {
            return null;
        }

        $stream = trim((string) $fila->url_stream);

        if ($stream === '' || ! StreamResolver::urlPublica($stream)) {
            return null;
        }

        return [
            'url' => (string) $fila->url,
            'url_stream' => $stream,
            'nombre_medio' => (string) ($fila->nombre_medio ?? ''),
            'media_kind' => (string) ($fila->media_kind ?? ''),
            'veredicto' => (string) ($fila->veredicto ?? ''),
            'tecnica' => (string) ($fila->tecnica ?? ''),
        ];
    }

    /**
     * @return list<array{url:string,nombre:string,host:string,veces:int,veredicto:?string,media_kind:?string,tecnica:?string,ultima_busqueda_at:?string}>
     */
    public function recientes(User $user, int $limite = self::LIMITE_DEFAULT): array
    {
        $limite = max(1, min(50, $limite));

        try {
            $filas = DB::table('grabacion_busquedas')
                ->where('user_id', (int) $user->id)
                ->orderByDesc('ultima_busqueda_at')
                ->orderByDesc('id')
                ->limit($limite)
                ->get(['url', 'nombre_medio', 'veces', 'veredicto', 'media_kind', 'tecnica', 'ultima_busqueda_at']);
        } catch (\Throwable $e) {
            Log::warning('grabacion.busquedas.listar_fallo', ['error' => $e->getMessage()]);

            return [];
        }

        return $filas->map(function ($fila) {
            $url = (string) $fila->url;
            $nombre = trim((string) ($fila->nombre_medio ?? ''));

            if ($nombre === '') {
                $nombre = StreamResolver::nombreDesdeUrl($url);
            }

            return [
                'url' => $url,
                'nombre' => $nombre,
                'host' => (string) (parse_url($url, PHP_URL_HOST) ?? ''),
                'veces' => (int) $fila->veces,
                'veredicto' => $fila->veredicto,
                'media_kind' => $fila->media_kind,
                'tecnica' => $fila->tecnica,
                'ultima_busqueda_at' => $fila->ultima_busqueda_at
                    ? Carbon::parse($fila->ultima_busqueda_at)->toIso8601String()
                    : null,
            ];
        })->values()->all();
    }

    /**
     * Registro global de dominios ya vistos (guía de medios).
     */
    public function registrarDominio(
        string $hostNorm,
        string $url,
        ?string $nombreMedio = null,
        ?string $mediaKind = null,
        ?string $veredicto = null,
        ?string $tecnica = null,
        bool $acierto = false,
    ): void {
        $hostNorm = $this->normalizarHost($hostNorm);
        $url = $this->normalizarUrl($url);

        if ($hostNorm === '' || $url === '') {
            return;
        }

        $nombre = $this->limpiarTexto($nombreMedio, 150) ?? '';
        $mediaKind = $this->limpiarTexto($mediaKind, 10);
        $veredicto = $this->limpiarTexto($veredicto, 20);
        $tecnica = $this->limpiarTexto($tecnica, 30);
        $ahora = now()->format('Y-m-d H:i:s.u');
        $ts = now();
        $inc = $acierto ? 1 : 0;

        try {
            DB::statement(
                'INSERT INTO grabacion_dominios
                    (host_norm, nombre, url_ejemplo, media_kind, veredicto, tecnica,
                     veces, aciertos, ultima_busqueda_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)
                 ON CONFLICT (host_norm) DO UPDATE SET
                    nombre = CASE WHEN EXCLUDED.nombre <> \'\' THEN EXCLUDED.nombre ELSE grabacion_dominios.nombre END,
                    url_ejemplo = CASE WHEN EXCLUDED.url_ejemplo <> \'\' THEN EXCLUDED.url_ejemplo ELSE grabacion_dominios.url_ejemplo END,
                    media_kind = COALESCE(EXCLUDED.media_kind, grabacion_dominios.media_kind),
                    veredicto = COALESCE(EXCLUDED.veredicto, grabacion_dominios.veredicto),
                    tecnica = COALESCE(EXCLUDED.tecnica, grabacion_dominios.tecnica),
                    veces = grabacion_dominios.veces + 1,
                    aciertos = grabacion_dominios.aciertos + ?,
                    ultima_busqueda_at = EXCLUDED.ultima_busqueda_at,
                    updated_at = EXCLUDED.updated_at',
                [$hostNorm, $nombre, mb_substr($url, 0, 1000), $mediaKind, $veredicto, $tecnica, $inc, $ahora, $ts, $ts, $inc]
            );
        } catch (\Throwable $e) {
            Log::warning('grabacion.dominios.registrar_fallo', ['error' => $e->getMessage()]);
        }

        $this->purgarSiToca();
    }

    /**
     * Últimos dominios registrados para la guía (solo admin en la UI).
     *
     * @return list<array{host:string,nombre:string,url:string,media_kind:?string,veredicto:?string,tecnica:?string,veces:int,aciertos:int,ultima_busqueda_at:?string}>
     */
    public function dominiosRecientes(int $limite = self::LIMITE_DEFAULT): array
    {
        $limite = max(1, min(100, $limite));

        try {
            $filas = DB::table('grabacion_dominios')
                ->orderByDesc('ultima_busqueda_at')
                ->orderByDesc('id')
                ->limit($limite)
                ->get([
                    'host_norm', 'nombre', 'url_ejemplo', 'media_kind', 'veredicto',
                    'tecnica', 'veces', 'aciertos', 'ultima_busqueda_at',
                ]);
        } catch (\Throwable $e) {
            Log::warning('grabacion.dominios.listar_fallo', ['error' => $e->getMessage()]);

            return [];
        }

        return $filas->map(fn ($fila) => [
            'host' => (string) $fila->host_norm,
            'nombre' => (string) ($fila->nombre !== '' ? $fila->nombre : $fila->host_norm),
            'url' => (string) $fila->url_ejemplo,
            'media_kind' => $fila->media_kind,
            'veredicto' => $fila->veredicto,
            'tecnica' => $fila->tecnica,
            'veces' => (int) $fila->veces,
            'aciertos' => (int) $fila->aciertos,
            'ultima_busqueda_at' => $fila->ultima_busqueda_at
                ? Carbon::parse($fila->ultima_busqueda_at)->toIso8601String()
                : null,
        ])->values()->all();
    }

    /**
     * Retención: 1 año en ambos registros; tope de 3000 dominios. Se ejecuta
     * como máximo una vez por hora (cache lock barato).
     */
    private function purgarSiToca(): void
    {
        try {
            if (! Cache::add(self::PURGA_CACHE_KEY, 1, 3600)) {
                return;
            }

            $corte = now()->subYear();

            DB::table('grabacion_busquedas')->where('ultima_busqueda_at', '<', $corte)->delete();
            DB::table('grabacion_dominios')->where('ultima_busqueda_at', '<', $corte)->delete();

            $sobrantes = DB::table('grabacion_dominios')
                ->orderByDesc('ultima_busqueda_at')
                ->orderByDesc('id')
                ->offset(self::LIMITE_DOMINIOS)
                ->limit(1000)
                ->pluck('id')
                ->all();

            if ($sobrantes !== []) {
                DB::table('grabacion_dominios')->whereIn('id', $sobrantes)->delete();
            }
        } catch (\Throwable $e) {
            Log::warning('grabacion.registro.purga_fallo', ['error' => $e->getMessage()]);
        }
    }

    private function limpiarTexto(?string $valor, int $max): ?string
    {
        if ($valor === null) {
            return null;
        }

        $valor = trim($valor);

        return $valor === '' ? null : mb_substr($valor, 0, $max);
    }

    private function normalizarHost(string $host): string
    {
        $host = strtolower(trim($host));

        if ($host === '') {
            return '';
        }

        if (str_contains($host, '://')) {
            $host = (string) (parse_url($host, PHP_URL_HOST) ?? '');
        }

        return $host;
    }

    private function normalizarUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '') {
            return '';
        }

        if (! preg_match('~^https?://~i', $url)) {
            $url = 'https://' . $url;
        }

        return mb_substr($url, 0, 1000);
    }
}
