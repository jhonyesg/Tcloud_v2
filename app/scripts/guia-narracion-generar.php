<?php
/**
 * Generador de narración de la guía del dashboard — change `guia-plataforma-narracion`.
 *
 * Produce un mp3 por punto de la guía, con el guion que vive en
 * `app/config/guia_narracion.php`, y los deja en `app/public/audio/guia-plataforma/`.
 * La guía los sirve como sirve las capturas: nginx, sin endpoint nuevo y sin BD.
 *
 * Uso (desde app/):
 *   php scripts/guia-narracion-generar.php --piloto=1        # 1 punto, para validar el conducto
 *   php scripts/guia-narracion-generar.php --modulo=archivos # un módulo
 *   php scripts/guia-narracion-generar.php                   # los 78 puntos
 *   php scripts/guia-narracion-generar.php --informe         # solo costo, sin tocar la API
 *
 * Reglas duras:
 *  - Reanudable: un punto que ya tiene su mp3 se SALTA. No se re-genera nada sin
 *    `--forzar`, porque cada re-roll paga créditos reales.
 *  - La key se lee de `ELEVENLABS_API_KEY` (app/.env, gitignored). Nunca se imprime,
 *    nunca se loguea, nunca viaja en un mensaje de error.
 *  - El presupuesto se valida contra `GET /v1/user/subscription` ANTES de lanzar el
 *    lote, y se aborta en cuanto la API responde 401/422/429 o cupo agotado.
 *  - Un punto = una llamada. Los guiones miden 170-330 caracteres, muy por debajo del
 *    tope de 10.000 de `eleven_multilingual_v2`, así que no hay que partir textos.
 *  - Al final se mide la duración real con ffprobe: ese número es el que gobierna el
 *    avance del reproductor.
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Http;

$opt = getopt('', ['piloto::', 'modulo::', 'informe', 'forzar', 'pausa::', 'voz::', 'modelo::']);

$cfg = config('guia_narracion');
$catalogo = config('guia_plataforma.modules');

if (!is_array($cfg) || empty($cfg['modulos'])) {
    fwrite(STDERR, "No carga config/guia_narracion.php. Corre: php artisan config:cache\n");
    exit(1);
}

$dirBase = public_path(rtrim((string) $cfg['ruta_audio'], '/'));
$pausa = isset($opt['pausa']) ? max(0.0, (float) $opt['pausa']) : max(0.0, (float) ($cfg['pausa_segundos'] ?? 3));
$voz = (string) ($opt['voz'] ?? $cfg['voz']);
$modelo = (string) ($opt['modelo'] ?? $cfg['modelo']);
$key = (string) ($cfg['api_key'] ?? '');

// ── Cuadrar guion ↔ punto por TÍTULO EXACTO ────────────────────────────────
$trabajo = [];
$sinGuion = [];
foreach ($catalogo as $id => $m) {
    if (isset($opt['modulo']) && $id !== $opt['modulo']) {
        continue;
    }
    $guios = [];
    foreach (($cfg['modulos'][$id] ?? []) as $e) {
        $guios[(string) ($e['for'] ?? '')] = $e;
    }
    foreach (($m['steps'] ?? []) as $i => $paso) {
        $titulo = (string) ($paso['title'] ?? '');
        $e = $guios[$titulo] ?? null;
        if ($e === null || empty($e['voice']) || empty($e['file'])) {
            $sinGuion[] = "{$id} · {$titulo}";
            continue;
        }
        $trabajo[] = [
            'modulo' => $id,
            'orden' => $i + 1,
            'titulo' => $titulo,
            'voice' => (string) $e['voice'],
            'file' => (string) $e['file'],
            'ruta' => $dirBase . '/' . $e['file'],
            'caracteres' => mb_strlen((string) $e['voice']),
            'palabras' => count(preg_split('/\s+/u', trim((string) $e['voice']), -1, PREG_SPLIT_NO_EMPTY)),
        ];
    }
}

if ($sinGuion !== []) {
    fwrite(STDERR, 'Puntos sin guion o sin archivo declarado (no se genera nada hasta cerrar el texto):' . PHP_EOL);
    foreach ($sinGuion as $s) {
        fwrite(STDERR, "  ! {$s}" . PHP_EOL);
    }
    exit(1);
}

if (isset($opt['piloto']) && (int) $opt['piloto'] > 0) {
    $trabajo = array_slice($trabajo, 0, (int) $opt['piloto']);
}

$costo = array_sum(array_column($trabajo, 'caracteres'));
$segundosEstimados = array_sum(array_map(fn ($t) => $t['palabras'] / (float) $cfg['palabras_por_segundo'], $trabajo));

printf("Guía del dashboard · narración\n  voz=%s (%s) · modelo=%s · puntos=%d · caracteres=%d · duración estimada=%d:%02d\n",
    $cfg['voz_nombre'] ?? '?', $voz, $modelo, count($trabajo), $costo,
    intdiv((int) round($segundosEstimados), 60), (int) round($segundosEstimados) % 60);

// ── Informe: no toca la API ────────────────────────────────────────────────
// getopt() devuelve false (no true) para las opciones sin valor: la presencia se
// mide por la existencia de la clave, no por su valor.
$informe = array_key_exists('informe', $opt);
$forzar = array_key_exists('forzar', $opt);

if ($informe) {
    $porModulo = [];
    foreach ($trabajo as $t) {
        $porModulo[$t['modulo']][] = $t;
    }
    foreach ($porModulo as $id => $fs) {
        $c = array_sum(array_column($fs, 'caracteres'));
        $s = array_sum(array_map(fn ($t) => $t['palabras'] / (float) $cfg['palabras_por_segundo'], $fs));
        $listos = count(array_filter($fs, fn ($t) => is_file($t['ruta'])));
        printf("  %-20s %2d puntos · %6d car · %d:%02d · %d/%d en disco\n", $id, count($fs), $c,
            intdiv((int) round($s), 60), (int) round($s) % 60, $listos, count($fs));
    }
    echo "  informe sin red: no se contactó la API y no se escribió nada\n";
    exit(0);
}

if ($key === '') {
    fwrite(STDERR, "No hay ELEVENLABS_API_KEY en app/.env. Afina el texto primero con --informe.\n");
    exit(1);
}

// ── Lock de ejecución ──────────────────────────────────────────────────────
// El crédito se cobra en cuanto la API responde, antes de que exista archivo. DOS
// corridas concurrentes ven los mismos pendientes y PAGAN DOS VECES el mismo punto,
// y ese gasto no se reembolsa. Se excluye con flock no bloqueante: el segundo se va
// con un mensaje claro en vez de competir.
$cerrojo = fopen(sys_get_temp_dir() . '/guia-narracion.lock', 'c');
if (!$cerrojo || !flock($cerrojo, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Otra corrida de guia-narracion está activa (lock en /tmp/guia-narracion.lock).\n");
    fwrite(STDERR, "No se lanza el lote: dos corridas concurrentes cobrarían dos veces los mismos puntos.\n");
    exit(1);
}
register_shutdown_function(function () use ($cerrojo) {
    if (is_resource($cerrojo)) {
        @flock($cerrojo, LOCK_UN);
        @fclose($cerrojo);
    }
});

// ── Libro de créditos pagados ──────────────────────────────────────────────
// Un punto puede quedar PAGADO Y SIN ARCHIVO si falla el disco después de la
// respuesta. Sin libro, la siguiente corrida lo ve como pendiente y lo vuelve a
// cobrar en silencio. El libro registra el pago para que ese caso sea RUIDOSO.
// Fuera de public/: es contabilidad, no material servible.
$libroRuta = storage_path('app/guia-narracion-creditos.json');
$libro = is_file($libroRuta) ? (array) json_decode((string) file_get_contents($libroRuta), true) : [];
$apuntar = function (string $file, array $datos) use (&$libro, $libroRuta): void {
    $libro[$file] = $datos + ['at' => date('c')];
    @file_put_contents($libroRuta, json_encode($libro, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
};

// ── Pendientes (reanudable) ────────────────────────────────────────────────
$pendientes = [];
$huérfanosDePago = [];
foreach ($trabajo as $t) {
    $escrito = is_file($t['ruta']) && filesize($t['ruta']) > 10_000;
    if ($escrito && !$forzar) {
        continue;
    }
    $pagado = $libro[$t['file']]['pagado'] ?? false;
    if ($pagado && !$escrito && !$forzar) {
        // Crédito ido y archivo ausente: no se re-paga solo, lo decide el operador.
        $huérfanosDePago[] = "{$t['modulo']}/{$t['file']} ({$libro[$t['file']]['caracteres']} car pagados)";
        continue;
    }
    $pendientes[] = $t;
}
if ($huérfanosDePago !== []) {
    fwrite(STDERR, "\nCRÉDITOS PAGADOS SIN ARCHIVO (no se re-pagan automáticamente):" . PHP_EOL);
    foreach ($huérfanosDePago as $h) {
        fwrite(STDERR, "  ! {$h}" . PHP_EOL);
    }
    fwrite(STDERR, "  Recupera el archivo o vuelve a generarlos con --forzar (vuelve a cobrar)." . PHP_EOL);
}
if ($pendientes === []) {
    echo "  todos los puntos ya tienen su mp3. Nada que generar (usa --forzar para re-grabar).\n";
    exit($huérfanosDePago === [] ? 0 : 1);
}
$costoPendiente = array_sum(array_column($pendientes, 'caracteres'));
printf("  pendientes=%d · caracteres a gastar=%d · ya en disco=%d\n",
    count($pendientes), $costoPendiente, count($trabajo) - count($pendientes));

// ── Valida presupuesto antes de gastar ─────────────────────────────────────
$sub = Http::withHeaders(['xi-api-key' => $key])->timeout(25)
    ->get(rtrim((string) $cfg['directriz'], '/') . '/v1/user/subscription');
if (!$sub->successful()) {
    fwrite(STDERR, "No se pudo leer el cupo del mes (HTTP {$sub->status()}). No se genera nada.\n");
    fwrite(STDERR, '  ' . mb_substr((string) $sub->json('detail.message'), 0, 200) . PHP_EOL);
    exit(1);
}
$usadoAntes = (int) $sub->json('character_count');
$limite = (int) $sub->json('character_limit');
$restante = max(0, $limite - $usadoAntes);
printf("  cupo: plan=%s · %d usados de %d · restante %d\n", (string) $sub->json('tier'), $usadoAntes, $limite, $restante);

if ($costoPendiente > $restante) {
    fwrite(STDERR, "El lote ({$costoPendiente} car) EXCEDE el cupo restante ({$restante}). Genera por módulo con --modulo= o espera el reset.\n");
    exit(1);
}

if (!is_dir($dirBase) && !mkdir($dirBase, 0775, true) && !is_dir($dirBase)) {
    fwrite(STDERR, "No se pudo crear {$dirBase}\n");
    exit(1);
}

// ── Generar ────────────────────────────────────────────────────────────────
$t0 = microtime(true);
$fallos = [];
$ok = 0;
$gastado = 0;

foreach ($pendientes as $idx => $t) {
    $subdir = dirname($t['ruta']);
    if (!is_dir($subdir) && !mkdir($subdir, 0775, true) && !is_dir($subdir)) {
        $fallos[] = "{$t['modulo']}/{$t['titulo']} → no se pudo crear {$subdir}";
        continue;
    }

    $resp = Http::withHeaders(['xi-api-key' => $key])
        ->timeout(120)
        ->accept('audio/mpeg')
        ->asJson()
        ->post(
            rtrim((string) $cfg['directriz'], '/') . '/v1/text-to-speech/' . rawurlencode($voz) . '?output_format=mp3_44100_128',
            [
                'text' => $t['voice'],
                'model_id' => $modelo,
                'voice_settings' => [
                    'stability' => 0.60,
                    'similarity_boost' => 0.72,
                    'style' => 0.10,
                ],
            ]
        );

    $esAudio = str_starts_with((string) $resp->header('Content-Type'), 'audio/');

    if (!$resp->successful() || !$esAudio) {
        $msg = mb_substr((string) ($resp->json('detail.message') ?? $resp->json('detail') ?? $resp->body()), 0, 220);
        $fallos[] = "{$t['modulo']}/{$t['titulo']} → HTTP {$resp->status()} {$msg}";
        printf("  ✗ %s/%s (HTTP %d)\n", $t['modulo'], $t['titulo'], $resp->status());
        // Un 4xx casi siempre es sistemático (formato de salida, model_id, voice_id,
        // cupo, autenticación): seguir girando quema el lote entero sin producir nada.
        // Se corta el lote en la primera.
        if ($resp->status() >= 400 && $resp->status() < 500) {
            $fallos[] = "lote cortado por error HTTP {$resp->status()} (casi siempre es de configuración o cupo, no del texto)";
            break;
        }
        if ($pausa > 0) {
            usleep((int) ($pausa * 1e6));
        }
        continue;
    }

    // El crédito ya está pagado desde acá: lo que sigue no puede fallar en silencio.
    $apuntar($t['file'], ['pagado' => true, 'caracteres' => $t['caracteres'], 'bytes' => strlen($resp->body())]);

    // Escritura ATÓMICA (tmp + rename). Un write truncado dejaría un mp3 incompleto
    // que la siguiente corrida vería como "ya generado" y no re-pagaría: material
    // perdido y cobrado. rename() es atómico dentro del mismo filesystem.
    $tmp = $t['ruta'] . '.part';
    if (file_put_contents($tmp, $resp->body(), LOCK_EX) === false) {
        @unlink($tmp);
        $fallos[] = "{$t['modulo']}/{$t['titulo']} → no se pudo escribir {$tmp} (crédito PAGADO: quedó en .creditos.json)";
        continue;
    }
    if (!rename($tmp, $t['ruta'])) {
        @unlink($tmp);
        $fallos[] = "{$t['modulo']}/{$t['titulo']} → no se pudo publicar {$t['ruta']} (crédito PAGADO: quedó en .creditos.json)";
        continue;
    }
    @chmod($t['ruta'], 0644);
    @chown($t['ruta'], 'www');
    @chgrp($t['ruta'], 'www');

    $ok++;
    $gastado += $t['caracteres'];
    printf("  ✓ %2d/%d %s/%s · %d car · %s\n", $idx + 1, count($pendientes), $t['modulo'], basename($t['file']),
        $t['caracteres'], fmtBytes((int) filesize($t['ruta'])));

    if ($pausa > 0 && $idx < count($pendientes) - 1) {
        usleep((int) ($pausa * 1e6));
    }
}

// ── Duración real y delta de créditos ──────────────────────────────────────
echo PHP_EOL . 'Duración real (ffprobe):' . PHP_EOL;
$totalReal = 0.0;
$porModulo = [];
foreach ($trabajo as $t) {
    if (!is_file($t['ruta'])) {
        continue;
    }
    $d = duracion((string) $t['ruta']);
    $totalReal += $d;
    $porModulo[$t['modulo']] = ($porModulo[$t['modulo']] ?? 0) + $d;
}
foreach ($porModulo as $id => $s) {
    printf("  %-20s %d:%02d\n", $id, intdiv((int) round($s), 60), (int) round($s) % 60);
}
printf("  NARRACIÓN TOTAL EN DISCO  %d:%02d\n", intdiv((int) round($totalReal), 60), (int) round($totalReal) % 60);

$sub2 = Http::withHeaders(['xi-api-key' => $key])->timeout(25)
    ->get(rtrim((string) $cfg['directriz'], '/') . '/v1/user/subscription');
if ($sub2->successful()) {
    $usadoDespues = (int) $sub2->json('character_count');
    printf("  créditos: %d → %d usados (delta %d · esperado %d) · restante %d\n",
        $usadoAntes, $usadoDespues, $usadoDespues - $usadoAntes, $gastado,
        max(0, (int) $sub2->json('character_limit') - $usadoDespues));
}

printf("%s  %.1f s de reloj\n", $fallos === [] ? "OK: {$ok} mp3 generados." : "FALLOS: " . count($fallos), microtime(true) - $t0);
foreach ($fallos as $f) {
    fwrite(STDERR, "  ✗ {$f}" . PHP_EOL);
}

exit($fallos === [] ? 0 : 1);

function duracion(string $ruta): float
{
    static $ff = false;
    if ($ff === false) {
        $ff = trim((string) @shell_exec('command -v ffprobe 2>/dev/null'));
    }
    if ($ff === '') {
        return 0.0;
    }
    $salida = @shell_exec(sprintf('%s -v error -show_entries format=duration -of default=nk=1:nw=1 %s 2>/dev/null',
        escapeshellarg($ff), escapeshellarg($ruta)));
    $v = trim((string) $salida);
    return is_numeric($v) ? (float) $v : 0.0;
}

function fmtBytes(int $b): string
{
    return $b < 1024 ? "{$b} B" : number_format($b / 1024, 1) . ' KB';
}
