<?php

namespace Tests\Unit;

use App\Services\GrabacionDemanda\StreamResolver;
use PHPUnit\Framework\TestCase;

/**
 * Unidad pura del resolvedor de medios (change `grabacion-a-demanda`).
 *
 * Tres superficies sin red:
 *  1. Guarda SSRF: `urlPublica` con IP literal y hosts de bloqueo (no toca
 *     DNS en los casos fallidos).
 *  2. Detección de stream directo: patrones de proveedor, extensiones y
 *     icecast; una página cualquiera NO es stream.
 *  3. Parseo del player: og:audio, <audio>, player JS y m3u8 en sueltos,
 *     con prioridad y desduplicación; nombre/tipo normalizados.
 */
class StreamResolverTest extends TestCase
{
    // ------------------------------------------------------------------
    // SSRF
    // ------------------------------------------------------------------

    /**
     * @dataProvider bloqueadas
     */
    public function test_url_privada_o_invalida_se_rechaza(string $url): void
    {
        $this->assertFalse(StreamResolver::urlPublica($url), "debió bloquear {$url}");
    }

    public static function bloqueadas(): array
    {
        return [
            'loopback' => ['http://127.0.0.1/x'],
            'loopback6' => ['http://[::1]/x'],
            'localhost' => ['http://localhost/api'],
            'privada 10' => ['http://10.1.2.3/x'],
            'privada 192' => ['http://192.168.0.118:5002/api'],
            'link-local' => ['http://169.254.169.254/latest/meta-data'],
            'sin esquema' => ['//example.com/x'],
            'esquema malo' => ['ftp://example.com/x'],
            'texto' => ['no-es-url'],
            'host interno' => ['http://metadata.google.internal/'],
            'host .local' => ['http://servidor.local/x'],
        ];
    }

    public function test_url_publica_por_ip_literal_se_acepta(): void
    {
        $this->assertTrue(StreamResolver::urlPublica('https://93.184.216.34/radio'));
    }

    // ------------------------------------------------------------------
    // Stream directo
    // ------------------------------------------------------------------

    /**
     * @dataProvider directas
     */
    public function test_detecta_stream_directo(string $url, bool $esperado): void
    {
        $this->assertSame($esperado, StreamResolver::esStreamDirecto($url), $url);
    }

    public static function directas(): array
    {
        return [
            'streamtheworld' => ['https://27373.live.streamtheworld.com/TR_POPAYANAAC_SC?csegid=2000', true],
            'extension m3u8' => ['https://hvtraficonew.ddns.net/cnc/index.m3u8?token=abc', true],
            'extension mp3' => ['https://cloudoledgoca.com:8002/stream', true],
            'icecast puerto' => ['https://vps1contabo.sensem.com.co:8020/lauradio.mp3', true],
            'ruta /stream' => ['https://sonic.paulatina.co/7062/stream', true],
            'segments.m3u8' => ['https://r90.letio.com/io/?idCDN=90&type=segments.m3u8', true],
            'página de radio' => ['https://www.emisorascolombianas.co/la-u-1077-fm2', false],
            'portal' => ['https://www.radioguatapuri.com/', false],
        ];
    }

    // ------------------------------------------------------------------
    // Parseo del player
    // ------------------------------------------------------------------

    public function test_extrae_og_audio_como_primer_candidato(): void
    {
        $html = '<html><head>
            <meta property="og:site_name" content="Radio Candelaria" />
            <meta property="og:audio" content="https://cdn.example.com/live.mp3" />
            <script src="/player.js"></script>
        </head></html>';

        $candidatos = StreamResolver::extraerCandidatos($html, 'https://radiocandelaria.com/');

        $this->assertSame('https://cdn.example.com/live.mp3', $candidatos[0] ?? null);
    }

    public function test_extrae_audio_tag_y_lo_absolutiza(): void
    {
        $html = '<audio controls><source src="/streams/main.aac" type="audio/aac"></audio>';

        $candidatos = StreamResolver::extraerCandidatos($html, 'https://emisora.example.com/en-vivo');

        $this->assertContains('https://emisora.example.com/streams/main.aac', $candidatos);
    }

    public function test_extrae_archivo_js_del_player_y_desduplica(): void
    {
        $html = '<script>jwplayer("x").setup({file: "https://cdn.example.com/live.m3u8"});'
            . '<source src="https://cdn.example.com/live.m3u8"></script>';

        $candidatos = StreamResolver::extraerCandidatos($html, 'https://emisora.example.com/');

        $this->assertContains('https://cdn.example.com/live.m3u8', $candidatos);
        $this->assertSame(
            1,
            count(array_filter($candidatos, fn ($c) => $c === 'https://cdn.example.com/live.m3u8')),
            'el mismo candidato no debe repetirse'
        );
    }

    public function test_sin_candidatos_devuelve_vacio(): void
    {
        $this->assertSame([], StreamResolver::extraerCandidatos('<html><body><p>hola</p></body></html>', 'https://x.test/'));
    }

    public function test_preferencia_audio_sobre_video_relativo(): void
    {
        $html = '<script>const a = {"file": "https://cdn.example.com/video.ts"};</script>'
            . '<audio src="https://cdn.example.com/live.mp3"></audio>';

        $candidatos = StreamResolver::extraerCandidatos($html, 'https://x.test/');

        $this->assertSame('https://cdn.example.com/live.mp3', $candidatos[0] ?? null, 'el audio debe ir primero');
    }

    // ------------------------------------------------------------------
    // Nombre y tipo
    // ------------------------------------------------------------------

    public function test_nombre_desde_html_prefiere_og_title_y_recorta_titulos_largos(): void
    {
        $html = '<meta property="og:title" content="La U 107.7 FM - La emisora de la U" />';

        $this->assertSame('La U 107.7 FM', StreamResolver::nombreDesdeHtml($html, 'https://la-u.test/'));
    }

    public function test_nombre_fallback_desde_host(): void
    {
        $this->assertSame('Radiocandelaria', StreamResolver::nombreDesdeUrl('https://www.radiocandelaria.com/en-vivo'));
        $this->assertSame('Medio sin nombre', StreamResolver::nombreDesdeUrl(''));
    }

    public function test_normaliza_nombre_conservando_el_caso_y_los_acentos_visibles(): void
    {
        // El nombre visible para el cliente conserva el caso y los acentos:
        // "FM" y "CNC" son parte del nombre, no se reescriben.
        $this->assertSame('Radio Bogotá', StreamResolver::normalizarNombre('  Radio Bogotá  '));
        $this->assertSame('Medio sin nombre', StreamResolver::normalizarNombre('   '));
        // La transliteración a minúsculas es SOLO para la ruta.
        $this->assertSame('radio_bogota', StreamResolver::slug('Radio Bogotá'));
    }

    public function test_slug_para_ruta_del_grabador(): void
    {
        $this->assertSame('radio_bogota', StreamResolver::slug('Radio Bogotá'));
        $this->assertSame('medio', StreamResolver::slug('***'));
    }

    public function test_tipo_desde_url(): void
    {
        $this->assertSame('tv', StreamResolver::tipoDesdeUrl('https://host/chunk.ts'));
        $this->assertSame('radio', StreamResolver::tipoDesdeUrl('https://host/live.mp3'));
        $this->assertNull(StreamResolver::tipoDesdeUrl('https://host/reproductor'), 'el HLS m3u8 no decide solo: lo decide la sonda');
    }
}
