<?php

namespace App\Services\GrabacionDemanda\Ia;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente HTTP del gateway LiteLLM (formato OpenAI Chat Completions).
 *
 * - POST {gateway}/v1/chat/completions con Bearer virtual key.
 * - GET  {gateway}/v1/models para poblar el selector del admin.
 * - `probarConexion()`: chat mínimo (max_tokens=8) que no guarda contenido.
 *
 * La key NUNCA se loguea ni se devuelve: solo viaja en el header
 * `Authorization: Bearer …` al gateway. Todas las respuestas de este cliente
 * son arrays con `ok`/`error` (nunca excepciones hacia arriba).
 *
 * Fallback: `completarConFallback()` intenta el modelo principal y ante
 * fallo (gateway caído, timeout, JSON inválido, HTTP 4xx/5xx) reintenta UNA
 * vez con el modelo fallback (spec `grabacion-ia-extraction`).
 */
class LiteLLMClient
{
    public function __construct()
    {
    }

    // ------------------------------------------------------------------
    // Chat completions
    // ------------------------------------------------------------------

    /**
     * Una llamada de chat completions con un modelo fijo.
     *
     * @param  list<array{role:string,content:string}>  $messages
     * @return array{ok:bool,content:?string,json:?array,tokens_in:int,tokens_out:int,duracion_ms:int,modelo:string,status:?int,error:?string}
     */
    public function chat(
        array $messages,
        ?string $modelo = null,
        ?int $maxTokens = null,
        bool $jsonObject = false,
    ): array {
        $modelo = $modelo ?: GrabacionIaSettings::modelPrimary();
        $inicio = microtime(true);

        $base = [
            'ok' => false,
            'content' => null,
            'json' => null,
            'tokens_in' => 0,
            'tokens_out' => 0,
            'duracion_ms' => 0,
            'modelo' => $modelo,
            'status' => null,
            'error' => null,
        ];

        $key = GrabacionIaSettings::virtualKey();

        if (! GrabacionIaSettings::activa()) {
            $base['error'] = 'ia_inactiva';

            return $base;
        }

        if ($key === '') {
            $base['error'] = 'sin_virtual_key';

            return $base;
        }

        $url = GrabacionIaSettings::gatewayUrl() . '/v1/chat/completions';

        $payload = [
            'model' => $modelo,
            'messages' => $messages,
            'temperature' => 0,
            'stream' => false,
        ];

        if ($maxTokens !== null) {
            $payload['max_tokens'] = $maxTokens;
        }

        if ($jsonObject) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        try {
            $response = Http::timeout(GrabacionIaSettings::tiempoMaxSeg())
                ->withToken($key)
                ->acceptJson()
                ->post($url, $payload);

            // Algunos modelos no soportan `response_format`: reintento sin él.
            if (! $response->successful() && $jsonObject && $response->status() === 400) {
                unset($payload['response_format']);

                $response = Http::timeout(GrabacionIaSettings::tiempoMaxSeg())
                    ->withToken($key)
                    ->acceptJson()
                    ->post($url, $payload);
            }
        } catch (\Throwable $e) {
            $base['duracion_ms'] = (int) round((microtime(true) - $inicio) * 1000);
            $base['error'] = 'gateway_no_alcanzable';

            Log::warning('grabacion.ia.gateway_error', [
                'modelo' => $modelo,
                'error' => $e->getMessage(),
            ]);

            return $base;
        }

        $base['duracion_ms'] = (int) round((microtime(true) - $inicio) * 1000);
        $base['status'] = $response->status();

        if (! $response->successful()) {
            $base['error'] = 'gateway_http_' . $response->status();

            Log::warning('grabacion.ia.gateway_http', [
                'modelo' => $modelo,
                'status' => $response->status(),
                'body' => mb_substr((string) $response->body(), 0, 200),
            ]);

            return $base;
        }

        $data = $response->json();

        if (! is_array($data)) {
            $base['error'] = 'respuesta_invalida';

            return $base;
        }

        $content = $data['choices'][0]['message']['content'] ?? null;

        if (is_array($content)) {
            // Algunos gateways devuelven content como array de bloques.
            $partes = [];

            foreach ($content as $bloque) {
                if (is_array($bloque) && isset($bloque['text'])) {
                    $partes[] = (string) $bloque['text'];
                }
            }

            $content = implode('', $partes);
        }

        if (! is_string($content) || trim($content) === '') {
            $base['error'] = 'respuesta_vacia';

            return $base;
        }

        $base['content'] = $content;
        $base['tokens_in'] = (int) ($data['usage']['prompt_tokens'] ?? 0);
        $base['tokens_out'] = (int) ($data['usage']['completion_tokens'] ?? 0);
        $base['json'] = self::extraerJson($content);
        $base['ok'] = true;

        return $base;
    }

    /**
     * Llama al modelo principal y, si falla, al fallback (una sola vez).
     *
     * Devuelve el primer resultado `ok`; si ambos fallan, devuelve el
     * resultado del fallback con `error` = 'ia_no_disponible' y el detalle.
     *
     * @param  list<array{role:string,content:string}>  $messages
     */
    public function completarConFallback(array $messages, ?int $maxTokens = null, bool $jsonObject = true): array
    {
        $principal = $this->chat($messages, GrabacionIaSettings::modelPrimary(), $maxTokens, $jsonObject);

        if ($principal['ok']) {
            return $principal;
        }

        $fallbackModelo = GrabacionIaSettings::modelFallback();

        if ($fallbackModelo !== '' && $fallbackModelo !== GrabacionIaSettings::modelPrimary()) {
            $fallback = $this->chat($messages, $fallbackModelo, $maxTokens, $jsonObject);

            if ($fallback['ok']) {
                return $fallback;
            }

            $fallback['error'] = 'ia_no_disponible';
            $fallback['fallo_principal'] = $principal['error'] ?? 'desconocido';

            return $fallback;
        }

        $principal['error'] = 'ia_no_disponible';

        return $principal;
    }

    // ------------------------------------------------------------------
    // Gateway: modelos y prueba
    // ------------------------------------------------------------------

    /**
     * Lista de modelos disponibles en el gateway (`GET /v1/models`).
     *
     * @return array{ok:bool,modelos:list<string>,error:?string}
     */
    public function modelosDisponibles(): array
    {
        $key = GrabacionIaSettings::virtualKey();

        if ($key === '') {
            return ['ok' => false, 'modelos' => [], 'error' => 'sin_virtual_key'];
        }

        try {
            $response = Http::timeout(10)
                ->withToken($key)
                ->acceptJson()
                ->get(GrabacionIaSettings::gatewayUrl() . '/v1/models');
        } catch (\Throwable $e) {
            return ['ok' => false, 'modelos' => [], 'error' => 'gateway_no_alcanzable'];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'modelos' => [], 'error' => 'gateway_http_' . $response->status()];
        }

        $data = $response->json();
        $lista = $data['data'] ?? [];

        $modelos = [];

        if (is_array($lista)) {
            foreach ($lista as $item) {
                if (is_array($item) && isset($item['id'])) {
                    $modelos[] = (string) $item['id'];
                }
            }
        }

        $modelos = array_values(array_unique($modelos));
        sort($modelos);

        return ['ok' => true, 'modelos' => $modelos, 'error' => null];
    }

    /**
     * Prueba mínima de conexión con el modelo principal (o el indicado).
     * NO persiste el contenido de la respuesta.
     *
     * @return array{ok:bool,modelo:string,duracion_ms:int,error:?string,status:?int}
     */
    public function probarConexion(?string $modelo = null): array
    {
        $modelo = $modelo ?: GrabacionIaSettings::modelPrimary();

        // 256 tokens: el modelo es de razonamiento y con muy pocas unidades
        // gasta todas en `reasoning_content` y devuelve `content` vacío.
        $r = $this->chat(
            [
                ['role' => 'system', 'content' => 'Responde solo con la palabra ok.'],
                ['role' => 'user', 'content' => 'ping'],
            ],
            $modelo,
            256,
            false,
        );

        return [
            'ok' => $r['ok'],
            'modelo' => $modelo,
            'duracion_ms' => $r['duracion_ms'],
            'error' => $r['error'],
            'status' => $r['status'],
        ];
    }

    // ------------------------------------------------------------------
    // Parseo robusto de JSON
    // ------------------------------------------------------------------

    /**
     * Extrae el primer objeto JSON de la respuesta del modelo.
     *
     * Soporta: JSON puro, bloques ```json ... ```, texto antes/después.
     * Devuelve null si no hay un objeto decodificable.
     *
     * @return array<string,mixed>|null
     */
    public static function extraerJson(string $texto): ?array
    {
        $texto = trim($texto);

        if ($texto === '') {
            return null;
        }

        $decode = json_decode($texto, true);

        if (is_array($decode)) {
            return $decode;
        }

        if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/is', $texto, $m) === 1) {
            $decode = json_decode($m[1], true);

            if (is_array($decode)) {
                return $decode;
            }
        }

        $inicio = strpos($texto, '{');

        if ($inicio === false) {
            return null;
        }

        $nivel = 0;
        $largo = strlen($texto);

        for ($i = $inicio; $i < $largo; $i++) {
            if ($texto[$i] === '{') {
                $nivel++;
            } elseif ($texto[$i] === '}') {
                $nivel--;

                if ($nivel === 0) {
                    $decode = json_decode(substr($texto, $inicio, $i - $inicio + 1), true);

                    return is_array($decode) ? $decode : null;
                }
            }
        }

        return null;
    }
}
