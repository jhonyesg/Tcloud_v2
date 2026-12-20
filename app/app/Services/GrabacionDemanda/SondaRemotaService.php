<?php

namespace App\Services\GrabacionDemanda;

use App\Models\Grabador;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sonda de grababilidad: pregunta al grabador si el stream es grabable.
 *
 * La sonda corre EN EL HOST DEL GRABADOR (design.md D5), no en Tcloud: el
 * ffmpeg que va a grabar corre ahí, así que la alcanzabilidad real (geo
 * bloqueo, respuesta distinta por IP, codec soportado) solo se sabe desde
 * ese lado. El grabador responde con codec, contenedor sugerido y si hay
 * que transcodificar (`POST /api/probar-url`, implementado en
 * Sistema_Grabador_Tcloud).
 *
 * FAIL-CLOSED (decisión del operador, T1.4): si la sonda no está
 * disponible (endpoint no desplegado, grabador caído), el análisis NO
 * permite reservar. Es mejor una reserva bloqueada que una grabación que
 * arranca sin nada que grabar.
 *
 * @phpstan-type SondaResultado array{
 *     disponible:bool,
 *     grabable:bool,
 *     tipo:string|null,
 *     formato_salida:string|null,
 *     codec:string|null,
 *     transcodificar:bool,
 *     motivo:string|null
 * }
 */
class SondaRemotaService
{
    private int $timeoutSegundos;

    public function __construct()
    {
        $this->timeoutSegundos = (int) config('grabacion.sonda.timeout_segundos', 12);
    }

    /**
     * Sondea un stream (ya resuelto por `StreamResolver`) contra el
     * grabador indicado.
     */
    public function sondear(Grabador $grabador, string $urlStream): array
    {
        $ttlCache = (int) config('grabacion.sonda.cache_ttl', 120);
        $claveCache = 'grabacion:sonda:' . sha1(rtrim((string) $grabador->base_url, '/') . '|' . $urlStream);

        if ($ttlCache > 0) {
            $cacheado = Cache::get($claveCache);

            if (is_array($cacheado)) {
                return $cacheado;
            }
        }

        try {
            $response = Http::timeout($this->timeoutSegundos)
                ->post("{$grabador->base_url}/probar-url", ['url' => $urlStream]);
        } catch (\Throwable $e) {
            Log::warning('grabacion.sonda.error', [
                'grabador_id' => (int) $grabador->id,
                'error' => $e->getMessage(),
            ]);

            return $this->indisponible();
        }

        if (! $response->successful()) {
            Log::warning('grabacion.sonda.http', [
                'grabador_id' => (int) $grabador->id,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 300),
            ]);

            return $this->indisponible($response->status() === 404 ? 'sonda_no_desplegada' : 'sonda_no_respondio');
        }

        $payload = $response->json();

        if (! is_array($payload) || ($payload['success'] ?? false) !== true) {
            return $this->indisponible();
        }

        $data = $payload['data'] ?? [];

        $resultado = [
            'disponible' => true,
            'grabable' => (bool) ($data['grabable'] ?? false),
            'tipo' => isset($data['tipo']) && in_array($data['tipo'], ['radio', 'tv'], true)
                ? (string) $data['tipo']
                : null,
            'formato_salida' => isset($data['formato_salida']) ? (string) $data['formato_salida'] : null,
            'codec' => isset($data['codec']) ? (string) $data['codec'] : null,
            'transcodificar' => (bool) ($data['transcodificar'] ?? false),
            'motivo' => isset($data['motivo']) ? (string) $data['motivo'] : null,
        ];

        if ($ttlCache > 0) {
            // Éxito: cachea la ventana corta completa. Fallo de sonda: solo
            // unos segundos, para permitir reintentos rápidos si el origen
            // vuelve a responder.
            Cache::put($claveCache, $resultado, $resultado['grabable'] ? $ttlCache : min(15, $ttlCache));
        }

        return $resultado;
    }

    /**
     * El grabador usado para sondear: cualquiera activo alcanza (las dos
     * filas del módulo de grabación apuntan al mismo servicio Flask).
     */
    public static function grabadorSonda(): ?Grabador
    {
        return Grabador::query()->where('activo', true)->orderBy('id')->first();
    }

    /**
     * @phpstan-return SondaResultado
     */
    private function indisponible(string $motivo = 'sonda_no_disponible'): array
    {
        return [
            'disponible' => false,
            'grabable' => false,
            'tipo' => null,
            'formato_salida' => null,
            'codec' => null,
            'transcodificar' => false,
            'motivo' => $motivo,
        ];
    }
}
