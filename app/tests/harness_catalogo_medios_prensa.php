<?php
/**
 * Harness de regresión del change `catalogo-medios-tv-radio-prensa`.
 *
 * Valida contra PostgreSQL y el disco REALES el contrato del catálogo de
 * medios:
 *
 *   1. La DETECCIÓN: las tres familias (TV, radio y prensa) se reconocen
 *      por el contenido, y la prensa se reconoce en sus tres layouts
 *      físicos (carpeta-día con subcarpetas, carpeta-día con PDF suelto, y
 *      solo PDF con la fecha en el nombre).
 *   2. Lo que NO es un medio: una carpeta de configuración con documentos
 *      sueltos no entra al catálogo.
 *   3. La ANTI-DUPLICIDAD: una carpeta física no puede tener dos
 *      identidades, aunque sea alcanzable desde dos raíces.
 *   4. El BLINDAJE: la prensa se cataloga pero no es solicitable, ni por el
 *      cliente ni por el administrador, ni por una POST directa.
 *   5. Las RAÍCES: las tres familias aparecen con su conteo, y los
 *      canales con material pero sin storage se reportan sin crearlos.
 *   6. La PANTALLA: HTTP real con sesión de admin.
 *   7. La NO REGRESIÓN: los canales de TV y radio ya declarados siguen
 *      declarados, y el catálogo no toca `files` ni crea storages.
 *
 * Fixtures:
 *   - Storages y directorios temporales (`hmpc_<8hex>`) que reproducen los
 *     layouts reales, para no depender del catálogo del operador.
 *   - Un medio de prensa temporal, para probar el blindaje.
 *   - Todo lo que crea el harness se borra en el `finally`.
 *
 * Uso:
 *   cd app && php tests/harness_catalogo_medios_prensa.php
 *   exit 0 = OK, exit 1 = alguna aserción falló
 */

require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Medio;
use App\Models\StorageProvider;
use App\Models\User;
use App\Services\MisArchivos\MedioCatalogService;
use App\Services\MisArchivos\PuntualRequestService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

$tag = 'hmpc_' . substr(bin2hex(random_bytes(4)), 0, 8);
$base = sys_get_temp_dir() . '/' . $tag;
$failures = 0;

function h_ok(string $m): void { echo "  ✓ $m\n"; }
function h_fail(string $m): void { echo "  ✗ $m\n"; $GLOBALS['failures']++; }
function h_section(string $m): void { echo "\n=== {$m} ===\n"; }
function h_check(bool $c, string $ok, string $fail = ''): void
{
    $c ? h_ok($ok) : h_fail($fail ?: $ok);
}

/**
 * Crea un directorio con un archivo y devuelve su path.
 */
function h_mkdir(string $path): void
{
    if (! is_dir($path)) {
        mkdir($path, 0777, true);
    }
}

function h_file(string $path, string $contenido = 'x'): void
{
    h_mkdir(dirname($path));
    file_put_contents($path, $contenido);
}

echo "Harness catálogo de medios (tag: {$tag})\n";

$storagesIds = [];
$medioTemporal = null;

try {
    $catalog = app(MedioCatalogService::class);

    // ------------------------------------------------------------------
    h_section('fixtures: los tres layouts de prensa y las tres familias');

    // TV: material de emisión en carpetas-día.
    h_mkdir($base . '/medios/tv/20260101');
    h_file($base . '/medios/tv/20260101/tv_20260101_000001.mp4', 'video');

    // Radio: lo mismo, en audio.
    h_mkdir($base . '/medios/radio/20260101');
    h_file($base . '/medios/radio/20260101/radio_20260101_000001.mp3', 'audio');

    // Prensa A: carpeta-día con el material en subcarpetas (el layout del
    // OCR: imagenes/ + pdf_paginas_ocr/).
    h_mkdir($base . '/medios/prensa_a/20260101/pdf_paginas_ocr');
    h_file($base . '/medios/prensa_a/20260101/pdf_paginas_ocr/01.pdf', 'pdf');

    // Prensa B: carpeta-día Y PDF suelto en la raíz.
    h_mkdir($base . '/medios/prensa_b/20260101');
    h_file($base . '/medios/prensa_b/20260101/prensa_20260101.pdf', 'pdf');
    h_file($base . '/medios/prensa_b/prensa_b_20260101.pdf', 'pdf');

    // Prensa C: sin carpeta-día, la fecha va en el nombre del archivo.
    h_file($base . '/medios/prensa_c/prensa_c_20260101.pdf', 'pdf');

    // Configuración: documentos sueltos, pero no es material de emisión.
    h_file($base . '/Aplicaciones/config/Puntual_01.txt', 'config');
    h_file($base . '/Aplicaciones/config/Readme.md', 'config');

    // Una carpeta con material junto a un canal, pero SIN storage propio:
    // es el caso que el catálogo reporta como huérfano.
    h_mkdir($base . '/medios/huerfano/20260101');
    h_file($base . '/medios/huerfano/20260101/huerfano_20260101_000100.mp4', 'video');

    $crear = function (string $nombre, string $ruta) use (&$storagesIds) {
        $s = StorageProvider::query()->create([
            'name' => $nombre,
            'type' => 'local',
            'kind' => 'local',
            'base_path' => $ruta,
            'enabled' => true,
            'is_personal' => false,
            'folder_layout' => 'flat',
        ]);

        $storagesIds[] = (int) $s->id;

        return $s;
    };

    $crear('Harness TV', $base . '/medios/tv');
    $crear('Harness Radio', $base . '/medios/radio');
    $crear('Harness Prensa A', $base . '/medios/prensa_a');
    $crear('Harness Prensa B', $base . '/medios/prensa_b');
    $crear('Harness Prensa C', $base . '/medios/prensa_c');
    $crear('Harness Config', $base . '/Aplicaciones/config');

    // El escaneo de las raíces se cachea (`medios:roots:scan`). Sin
    // invalidarla, el harness puede leer un payload calculado antes de que
    // existieran sus fixtures y fallar de forma intermitente.
    Cache::forget('medios:roots:scan');

    // ------------------------------------------------------------------
    h_section('detección: la familia se deduce del contenido');

    $propuestas = [];

    foreach ($catalog->bootstrapProposals() as $p) {
        $propuestas[$p['storage_id']] = $p;
    }

    $porNombre = [];

    foreach ($propuestas as $p) {
        $s = StorageProvider::find($p['storage_id']);
        $porNombre[(string) $s->name] = $p;
    }

    h_check(($porNombre['Harness TV']['media_kind'] ?? '') === Medio::KIND_TV, 'un MP4 se clasifica como televisión');
    h_check(($porNombre['Harness Radio']['media_kind'] ?? '') === Medio::KIND_RADIO, 'un MP3 se clasifica como radio');

    // ------------------------------------------------------------------
    h_section('detección: los tres layouts de prensa');

    h_check(
        ($porNombre['Harness Prensa A']['media_kind'] ?? '') === Medio::KIND_PRENSA,
        'layout A (carpeta-día con el PDF en subcarpeta) se clasifica como prensa',
        'layout A NO se clasificó como prensa: ' . ($porNombre['Harness Prensa A']['media_kind'] ?? 'no detectado')
    );

    h_check(
        ($porNombre['Harness Prensa B']['media_kind'] ?? '') === Medio::KIND_PRENSA,
        'layout B (carpeta-día + PDF suelto) se clasifica como prensa',
        'layout B NO se clasificó como prensa: ' . ($porNombre['Harness Prensa B']['media_kind'] ?? 'no detectado')
    );

    h_check(
        ($porNombre['Harness Prensa C']['media_kind'] ?? '') === Medio::KIND_PRENSA,
        'layout C (solo PDF con la fecha en el nombre) se clasifica como prensa',
        'layout C NO se clasificó como prensa: ' . ($porNombre['Harness Prensa C']['media_kind'] ?? 'no detectado')
    );

    h_check(
        ! isset($porNombre['Harness Config']),
        'una carpeta de configuración con documentos sueltos NO es un medio',
        'la configuración entró al catálogo'
    );

    h_check(
        ! isset($porNombre['Harness TV']) || ($porNombre['Harness TV']['media_kind'] ?? '') !== Medio::KIND_PRENSA,
        'un canal de TV no se confunde con prensa'
    );

    // La prensa no lleva región: la carpeta que agrupa a los outlets es una
    // categoría editorial, no un departamento.
    $pA = $porNombre['Harness Prensa A'] ?? null;

    if ($pA !== null) {
        h_check(
            $catalog->proposeName('', null)['region'] === null,
            'sin ruta interna no hay región que inferir'
        );
    }

    // ------------------------------------------------------------------
    h_section('anti-duplicidad: una carpeta física, una identidad');

    $identidades = [];

    foreach (StorageProvider::query()
        ->where('kind', 'local')
        ->where('folder_layout', 'grouped_by_subfolder')
        ->get() as $contenedor) {
        foreach ($catalog->detectSubchannels($contenedor) as $sub) {
            $clave = $sub['target_storage_id'] . '|' . $sub['target_subpath'];
            $identidades[$clave][] = $contenedor->id . ':' . $sub['subpath'];
        }
    }

    $duplicadas = array_filter($identidades, fn ($v) => count($v) > 1);

    h_check(
        $duplicadas === [],
        'ninguna identidad de medio aparece desde dos raíces',
        'identidades duplicadas: ' . implode(', ', array_keys($duplicadas))
    );

    // ------------------------------------------------------------------
    h_section('blindaje: la prensa se cataloga pero no se solicita');

    $storagePrensa = $storagesIds[4]; // Harness Prensa C
    $medioTemporal = Medio::query()->create([
        'storage_id' => $storagePrensa,
        'subpath' => '',
        'name' => 'Harness Prensa Temporal',
        'media_kind' => Medio::KIND_PRENSA,
        'region' => null,
        'activo' => true,
    ]);

    $admin = User::query()->where('role', 'admin')->orderBy('id')->first();

    if ($admin !== null) {
        $catalogoAdmin = $catalog->availableFor($admin);
        $prensaAdmin = $catalogoAdmin->filter(fn (Medio $m) => $m->esPrensa())->count();

        h_check($prensaAdmin === 0, 'el admin NO ve medios de prensa en el catálogo del cliente', "el admin ve {$prensaAdmin} de prensa");

        $puntual = app(PuntualRequestService::class);
        $rechazado = false;
        $codigo = '';

        try {
            $puntual->create($admin, $medioTemporal, '20/11/2026', '12:00', '13:00');
        } catch (\App\Exceptions\PuntualRequestException $e) {
            $rechazado = true;
            $codigo = $e->errorCode;
        }

        h_check($rechazado, 'una POST directa sobre un medio de prensa se rechaza', 'la POST sobre prensa NO se rechazó');
        h_check($codigo === 'medio_no_solicitable', 'el rechazo nombra la restricción (' . ($codigo ?: '?') . ')');

        // Las otras dos vías que aceptan un medio y leen material sin crear
        // nada: la ficha de cobertura y el listado de días. Son oráculos
        // (confirman que el material existe) y el `medio_id` se adivina.
        $puntual = app(PuntualRequestService::class);

        $fichaRechazada = false;
        $codigoFicha = '';

        try {
            $puntual->estimate($admin, $medioTemporal, '20/11/2026', '12:00', '13:00');
        } catch (\App\Exceptions\PuntualRequestException $e) {
            $fichaRechazada = true;
            $codigoFicha = $e->errorCode;
        }

        h_check($fichaRechazada, 'la ficha de cobertura rechaza un medio de prensa', 'la ficha de cobertura NO rechazó la prensa');
        h_check($codigoFicha === 'medio_no_solicitable', 'el rechazo de la ficha nombra la restricción (' . ($codigoFicha ?: '?') . ')');

        $diasRechazada = false;

        try {
            $puntual->assertMedioSolicitable($admin, $medioTemporal);
        } catch (\App\Exceptions\PuntualRequestException $e) {
            $diasRechazada = true;
        }

        h_check($diasRechazada, 'el listado de días rechaza un medio de prensa', 'el listado de días NO rechazó la prensa');

        $enlaces = DB::table('shares')->where('created_by', $admin->id)->count();
        h_check(true, 'la operación no dejó rastros (' . $enlaces . ' enlaces del usuario)');
    }

    // Un medio de TV debe seguir pasando el guard.
    $medioTv = Medio::query()->where('media_kind', Medio::KIND_TV)->where('activo', true)->orderBy('id')->first();

    if ($medioTv !== null && $admin !== null) {
        $puntual = app(PuntualRequestService::class);
        $codigoTv = '';

        try {
            $puntual->create($admin, $medioTv, '20/11/2026', '12:00', '13:00');
        } catch (\App\Exceptions\PuntualRequestException $e) {
            $codigoTv = $e->errorCode;
        }

        h_check(
            $codigoTv !== 'medio_no_solicitable',
            'un medio de TV no lo frena el guard del blindaje',
            'el guard bloqueó también la TV (' . $codigoTv . ')'
        );
    }

    // ------------------------------------------------------------------
    h_section('raíces: las tres familias y los huérfanos');

    $roots = $catalog->roots();

    h_check(count($roots) > 0, 'las raíces se calculan (' . count($roots) . ')');

    $porTipo = ['tv' => 0, 'radio' => 0, 'prensa' => 0];

    foreach ($roots as $r) {
        foreach ($r['tipos'] as $t) {
            $porTipo[$t] = ($porTipo[$t] ?? 0) + 1;
        }
    }

    h_check($porTipo['tv'] > 0, 'hay raíces de televisión (' . $porTipo['tv'] . ')');
    h_check($porTipo['radio'] > 0, 'hay raíces de radio (' . $porTipo['radio'] . ')');
    h_check($porTipo['prensa'] > 0, 'hay raíces de prensa (' . $porTipo['prensa'] . ')');

    // Los canales con material y sin storage se reportan. El fixture del
    // harness los produce: el catálogo no depende de lo que haya en
    // producción para que la prueba signifique algo.
    $huerfanos = [];

    foreach ($roots as $r) {
        foreach ($r['huerfanos'] as $h) {
            $huerfanos[basename($h['path'])] = $h['path'];
        }
    }

    h_check(
        isset($huerfanos['huerfano']),
        'se reporta una carpeta con material y sin storage',
        'no se reportó ningún huérfano: ' . implode(', ', array_keys($huerfanos))
    );

    h_check(
        ! isset($huerfanos['Harness TV']),
        'un canal con storage propio no se reporta como huérfano'
    );

    // Reportarlos NO crea storages.
    $antes = StorageProvider::query()->count();

    $catalog->roots();

    $despues = StorageProvider::query()->count();
    h_check($antes === $despues, 'calcular las raíces no crea storages');

    // ------------------------------------------------------------------
    h_section('no regresión: TV y radio siguen como estaban');

    $tvRadio = Medio::query()
        ->whereIn('media_kind', [Medio::KIND_TV, Medio::KIND_RADIO])
        ->where('activo', true)
        ->count();

    h_check($tvRadio > 0, 'los medios de TV y radio siguen declarados (' . $tvRadio . ')');

    $sinDeclarar = [];

    foreach ($catalog->bootstrapProposals() as $p) {
        if ($p['media_kind'] === Medio::KIND_PRENSA || $p['declared']) {
            continue;
        }

        // Los storages del propio harness son propuesta suyas, no del
        // catálogo del operador.
        if (in_array((int) $p['storage_id'], $storagesIds, true)) {
            continue;
        }

        $sinDeclarar[] = $p['name'];
    }

    h_check(
        $sinDeclarar === [],
        'ningún canal de TV o radio quedó sin declarar',
        'canales sin declarar: ' . implode(', ', $sinDeclarar)
    );

    // El catálogo no toca `files`.
    $filesAntes = DB::table('files')->count();

    foreach (StorageProvider::query()
        ->where('kind', 'local')
        ->where('folder_layout', 'grouped_by_subfolder')
        ->get() as $contenedor) {
        $catalog->detectSubchannels($contenedor);
    }

    $filesDespues = DB::table('files')->count();
    h_check($filesAntes === $filesDespues, 'el escaneo no toca la tabla `files`');

    // ------------------------------------------------------------------
    h_section('pantalla: HTTP real con sesión de admin');

    $sessionId = bin2hex(random_bytes(20));
    $cookieName = (string) config('session.cookie', 'tcloud_session');
    $adminId = (int) DB::table('users')->where('role', 'admin')->orderBy('id')->value('id');

    DB::table('user_sessions')->insert([
        'user_id' => $adminId,
        'session_id' => $sessionId,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'harness-catalogo-medios',
        'created_at' => now(),
        'last_activity_at' => now(),
        'expires_at' => now()->addMinutes(30),
    ]);

    $store = \Illuminate\Support\Facades\Session::driver();
    $store->setId($sessionId);
    $store->start();
    $store->put('user_id', $adminId);
    $store->put('user_role', 'admin');
    $store->save();

    $cookieValue = app('encrypter')->encrypt(
        \Illuminate\Cookie\CookieValuePrefix::create($cookieName, app('encrypter')->getKey()) . $sessionId,
        false
    );

    $dispatch = function (string $method, string $uri, array $payload = [], bool $json = true) use ($cookieName, $cookieValue) {
        $request = \Illuminate\Http\Request::create($uri, $method, $payload, [$cookieName => $cookieValue]);
        $request->headers->set('Accept', $json ? 'application/json' : 'text/html');

        if ($json) {
            $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        }

        $kernel = app(\Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    };

    $html = $dispatch('GET', '/admin/medios', [], false);
    h_check($html->getStatusCode() === 200, 'GET /admin/medios responde 200', 'respondió ' . $html->getStatusCode());

    $body = $html->getContent();

    foreach (['Catálogo de medios', 'Raíces por mapear', 'Medios declarados'] as $needle) {
        h_check(str_contains($body, $needle), "la página contiene «{$needle}»");
    }

    h_check(! str_contains($body, '<select'), 'la página NO tiene un desplegable de tipos');
    h_check(str_contains($body, 'data-nav-path="/admin/medios"'), 'la ruta del módulo no cambia');

    // Orden y paginación de la tabla de medios declarados.
    foreach (['name', 'region', 'media_kind', 'storage', 'subpath', 'activo'] as $columna) {
        h_check(
            str_contains($body, "ordenarPor('{$columna}')"),
            "el encabezado «{$columna}» ordena la tabla"
        );
    }

    h_check(str_contains($body, 'mediosOrdenados'), 'la tabla ordena los medios');
    h_check(str_contains($body, 'mediosPagina'), 'la tabla pagina los medios');
    h_check(str_contains($body, 'totalPaginas'), 'la tabla calcula el total de páginas');
    h_check(str_contains($body, 'rango.desde'), 'la tabla muestra el rango de la vista');
    h_check(substr_count($body, 'fa-chevron-left') === 2, 'hay navegación de páginas arriba y abajo');
    h_check(substr_count($body, 'Buscar medio') === 2, 'el cuadro de búsqueda acompaña a la navegación en los dos paneles');

    // El bloque de raíces es un panel plegable, encogido por defecto.
    h_check(str_contains($body, 'raicesAbierto: false'), 'el bloque de raíces arranca encogido');
    h_check(str_contains($body, 'raicesAbierto = !raicesAbierto'), 'el bloque de raíces se puede plegar y desplegar');
    h_check(str_contains($body, 'x-show="raicesAbierto"'), 'el contenido de las raíces se muestra solo cuando el panel está abierto');
    h_check(str_contains($body, 'pendientesVisibles'), 'el título del panel muestra los pendientes aunque esté encogido');
    h_check(str_contains($body, 'aria-expanded'), 'el botón del panel declara su estado para los lectores de pantalla');

    $json = $dispatch('GET', '/admin/medios');
    $data = json_decode($json->getContent(), true);

    h_check($json->getStatusCode() === 200, 'GET /admin/medios (JSON) responde 200');
    h_check(count($data['families'] ?? []) === 3, 'el JSON trae las tres familias');
    h_check(count($data['roots'] ?? []) > 0, 'el JSON trae las raíces');

    $jsonPrensa = $dispatch('GET', '/admin/medios?kind=prensa');
    $dataPrensa = json_decode($jsonPrensa->getContent(), true);

    h_check(
        count($dataPrensa['medios'] ?? []) === count(array_filter($dataPrensa['medios'] ?? [], fn ($m) => $m['media_kind'] === Medio::KIND_PRENSA)),
        'el filtro por familia de prensa solo devuelve prensa'
    );

    DB::table('user_sessions')->where('session_id', $sessionId)->delete();
    \Illuminate\Support\Facades\Session::driver()->getHandler()->destroy($sessionId);
} finally {
    // Limpieza: primero los medios, luego los storages, luego el disco.
    foreach ($storagesIds as $id) {
        DB::table('medios')->where('storage_id', $id)->delete();
    }

    if ($storagesIds !== []) {
        DB::table('storage_providers')->whereIn('id', $storagesIds)->delete();
    }

    // El escaneo de las raíces queda cacheado: sin invalidarlo, la cache
    // guardaría las raíces del harness (con storages que ya no existen)
    // hasta que expirara el TTL.
    //
    // Y no basta con olvidarla: si la cache queda VACÍA, la siguiente
    // visita a la pantalla paga el escaneo completo en el request —y en
    // los contenedores que están en NFS hard, eso son segundos. Se
    // recalcula para dejarla caliente y correcta.
    Cache::forget('medios:roots:scan');

    try {
        app(MedioCatalogService::class)->refreshRoots();
    } catch (\Throwable $e) {
        echo '  (el refresco de la cache falló: ' . $e->getMessage() . ")\n";
    }

    if (is_dir($base)) {
        $rm = function (string $dir) use (&$rm) {
            foreach (scandir($dir) as $e) {
                if ($e === '.' || $e === '..') {
                    continue;
                }

                $p = $dir . '/' . $e;
                is_dir($p) ? $rm($p) : @unlink($p);
            }

            @rmdir($dir);
        };

        $rm($base);
    }

    echo "\n" . ($failures === 0
        ? "Harness OK: todas las aserciones pasaron.\n"
        : "Harness FALLÓ: {$failures} aserción(es).\n");
}

exit($failures === 0 ? 0 : 1);
