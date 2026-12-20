<?php

namespace Tests\Unit;

use App\Services\GrabacionDemanda\Ia\LiteLLMClient;
use PHPUnit\Framework\TestCase;

/**
 * Unidad del parseo robusto del cliente LiteLLM (change grabacion-ia-extractor).
 * No llama al gateway: solo comprueba que la salida del modelo se normaliza.
 */
class LiteLLMClientTest extends TestCase
{
    public function test_json_puro(): void
    {
        $this->assertSame(
            ['stream_url' => 'https://x.test/a.mp3'],
            LiteLLMClient::extraerJson('{"stream_url":"https://x.test/a.mp3"}')
        );
    }

    public function test_json_con_texto_alrededor(): void
    {
        $this->assertSame(
            ['ok' => true],
            LiteLLMClient::extraerJson('Claro: {"ok":true} Espero que sirva.')
        );
    }

    public function test_json_en_bloque_markdown(): void
    {
        $this->assertSame(
            ['a' => 1],
            LiteLLMClient::extraerJson("```json\n{\"a\": 1}\n```")
        );
    }

    public function test_json_anidado_cuenta_llaves(): void
    {
        $this->assertSame(
            ['a' => ['b' => 2]],
            LiteLLMClient::extraerJson('prefijo {"a": {"b": 2}} sufijo')
        );
    }

    public function test_sin_json_devuelve_null(): void
    {
        $this->assertNull(LiteLLMClient::extraerJson('no hay nada aquí'));
        $this->assertNull(LiteLLMClient::extraerJson(''));
    }
}
