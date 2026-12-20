<?php
/**
 * Harness de regresión del change `extraer-link-puntuales`.
 *
 * Valida contra PostgreSQL/Redis reales y con la sonda/navegador stubbeados:
 *   1. La vista Editar Canal muestra el campo paralelo y conserva Link de Origen.
 *   2. Autorización: dueño/admin pasan; un usuario ajeno recibe 403.
 *   3. Stream directo: se resuelve sin descargar HTML, con la sonda del grabador
 *      del canal, sin llamar a IA y sin persistir el canal.
 *   4. Página con og:audio: capa determinista devuelve el stream.
 *   5. Skill activo: resuelve con tecnica=skill y CERO llamadas al gateway.
 *   6. Error: emite error legible sin romper; no ensucia grabacion_busquedas.
 *
 * Fixtures: tag `hpel_<8hex>`. Limpieza en el `finally`.
 *
 * Uso:
 *   cd app && php tests/harness_puntual_extraer_link.php
 */

require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Canal;
use App\Models\Grabador;
use App\Models\User;
use App\Services\GrabacionDemanda\Ia\BrowserStrategy;
use App\Services\GrabacionDemanda\Ia\SkillRepository;
use App\Services\GrabacionDemanda\SondaRemotaService;
use App\Services\GrabacionDemanda\StreamResolver;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Session;

$tag = 'hpel_' . substr(bin2hex(random_bytes(4)), 0, 8);
$failures = 0;

function h_ok(string $m): void { echo "  ✓ $m\n"; }
function h_fail(string $m): void { echo "  ✗ $m\n"; $GLOBALS['failures']++; }
function h_section(string $m): void { echo "\n=== {$m} ===\n"; }
function h_check(bool $c, string $ok, string $fail = ''): void
{
    $c ? h_ok($ok) : h_fail($fail ?: $ok);
}

/** Http::fake acumula stubs; cada sección parte de una fábrica fresca. */
function h_http_fake(callable|array $stubs): void
{
    Http::swap(new HttpFactory());
    Http::fake($stubs);
}

function h_http_reset(): void
{
    Http::swap(new HttpFactory());
}

echo "Harness extraer-link-puntuales (tag: {$tag})\n";

$userIds = [];
$sessionIds = [];
$canalId = null;
$canalTvId = null;
$hosts = ['93.184.216.51', '93.184.216.52', '93.184.216.53', '93.184.216.54'];

try {
    // ------------------------------------------------------------------
    h_section('1. Fixtures y vista Editar Canal');

    $owner = User::create([
        'email' => "{$tag}_owner@harness.local",
        'username' => "{$tag}_owner",
        'password_hash' => 'x',
        'role' => 'user',
        'status' => 'active',
    ]);
    $other = User::create([
        'email' => "{$tag}_other@harness.local",
        'username' => "{$tag}_other",
        'password_hash' => 'x',
        'role' => 'user',
        'status' => 'active',
    ]);
    $admin = User::create([
        'email' => "{$tag}_admin@harness.local",
        'username' => "{$tag}_admin",
        'password_hash' => 'x',
        'role' => 'admin',
        'status' => 'active',
    ]);
    $userIds = [(int) $owner->id, (int) $other->id, (int) $admin->id];

    $grabador = Grabador::query()->where('activo', true)->orderBy('id')->first();
    if ($grabador === null) {
        throw new RuntimeException('No hay grabadores activos para el harness');
    }

    $linkPrevio = 'https://93.184.216.40/viejo-previa.mp3';
    $canal = Canal::create([
        'grabador_id' => $grabador->id,
        'usuario_id' => $owner->id,
        'slot_nombre' => 'Puntual_' . $tag,
        'ruta_destino' => '/tmp/' . $tag,
        'link_origen' => $linkPrevio,
        'detalle' => '',
        'activo' => true,
    ]);
    $canalId = (int) $canal->id;

    $grabadorTv = Grabador::query()->where('activo', true)->where('tipo', 'tv')->orderBy('id')->first();
    $canalTvId = null;
    if ($grabadorTv !== null) {
        $canalTv = Canal::create([
            'grabador_id' => $grabadorTv->id,
            'usuario_id' => $owner->id,
            'slot_nombre' => 'PuntualTV_' . $tag,
            'ruta_destino' => '/tmp/' . $tag . '/tv',
            'link_origen' => null,
            'detalle' => '',
            'activo' => true,
        ]);
        $canalTvId = (int) $canalTv->id;
    }

    // Stubs de sonda y navegador en el contenedor: las peticiones HTTP del
    // endpoint resuelven el SkillExtractor real con estas dependencias.
    $sondaStub = new class () extends SondaRemotaService {
        public array $resultado = [
            'disponible' => true,
            'grabable' => true,
            'tipo' => 'radio',
            'formato_salida' => '.mp3',
            'codec' => 'mp3',
            'transcodificar' => false,
            'motivo' => null,
        ];
        public array $llamadas = [];

        public function sondear(Grabador $grabador, string $urlStream): array
        {
            $this->llamadas[] = ['grabador_id' => (int) $grabador->id, 'url' => $urlStream];

            return $this->resultado;
        }
    };
    $browserStub = new class () extends BrowserStrategy {
        public int $llamados = 0;

        public function renderizar(string $url, string $tecnologia = 'playwright', int $esperaMs = 3000): array
        {
            $this->llamados++;

            return ['ok' => false, 'html' => '', 'encontre' => [], 'error' => 'stub_sin_render'];
        }
    };
    app()->instance(SondaRemotaService::class, $sondaStub);
    app()->instance(BrowserStrategy::class, $browserStub);

    $cookieName = (string) config('session.cookie', 'tcloud_session');

    $crearSesion = function (User $u) use ($cookieName, &$sessionIds, $tag): array {
        $sessionId = bin2hex(random_bytes(20));
        $sessionIds[] = $sessionId;
        DB::table('user_sessions')->insert([
            'user_id' => $u->id,
            'session_id' => $sessionId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'harness-puntual-extraer-link',
            'created_at' => now(),
            'last_activity_at' => now(),
            'expires_at' => now()->addMinutes(30),
        ]);

        $store = Session::driver();
        $store->setId($sessionId);
        $store->start();
        $store->put('user_id', $u->id);
        $store->put('user_role', $u->role);
        $store->save();
        $csrf = (string) $store->get('_token');

        $cookieValue = app('encrypter')->encrypt(
            CookieValuePrefix::create($cookieName, app('encrypter')->getKey()) . $sessionId,
            false
        );

        return ['cookie' => $cookieValue, 'csrf' => $csrf, 'id' => $sessionId];
    };

    $sesionOwner = $crearSesion($owner);
    $sesionOther = $crearSesion($other);
    $sesionAdmin = $crearSesion($admin);

    $dispatch = function (array $sesion, string $method, string $uri, ?array $body = null, string $accept = 'application/json') use ($cookieName) {
        $request = Request::create($uri, $method, [], [$cookieName => $sesion['cookie']], [], [], $body !== null ? json_encode($body) : null);
        $request->headers->set('Accept', $accept);
        if ($accept !== 'text/html') {
            $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        }
        if ($body !== null) {
            $request->headers->set('Content-Type', 'application/json');
        }
        if ($sesion['csrf'] !== '') {
            $request->headers->set('X-CSRF-TOKEN', $sesion['csrf']);
        }
        $request->server->set('REMOTE_ADDR', '10.255.' . random_int(1, 250) . '.' . random_int(1, 250));

        $kernel = app(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    };

    $listado = $dispatch($sesionOwner, 'GET', '/grabaciones-puntuales/canales', null, 'text/html');
    $htmlListado = (string) $listado->getContent();
    h_check(
        $listado->getStatusCode() === 200
            && str_contains($htmlListado, 'Acompañamiento con IA para actualizar tus registros')
            && str_contains($htmlListado, 'Apoyo con IA')
            && str_contains($htmlListado, 'Aplica solo para emisoras')
            && str_contains($htmlListado, 'También para TV')
            && str_contains($htmlListado, '80 % de los medios de streaming'),
        'el listado muestra la tarjeta de acompañamiento con IA y el alcance (solo emisoras y también TV, ~80 % en Internet)',
        'status=' . $listado->getStatusCode()
    );

    $edit = $dispatch($sesionOwner, 'GET', "/grabaciones-puntuales/canales/{$canal->id}/edit", null, 'text/html');
    $html = (string) $edit->getContent();
    h_check($edit->getStatusCode() === 200, 'GET Editar Canal responde 200', 'respondió ' . $edit->getStatusCode());
    h_check(
        str_contains($html, 'Apoyo con IA')
            && str_contains($html, 'Aplica solo para emisoras')
            && str_contains($html, 'la IA te ayuda a extraer el link del streaming'),
        'Editar Canal (emisora) muestra Apoyo con IA y aclara que aplica solo para emisoras'
    );
    if ($canalTvId !== null) {
        $editTv = $dispatch($sesionOwner, 'GET', "/grabaciones-puntuales/canales/{$canalTvId}/edit", null, 'text/html');
        $htmlTv = (string) $editTv->getContent();
        h_check(
            $editTv->getStatusCode() === 200
                && str_contains($htmlTv, 'Apoyo con IA')
                && str_contains($htmlTv, 'Aplica solo para televisión')
                && str_contains($htmlTv, '80 % de los medios de streaming'),
            'Editar Canal (TV) muestra Apoyo con IA y aclara que aplica solo para televisión (~80 % de streams visibles en Internet)',
            'status=' . $editTv->getStatusCode()
        );
    }
    h_check(
        str_contains($html, 'id="pagina_medio_url"')
            && str_contains($html, 'id="btn-extraer-link"')
            && str_contains($html, 'Extraer link')
            && str_contains($html, '¿Solo tienes la página del medio?'),
        'la vista muestra el campo paralelo y el botón Extraer link'
    );
    h_check(
        str_contains($html, 'name="link_origen"')
            && str_contains($html, 'id="btn-guardar"')
            && str_contains($html, 'name="detalle"'),
        'la vista conserva Link de Origen, Detalle y Guardar'
    );
    h_check(
        str_contains($html, 'application/x-ndjson')
            && str_contains($html, "/grabaciones-puntuales/canales/{$canal->id}/extraer-link")
            && str_contains($html, 'mostrarConfirmacionExtraccion(res)')
            && !str_contains($html, 'linkOrigen.value = res.url_stream')
            && str_contains($html, "addEventListener('paste'"),
        'el JS consume NDJSON y llama al endpoint sin autollenar directo'
    );
    h_check(
        str_contains($html, 'id="extraer-link-confirmar"')
            && str_contains($html, 'id="btn-aplicar-link"')
            && str_contains($html, 'id="btn-mantener-link"')
            && str_contains($html, 'linkOrigen.value = linkExtraido.url_stream')
            && str_contains($html, 'detalle.value = linkExtraido.nombre_sugerido')
            && str_contains($html, 'Restaurar link anterior')
            && str_contains($html, 'Se mantuvo el Link de Origen actual.'),
        'la vista pide confirmación antes de reemplazar y permite mantener/restaurar el link actual'
    );

    // ------------------------------------------------------------------
    h_section('2. Autorización y validación');

    $ajeno = $dispatch($sesionOther, 'POST', "/grabaciones-puntuales/canales/{$canal->id}/extraer-link", ['url' => 'https://93.184.216.51/live.mp3']);
    h_check($ajeno->getStatusCode() === 403, 'un usuario ajeno recibe 403', 'respondió ' . $ajeno->getStatusCode());

    $ownerVacio = $dispatch($sesionOwner, 'POST', "/grabaciones-puntuales/canales/{$canal->id}/extraer-link", []);
    h_check($ownerVacio->getStatusCode() === 422, 'el dueño pasa la autorización y falla la validación de url vacía (422)', 'respondió ' . $ownerVacio->getStatusCode());

    $adminVacio = $dispatch($sesionAdmin, 'POST', "/grabaciones-puntuales/canales/{$canal->id}/extraer-link", []);
    h_check($adminVacio->getStatusCode() === 422, 'el admin pasa la autorización sobre el canal ajeno (422 de validación)', 'respondió ' . $adminVacio->getStatusCode());

    // ------------------------------------------------------------------
    h_section('3. Stream directo: sin descarga HTML, sin IA, sonda del canal');

    $sondaStub->resultado = [
        'disponible' => true,
        'grabable' => true,
        'tipo' => 'radio',
        'formato_salida' => '.mp3',
        'codec' => 'mp3',
        'transcodificar' => false,
        'motivo' => null,
    ];
    $sondaStub->llamadas = [];
    h_http_fake(['*' => Http::response('no-debe-llamarse', 599)]);

    $directa = 'https://93.184.216.51/live-directo.mp3';
    $resDirecta = $dispatch($sesionOwner, 'POST', "/grabaciones-puntuales/canales/{$canal->id}/extraer-link", ['url' => $directa]);
    $dataDirecta = json_decode((string) $resDirecta->getContent(), true);
    $resultadoDirecta = (array) ($dataDirecta['resultado'] ?? []);
    h_check(
        $resDirecta->getStatusCode() === 200
            && ($dataDirecta['success'] ?? false) === true
            && ($resultadoDirecta['url_stream'] ?? '') === $directa
            && ($resultadoDirecta['tecnica'] ?? '') === 'determinista'
            && ($resultadoDirecta['reservable'] ?? false) === true,
        'stream directo devuelve el mismo url_stream con tecnica=determinista',
        json_encode($dataDirecta)
    );
    h_check(
        count($sondaStub->llamadas) === 1
            && (int) ($sondaStub->llamadas[0]['grabador_id'] ?? 0) === (int) $canal->grabador_id
            && ($sondaStub->llamadas[0]['url'] ?? '') === $directa,
        'la sonda se ejecutó contra el grabador del canal con el stream detectado'
    );
    h_check(count(Http::recorded()) === 0, 'el stream directo NO descargó HTML ni llamó al gateway', 'peticiones=' . count(Http::recorded()));

    $resAdmin = $dispatch($sesionAdmin, 'POST', "/grabaciones-puntuales/canales/{$canal->id}/extraer-link", ['url' => $directa]);
    h_check($resAdmin->getStatusCode() === 200, 'el admin puede extraer en el canal de otro cliente', 'respondió ' . $resAdmin->getStatusCode());

    // Sonda rechaza el stream directo: error legible, sin persistir.
    $sondaStub->resultado['grabable'] = false;
    $sondaStub->resultado['motivo'] = 'La señal no responde como streaming activo';
    $resDirectaFallo = $dispatch($sesionOwner, 'POST', "/grabaciones-puntuales/canales/{$canal->id}/extraer-link", ['url' => $directa]);
    $dataFallo = json_decode((string) $resDirectaFallo->getContent(), true);
    h_check(
        $resDirectaFallo->getStatusCode() === 422
            && ($dataFallo['success'] ?? true) === false
            && str_contains((string) ($dataFallo['error'] ?? ''), 'no responde'),
        'si la sonda rechaza el stream directo responde 422 con motivo legible',
        json_encode($dataFallo)
    );

    // ------------------------------------------------------------------
    h_section('4. Página HTML: capa determinista (og:audio)');

    $sondaStub->resultado = [
        'disponible' => true,
        'grabable' => true,
        'tipo' => 'radio',
        'formato_salida' => '.mp3',
        'codec' => 'mp3',
        'transcodificar' => false,
        'motivo' => null,
    ];
    $sondaStub->llamadas = [];

    $htmlPagina = '<html><head><title>Emisora Test</title>'
        . '<meta property="og:audio" content="https://93.184.216.40/live-52.mp3">'
        . '</head><body></body></html>';
    h_http_fake(function ($request) use ($htmlPagina) {
        if (str_contains($request->url(), '93.184.216.52')) {
            return Http::response($htmlPagina, 200);
        }

        return Http::response(['error' => 'ia-no-esperada'], 599);
    });

    $urlHtml = 'https://93.184.216.52/emisora';
    $resHtml = $dispatch($sesionOwner, 'POST', "/grabaciones-puntuales/canales/{$canal->id}/extraer-link", ['url' => $urlHtml]);
    $dataHtml = json_decode((string) $resHtml->getContent(), true);
    $resultadoHtml = (array) ($dataHtml['resultado'] ?? []);
    h_check(
        $resHtml->getStatusCode() === 200
            && ($resultadoHtml['url_stream'] ?? '') === 'https://93.184.216.40/live-52.mp3'
            && ($resultadoHtml['tecnica'] ?? '') === 'determinista'
            && ($resultadoHtml['nombre_sugerido'] ?? '') !== '',
        'la página con og:audio resuelve el stream por la capa determinista',
        json_encode($dataHtml)
    );

    // ------------------------------------------------------------------
    h_section('5. Skill activo: resuelve con 0 llamadas al gateway');

    $hostSkill = '93.184.216.53';
    $repo = app(SkillRepository::class);
    $repo->upsertPropuesta([
        'host_norm' => $hostSkill,
        'path_patron' => '',
        'strategy' => 'css',
        'plantilla' => ['selector' => 'button.station_play', 'attr' => 'stream'],
        'razon' => $tag,
    ], 70);

    $htmlSkill = '<html><head><title>Radio Skill</title></head><body>'
        . '<button class="station_play" stream="https://93.184.216.40/skill-53.mp3" streamtype="mp3">Play</button>'
        . '</body></html>';
    $llamadasGateway = 0;
    $llamadasBrowserAntes = $browserStub->llamados;

    h_http_fake(function ($request) use ($htmlSkill, &$llamadasGateway) {
        if (str_contains($request->url(), '93.184.216.53')) {
            return Http::response($htmlSkill, 200);
        }
        if (str_contains($request->url(), 'chat/completions')) {
            $llamadasGateway++;
        }

        return Http::response(['error' => 'ia-no-esperada'], 599);
    });

    $urlSkill = 'https://93.184.216.53/radio';
    $resSkill = $dispatch($sesionOwner, 'POST', "/grabaciones-puntuales/canales/{$canal->id}/extraer-link", ['url' => $urlSkill]);
    $dataSkill = json_decode((string) $resSkill->getContent(), true);
    $resultadoSkill = (array) ($dataSkill['resultado'] ?? []);
    h_check(
        $resSkill->getStatusCode() === 200
            && ($resultadoSkill['url_stream'] ?? '') === 'https://93.184.216.40/skill-53.mp3'
            && ($resultadoSkill['tecnica'] ?? '') === 'skill',
        'un dominio con skill activo resuelve por skill',
        json_encode($dataSkill)
    );
    h_check(
        $llamadasGateway === 0 && $browserStub->llamados === $llamadasBrowserAntes,
        'la resolución por skill no llamó al gateway ni al navegador',
        "gateway={$llamadasGateway}"
    );
    $filaSkill = DB::table('grabacion_ia_skills')->where('host_norm', $hostSkill)->where('path_patron', '')->first();
    h_check(
        $filaSkill !== null && (int) $filaSkill->usos >= 1 && (int) $filaSkill->aciertos >= 1,
        'el skill global acumuló usos y aciertos (memoria compartida con Grabación a demanda)'
    );

    // ------------------------------------------------------------------
    h_section('6. Error legible, sin persistencia y sin historial de demanda');

    $htmlSinStream = '<html><head><title>Página sin player</title></head><body><div id="app"></div></body></html>';
    h_http_fake(function ($request) use ($htmlSinStream) {
        if (str_contains($request->url(), '93.184.216.54')) {
            return Http::response($htmlSinStream, 200);
        }

        return Http::response(['error' => 'ia-no-disponible'], 500);
    });

    $resError = $dispatch($sesionOwner, 'POST', "/grabaciones-puntuales/canales/{$canal->id}/extraer-link", ['url' => 'https://93.184.216.54/pagina']);
    $dataError = json_decode((string) $resError->getContent(), true);
    h_check(
        $resError->getStatusCode() === 422
            && ($dataError['success'] ?? true) === false
            && trim((string) ($dataError['error'] ?? '')) !== '',
        'una página sin stream y con IA caída devuelve 422 con error legible',
        json_encode($dataError)
    );

    $canalFresco = Canal::find($canal->id);
    h_check(
        $canalFresco !== null && $canalFresco->link_origen === $linkPrevio,
        'la extracción no persistió link_origen (guardar sigue siendo el submit del form)'
    );
    $busquedas = DB::table('grabacion_busquedas')->where('user_id', $owner->id)->count();
    h_check($busquedas === 0, 'la extracción de Puntuales no creó filas en las búsquedas de Grabación a demanda', "filas={$busquedas}");

    // Guard SSRF: URL interna rechazada sin acceder al destino.
    $sondaStub->resultado['grabable'] = true;
    $resSsrf = $dispatch($sesionOwner, 'POST', "/grabaciones-puntuales/canales/{$canal->id}/extraer-link", ['url' => 'http://127.0.0.1/privado']);
    $dataSsrf = json_decode((string) $resSsrf->getContent(), true);
    h_check(
        $resSsrf->getStatusCode() === 422
            && str_contains(mb_strtolower((string) ($dataSsrf['error'] ?? '')), 'interna'),
        'una URL interna es rechazada por el guard SSRF',
        json_encode($dataSsrf)
    );
} catch (\Throwable $e) {
    h_fail('excepción no manejada: ' . get_class($e) . ' — ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    echo "\n--- limpieza ---\n";
    h_http_reset();

    try {
        if ($canalId !== null) {
            DB::table('canales')->where('id', $canalId)->delete();
        }
        if ($canalTvId !== null) {
            DB::table('canales')->where('id', $canalTvId)->delete();
        }
        DB::table('grabacion_ia_skills')->whereIn('host_norm', $hosts)->delete();
        DB::table('grabacion_ia_uso')->whereIn('host_norm', $hosts)->delete();
        if ($userIds !== []) {
            DB::table('grabacion_busquedas')->whereIn('user_id', $userIds)->delete();
            DB::table('user_sessions')->whereIn('session_id', $sessionIds)->delete();
            DB::table('users')->whereIn('id', $userIds)->delete();
        }
        echo "  ✓ fixtures eliminados\n";
    } catch (\Throwable $e) {
        echo '  (limpieza con error: ' . $e->getMessage() . ")\n";
    }
}

echo "\n";
if ($failures === 0) {
    echo "✓ Harness extraer-link-puntuales: todas las aserciones pasaron.\n";
    exit(0);
}

echo "✗ Harness extraer-link-puntuales: {$failures} aserción(es) fallaron.\n";
exit(1);
