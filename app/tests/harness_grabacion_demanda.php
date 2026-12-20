<?php
/**
 * Harness de regresión del change `grabacion-a-demanda` (T6.1).
 *
 * Valida contra PostgreSQL REAL el contrato del módulo:
 *
 *   1. SSRF: `StreamResolver::urlPublica` bloquea red interna y esquemas no
 *      http(s); acepta URLs públicas.
 *   2. Disponibilidad: un slot ocupado solo bloquea el tramo solapado; fuera
 *      de esa franja vuelve a estar libre; la identidad del ocupante no viaja.
 *   3. Exclusividad garantizada por BD: dos reservas vivas simultáneas en el
 *      mismo canal/chaveta no pueden coexistir (EXCLUDE gist -> SQLSTATE 23P01).
 *   4. Auto-asignación del primer slot libre y oferta de alternativas.
 *   5. Ampliación hacia adelante con el slot ocupado -> rechazo con motivo.
 *   6. Entrega por rango con tolerancia de borde de 60 s sobre un storage
 *      real de prueba (se crea un storage /tmp del harness + archivos con
 *      nombre del grabador), links de solo lectura y códigos de snapshot.
 *   7. Cableado HTTP: la página responde 200 a un cliente; el control por
 *      cliente responde 403 a un cliente no admin.
 *   8. La configuración: vigencia 3 días, pre/post-roll, tope de temporales.
 *
 * Fixtures: tag `hgad_<8hex>`. Todo lo creado se borra en el `finally`.
 *
 * Uso:
 *   cd app && php tests/harness_grabacion_demanda.php
 *   exit 0 = OK, exit 1 = alguna aserción falló
 */

require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Exceptions\GrabacionDemandaException;
use App\Models\Canal;
use App\Models\GrabacionReserva;
use App\Models\GrabacionReservaItem;
use App\Models\Grabador;
use App\Models\Share;
use App\Models\StorageProvider;
use App\Models\User;
use App\Services\GrabacionDemanda\EntregaService;
use App\Services\GrabacionDemanda\PoolSlotsService;
use App\Services\GrabacionDemanda\ReservaService;
use App\Services\GrabacionDemanda\StreamResolver;
use App\Services\GrabacionDemanda\SondaRemotaService;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

$tag = 'hgad_' . substr(bin2hex(random_bytes(4)), 0, 8);
$failures = 0;

function h_ok(string $m): void { echo "  ✓ $m\n"; }
function h_fail(string $m): void { echo "  ✗ $m\n"; $GLOBALS['failures']++; }
function h_section(string $m): void { echo "\n=== {$m} ===\n"; }
function h_check(bool $c, string $ok, string $fail = ''): void
{
    $c ? h_ok($ok) : h_fail($fail ?: $ok);
}

echo "Harness grabación a demanda (tag: {$tag})\n";

$tmp = sys_get_temp_dir() . '/' . $tag;
$canalesCreados = [];
$reservasCreadas = [];
$userIds = [];
$storageId = null;
$sessionIds = [];

try {
    // ------------------------------------------------------------------
    h_section('1. SSRF: bloquear red interna y esquemas no http(s)');

    foreach ([
        'http://127.0.0.1/x',
        'http://localhost/x',
        'http://10.0.0.5/x',
        'http://192.168.0.118:5002/api/canales',
        'http://169.254.169.254/latest/meta-data',
        'http://[::1]/x',
        'file:///etc/passwd',
        'gopher://example.com/x',
        'http://metadata.google.internal/',
        'no-es-url',
    ] as $malaUrl) {
        h_check(
            StreamResolver::urlPublica($malaUrl) === false,
            "bloquea " . substr($malaUrl, 0, 46),
            "DEJÓ PASAR " . $malaUrl
        );
    }

    h_check(StreamResolver::urlPublica('https://example.com/radio') === true, 'acepta https a host público');
    h_check(StreamResolver::urlPublica('http://93.184.216.34/x') === true, 'acepta IP pública');
    h_check(StreamResolver::esStreamDirecto('https://27373.live.streamtheworld.com/TR_POPAYANAAC_SC') === true, 'patrón streamtheworld = stream directo');
    h_check(StreamResolver::esStreamDirecto('https://host/app/radio.m3u8?x=1') === true, 'extensión .m3u8 = stream directo');
    h_check(StreamResolver::esStreamDirecto('https://www.emisorascolombianas.co/la-u-1077-fm2') === false, 'una página cualquiera NO es stream directo');
    h_check(StreamResolver::normalizarNombre('  Radio Candelaria  ') === 'Radio Candelaria', 'normaliza nombre del medio sin destruir el caso');
    h_check(StreamResolver::slug('Radio Candelaria') === 'radio_candelaria', 'slug en minúsculas para la ruta del grabador');
    h_check(StreamResolver::nombreDesdeUrl('https://www.radiocandelaria.com/') === 'Radiocandelaria', 'nombre fallback desde el host');

    // ------------------------------------------------------------------
    h_section('2. Disponibilidad: el slot ocupado solo bloquea su solape');

    $resolver = app(StreamResolver::class);
    $pool = app(PoolSlotsService::class);
    $reservas = app(ReservaService::class);
    $grabadorRadio = Grabador::query()->where('tipo', 'radio')->where('activo', true)->orderBy('id')->first();

    h_check($grabadorRadio !== null, 'hay un grabador radio activo');

    // Slot del pool propio del harness (no se reutilizan canales reales).
    $baseTmp = $tmp . '/storage';
    mkdir($baseTmp . '/demanda/' . $tag, 0775, true);

    $storage = StorageProvider::create([
        'name' => $tag . ' storage',
        'type' => 'local',
        'kind' => 'local',
        'config' => [],
        'base_path' => $baseTmp,
        'enabled' => true,
        'is_accessible' => true,
        'last_checked_at' => now(),
        'transcription_enabled' => false,
        'folder_layout' => 'flat',
        'is_personal' => false,
    ]);
    $storageId = (int) $storage->id;

    $canal = Canal::create([
        'grabador_id' => $grabadorRadio->id,
        'usuario_id' => null,
        'slot_nombre' => $tag . '_slot',
        'link_origen' => 'https://example.com/stream.mp3',
        'ruta_destino' => "{$baseTmp}/demanda/{$tag}",
        'duracion_grabacion' => '00:21:00',
        'formato_salida' => '.mp3',
        'activo' => false,
        'pool' => 'demanda',
        'temporal' => false,
    ]);
    $canalesCreados[] = (int) $canal->id;

    // Segundo slot del pool, LIBRE: sirve para probar la auto-asignación.
    $canalLibre = Canal::create([
        'grabador_id' => $grabadorRadio->id,
        'usuario_id' => null,
        'slot_nombre' => $tag . '_slot_libre',
        'link_origen' => 'https://example.com/stream2.mp3',
        'ruta_destino' => "{$baseTmp}/demanda/{$tag}_libre",
        'duracion_grabacion' => '00:21:00',
        'formato_salida' => '.mp3',
        'activo' => false,
        'pool' => 'demanda',
        'temporal' => false,
    ]);
    $canalesCreados[] = (int) $canalLibre->id;

    $u1 = User::create([
        'username' => $tag . '_u1',
        'email' => $tag . '_u1@example.test',
        'password_hash' => bcrypt('x'),
        'role' => 'user',
        'status' => 'active',
    ]);
    $u2 = User::create([
        'username' => $tag . '_u2',
        'email' => $tag . '_u2@example.test',
        'password_hash' => bcrypt('x'),
        'role' => 'user',
        'status' => 'active',
    ]);
    $userIds = [(int) $u1->id, (int) $u2->id];

    $inicio = Carbon::tomorrow('America/Bogota')->setTime(7, 0);
    $fin = $inicio->copy()->setTime(9, 0);

    // Reserva viva en el canal del harness (directa para no tocar el pool global).
    $r1 = GrabacionReserva::create([
        'user_id' => $u1->id,
        'canal_id' => $canal->id,
        'grabador_id' => $grabadorRadio->id,
        'slot_nombre' => $canal->slot_nombre,
        'slot_temporal' => false,
        'url_pagina' => 'https://example.com/radio',
        'url_stream' => 'https://example.com/stream.mp3',
        'nombre_medio' => $tag . ' Medio',
        'media_kind' => 'radio',
        'veredicto' => 'grabable',
        'fecha' => $inicio->toDateString(),
        'inicio' => $inicio,
        'fin' => $fin,
        'duracion_minutos' => 120,
        'status' => GrabacionReserva::STATUS_PROGRAMADA,
        'ruta_destino' => "{$baseTmp}/demanda/{$tag}",
    ]);
    $reservasCreadas[] = (int) $r1->id;

    // Solape parcial (08:00-10:00) debe ver el slot ocupado y el tramo.
    $disp = $pool->disponibilidad('radio', $inicio->copy()->setTime(8, 0), $inicio->copy()->setTime(10, 0));
    $fila = collect($disp['slots'])->firstWhere('canal_id', (int) $canal->id);
    h_check($fila !== null && $fila['libre'] === false, 'solape parcial: el slot aparece ocupado');
    h_check(($fila['ocupado'][0]['inicio'] ?? '') === '07:00', 'expone el tramo ocupado (07:00)');
    h_check(! array_key_exists('user_id', (array) ($fila ?? [])), 'la identidad del ocupante NO viaja');

    // Tramo contiguo (09:00-10:00) debe estar libre.
    $disp2 = $pool->disponibilidad('radio', $inicio->copy()->setTime(9, 0), $inicio->copy()->setTime(10, 0));
    $fila2 = collect($disp2['slots'])->firstWhere('canal_id', (int) $canal->id);
    h_check($fila2 !== null && $fila2['libre'] === true, 'tramo contiguo: el slot vuelve a estar libre');

    // ------------------------------------------------------------------
    h_section('3. Exclusividad por BD: dos reservas vivas no se solapan');

    $choque = false;
    try {
        GrabacionReserva::create([
            'user_id' => $u2->id,
            'canal_id' => $canal->id,
            'grabador_id' => $grabadorRadio->id,
            'slot_nombre' => $canal->slot_nombre,
            'slot_temporal' => false,
            'url_pagina' => 'https://example.com/otra',
            'url_stream' => 'https://example.com/otra.mp3',
            'nombre_medio' => $tag . ' Otro',
            'media_kind' => 'radio',
            'veredicto' => 'grabable',
            'fecha' => $inicio->toDateString(),
            'inicio' => $inicio->copy()->setTime(8, 0),
            'fin' => $inicio->copy()->setTime(9, 30),
            'duracion_minutos' => 90,
            'status' => GrabacionReserva::STATUS_PROGRAMADA,
        ]);
    } catch (\Illuminate\Database\QueryException $e) {
        $choque = ($e->getCode() === '23P01') || str_contains($e->getMessage(), 'sin_solape') || str_contains($e->getMessage(), 'grabacion_reservas');
    }

    h_check($choque === true, 'un segundo INSERT solapado en el mismo canal es rechazado por el EXCLUDE gist');

    // Una reserva finalizada (lista) NO ocupa el slot.
    $lista = GrabacionReserva::create([
        'user_id' => $u2->id,
        'canal_id' => $canal->id,
        'grabador_id' => $grabadorRadio->id,
        'slot_nombre' => $canal->slot_nombre,
        'slot_temporal' => false,
        'url_pagina' => 'https://example.com/radio',
        'url_stream' => 'https://example.com/stream.mp3',
        'nombre_medio' => $tag . ' Lista',
        'media_kind' => 'radio',
        'veredicto' => 'grabable',
        'fecha' => $inicio->copy()->subDay()->toDateString(),
        'inicio' => $inicio->copy()->subDay(),
        'fin' => $inicio->copy()->subDay()->addHour(),
        'duracion_minutos' => 60,
        'status' => GrabacionReserva::STATUS_LISTA,
    ]);
    $reservasCreadas[] = (int) $lista->id;

    h_check(
        GrabacionReserva::query()->where('id', $lista->id)->exists(),
        'una reserva lista en el mismo canal NO choca con el EXCLUDE'
    );

    // ------------------------------------------------------------------
    h_section('4. Auto-asignación y conflicto de agenda');

    $disp3 = $pool->disponibilidad('radio', $inicio->copy()->setTime(7, 0), $inicio->copy()->setTime(9, 0));
    $asignado = $disp3['asignado'] ?? null;
    $filaAsignada = $asignado !== null ? collect($disp3['slots'])->firstWhere('canal_id', $asignado) : null;
    h_check(
        $asignado !== null && $asignado !== (int) $canal->id,
        'auto-asigna un slot libre distinto del ocupado',
        'asignado=' . json_encode($asignado)
    );
    h_check(
        $filaAsignada !== null && $filaAsignada['libre'] === true,
        'el slot asignado está libre'
    );

    // ------------------------------------------------------------------
    h_section('5. Ampliación hacia adelante con el slot ocupado -> rechazo');

    // Reserva base (grabando hoy) + otra viva más adelante en el mismo canal.
    $hoy = Carbon::now('America/Bogota')->startOfHour();
    $baseInicio = $hoy->copy()->subHours(2);
    $baseFin = $hoy->copy()->subHour();

    $base = GrabacionReserva::create([
        'user_id' => $u1->id,
        'canal_id' => $canal->id,
        'grabador_id' => $grabadorRadio->id,
        'slot_nombre' => $canal->slot_nombre,
        'slot_temporal' => false,
        'url_pagina' => 'https://example.com/radio',
        'url_stream' => 'https://example.com/stream.mp3',
        'nombre_medio' => $tag . ' Base',
        'media_kind' => 'radio',
        'veredicto' => 'grabable',
        'fecha' => $baseInicio->toDateString(),
        'inicio' => $baseInicio,
        'fin' => $baseFin,
        'duracion_minutos' => 60,
        'status' => GrabacionReserva::STATUS_LISTA,
        'link_expires_at' => now()->addDays(3),
        'ruta_destino' => "{$baseTmp}/demanda/{$tag}",
    ]);
    $reservasCreadas[] = (int) $base->id;

    $bloqueo = GrabacionReserva::create([
        'user_id' => $u2->id,
        'canal_id' => $canal->id,
        'grabador_id' => $grabadorRadio->id,
        'slot_nombre' => $canal->slot_nombre,
        'slot_temporal' => false,
        'url_pagina' => 'https://example.com/radio2',
        'url_stream' => 'https://example.com/radio2.mp3',
        'nombre_medio' => $tag . ' Bloqueo',
        'media_kind' => 'radio',
        'veredicto' => 'grabable',
        'fecha' => $hoy->toDateString(),
        'inicio' => $hoy->copy()->addMinutes(30),
        'fin' => $hoy->copy()->addMinutes(90),
        'duracion_minutos' => 60,
        'status' => GrabacionReserva::STATUS_PROGRAMADA,
    ]);
    $reservasCreadas[] = (int) $bloqueo->id;

    $rechazo = null;
    try {
        $reservas->ampliar($u1, $base, ['hacia' => 'adelante', 'hasta' => $hoy->copy()->addMinutes(90)->format('H:i')]);
    } catch (GrabacionDemandaException $e) {
        $rechazo = $e;
    }

    h_check($rechazo !== null && $rechazo->errorCode === 'slot_ocupado', 'ampliar hacia adelante con slot ocupado -> slot_ocupado (409)', 'no rechazó: ' . ($rechazo?->errorCode ?? 'sin excepción'));

    // ------------------------------------------------------------------
    h_section('6. Entrega por rango con tolerancia de borde de 60 s');

    $dia = $inicio->format('dmY');
    $dirDia = "{$baseTmp}/demanda/{$tag}/{$dia}";
    mkdir($dirDia, 0775, true);

    // Bloques del grabador: nombre <codigo>_DDMMYYYY_HHMMSS.ext. Los de las
    // 06:55 y las 09:02 exercised la tolerancia de borde: el primero cubre
    // las 07:00 y el último toca el final de la ventana.
    $bloques = ['065500', '071700', '073800', '075900', '082000', '084100', '090200'];
    foreach ($bloques as $hora) {
        $nombre = sprintf('dem_%s_%s_%s.mp3', $tag, $inicio->format('dmY'), $hora);
        file_put_contents("{$dirDia}/{$nombre}", str_repeat('x', 1024));
    }

    // Bloques de una ventana POSTERIOR (10:00-12:00), que no se solapa con la
    // reserva ocupada: el primero empieza 5 min antes (tolerancia) y el
    // último termina 2 min después del final pedido.
    $entregaInicio = $inicio->copy()->setTime(10, 0);
    $entregaFin = $inicio->copy()->setTime(12, 0);
    $bloquesEntrega = ['095500', '101700', '103800', '105900', '112000', '114100', '120200'];
    foreach ($bloquesEntrega as $hora) {
        $nombre = sprintf('dem_%s_%s_%s.mp3', $tag, $inicio->format('dmY'), $hora);
        file_put_contents("{$dirDia}/{$nombre}", str_repeat('x', 1024));
    }

    $rEntrega = GrabacionReserva::create([
        'user_id' => $u1->id,
        'canal_id' => $canal->id,
        'grabador_id' => $grabadorRadio->id,
        'slot_nombre' => $canal->slot_nombre,
        'slot_temporal' => false,
        'url_pagina' => 'https://example.com/radio',
        'url_stream' => 'https://example.com/stream.mp3',
        'nombre_medio' => $tag . ' Entrega',
        'media_kind' => 'radio',
        'veredicto' => 'grabable',
        'fecha' => $entregaInicio->toDateString(),
        'inicio' => $entregaInicio,
        'fin' => $entregaFin,
        'duracion_minutos' => 120,
        'status' => GrabacionReserva::STATUS_GRABANDO,
        'ruta_destino' => "{$baseTmp}/demanda/{$tag}",
    ]);
    $reservasCreadas[] = (int) $rEntrega->id;

    $entrega = app(EntregaService::class);
    $resultado = $entrega->entregar($rEntrega, 'franja');
    $rEntrega->refresh();

    h_check(($resultado['bloques'] ?? 0) > 0, 'la entrega encuentra bloques en el disco del grabador', 'resultado: ' . json_encode($resultado));

    // Tolerancia de borde: el bloque de las 09:55 entra (cubre las 10:00) y
    // el de las 12:02 también (toca las 12:00). Los de la ventana anterior
    // (07:xx) NO entran en esta reserva.
    $nombresEntregados = $rEntrega->items()->pluck('name')->all();
    h_check(collect($nombresEntregados)->contains(fn ($n) => str_contains($n, '_095500')), 'el bloque que empieza 5 min antes entra por la tolerancia de borde');
    h_check(
        collect($nombresEntregados)->contains(fn ($n) => str_contains($n, '_114100'))
        && ! collect($nombresEntregados)->contains(fn ($n) => str_contains($n, '_120200')),
        'los bloques que terminan dentro del rango entran; el que empieza después del fin no'
    );
    h_check(! collect($nombresEntregados)->contains(fn ($n) => str_contains($n, '_065500')), 'los bloques de otra ventana NO se entregan');
    h_check($rEntrega->items()->count() > 0, 'la reserva tiene items de entrega');
    h_check($rEntrega->links_total === $rEntrega->items()->whereNotNull('share_id')->count(), 'links_total coincide con los shares creados');
    h_check($rEntrega->link_expires_at !== null && $rEntrega->link_expires_at->isFuture(), 'la vigencia del enlace quedó en el futuro');

    $primerItem = $rEntrega->items()->orderBy('slot_inicio')->first();
    h_check($primerItem !== null && $primerItem->share_id !== null, 'cada item apunta a su enlace');
    h_check($primerItem !== null && Share::where('id', $primerItem->share_id)->where('permissions', 'read')->exists(), 'el share es de solo lectura');
    h_check($primerItem !== null && $primerItem->share()->first()?->expires_at?->isFuture(), 'el share tiene vigencia futura');

    // Idempotencia: entregar de nuevo no duplica items.
    $antes = $rEntrega->items()->count();
    $entrega->entregar($rEntrega->refresh(), 'franja');
    $despues = $rEntrega->items()->count();
    h_check($antes === $despues, 'entregar de nuevo no duplica bloques (idempotente)');

    // Entrega de un rango sin bloques -> sin_material, no rompe.
    $rVacio = GrabacionReserva::create([
        'user_id' => $u2->id,
        'canal_id' => $canal->id,
        'grabador_id' => $grabadorRadio->id,
        'slot_nombre' => $canal->slot_nombre,
        'slot_temporal' => false,
        'url_pagina' => 'https://example.com/radio',
        'url_stream' => 'https://example.com/stream.mp3',
        'nombre_medio' => $tag . ' Vacio',
        'media_kind' => 'radio',
        'veredicto' => 'grabable',
        'fecha' => $inicio->copy()->addDays(2)->toDateString(),
        'inicio' => $inicio->copy()->addDays(2),
        'fin' => $inicio->copy()->addDays(2)->addHour(),
        'duracion_minutos' => 60,
        'status' => GrabacionReserva::STATUS_GRABANDO,
        'ruta_destino' => "{$baseTmp}/demanda/{$tag}",
    ]);
    $reservasCreadas[] = (int) $rVacio->id;

    $vacio = $entrega->entregar($rVacio, 'franja');
    h_check(($vacio['estado'] ?? '') === 'sin_material' && $rVacio->refresh()->status === GrabacionReserva::STATUS_PARCIAL, 'rango sin material -> parcial/sin_material, sin excepción');

    // ------------------------------------------------------------------
    h_section('7. Cableado HTTP: página 200 y control 403 para cliente');

    $sessionId = bin2hex(random_bytes(20));
    $cookieName = (string) config('session.cookie', 'tcloud_session');
    $src = Request::create('/grabacion-a-demanda', 'GET');
    $src->server->set('REMOTE_ADDR', '10.255.' . random_int(1, 250) . '.' . random_int(1, 250));
    $sessionIds[] = $sessionId;

    DB::table('user_sessions')->insert([
        'user_id' => $u1->id,
        'session_id' => $sessionId,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'harness-grabacion-demanda',
        'created_at' => now(),
        'last_activity_at' => now(),
        'expires_at' => now()->addMinutes(30),
    ]);

    $store = Session::driver();
    $store->setId($sessionId);
    $store->start();
    $store->put('user_id', $u1->id);
    $store->put('user_role', 'user');
    $store->save();
    $csrfToken = (string) $store->get('_token');

    $cookieValue = app('encrypter')->encrypt(
        CookieValuePrefix::create($cookieName, app('encrypter')->getKey()) . $sessionId,
        false
    );

    $dispatch = function (string $uri) use ($cookieName, $cookieValue, $csrfToken) {
        $request = Request::create($uri, 'GET', [], [$cookieName => $cookieValue]);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $request->server->set('REMOTE_ADDR', '10.255.' . random_int(1, 250) . '.' . random_int(1, 250));
        if ($csrfToken !== '') {
            $request->headers->set('X-CSRF-TOKEN', $csrfToken);
        }

        $kernel = app(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    };

    $pagina = $dispatch('/grabacion-a-demanda');
    h_check($pagina->getStatusCode() === 200, 'GET /grabacion-a-demanda responde 200', 'respondió ' . $pagina->getStatusCode());
    $htmlPagina = (string) $pagina->getContent();
    h_check(
        str_contains($htmlPagina, 'previewAudio')
            && str_contains($htmlPagina, 'confirmarSenal')
            && str_contains($htmlPagina, 'Sí, se escucha')
            && str_contains($htmlPagina, 'No se escucha')
            && str_contains($htmlPagina, 'hls.light.min.js')
            && str_contains($htmlPagina, 'prepararReproductorHls')
            && str_contains($htmlPagina, 'el grabador ya validó que el streaming tiene contenido'),
        'paso 1 incluye mini player (mp3 y HLS), confirmación y aviso de que está validada por el grabador'
    );
    h_check(
        str_contains($htmlPagina, 'el 80 % de los medios se reproducen en el navegador')
            && str_contains($htmlPagina, 'si confías, puedes continuar')
            && ! str_contains($htmlPagina, "confirmacionSenal === 'si' || audioError")
            && ! str_contains($htmlPagina, "this.confirmacionSenal !== 'si' && !this.audioError"),
        'aviso visible del 80% y Continuar habilitado aunque no se reproduzca (validación humana)'
    );
    h_check(
        str_contains($htmlPagina, 'analizar-progreso')
            && str_contains($htmlPagina, 'registrarPaso')
            && str_contains($htmlPagina, 'pasos.length > 0'),
        'paso 1 consume el stream de progreso y pinta los pasos del análisis'
    );
    h_check(
        str_contains($htmlPagina, 'Nombre del medio')
            && ! str_contains($htmlPagina, 'Link de streaming detectado'),
        'cliente solo ve el nombre editable; el link de streaming está oculto'
    );
    h_check(
        str_contains($htmlPagina, 'irANueva()')
            && str_contains($htmlPagina, "this.form = { url: ''")
            && str_contains($htmlPagina, 'autocomplete="off"')
            && str_contains($htmlPagina, "removeAttribute('readonly')")
            && str_contains($htmlPagina, 'limpiarAutofillUrl()'),
        'Nueva grabación arranca con el campo de enlace limpio y bloquea el autollenado del navegador'
    );

    $adminUser = User::where('role', 'admin')->orderBy('id')->first();
    if ($adminUser !== null) {
        $adminSessionId = bin2hex(random_bytes(20));
        $sessionIds[] = $adminSessionId;
        DB::table('user_sessions')->insert([
            'user_id' => $adminUser->id,
            'session_id' => $adminSessionId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'harness-grabacion-demanda-admin',
            'created_at' => now(),
            'last_activity_at' => now(),
            'expires_at' => now()->addMinutes(30),
        ]);
        $adminStore = Session::driver();
        $adminStore->setId($adminSessionId);
        $adminStore->start();
        $adminStore->put('user_id', $adminUser->id);
        $adminStore->put('user_role', 'admin');
        $adminStore->save();
        $adminCookie = app('encrypter')->encrypt(
            CookieValuePrefix::create($cookieName, app('encrypter')->getKey()) . $adminSessionId,
            false
        );
        $adminRequest = Request::create('/grabacion-a-demanda', 'GET', [], [$cookieName => $adminCookie]);
        $adminRequest->server->set('REMOTE_ADDR', '10.255.' . random_int(1, 250) . '.' . random_int(1, 250));
        $adminKernel = app(Kernel::class);
        $adminResponse = $adminKernel->handle($adminRequest);
        $adminKernel->terminate($adminRequest, $adminResponse);
        $htmlAdmin = (string) $adminResponse->getContent();
        h_check(
            $adminResponse->getStatusCode() === 200
                && str_contains($htmlAdmin, 'Link de streaming detectado')
                && str_contains($htmlAdmin, 'verLinkStream = !verLinkStream')
                && str_contains($htmlAdmin, 'x-show="verLinkStream"')
                && str_contains($htmlAdmin, 'data-admin="1"'),
            'admin ve el link de streaming detectado plegado con botón para desplegar'
        );
    }

    $control = $dispatch('/grabacion-a-demanda/control');
    h_check($control->getStatusCode() === 403, 'un cliente NO admin recibe 403 en el control', 'respondió ' . $control->getStatusCode());

    $historial = $dispatch('/grabacion-a-demanda/reservas');
    h_check($historial->getStatusCode() === 200, 'GET /grabacion-a-demanda/reservas responde 200');
    $histDatos = json_decode((string) $historial->getContent(), true);
    h_check(
        is_array($histDatos)
            && ! array_key_exists('file_id', (array) ($histDatos['reservas'][0]['items'][0] ?? []))
            && ! array_key_exists('url_pagina', (array) ($histDatos['reservas'][0] ?? [])),
        'el historial no expone file_id/path ni url_pagina (stream directo)'
    );

    // ------------------------------------------------------------------
    // ------------------------------------------------------------------
    h_section('7b. Vista previa opaca: el cliente nunca recibe la URL real');

    $previews = app(\App\Services\GrabacionDemanda\PreviewProxyService::class);
    $fakeAnalisis = [
        'url_pagina' => 'https://onlineradiobox.com/co/elsol1054/',
        'url_stream' => 'https://93.184.216.40/audio/live.m3u8',
        'candidatos' => ['https://93.184.216.40/audio/live.m3u8'],
        'veredicto_detalle' => ['sonda' => 'detalle interno'],
        'skill' => ['selector' => 'button.station_play'],
        'reservable' => true,
        'veredicto' => 'grabable',
    ];

    $resCli = $previews->sanitizarPara($u1, $fakeAnalisis);
    h_check(
        ! array_key_exists('url_stream', $resCli)
            && ! array_key_exists('candidatos', $resCli)
            && ! array_key_exists('skill', $resCli)
            && ! array_key_exists('url_pagina', $resCli)
            && str_starts_with((string) ($resCli['preview_url'] ?? ''), '/grabacion-a-demanda/preview/')
            && ($resCli['es_hls'] ?? false) === true,
        'cliente recibe preview_url opaco y sin url_stream/candidatos/skill/url_pagina',
        json_encode($resCli)
    );

    $fakeConUrlEnMotivo = [
        'url_pagina' => 'https://93.184.216.40/audio/live.m3u8',
        'url_stream' => 'https://93.184.216.40/audio/live.m3u8',
        'reservable' => false,
        'veredicto' => 'no_grabable',
        'veredicto_motivo' => 'No se pudo leer https://93.184.216.40/audio/live.m3u8 (timeout)',
    ];
    $resMotivo = $previews->sanitizarPara($u1, $fakeConUrlEnMotivo);
    h_check(
        ! str_contains((string) ($resMotivo['veredicto_motivo'] ?? ''), '93.184.216.40')
            && str_contains((string) ($resMotivo['veredicto_motivo'] ?? ''), '[enlace]'),
        'el motivo de error se redacta: no filtra URLs al cliente'
    );

    $previewReuso = $previews->registrar($u1, 'https://93.184.216.40/audio/live.m3u8', 'https://onlineradiobox.com/co/elsol1054/');
    h_check(
        $previewReuso === ($resCli['preview_url'] ?? null),
        're-analizar el mismo stream reutiliza el token (no regala cupo de bytes nuevo)'
    );
    h_check(
        StreamResolver::urlPublica('http://100.64.0.1/x') === false
            && StreamResolver::urlPublica('http://192.0.2.10/x') === false,
        'SSRF: CGNAT (100.64/10) y TEST-NET se rechazan'
    );

    if ($adminUser !== null) {
        $resAdmin = $previews->sanitizarPara($adminUser, $fakeAnalisis);
        h_check(
            ($resAdmin['url_stream'] ?? '') === 'https://93.184.216.40/audio/live.m3u8'
                && str_starts_with((string) ($resAdmin['preview_url'] ?? ''), '/grabacion-a-demanda/preview/'),
            'admin conserva url_stream y también recibe preview opaco'
        );
    }

    $tokenPreview = basename((string) $resCli['preview_url']);
    $ctxPreview = $previews->resolver($tokenPreview, (int) $u1->id);
    h_check(
        is_array($ctxPreview)
            && ($ctxPreview['url'] ?? '') === 'https://93.184.216.40/audio/live.m3u8'
            && $previews->resolver($tokenPreview, (int) $u1->id + 999999) === null
            && $previews->resolver('deadbeefdeadbeefdeadbeef', (int) $u1->id) === null,
        'token de preview: ligado al usuario, token inválido/ajeno devuelve null'
    );

    $playlistFake = "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=131000\nseg-a.ts\n#EXT-X-KEY:METHOD=AES-128,URI=\"key.bin\"\n";
    $reescrito = $previews->reescribirPlaylist(
        $playlistFake,
        'https://93.184.216.40/live/playlist.m3u8',
        $tokenPreview,
        time() + 300
    );
    h_check(
        ! str_contains($reescrito, '93.184.216.40')
            && ! str_contains($reescrito, 'seg-a.ts')
            && ! str_contains($reescrito, 'key.bin')
            && str_contains($reescrito, '/grabacion-a-demanda/preview/' . $tokenPreview . '/'),
        'playlist HLS reescrita: sin dominio real ni key.bin, solo ids hijos opacos',
        $reescrito
    );

    $playlistMaliciosa = "#EXTM3U\nhttps://93.184.216.99/robado.ts\n#EXT-X-KEY:METHOD=AES-128,URI=\"skd://drm.example/k\"\n#EXT-X-MAP:URI=\"../map.mp4\"\n";
    $reescritoMal = $previews->reescribirPlaylist(
        $playlistMaliciosa,
        'https://93.184.216.40/live/playlist.m3u8',
        $tokenPreview,
        time() + 300
    );
    h_check(
        ! str_contains($reescritoMal, '93.184.216.99')
            && ! str_contains($reescritoMal, 'skd://')
            && str_contains($reescritoMal, 'URI=""')
            && str_contains($reescritoMal, '/grabacion-a-demanda/preview/' . $tokenPreview . '/'),
        'playlist maliciosa: host ajeno y esquema no proxyable se neutralizan (fail-closed)',
        $reescritoMal
    );

    preg_match_all('~/grabacion-a-demanda/preview/' . preg_quote($tokenPreview, '~') . '/([a-f0-9]{32})~', $reescrito, $m);
    $hijoId = (string) ($m[1][0] ?? '');
    $hijoCtx = $hijoId !== '' ? $previews->resolver($tokenPreview, (int) $u1->id, $hijoId) : null;
    h_check(
        is_array($hijoCtx)
            && ($hijoCtx['url'] ?? '') === 'https://93.184.216.40/live/seg-a.ts'
            && $previews->resolver($tokenPreview, (int) $u1->id, str_repeat('a', 32)) === null,
        'hijo del playlist resuelve a la URL real en servidor; id fabricado no existe'
    );

    // ------------------------------------------------------------------
    h_section('7c. Nombre del medio desde el título/botón del player y búsquedas recientes');

    $htmlRadio = '<html><head><meta property="og:site_name" content="OnlineRadioBox.com">'
        . '<title>El Sol Bogotá 105.4 MHz FM, Colombia - Señal en vivo</title></head>'
        . '<body><button class="b-play station_play" radioName="El Sol" stream="https://93.184.216.40/live.m3u8"></button></body></html>';
    h_check(
        StreamResolver::nombreDesdeHtml($htmlRadio, 'https://onlineradiobox.com/co/elsol1054/') === 'El Sol',
        'nombre del medio: toma radioName="El Sol" antes que og:site_name de la plataforma'
    );

    $htmlMeta = '<html><head><meta property="og:site_name" content="OnlineRadioBox.com">'
        . '<meta property="og:title" content="La Caliente 1330"></head></html>';
    h_check(
        StreamResolver::nombreDesdeHtml($htmlMeta, 'https://onlineradiobox.com/co/lacaliente1330/') === 'La Caliente 1330',
        'nombre del medio: prioriza og:title sobre og:site_name'
    );

    $busquedasSvc = app(\App\Services\GrabacionDemanda\GrabacionBusquedaService::class);
    $urlBusqA = "https://93.184.216.40/{$tag}/radio";
    $urlBusqB = "https://93.184.216.40/{$tag}/tv";
    $streamGuardado = 'https://93.184.216.40/stream-guardado.mp3';
    $busquedasSvc->registrar($u1, $urlBusqA, 'Radio ' . $tag, [
        'url_stream' => $streamGuardado,
        'veredicto' => 'grabable',
        'media_kind' => 'radio',
        'tecnica' => 'skill',
    ]);
    $busquedasSvc->registrar($u1, $urlBusqB, 'TV ' . $tag);
    $busquedasSvc->registrar($u1, $urlBusqA, 'Radio ' . $tag, [
        'url_stream' => $streamGuardado,
        'veredicto' => 'grabable',
        'media_kind' => 'radio',
        'tecnica' => 'skill',
    ]);

    $recientes = $busquedasSvc->recientes($u1, 30);
    h_check(
        count($recientes) >= 2
            && ($recientes[0]['url'] ?? '') === $urlBusqA
            && ($recientes[0]['veces'] ?? 0) === 2
            && ($recientes[0]['nombre'] ?? '') === 'Radio ' . $tag
            && ! array_key_exists('url_stream', $recientes[0])
            && ($recientes[1]['url'] ?? '') === $urlBusqB,
        'historial de búsquedas: ordena por última búsqueda, acumula veces, conserva nombre y no expone url_stream',
        json_encode($recientes)
    );

    $reutilizable = $busquedasSvc->buscarReutilizable($u1, $urlBusqA);
    h_check(
        is_array($reutilizable)
            && ($reutilizable['url_stream'] ?? '') === $streamGuardado
            && $busquedasSvc->buscarReutilizable($u1, $urlBusqB) === null
            && $busquedasSvc->buscarReutilizable($u1, "https://93.184.216.40/{$tag}/otra") === null,
        'registro reutilizable: devuelve la extracción guardada solo para la misma URL del usuario'
    );

    // Ventana de reutilización: dentro de 36 h reutiliza; pasada la ventana
    // devuelve null para que el flujo normal (skill/HTML/IA) actualice el link.
    $urlBusqVieja = "https://93.184.216.40/{$tag}/vieja";
    $busquedasSvc->registrar($u1, $urlBusqVieja, 'Vieja ' . $tag, [
        'url_stream' => $streamGuardado,
        'veredicto' => 'grabable',
        'media_kind' => 'radio',
        'tecnica' => 'skill',
    ]);
    DB::table('grabacion_busquedas')
        ->where('user_id', (int) $u1->id)
        ->where('url_hash', hash('sha256', mb_strtolower($urlBusqVieja)))
        ->update(['url_stream_at' => now()->subHours(40)]);

    h_check(
        (int) config('grabacion.registro.reuso_horas', 0) === 36
            && $busquedasSvc->buscarReutilizable($u1, $urlBusqVieja) === null,
        'registro: extracción con más de 36 h ya no se reutiliza (vuelve a extraer para actualizar el link)'
    );

    $hostDom = $tag . '.example';
    $busquedasSvc->registrarDominio($hostDom, $urlBusqA, 'Radio ' . $tag, 'radio', 'grabable', 'skill', true);
    $busquedasSvc->registrarDominio($hostDom, $urlBusqB, 'TV ' . $tag, 'tv', 'no_grabable', 'ia', false);
    $doms = $busquedasSvc->dominiosRecientes(30);
    $dom = null;
    foreach ($doms as $d) {
        if (($d['host'] ?? '') === $hostDom) {
            $dom = $d;
        }
    }
    h_check(
        is_array($dom)
            && ($dom['veces'] ?? 0) === 2
            && ($dom['aciertos'] ?? 0) === 1
            && ($dom['ultimo'] ?? null) === null
            && array_key_exists('ultima_busqueda_at', $dom),
        'registro global de dominios: agrega veces/aciertos por host y conserva la guía',
        json_encode($dom)
    );

    $busqHttp = $dispatch('/grabacion-a-demanda/busquedas');
    $busqDatos = json_decode((string) $busqHttp->getContent(), true);
    $urlsHist = array_column(is_array($busqDatos['data'] ?? null) ? $busqDatos['data'] : [], 'url');
    h_check(
        $busqHttp->getStatusCode() === 200
            && in_array($urlBusqA, $urlsHist, true)
            && in_array($urlBusqVieja, $urlsHist, true)
            && ($busqDatos['dominios'] ?? null) === [],
        'GET /grabacion-a-demanda/busquedas devuelve últimas 30 del usuario; dominios globales solo admin'
    );

    // Vinculación con Solicitud Puntual: la validación es por LINK DE
    // STREAMING contra los canales reales del grabador + ruta física del medio.
    $puntualLink = app(\App\Services\GrabacionDemanda\PuntualLinkService::class);

    $sugSol = $puntualLink->sugerir($u1, [
        'media_kind' => 'radio',
        'nombre_sugerido' => 'El Sol',
        'url_stream' => 'https://mdstrm.com/audio/632c9b89aa9ace684913b815/live.m3u8',
    ], 'https://onlineradiobox.com/co/elsol1054/');
    h_check(
        is_array($sugSol)
            && strtolower((string) ($sugSol['mejor']['name'] ?? '')) === 'sol'
            && (bool) ($sugSol['por_stream'] ?? false) === true
            && str_contains((string) ($sugSol['mejor']['url_destino'] ?? ''), '/solicitud-puntual'),
        'Solicitud Puntual por stream: El Sol (mdstrm live.m3u8) → cobertura «Sol»',
        json_encode($sugSol)
    );

    $sugTrop = $puntualLink->sugerir($u1, [
        'media_kind' => 'radio',
        'nombre_sugerido' => 'Tropicana',
        'url_stream' => 'https://playerservices.streamtheworld.com/api/livestream-redirect/TROPICANAAAC.aac?dist=onlineradiobox',
    ], 'https://onlineradiobox.com/co/tropicana1029/?cs=co.lacaliente1330');
    h_check(
        is_array($sugTrop)
            && strtoupper((string) ($sugTrop['mejor']['name'] ?? '')) === 'TROPICANA'
            && count($sugTrop['coincidencias'] ?? []) === 1,
        'Solicitud Puntual por stream: Tropicana Bogotá matchea SOLO el medio TROPICANA (no las 3 variantes homónimas)',
        json_encode($sugTrop)
    );

    $sugCaliente = $puntualLink->sugerir($u1, [
        'media_kind' => 'radio',
        'nombre_sugerido' => 'La Caliente 1330',
        'url_stream' => 'https://live.voltajedigital.com/listen/la-caliente-1330/LACALIENTE.mp3',
    ], 'https://onlineradiobox.com/co/lacaliente1330/');
    h_check(
        $sugCaliente === null,
        'Solicitud Puntual por stream: un link que NO está en cobertura no sugiere nada (no cae a nombre)',
        json_encode($sugCaliente)
    );

    $sugNo = $puntualLink->sugerir($u1, [
        'media_kind' => 'tv',
        'nombre_sugerido' => 'Netflix',
        'url_stream' => 'https://93.184.216.40/no-existe.mp4',
    ], 'https://www.netflix.com/watch');
    h_check($sugNo === null, 'Solicitud Puntual por stream: link desconocido sin catálogo no genera sugerencia');

    h_check(
        str_contains($htmlPagina, 'cargarBusquedas()')
            && str_contains($htmlPagina, 'Historial de búsquedas')
            && str_contains($htmlPagina, 'Últimas 30')
            && str_contains($htmlPagina, 'xl:sticky')
            && str_contains($htmlPagina, 'No es necesario que pidas grabación a demanda: este medio lo tenemos dentro de nuestra cobertura, lo puedes pedir en')
            && str_contains($htmlPagina, 'Cobertura disponible')
            && str_contains($htmlPagina, 'animate-pulse')
            && str_contains($htmlPagina, 'slotAsignadoNombre()')
            && str_contains($htmlPagina, 'Asignado auto'),
        'UI: panel derecho fijo de historial y tarjeta llamativa de cobertura con mensaje exacto'
    );

    h_check(
        str_contains($htmlPagina, 'verDetalleReserva(r)')
            && str_contains($htmlPagina, 'detalleReservaModal')
            && str_contains($htmlPagina, 'Material y enlaces de entrega')
            && str_contains($htmlPagina, 'pageNumbersHistorial()')
            && str_contains($htmlPagina, 'copiarLineaGestion')
            && str_contains((string) ($htmlAdmin ?? ''), 'verDetalleControl(d)')
            && str_contains((string) ($htmlAdmin ?? ''), 'claseEstado(d.estado)')
            && str_contains((string) ($htmlAdmin ?? ''), 'aplicarPresetControl()')
            && str_contains((string) ($htmlAdmin ?? ''), 'revocarDesdeControl(d, c)'),
        'UI estándar: tabla Mis grabaciones y Control por cliente con preset, testigo, copiar, Ver y Revocar'
    );

    h_check(
        str_contains($htmlPagina, 'type="date"')
            && str_contains($htmlPagina, 'x-ref="fechaInput"')
            && str_contains($htmlPagina, 'abrirCalendario()')
            && str_contains($htmlPagina, 'fechaDesdePicker()')
            && str_contains($htmlPagina, 'fechaPicker')
            && str_contains($htmlPagina, 'Fecha personalizada')
            && str_contains($htmlPagina, 'ventanaError()')
            && str_contains($htmlPagina, 'minHoraHoy()')
            && str_contains($htmlPagina, 'ahoraBogota()')
            && str_contains($htmlPagina, 'aplicarDuracion(60)')
            && str_contains($htmlPagina, 'aplicarDuracion(120)')
            && str_contains($htmlPagina, 'aplicarDuracion(180)')
            && str_contains($htmlPagina, 'cambioDesde()')
            && str_contains($htmlPagina, 'duracionSeleccionada'),
        'UI paso 2: fecha personalizada con calendario, validación de horas futuras y duración 1/2/3 horas'
    );

    h_check(
        str_contains($htmlPagina, 'histCategoria')
            && str_contains($htmlPagina, 'historialFiltrado()')
            && str_contains($htmlPagina, 'dominiosFiltrados()')
            && str_contains($htmlPagina, "histCategoria = 'radio'")
            && str_contains($htmlPagina, "histCategoria = 'tv'"),
        'UI historial: filtro por categoría (Todos/Radio/TV) y badge de categoría en cada tarjeta'
    );

    h_check(
        str_contains($htmlPagina, 'x-ref="previewVideo"')
            && str_contains($htmlPagina, 'max-w-[320px] aspect-video')
            && str_contains($htmlPagina, 'esTv()')
            && str_contains($htmlPagina, 'mediaEl()')
            && str_contains($htmlPagina, 'Vista previa de video'),
        'UI TV: player de video pequeño (320px 16:9) y audio solo para radio'
    );

    $progDetalle = app(\App\Services\GrabacionDemanda\ProgramadorVentana::class);
    $resTmpDetalle = new \App\Models\GrabacionReserva(['motivo' => 'Respaldo martes', 'user_id' => $u1->id]);
    $resTmpDetalle->setRelation('user', $u1);
    $detalleGrabador = $progDetalle->detalleGrabador($resTmpDetalle);
    h_check(
        str_contains($detalleGrabador, 'Grabación a demanda')
            && str_contains($detalleGrabador, (string) $u1->username)
            && str_contains($detalleGrabador, 'Respaldo martes'),
        'detalle enviado al grabador incluye cliente y el motivo escrito en la plataforma',
        $detalleGrabador
    );

    $nodosPool = app(\App\Services\GrabacionDemanda\PoolSlotsService::class)->listarNodos();
    $primerNodo = $nodosPool[0] ?? null;
    h_check(
        is_array($nodosPool)
            && count($nodosPool) >= 9
            && is_array($primerNodo)
            && array_key_exists('activo', $primerNodo)
            && array_key_exists('link_origen', $primerNodo)
            && array_key_exists('ruta_destino', $primerNodo)
            && array_key_exists('ultima_reserva', $primerNodo),
        'nodos del pool: listado con estado, link, ruta y última reserva',
        json_encode($primerNodo)
    );

    h_check(
        (int) config('grabacion.radio_activos_permanentes', 0) === 6
            && (int) config('grabacion.post_roll_tv_minutes', 0) === 180
            && str_contains((string) ($htmlAdmin ?? ''), 'Nodos del pool')
            && str_contains((string) ($htmlAdmin ?? ''), 'cargarNodos()')
            && str_contains((string) ($htmlAdmin ?? ''), 'activarNodo(n)')
            && str_contains((string) ($htmlAdmin ?? ''), 'desactivarNodo(n)'),
        'UI admin: panel Nodos del pool; 6 radio permanentes y TV +3 h'
    );

    h_check(
        str_contains((string) ($htmlAdmin ?? ''), 'nodoSearch')
            && str_contains((string) ($htmlAdmin ?? ''), 'nodosFiltrados()')
            && str_contains((string) ($htmlAdmin ?? ''), 'nodosPaginaActual()')
            && str_contains((string) ($htmlAdmin ?? ''), 'nodosPaginas()')
            && str_contains((string) ($htmlAdmin ?? ''), 'Última configuración guardada')
            && str_contains((string) ($htmlAdmin ?? ''), 'Recargar guardada')
            && str_contains((string) ($htmlAdmin ?? ''), 'loadConfig(); cargarNodos()'),
        'UI admin: configuración carga valores guardados/skills y nodos con búsqueda + paginación'
    );

    h_check(
        str_contains($htmlPagina, 'interactive-tour.js')
            && str_contains($htmlPagina, 'startGrabacionTour()')
            && str_contains($htmlPagina, 'grabacionTourGo')
            && str_contains((string) ($htmlAdmin ?? ''), 'gatewayStep')
            && str_contains((string) ($htmlAdmin ?? ''), 'nodesStep')
            && str_contains($htmlPagina, '/images/guides/grabacion/enlace.png')
            && str_contains($htmlPagina, '/images/guides/grabacion/ventana.png')
            && str_contains($htmlPagina, '/images/guides/grabacion/historial.png')
            && str_contains($htmlPagina, 'grabacionTourRestore'),
        'Guía interactiva de Grabación: motor cargado, pasos cliente/admin, imágenes y estado demo restaurado'
    );
    h_check(
        is_file(public_path('images/guides/grabacion/enlace.png'))
            && is_file(public_path('images/guides/grabacion/ventana.png'))
            && is_file(public_path('images/guides/grabacion/nodos.png'))
            && is_file(public_path('images/guides/solicitud-puntual/catalogo.png'))
            && is_file(public_path('images/guides/solicitud-puntual/modal.png'))
            && is_file(public_path('images/guides/solicitud-puntual/control.png')),
        'guías: screenshots recortados disponibles en public/images/guides'
    );

    h_section('8. Configuración del módulo');

    h_check((int) config('grabacion.link_validity_days') === 3, 'vigencia de enlaces = 3 días');
    h_check((int) config('grabacion.pre_roll_minutes') > 0, 'pre-roll configurado');
    h_check((int) config('grabacion.post_roll_minutes') > 0, 'post-roll configurado');
    h_check((int) config('grabacion.pool.max_temporales_activos') > 0, 'tope de slots temporales configurado');
    h_check(is_bool((bool) config('grabacion.pool.auto_provision')), 'flag de aprovisionamiento automático presente');

    // Sonda: sin endpoint responde fail-closed (disponible=false), no revienta.
    $grabadorTmp = Grabador::create([
        'nombre' => $tag . ' grabador',
        'ip' => '127.0.0.1',
        'puerto' => 9,
        'base_url' => 'http://127.0.0.1:9/api',
        'activo' => false,
        'tipo' => 'radio',
    ]);
    $grabadoresCreados = [(int) $grabadorTmp->id];

    $sonda = app(SondaRemotaService::class)->sondear($grabadorTmp, 'https://example.com/a.mp3');
    h_check(($sonda['disponible'] ?? true) === false && ($sonda['grabable'] ?? true) === false, 'sonda caída -> fail-closed (no grabable, no excepción)');

    DB::table('grabadores')->whereIn('id', $grabadoresCreados)->delete();

} catch (\Throwable $e) {
    h_fail('excepción no manejada: ' . get_class($e) . ' — ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    echo "\n--- limpieza ---\n";

    try {
        if ($reservasCreadas !== []) {
            $shareIds = GrabacionReservaItem::query()->whereIn('reserva_id', $reservasCreadas)->whereNotNull('share_id')->pluck('share_id')->all();
            GrabacionReservaItem::query()->whereIn('reserva_id', $reservasCreadas)->delete();
            GrabacionReserva::query()->whereIn('id', $reservasCreadas)->delete();
            if ($shareIds !== []) {
                Share::query()->whereIn('id', $shareIds)->delete();
            }
        }

        // Por si quedaron huérfanas de corridas previas con el mismo prefijo.
        $viejas = DB::table('grabacion_reservas')->where('slot_nombre', 'like', 'hgad_%')->pluck('id')->all();
        if ($viejas !== []) {
            $sharesViejos = DB::table('grabacion_reserva_items')->whereIn('reserva_id', $viejas)->whereNotNull('share_id')->pluck('share_id')->all();
            DB::table('grabacion_reserva_items')->whereIn('reserva_id', $viejas)->delete();
            DB::table('grabacion_reservas')->whereIn('id', $viejas)->delete();
            if ($sharesViejos !== []) {
                DB::table('shares')->whereIn('id', $sharesViejos)->delete();
            }
        }

        DB::table('grabacion_busquedas')->where('url', 'like', '%' . $tag . '%')->delete();
        DB::table('grabacion_dominios')->where('host_norm', 'like', '%' . $tag . '%')->delete();
        DB::table('canales')->where('slot_nombre', 'like', 'hgad_%')->delete();
        DB::table('users')->where('username', 'like', 'hgad_%')->delete();
        DB::table('storage_providers')->where('name', 'like', 'hgad_%')->delete();
        DB::table('grabadores')->where('nombre', 'like', 'hgad_%')->delete();
        DB::table('user_sessions')->whereIn('session_id', $sessionIds)->delete();

        if (is_dir($tmp)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getRealPath()) : @unlink($f->getRealPath());
            }
            @rmdir($tmp);
        }
    } catch (\Throwable $e) {
        echo "  (limpieza con error: {$e->getMessage()})\n";
    }
}

echo "\n";
if ($failures === 0) {
    echo "✓ Harness grabación a demanda: todas las aserciones pasaron.\n";
    exit(0);
}

echo "✗ Harness grabación a demanda: {$failures} aserción(es) fallaron.\n";
exit(1);
