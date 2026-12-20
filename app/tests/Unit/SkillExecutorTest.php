<?php

namespace Tests\Unit;

use App\Services\GrabacionDemanda\Ia\SkillExecutor;
use PHPUnit\Framework\TestCase;

/**
 * Unidad del ejecutor de skills (change grabacion-ia-extractor, T3.2).
 * HTML de juguete: mismo patrón que las plataformas agregadoras reales
 * (botón de play con atributo `stream`).
 */
class SkillExecutorTest extends TestCase
{
    private const HTML = '<html><head><title>La Super</title></head><body>'
        . '<button class="station_play" stream="https://cdn.test.example/live.mp3">Play</button>'
        . '<div class="cfg">{"player":{"url":"https://cdn.test.example/live.aac"}}</div>'
        . '<img src="https://static.test.example/x.png">'
        . '</body></html>';

    public function test_regex_simple(): void
    {
        $r = (new SkillExecutor())->ejecutar(
            ['strategy' => 'regex', 'plantilla' => ['pattern' => 'https://cdn\\.test\\.example/live\\.mp3', 'flags' => 'i']],
            'https://x.test/a',
            self::HTML
        );

        $this->assertTrue($r['ok']);
        $this->assertSame('https://cdn.test.example/live.mp3', $r['candidate']);
    }

    public function test_css_lee_atributo_del_player(): void
    {
        $r = (new SkillExecutor())->ejecutar(
            ['strategy' => 'css', 'plantilla' => ['selector' => 'button.station_play', 'attr' => 'stream']],
            'https://x.test/a',
            self::HTML
        );

        $this->assertTrue($r['ok']);
        $this->assertSame('https://cdn.test.example/live.mp3', $r['candidate']);
    }

    public function test_css_sin_match_devuelve_error_controlado(): void
    {
        $r = (new SkillExecutor())->ejecutar(
            ['strategy' => 'css', 'plantilla' => ['selector' => 'button.nope', 'attr' => 'stream']],
            'https://x.test/a',
            self::HTML
        );

        $this->assertFalse($r['ok']);
    }

    public function test_selector_peligroso_se_rechaza(): void
    {
        $r = (new SkillExecutor())->ejecutar(
            ['strategy' => 'css', 'plantilla' => ['selector' => 'script[onclick="x"]', 'attr' => 'stream']],
            'https://x.test/a',
            self::HTML
        );

        $this->assertFalse($r['ok']);
    }

    public function test_json_path(): void
    {
        $r = (new SkillExecutor())->ejecutar(
            ['strategy' => 'json_path', 'plantilla' => ['pattern' => '\{"player".*\}', 'path' => 'player.url']],
            'https://x.test/a',
            self::HTML
        );

        $this->assertTrue($r['ok']);
        $this->assertSame('https://cdn.test.example/live.aac', $r['candidate']);
    }

    public function test_url_pattern_deriva_slug(): void
    {
        $r = (new SkillExecutor())->ejecutar(
            ['strategy' => 'url_pattern', 'plantilla' => ['template' => 'https://cdn.test.example/{slug}/stream.mp3']],
            'https://x.test/co/la-super/?cs=x',
            self::HTML
        );

        $this->assertTrue($r['ok']);
        $this->assertSame('https://cdn.test.example/la-super/stream.mp3', $r['candidate']);
    }

    public function test_url_pattern_placeholder_sin_resolver_falla(): void
    {
        $r = (new SkillExecutor())->ejecutar(
            ['strategy' => 'url_pattern', 'plantilla' => ['template' => 'https://cdn.test.example/{desconocido}/stream.mp3']],
            'https://x.test/co/la-super/',
            self::HTML
        );

        $this->assertFalse($r['ok']);
    }

    public function test_regex_invalida_no_lanza(): void
    {
        $r = (new SkillExecutor())->ejecutar(
            ['strategy' => 'regex', 'plantilla' => ['pattern' => '([', 'flags' => 'i']],
            'https://x.test/a',
            self::HTML
        );

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('regex_invalida', (string) $r['error']);
    }

    public function test_estrategia_desconocida(): void
    {
        $r = (new SkillExecutor())->ejecutar(
            ['strategy' => 'magic', 'plantilla' => ['x' => 1]],
            'https://x.test/a',
            self::HTML
        );

        $this->assertFalse($r['ok']);
        $this->assertSame('strategy_no_soportada', $r['error']);
    }
}
