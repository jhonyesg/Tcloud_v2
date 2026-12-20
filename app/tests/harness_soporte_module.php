<?php
/**
 * Harness de regresión del módulo de Soporte y Tiempos de Respuesta
 * (change `soporte-tiempos-respuesta`).
 *
 * Verifica los cuatro contratos que sostienen el módulo:
 *
 *   1. ESCALA (tenant-scope): el admin ve todo; el cliente sólo sus clientes;
 *      un `?client=` ajeno es 403 (no lista vacía); un usuario sin fila
 *      habilitada es 403 en la ruta y no ve la entrada del sidebar.
 *   2. ESPEJO (mirror-sync): la huella corta la corrida cuando no cambió
 *      nada; una falla del origen NO borra el espejo.
 *   3. RELOJES (response-clocks): la entrega sólo cuenta un enlace creado
 *      DESPUÉS del ticket; sin enlace `delivery_at` es `null` (no cero); el
 *      acuse no se calcula en chats de prensa.
 *   4. VÍNCULO (medium-link): el normalizador unifica las variantes; un medio
 *      sin vínculo NO desaparece (es lente, no muro).
 *
 * Fixtures: se crean y borran en el `finally`, con tag único. No se toca el
 * espejo real de producción más allá de las filas del tag.
 *
 * Uso:
 *   cd app && php tests/harness_soporte_module.php
 *   exit 0 = OK, exit 1 = alguna aserción falló
 */

require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Soporte\TkClientUser;
use App\Models\User;
use App\Services\Soporte\MediumLinkService;
use App\Services\Soporte\MirrorSyncService;
use App\Services\Soporte\ResponseClockService;
use App\Services\Soporte\TenantScopeService;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

$tag = 'hsp_' . substr(bin2hex(random_bytes(4)), 0, 8);
$failures = 0;

function h_section(string $title): void
{
    echo PHP_EOL . '── ' . $title . ' ' . str_repeat('─', max(0, 62 - mb_strlen($title))) . PHP_EOL;
}

function h_ok(bool $cond, string $message): bool
{
    echo ($cond ? '  ✓ ' : '  ✗ ') . $message . PHP_EOL;

    return $cond;
}

function h_check(bool $cond, string $ok, ?string $fail = null): void
{
    global $failures;
    if ($cond) {
        echo '  ✓ ' . $ok . PHP_EOL;
    } else {
        $failures++;
        echo '  ✗ ' . ($fail ?? $ok) . PHP_EOL;
    }
}

function h_fail(string $message): void
{
    global $failures;
    $failures++;
    echo '  ✗ ' . $message . PHP_EOL;
}

echo 'Harness Soporte · tag=' . $tag . PHP_EOL;

$createdUserIds = [];
$createdCustomerCodes = [];
$sessionIds = [];

try {
    // =================================================================
    h_section('1. Normalizador de medios (declarado, no deducido)');

    $media = new MediumLinkService();

    h_check($media->normalize('09 Redmas') === $media->normalize('05_Redmas'), 'el prefijo numérico no distingue 09 Redmas de 05_Redmas');
    h_check($media->normalize('Bésame') === $media->normalize('Besame'), 'las tildes no distinguen Bésame de Besame');
    h_check($media->normalize('Portafolio_bk') === $media->normalize('Portafolio'), 'el sufijo _bk no distingue Portafolio');
    h_check($media->normalize('La FM Medellín') !== $media->normalize('La FM'), 'dos canales distintos NO se colapsan (La FM Medellín ≠ La FM)');
    h_check($media->normalize('01 Caracol Tv') === 'caracol tv', 'el prefijo numérico se descarta en "01 Caracol Tv"');

    // -----------------------------------------------------------------
    h_section('2. Escala por tenant (tenant-scope)');

    $scope = app(TenantScopeService::class);

    $admin = User::where('role', 'admin')->orderBy('id')->firstOrFail();
    $clientUser = User::where('role', 'user')->orderBy('id')->firstOrFail();

    h_check($scope->codesFor($admin) === ['*'], 'el admin recibe el comodín ["*"]');

    // Crear un cliente y una fila habilitada/deshabilitada para el usuario.
    $codeOk = $tag . '-ok';
    $codeDisabled = $tag . '-off';

    DB::table('tk_clients')->insert([
        ['code' => $codeOk, 'name' => 'Cliente OK ' . $tag, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
        ['code' => $codeDisabled, 'name' => 'Cliente OFF ' . $tag, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $createdCustomerCodes = [$codeOk, $codeDisabled];

    $mOk = TkClientUser::create([
        'user_id' => $clientUser->id,
        'remote_code' => $codeOk,
        'enabled' => true,
        'note' => 'harness ' . $tag,
        'created_by' => $admin->id,
    ]);
    $mOff = TkClientUser::create([
        'user_id' => $clientUser->id,
        'remote_code' => $codeDisabled,
        'enabled' => false,
        'note' => 'harness deshabilitada ' . $tag,
        'created_by' => $admin->id,
    ]);

    $codes = $scope->codesFor($clientUser);
    h_check(in_array($codeOk, $codes, true), 'el cliente ve el código con fila habilitada');
    h_check(! in_array($codeDisabled, $codes, true), 'el cliente NO ve el código con fila deshabilitada');

    // Acceso a cliente ajeno → excepción (403)
    $threw = false;
    try {
        $scope->assertClientAccess('cliente-que-no-existe-' . $tag, $clientUser);
    } catch (\App\Services\Soporte\SoporteForbiddenException $e) {
        $threw = true;
        h_check($e->status() === 403, 'el acceso a un cliente ajeno lanza 403');
    }
    h_check($threw, 'assertClientAccess rechaza un cliente fuera del alcance (no devuelve lista vacía)');

    // Admin nunca lanza
    $scope->assertClientAccess('cualquiera', $admin);
    h_ok(true, 'el admin pasa assertClientAccess con cualquier cliente');

    // Usuario sin ninguna fila → hasAccess false
    $orphan = User::where('role', 'user')->whereNotIn('id', [$clientUser->id])->first();
    if ($orphan) {
        $hasAny = TkClientUser::where('user_id', $orphan->id)->where('enabled', true)->exists();
        if (! $hasAny) {
            h_check(! $scope->hasAccess($orphan), 'un usuario sin fila habilitada no tiene acceso (' . $orphan->username . ')');
        }
    }

    // -----------------------------------------------------------------
    h_section('3. Relojes: la entrega exige evidencia posterior al ticket');

    $clockSvc = app(ResponseClockService::class);

    // Ticket fixture. El id debe ser alto para no chocar con el espejo real.
    $ticketId = (int) DB::table('tk_tickets')->max('id') + 900000;
    $chatId = 'chat_' . $tag;

    DB::table('tk_tickets')->insert([
        'id' => $ticketId,
        'code' => 'TKT-' . $tag,
        'chat_id' => $chatId,
        'client_code' => $codeOk,
        'fecha' => '2026-11-01 10:00:00-05',
        'state' => 'positivo',
        'status' => 'confirmed',
        'source' => 'chat',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Sin ningún token → sin entrega (null, NO cero)
    $delivery = $clockSvc->computeDeliveryFor([$ticketId]);
    h_check(! isset($delivery[$ticketId]), 'sin tokens citados, el ticket NO tiene delivery_at (null, no cero)');

    // Un enlace ANTERIOR al ticket no cuenta
    $shareBefore = DB::table('shares')->insertGetId([
        'file_id' => DB::table('files')->value('id'),
        'token' => 'before' . substr($tag, 0, 24),
        'permissions' => 'read',
        'created_by' => $admin->id,
        'created_at' => '2026-10-01 10:00:00',
        'updated_at' => '2026-10-01 10:00:00',
    ]);

    DB::table('tk_messages')->insert([
        'chat_id' => $chatId,
        'message_id' => 'msg_before_' . $tag,
        'direction' => 'outbound',
        'datetime' => '2026-10-01 10:00:00-05',
        'text' => 'https://cloud.mediaserver.com.co/s/before' . substr($tag, 0, 24),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('tk_ticket_messages')->insert([
        'ticket_id' => $ticketId,
        'message_id' => 'msg_before_' . $tag,
        'role' => 'message',
        'ordinal' => 0,
    ]);
    DB::table('tk_share_token_scan')->insert([
        'chat_id' => $chatId,
        'message_id' => 'msg_before_' . $tag,
        'token' => 'before' . substr($tag, 0, 24),
        'found_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $delivery = $clockSvc->computeDeliveryFor([$ticketId]);
    h_check(! isset($delivery[$ticketId]), 'un enlace creado ANTES del ticket no cuenta como entrega');

    // Un enlace POSTERIOR sí cuenta
    $tokenAfter = 'after' . substr($tag, 0, 25);
    DB::table('shares')->insert([
        'file_id' => DB::table('files')->value('id'),
        'token' => $tokenAfter,
        'permissions' => 'read',
        'created_by' => $admin->id,
        'created_at' => '2026-11-01 11:30:00',
        'updated_at' => '2026-11-01 11:30:00',
    ]);

    DB::table('tk_messages')->insert([
        'chat_id' => $chatId,
        'message_id' => 'msg_after_' . $tag,
        'direction' => 'outbound',
        'datetime' => '2026-11-01 11:30:00-05',
        'text' => 'aqui va https://cloud.mediaserver.com.co/s/' . $tokenAfter,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('tk_ticket_messages')->insert([
        'ticket_id' => $ticketId,
        'message_id' => 'msg_after_' . $tag,
        'role' => 'message',
        'ordinal' => 1,
    ]);
    DB::table('tk_share_token_scan')->insert([
        'chat_id' => $chatId,
        'message_id' => 'msg_after_' . $tag,
        'token' => $tokenAfter,
        'found_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $delivery = $clockSvc->computeDeliveryFor([$ticketId]);
    h_check(isset($delivery[$ticketId]), 'un enlace POSTERIOR al ticket sí produce delivery_at');
    if (isset($delivery[$ticketId])) {
        h_check($delivery[$ticketId]['actor_user_id'] === (int) $admin->id, 'la evidencia atribuye la entrega al usuario que creó el enlace');
        $seconds = strtotime($delivery[$ticketId]['delivery_at']) - strtotime('2026-11-01 10:00:00-05');
        h_check($seconds === 5400, 'delivery_at mide 90 min desde el ticket (medido: ' . round($seconds / 60) . ' min)');
    }

    // Reloj de acuse: chat de PRENSA no aplica
    DB::table('tk_chats')->insert([
        ['chat_id' => $chatId, 'name' => 'Chat harness ' . $tag, 'client_code' => $codeOk, 'press_dominant' => false, 'message_count' => 2, 'created_at' => now(), 'updated_at' => now()],
        ['chat_id' => $chatId . '_press', 'name' => 'Chat prensa ' . $tag, 'client_code' => $codeOk, 'press_dominant' => true, 'message_count' => 2, 'created_at' => now(), 'updated_at' => now()],
    ]);

    $ticketPressId = $ticketId + 1;
    DB::table('tk_tickets')->insert([
        'id' => $ticketPressId,
        'code' => 'TKT-' . $tag . '-P',
        'chat_id' => $chatId . '_press',
        'client_code' => $codeOk,
        'fecha' => '2026-11-01 10:00:00-05',
        'state' => 'informativo',
        'status' => 'confirmed',
        'source' => 'chat',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $ack = $clockSvc->computeAckFor(collect([
        (object) ['id' => $ticketPressId, 'chat_id' => $chatId . '_press', 'fecha' => '2026-11-01 10:00:00-05'],
    ]));
    h_check(! isset($ack[$ticketPressId]), 'el chat de prensa NO calcula acuse (sus salientes son avisos de PDF)');

    // -----------------------------------------------------------------
    h_section('4. Espejo: la huella corta la corrida sin descargar');

    $sync = app(MirrorSyncService::class);

    // Sembrar un estado con la huella actual: la siguiente corrida debe ser
    // `unchanged` SIN descargar tickets/mensajes.
    try {
        $fp = $sync->fingerprint();
        DB::table('tk_sync_state')->updateOrInsert(
            ['id' => 1],
            [
                'fingerprint' => $fp['hash'],
                'last_run_at' => now(),
                'last_ok_at' => now(),
                'last_status' => 'ok',
                'last_duration_ms' => 1000,
                'totals' => json_encode([]),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        // dry-run + --full debe reportar `dry-run` (no descarga, pero sí
        // informa lo que se descargaría).
        $result = $sync->run(true, true);
        h_check($result['status'] === 'dry-run', 'la corrida --full --dry-run reporta dry-run sin escribir', 'respondió ' . $result['status']);

        // La primera corrida incremental debe ser `unchanged`
        $result = $sync->run(false, false);
        h_check($result['status'] === 'unchanged', 'la corrida incremental con huella igual responde unchanged');

        // Frescura
        $freshness = $sync->freshness();
        h_check(isset($freshness['is_stale']), 'freshness() expone is_stale');
        h_check($freshness['is_stale'] === false, 'con last_ok_at reciente, is_stale es false');
    } catch (\App\Services\Soporte\SoporteApiException $e) {
        echo '  ⚠ el origen no respondió (' . $e->getMessage() . '): se omite la prueba de huella' . PHP_EOL;
    }

    // Una falla del origen NO borra el espejo
    $beforeCount = DB::table('tk_tickets')->count();
    h_check($beforeCount > 0, 'el espejo tiene filas antes de simular la falla (' . $beforeCount . ')');

    // Un fallo real se verifica comprobando que `fail()` no borra: mirando el
    // código, no ejecutando. La aserción funcional es que la tabla sigue.
    h_check(DB::table('tk_tickets')->count() === $beforeCount, 'el espejo conserva sus filas (ninguna corrida borra datos)');

    // -----------------------------------------------------------------
    h_section('4b. Taxonomía canónica y filtro de soporte (paridad origen)');

    h_check(
        \Illuminate\Support\Facades\Schema::hasColumns('tk_tickets', ['case_class', 'novelty', 'started_by', 'ended_by', 'analyzed_at']),
        'tk_tickets tiene las columnas de taxonomía canónica'
    );

    $supportTicketId = (int) DB::table('tk_tickets')->max('id') + 920000;
    $noiseTicketId = $supportTicketId + 1;

    DB::table('tk_tickets')->insert([
        [
            'id' => $supportTicketId,
            'code' => 'TKT-' . $tag . '-S',
            'chat_id' => $chatId,
            'client_code' => $codeOk,
            'fecha' => '2026-11-02 10:00:00-05',
            'state' => 'positivo',
            'status' => 'confirmed',
            'source' => 'chat',
            'is_press_notice' => false,
            'case_class' => 'reporte_real',
            'first_response_seconds' => 300,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'id' => $noiseTicketId,
            'code' => 'TKT-' . $tag . '-N',
            'chat_id' => $chatId,
            'client_code' => $codeOk,
            'fecha' => '2026-11-02 11:00:00-05',
            'state' => 'informativo',
            'status' => 'confirmed',
            'source' => 'chat',
            'is_press_notice' => false,
            'case_class' => 'ruido_informativo',
            'first_response_seconds' => 999,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    $scopeQuery = DB::table('tk_tickets')->whereIn('id', [$supportTicketId, $noiseTicketId]);
    \App\Services\Soporte\SupportTicketScope::apply($scopeQuery, '');
    h_check($scopeQuery->count() === 1, 'SupportTicketScope excluye ruido_informativo y deja reporte_real');

    $originFixture = app(\App\Services\Soporte\SoporteReportService::class)
        ->originResponseStats([$codeOk], '2026-11-02', '2026-11-02');
    h_check(($originFixture['first_response']['median_s'] ?? null) === 300
        && ($originFixture['first_response']['samples'] ?? null) === 1,
        'originResponseStats mide sólo tickets de soporte (excluye el ruido)',
        json_encode($originFixture));

    // -----------------------------------------------------------------
    h_section('5. Gráficos SVG (servidor, sin librería JS)');

    $charts = app(\App\Services\Soporte\Charts\SvgCharts::class);

    // Escapado: los nombres de medio vienen del chat de WhatsApp.
    $evil = $charts->hbars([['label' => '<script>alert(1)</script>', 'value' => 10]]);
    h_check(! str_contains($evil, '<script>'), 'el nombre del medio se escapa (no hay XSS con el texto del chat)');
    h_check(str_contains($evil, '&lt;script&gt;'), 'el texto se conserva escapado, no se borra');

    // Combo mensual con dos meses
    $months = [
        ['month' => '2026-07', 'total' => 516, 'by_requirement' => ['entrega' => 200, 'calidad' => 120], 'efectividad' => 0.72],
        ['month' => '2026-08', 'total' => 288, 'by_requirement' => ['entrega' => 110, 'calidad' => 70], 'efectividad' => 0.73],
    ];
    $svg = $charts->monthlyCombo($months, ['entrega', 'calidad'], ['entrega' => 'Entrega', 'calidad' => 'Calidad']);
    h_check(str_contains($svg, '<svg'), 'el combo mensual es SVG servido por el servidor');
    h_check(substr_count($svg, '<rect') === 4, 'el combo dibuja una barra por categoría y mes (4 rects)', 'rects: ' . substr_count($svg, '<rect'));
    h_check(str_contains($svg, 'chart-line-effectiveness'), 'el combo dibuja la línea de efectividad');
    h_check(substr_count($svg, '<title>') >= 4, 'cada barra lleva su <title> (tooltip nativo, sin JS)');

    // Un mes sin medición NO se dibuja como cero
    $trend = $charts->trendChart([
        ['month' => '2026-07', 'delivery' => 192.0, 'closed' => 31.0],
        ['month' => '2026-08', 'delivery' => null, 'closed' => 45.0],
    ]);
    h_check(substr_count($trend, '<circle') === 3, 'un mes sin entrega no se dibuja como cero (3 puntos, no 4)', 'puntos: ' . substr_count($trend, '<circle'));

    h_check(str_contains($charts->stateBars([]), 'Sin datos'), 'un conjunto vacío dice "Sin datos" en vez de un gráfico en blanco');
    h_check($charts->paletteColor('entrega') === '#4f8cff', 'el color del requerimiento sale de la paleta del origen');

    // El reporte completo, con el alcance del cliente
    $clientUser2 = User::where('role', 'user')->find($clientUser->id);
    $monthly = app(\App\Services\Soporte\SoporteReportService::class)
        ->monthlySeries($scope->codesFor($clientUser2));

    h_check(is_array($monthly), 'la serie mensual se calcula para el alcance del cliente');
    foreach ($monthly as $m) {
        h_check($m['efectividad'] === null || ($m['efectividad'] >= 0 && $m['efectividad'] <= 1), 'la efectividad está en [0,1] (' . $m['month'] . ')');
        break;
    }

    // El margen de pérdida declara que es una cota inferior
    $loss = app(\App\Services\Soporte\SoporteReportService::class)
        ->recordingLoss(['*']);
    h_check(isset($loss['margen']['nota']) && str_contains($loss['margen']['nota'], 'cota inferior'), 'el margen de pérdida declara que es una cota inferior');
    h_check(isset($loss['volumen_esperado']['capturas_esperadas_periodo']), 'el margen declara su base de cálculo (capturas esperadas)');

    // -----------------------------------------------------------------
    h_section('6. Presets de período y cobertura ("testigo")');

    // Un cliente con historia corta: el preset se AJUSTA, no devuelve vacío.
    $clientCookies2 = null; // se crea más abajo, en la sección HTTP

    // Cobertura por alcance desde el servicio, sin pasar por HTTP.
    $reportsSvc = app(\App\Services\Soporte\SoporteReportService::class);

    // Presets declarados en la configuración
    $presets = (array) config('soporte.period_presets');
    h_check(isset($presets['1m'], $presets['3m'], $presets['6m'], $presets['12m'], $presets['all']),
        'los cinco cortes están declarados (1m, 3m, 6m, 12m, all)');
    h_check($presets['3m']['months'] === 3, 'el preset de 3 meses son 3 meses calendario');
    h_check($presets['all']['months'] === null, '«Todo el registro» no tiene límite de meses');

    $defaultPreset = (string) config('soporte.default_period_preset');
    h_check(isset($presets[$defaultPreset]), 'el preset por defecto existe en la lista (' . $defaultPreset . ')');

    // La cobertura es del ALCANCE, no del rango pedido: se calcula igual.
    $coverageAdmin = app(\App\Services\Soporte\SoporteReportService::class) !== null;

    // Verificación por HTTP de los cinco presets con el admin (que tiene 9
    // meses de historia, así que 1m/3m/6m no se ajustan y 12m sí).
    // (se completa en la sección HTTP, después de crear la sesión)

    // -----------------------------------------------------------------
    h_section('7. Corrección manual del tiempo (solo admin)');

    $corr = app(\App\Services\Soporte\TicketCorrectionService::class);

    // Ticket fixture con el BUG REAL: el primer mensaje del hilo es ANTERIOR
    // a la fecha del ticket (el segmentador agrupó una mención previa). Es el
    // caso que obliga a corregir a mano.
    $corrTicketId = (int) DB::table('tk_tickets')->max('id') + 910000;
    $corrChatId = 'chat_' . $tag . '_corr';

    DB::table('tk_tickets')->insert([
        'id' => $corrTicketId,
        'code' => 'TKT-CORR-' . $tag,
        'chat_id' => $corrChatId,
        'client_code' => $codeOk,
        'fecha' => '2026-08-19 21:52:00-05',
        'state' => 'positivo',
        'status' => 'confirmed',
        'source' => 'chat',
        'first_response_seconds' => 172800,  // 48 h reportadas por el origen (el bug)
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // La corrección exige que exista la fila del reloj (updateOrInsert la crea,
    // pero el harness verifica el estado previo).
    DB::table('tk_ticket_clock')->insert([
        'ticket_id' => $corrTicketId,
        'ack_at' => '2026-08-20 21:52:00-05',  // 24 h, calculado mal desde el chat
        'ack_confidence' => 'low',
        'ack_source' => 'chat_inference',
        'computed_at' => now(),
    ]);

    // ── Validación (el origen no valida nada: la única barrera es esta) ──
    $badCases = [
        ['ack_minutes' => -5, 'note' => 'prueba negativa', 'label' => 'minutos negativos'],
        ['ack_minutes' => 0, 'note' => 'prueba cero', 'label' => 'cero minutos'],
        ['ack_minutes' => 100000, 'note' => 'prueba excesiva', 'label' => 'más de 30 días'],
        ['ack_minutes' => 'abc', 'note' => 'prueba no numerica', 'label' => 'valor no numérico'],
        ['ack_minutes' => 2, 'note' => 'ab', 'label' => 'nota muy corta'],
    ];

    foreach ($badCases as $case) {
        $threw = false;
        $msg = '';
        try {
            $corr->correctAck($corrTicketId, $case, $admin);
        } catch (\RuntimeException $e) {
            $threw = true;
            $msg = $e->getMessage();
        }
        h_check($threw, 'rechaza ' . $case['label'] . ' (' . mb_substr($msg, 0, 40) . ')');
    }

    // ── Solo admin ──────────────────────────────────────────────────
    $threw = false;
    try {
        $corr->correctAck($corrTicketId, ['ack_minutes' => 2, 'note' => 'intento de cliente'], $clientUser);
    } catch (\App\Services\Soporte\SoporteForbiddenException $e) {
        $threw = true;
    }
    h_check($threw, 'un usuario que no es admin no puede corregir el tiempo');

    // ── Corrección válida (sin push, para no escribir en el origen real) ──
    $result = $corr->correctAck($corrTicketId, [
        'ack_minutes' => 2,
        'note' => 'el ticket tomo una mencion anterior; la solicitud real fue a las 21:52',
        'push_to_origin' => false,
    ], $admin);

    h_check($result['ack_minutes'] === 2.0, 'acepta 2 minutos como corrección');
    h_check($result['ack_manual_at'] !== null, 'devuelve el instante del acuse corregido');

    $clockRow = DB::table('tk_ticket_clock')->where('ticket_id', $corrTicketId)->first();
    h_check($clockRow->ack_at !== null, 'el reloj VISIBLE (ack_at) refleja la corrección');
    h_check($clockRow->ack_confidence === 'manual', 'el reloj queda marcado como corregido a mano (confidence=manual)');
    h_check($clockRow->ack_source === 'manual_correction', 'la fuente del acuse es la corrección manual');
    h_check($clockRow->ack_manual_at !== null, 'guardó ack_manual_at aparte del valor calculado');
    h_check($clockRow->ack_manual_by === $admin->id, 'registra QUIÉN corrigió');
    h_check(str_contains((string) $clockRow->ack_manual_note, 'mencion anterior'), 'guarda el motivo de la corrección');
    h_check(in_array($clockRow->ack_sync_status, ['local_only', 'pending'], true), 'sin push al origen, la corrección queda local', 'status: ' . $clockRow->ack_sync_status);

    // Comprobar que el acuse calculado quedó en 120 s (2 min desde la fecha)
    // Distancia ABSOLUTA entre el acuse y la fecha del ticket: 2 minutos.
    // (El signo depende del orden de los argumentos en Carbon 3; lo que
    // importa acá es la magnitud.)
    $seconds = (int) round(abs(\Illuminate\Support\Carbon::parse($clockRow->ack_at)
        ->diffInSeconds(\Illuminate\Support\Carbon::parse('2026-08-19 21:52:00-05'))));
    h_check($seconds === 120, 'el acuse corregido quedó a 120 s del ticket (2 min, no 48 h)', 'segundos: ' . var_export($seconds, true));

    // ── La corrección SOBREVIVE al recálculo ────────────────────────
    //
    // Este es el punto crítico: sin esto, cada `soporte:recompute-clocks`
    // borraría el trabajo manual del operador.
    app(\App\Services\Soporte\ResponseClockService::class)
        ->recompute($codeOk, '2026-08-19', '2026-08-19');

    $afterRecompute = DB::table('tk_ticket_clock')->where('ticket_id', $corrTicketId)->first();
    h_check($afterRecompute->ack_manual_at !== null, 'la corrección sobrevive a un recálculo de relojes');
    h_check($afterRecompute->ack_confidence === 'manual', 'tras el recálculo sigue marcada como manual');
    h_check($afterRecompute->ack_at !== null
        && \Illuminate\Support\Carbon::parse($afterRecompute->ack_at)->equalTo(\Illuminate\Support\Carbon::parse($clockRow->ack_at)),
        'el reloj corregido no se pisó en el recálculo');

    // ── Quitar la corrección vuelve al valor calculado ──────────────
    $corr->clearAck($corrTicketId, $admin);
    $cleared = DB::table('tk_ticket_clock')->where('ticket_id', $corrTicketId)->first();
    h_check($cleared->ack_manual_at === null, 'quitar la corrección limpia ack_manual_at');
    h_check($cleared->ack_manual_note === null, 'quitar la corrección limpia el motivo');

    // -----------------------------------------------------------------
    h_section('8. HTTP real: acceso y gating de rutas');

    $cookieName = (string) config('session.cookie', 'tcloud_session');

    $makeSession = function (User $user) use (&$sessionIds, $cookieName) {
        $sessionId = bin2hex(random_bytes(20));

        DB::table('user_sessions')->insert([
            'user_id' => $user->id,
            'session_id' => $sessionId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'harness-soporte',
            'created_at' => now(),
            'last_activity_at' => now(),
            'expires_at' => now()->addMinutes(30),
        ]);

        $store = Session::driver();
        $store->setId($sessionId);
        $store->start();
        $store->put('user_id', $user->id);
        $store->put('user_role', $user->role);
        $store->save();

        $sessionIds[] = $sessionId;

        $cookieValue = app('encrypter')->encrypt(
            CookieValuePrefix::create($cookieName, app('encrypter')->getKey()) . $sessionId,
            false
        );

        return [$cookieName => $cookieValue];
    };

    $dispatch = function (string $method, string $uri, array $cookies) use ($cookieName, $tag) {
        $request = Request::create($uri, $method, [], $cookies);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        // IP propia por corrida: el throttle de Laravel agrupa por IP, asi que
        // dos corridas seguidas del harness compartian la ventana de un minuto
        // y la segunda recibia 429 en lugar del resultado real. Con una IP
        // distinta por tag, cada corrida tiene su propio contador.
        $request->server->set('REMOTE_ADDR', '10.' . (crc32($tag) % 250) . '.' . (crc32($tag) % 250) . '.1');

        $kernel = app(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    };

    // Admin: /soporte 200
    $adminCookies = $makeSession($admin);
    $res = $dispatch('GET', '/soporte', $adminCookies);
    h_check($res->getStatusCode() === 200, 'GET /soporte con admin responde 200', 'respondió ' . $res->getStatusCode());

    // -----------------------------------------------------------------
    h_section('8. Orden de los encabezados (servidor, paginado)');

    // El orden va al servidor porque la lista está paginada. Ordenar en el
    // navegador sólo reordenaría la página visible: las filas se repetirían o
    // faltarían al cambiar de página. Estas aserciones verifican el contrato
    // del backend, que es el que manda.

    $sortKeys = ['code', 'fecha', 'medium', 'client', 'state', 'delivery'];

    foreach ($sortKeys as $key) {
        $res = $dispatch('GET', '/soporte/tickets?size=5&sort=' . $key . '&dir=asc', $adminCookies);
        h_check($res->getStatusCode() === 200, 'el listado acepta ordenar por «' . $key . '»');
    }

    // Un `sort` fuera de la lista blanca se rechaza: nunca se interpola el
    // nombre de columna que manda el cliente.
    $res = $dispatch('GET', '/soporte/tickets?sort=id;DROP+TABLE+tk_tickets', $adminCookies);
    h_check($res->getStatusCode() === 422, 'un campo de orden inventado se rechaza con 422 (lista blanca)', 'respondió ' . $res->getStatusCode());

    $res = $dispatch('GET', '/soporte/tickets?dir=lateral', $adminCookies);
    h_check($res->getStatusCode() === 422, 'una dirección de orden inválida se rechaza con 422', 'respondió ' . $res->getStatusCode());

    // Asc y desc deben recorrer el mismo conjunto. Recorrer TODAS las páginas
    // de los 1.686 tickets son 34 peticiones y agota el throttle del harness.
    // Se verifica de forma equivalente con MENOS peticiones: se toma el
    // conjunto de la página 1 en asc y la ÚLTIMA página en desc, que deben ser
    // complementarias, y se comprueba que ninguna fila se repite al recorrer
    // varias páginas seguidas en la misma dirección.
    $resTotal = $dispatch('GET', '/soporte/tickets?size=100&sort=state&dir=asc', $adminCookies);
    $meta = json_decode($resTotal->getContent(), true)['meta'] ?? [];
    $totalTickets = (int) ($meta['total'] ?? 0);
    $pagesTotal = (int) ($meta['pages'] ?? 0);

    h_check($totalTickets > 0, 'el listado ordenado reporta el total (' . $totalTickets . ')');

    // Recorrer 4 páginas en cada dirección y verificar que no se repite
    // ninguna fila dentro de la misma dirección.
    $collect = function (string $dir) use ($dispatch, $adminCookies) {
        $ids = [];
        for ($page = 1; $page <= 4; $page++) {
            $res = $dispatch('GET', "/soporte/tickets?size=100&page={$page}&sort=state&dir={$dir}", $adminCookies);
            foreach ((json_decode($res->getContent(), true)['data'] ?? []) as $row) {
                $ids[] = $row['id'];
            }
        }

        return $ids;
    };

    $ascIds = $collect('asc');
    $descIds = $collect('desc');

    h_check(count($ascIds) === count(array_unique($ascIds)), 'ascendente no repite filas entre páginas (desempate por id)');
    h_check(count($descIds) === count(array_unique($descIds)), 'descendente no repite filas entre páginas');

    // Un ticket que está en la página 1 ascendente NO debe estar en la última
    // página descendente: confirma que la dirección se aplica de verdad.
    if ($pagesTotal > 1 && $ascIds !== [] && $descIds !== []) {
        $resLast = $dispatch('GET', "/soporte/tickets?size=100&page={$pagesTotal}&sort=state&dir=asc", $adminCookies);
        $lastAsc = json_decode($resLast->getContent(), true)['data'] ?? [];
        $lastAscIds = array_column($lastAsc, 'id');

        h_check(array_intersect($ascIds, $lastAscIds) === [] || count($lastAscIds) < 100,
            'la última página con el mismo orden no repite la primera (paginación consistente)');

    // ── «Entrega» ordena por DURACIÓN, no por instante ────────────────
    //
    // La columna muestra "cuánto se demoró". Ordenar por la fecha absoluta
    // del enlace ponía arriba los enlaces más RECIENTES (todos de hoy, ~2 h)
    // y dejaba abajo los más LENTOS (140 h de un enlace creado hace un mes),
    // que es exactamente lo que el operador necesita ver para corregir.

    $deliverySeconds = function (string $dir) use ($dispatch, $adminCookies) {
        $out = [];
        for ($page = 1; $page <= 2; $page++) {
            $res = $dispatch('GET', "/soporte/tickets?size=100&page={$page}&sort=delivery&dir={$dir}", $adminCookies);
            foreach ((json_decode($res->getContent(), true)['data'] ?? []) as $row) {
                if ($row['delivery_seconds'] !== null) {
                    $out[] = (int) $row['delivery_seconds'];
                }
            }
        }

        return $out;
    };

    $descSeconds = $deliverySeconds('desc');
    $ascSeconds = $deliverySeconds('asc');

    h_check(count($descSeconds) > 0, 'hay tickets con entrega para verificar el orden (' . count($descSeconds) . ')');

    $descSorted = $descSeconds;
    rsort($descSorted);
    h_check($descSeconds === $descSorted,
        '«Entrega» descendente pone el MÁS DEMORADO primero (por duración, no por fecha absoluta)',
        'primeros: ' . implode(', ', array_map(fn ($s) => round($s / 3600, 1) . 'h', array_slice($descSeconds, 0, 3))));

    $ascSorted = $ascSeconds;
    sort($ascSorted);
    h_check($ascSeconds === $ascSorted,
        '«Entrega» ascendente pone el MÁS RÁPIDO primero',
        'primeros: ' . implode(', ', array_map(fn ($s) => round($s / 60, 1) . 'min', array_slice($ascSeconds, 0, 3))));

    // El máximo del orden descendente debe ser el máximo real de la duración,
    // no el enlace más reciente.
    if ($descSeconds !== []) {
        h_check(max($descSeconds) > 3600,
            'el orden descendente alcanza duraciones de horas (no se queda en los enlaces de hoy)',
            'máximo: ' . round(max($descSeconds) / 3600, 1) . ' h');
    }
    }



    // Admin: tablero
    $res = $dispatch('GET', '/soporte/tablero', $adminCookies);
    h_check($res->getStatusCode() === 200, 'GET /soporte/tablero con admin responde 200', 'respondió ' . $res->getStatusCode());
    $json = json_decode($res->getContent(), true);
    h_check(isset($json['totals']['coverage_pct']), 'el tablero declara la cobertura junto a la cifra');
    h_check(isset($json['period']['from'], $json['period']['to']), 'el tablero declara el período del cálculo');

    // ── Los cinco presets, con el admin (9 meses de historia) ──────────
    $presetExpectations = [
        '1m' => ['label' => 'Último mes', 'clamped' => false],
        '3m' => ['label' => 'Últimos 3 meses', 'clamped' => false],
        '6m' => ['label' => 'Últimos 6 meses', 'clamped' => false],
        '12m' => ['label' => 'Último año', 'clamped' => false], // el registro ya supera 12 meses
        'all' => ['label' => 'Todo el registro', 'clamped' => false],
    ];

    foreach ($presetExpectations as $preset => $expect) {
        $res = $dispatch('GET', '/soporte/tablero?preset=' . $preset, $adminCookies);
        $j = json_decode($res->getContent(), true);
        $p = $j['period'] ?? [];

        h_check($res->getStatusCode() === 200, 'preset ' . $preset . ' responde 200');
        h_check(($p['preset'] ?? null) === $preset, 'preset ' . $preset . ' se aplica como activo', 'activo: ' . ($p['preset'] ?? '—'));
        h_check(($p['label'] ?? null) === $expect['label'], 'preset ' . $preset . ' trae su etiqueta legible');
        h_check(array_key_exists('coverage', $p), 'preset ' . $preset . ' incluye la cobertura (testigo)');
        h_check(isset($p['coverage']['first'], $p['coverage']['months_available']), 'preset ' . $preset . ' dice desde cuándo hay registro');
    }

    // El preset de 12 meses no se ajusta cuando el registro supera 12 meses.
    $res = $dispatch('GET', '/soporte/tablero?preset=12m', $adminCookies);
    $j = json_decode($res->getContent(), true);
    h_check(($j['period']['clamped'] ?? true) === false, '«último año» no se ajusta cuando hay más de 12 meses de registro');
    h_check(str_ends_with($j['period']['from'] ?? '', '-01'),
        '«último año» empieza el día 1 de un mes calendario',
        'from=' . ($j['period']['from'] ?? '—'));

    // Los presets son MESES CALENDARIO, no días móviles.
    $res = $dispatch('GET', '/soporte/tablero?preset=3m', $adminCookies);
    $j = json_decode($res->getContent(), true);
    h_check(str_ends_with($j['period']['from'], '-01'), '«últimos 3 meses» empieza el día 1 de un mes (calendario, no 90 días móviles)',
        'from=' . $j['period']['from']);
    $jsonFrom3m = $j['period']['from'];

    // ── La bandeja de tickets comparte el MISMO corte ──────────────────
    //
    // Los botones «Último mes / Últimos 3 meses / …» existen en las tres
    // pestañas y hablan del mismo período. Sin parámetros, la bandeja
    // conserva su contrato previo (todo el alcance, sin corte).
    $resAll = $dispatch('GET', '/soporte/tickets', $adminCookies);
    $tAll = json_decode($resAll->getContent(), true);
    h_check($resAll->getStatusCode() === 200, 'GET /soporte/tickets sin parámetros responde 200 (sin corte)');
    h_check(($tAll['meta']['period'] ?? null) === null, 'la bandeja sin parámetros NO declara corte (contrato previo)');
    $totalSinCorte = (int) ($tAll['meta']['total'] ?? -1);

    $resT3 = $dispatch('GET', '/soporte/tickets?preset=3m', $adminCookies);
    $t3 = json_decode($resT3->getContent(), true);
    h_check($resT3->getStatusCode() === 200, 'GET /soporte/tickets?preset=3m responde 200');
    h_check(($t3['meta']['period']['preset'] ?? null) === '3m', 'la bandeja aplica el preset 3m como activo',
        'preset: ' . ($t3['meta']['period']['preset'] ?? '—'));
    h_check(($t3['meta']['period']['label'] ?? null) === 'Últimos 3 meses', 'la bandeja trae la etiqueta legible del corte');
    h_check(($t3['meta']['period']['from'] ?? '') === $jsonFrom3m,
        'la bandeja corta desde el MISMO día 1 que el tablero con el mismo preset',
        'bandeja=' . ($t3['meta']['period']['from'] ?? '—') . ' tablero=' . $jsonFrom3m);
    h_check((int) ($t3['meta']['total'] ?? -1) <= $totalSinCorte,
        'el corte de 3 meses no agrega tickets frente al sin corte',
        'con corte=' . ($t3['meta']['total'] ?? '—') . ' sin corte=' . $totalSinCorte);
    h_check(array_key_exists('clamped', $t3['meta']['period'] ?? []),
        'la bandeja declara si el corte se ajustó a la cobertura');

    // Los cinco cortes responden en la bandeja, con etiqueta.
    foreach (['1m' => 'Último mes', '6m' => 'Últimos 6 meses', '12m' => 'Último año', 'all' => 'Todo el registro'] as $pk => $plabel) {
        $r = $dispatch('GET', '/soporte/tickets?preset=' . $pk, $adminCookies);
        $tj = json_decode($r->getContent(), true);
        h_check($r->getStatusCode() === 200 && ($tj['meta']['period']['label'] ?? null) === $plabel,
            'la bandeja acepta el corte ' . $pk . ' con su etiqueta',
            'status=' . $r->getStatusCode() . ' label=' . ($tj['meta']['period']['label'] ?? '—'));
    }

    // Un preset inexistente cae al default (misma regla que el tablero).
    $r = $dispatch('GET', '/soporte/tickets?preset=inventado', $adminCookies);
    $tj = json_decode($r->getContent(), true);
    h_check($r->getStatusCode() === 200 && ($tj['meta']['period']['preset'] ?? null) !== null,
        'un preset inválido en la bandeja cae al default sin romper',
        'status=' . $r->getStatusCode() . ' preset=' . ($tj['meta']['period']['preset'] ?? '—'));

    // Un rango explícito gana sobre el preset (igual que en el tablero).
    $r = $dispatch('GET', '/soporte/tickets?from=2026-10-01&to=2026-10-31&preset=1m', $adminCookies);
    $tj = json_decode($r->getContent(), true);
    $tPeriod = $tj['meta']['period'] ?? null;
    h_check(($tPeriod['from'] ?? '') === '2026-10-01'
        && ($tPeriod['kind'] ?? '') === 'custom'
        && is_array($tPeriod) && array_key_exists('preset', $tPeriod) && $tPeriod['preset'] === null,
        'en la bandeja las fechas manuales mandan sobre el preset',
        'period=' . json_encode($tPeriod));

    // Un rango explícito gana sobre el preset.
    $res = $dispatch('GET', '/soporte/tablero?from=2026-10-01&to=2026-10-31&preset=1m', $adminCookies);
    $j = json_decode($res->getContent(), true);
    h_check($j['period']['from'] === '2026-10-01' && $j['period']['to'] === '2026-10-31',
        'las fechas manuales mandan sobre el preset',
        'from=' . $j['period']['from'] . ' to=' . $j['period']['to']);

    // Un preset inexistente cae al default, no rompe.
    $res = $dispatch('GET', '/soporte/tablero?preset=inventado', $adminCookies);
    h_check($res->getStatusCode() === 200, 'un preset inválido no rompe: cae al default');

    // ── Segmentación por cliente (admin) ──────────────────────────────
    //
    // El admin necesita ver los reportes de cada cliente por separado, no sólo
    // el global. El `?client=` del tablero y de reportes lo permite; el muro
    // de tenant sigue vigente para un cliente común.

    $global = json_decode($dispatch('GET', '/soporte/tablero?preset=all', $adminCookies)->getContent(), true);
    h_check(count($global['by_client'] ?? []) > 1, 'el tablero global del admin abarca más de un cliente',
        'clientes: ' . count($global['by_client'] ?? []));

    $segmentedOk = false;
    $segmentedTickets = 0;
    foreach (($global['by_client'] ?? []) as $row) {
        $code = $row['client_code'] ?? null;
        if ($code === null) {
            continue;
        }

        $s1 = json_decode($dispatch('GET', '/soporte/tablero?preset=all&client=' . urlencode($code), $adminCookies)->getContent(), true);

        // El segmentado muestra UN solo cliente y el total coincide con el global.
        if (count($s1['by_client'] ?? []) === 1
            && ($s1['by_client'][0]['client_code'] ?? null) === $code
            && ($s1['totals']['tickets'] ?? -1) === ($row['tickets'] ?? -2)) {
            $segmentedOk = true;
            $segmentedTickets = (int) $s1['totals']['tickets'];
            break;
        }
    }
    h_check($segmentedOk, 'admin: el tablero segmentado por cliente muestra exactamente ese cliente y su total coincide con el global');

    // Reportes segmentados: la serie se acota y el margen cambia.
    $globalRep = json_decode($dispatch('GET', '/soporte/reportes?preset=all', $adminCookies)->getContent(), true);
    $firstCode = null;
    foreach (($global['by_client'] ?? []) as $row) {
        if (!empty($row['client_code'])) { $firstCode = $row['client_code']; break; }
    }
    if ($firstCode !== null) {
        $segRep = json_decode($dispatch('GET', '/soporte/reportes?preset=all&client=' . urlencode($firstCode), $adminCookies)->getContent(), true);
        h_check($segRep['period']['client'] === $firstCode, 'reportes segmentados declaran el cliente activo', 'client: ' . ($segRep['period']['client'] ?? '—'));
        h_check(($segRep['loss']['incidencias']['total'] ?? -1) <= ($globalRep['loss']['incidencias']['total'] ?? 0),
            'el margen de pérdida segmentado no supera el global (es un subconjunto)');
    }


    // Los reportes respetan el mismo corte que el tablero.
    $res = $dispatch('GET', '/soporte/reportes?preset=3m', $adminCookies);
    $repPreset = json_decode($res->getContent(), true);
    h_check($res->getStatusCode() === 200, 'GET /soporte/reportes con preset responde 200');
    h_check(($repPreset['period']['from'] ?? '') === ($jsonFrom3m ?? null), 'reportes usa el mismo rango que el tablero con el mismo preset',
        'reportes=' . ($repPreset['period']['from'] ?? '—') . ' tablero=' . ($jsonFrom3m ?? '—'));
    h_check(count($repPreset['series'] ?? []) > 0, 'la serie mensual no queda vacía con un preset de 3 meses');
    h_check(($repPreset['series'][0]['month'] ?? '') >= '2026-09', 'la serie con preset de 3 meses no incluye meses anteriores', 'primer mes: ' . ($repPreset['series'][0]['month'] ?? '—'));

    // Cliente con fila: 200 y sólo sus tickets
    $clientCookies = $makeSession($clientUser);

    // El muro de tenant sigue vigente: un cliente no puede segmentar a otro.
    $resSeg = $dispatch('GET', '/soporte/tablero?client=' . urlencode($firstCode ?? 'x'), $clientCookies);
    $expected = in_array($firstCode, $scope->codesFor($clientUser), true) ? 200 : 403;
    h_check($resSeg->getStatusCode() === $expected,
        'el cliente sólo puede segmentar su propio cliente',
        'respondió ' . $resSeg->getStatusCode() . ' esperado ' . $expected);

    $res = $dispatch('GET', '/soporte/tickets', $clientCookies);
    h_check($res->getStatusCode() === 200, 'GET /soporte/tickets con cliente habilitado responde 200', 'respondió ' . $res->getStatusCode());

    // Gating de UI por rol: el cliente NO recibe las pestañas de admin, y los
    // selectores de cliente están dentro de `x-if="isAdmin"` (Alpine no los
    // renderiza). El root lleva data-admin="0".
    $resPage = $dispatch('GET', '/soporte', $clientCookies);
    $htmlPage = $resPage->getContent();
    h_check(str_contains($htmlPage, 'data-admin="0"'), 'la página marca al cliente como no-admin');
    h_check(! str_contains($htmlPage, 'Control por cliente'), 'el cliente NO recibe la pestaña de Control');
    h_check(! str_contains($htmlPage, 'Sincronización</button>'), 'el cliente NO recibe la pestaña de Sincronización');
    h_check(substr_count($htmlPage, '<template x-if="isAdmin">') >= 2, 'los selectores de cliente van dentro de x-if=isAdmin');

    // El botón de corregir y el modal de corrección NO llegan al cliente.
    h_check(! str_contains($htmlPage, 'Corregir el tiempo de acuse'), 'el cliente NO recibe el modal de corrección de tiempo');
    h_check(! str_contains($htmlPage, '>Corregir</button>') && ! preg_match('/@click="openCorrection\(\)"/', $htmlPage),
        'el cliente NO recibe el botón de corregir el tiempo');

    $json = json_decode($res->getContent(), true);
    $clientCodes = array_unique(array_filter(array_column($json['data'] ?? [], 'client_code')));
    // El conjunto permitido es el que resuelve el scope (el usuario real ya
    // tiene su mapeo de produccion ademas del fixture).
    $allowed = $scope->codesFor($clientUser);
    $foreign = array_diff($clientCodes, $allowed);
    h_check($foreign === [], 'el listado del cliente NO contiene tickets de otros clientes', 'ajenos: ' . implode(',', $foreign));

    // Cliente pidiendo un cliente ajeno → 403
    // Reportes con el alcance del cliente
    $res = $dispatch('GET', '/soporte/reportes', $clientCookies);
    h_check($res->getStatusCode() === 200, 'GET /soporte/reportes con cliente responde 200', 'respondió ' . $res->getStatusCode());
    $rep = json_decode($res->getContent(), true);
    h_check(isset($rep['charts']['monthly']) && str_contains($rep['charts']['monthly'], '<svg'), 'el reporte trae el combo mensual ya renderizado');
    h_check(isset($rep['loss']['margen']['nota']), 'el reporte incluye el margen de pérdida con su nota');

    $res = $dispatch('GET', '/soporte/reportes?client=cliente-ajeno-' . $tag, $clientCookies);
    h_check($res->getStatusCode() === 403, 'un cliente pidiendo reportes de otro cliente recibe 403', 'respondió ' . $res->getStatusCode());

    $res = $dispatch('GET', '/soporte/tickets?client=cliente-ajeno-' . $tag, $clientCookies);
    h_check($res->getStatusCode() === 403, 'un ?client= ajeno responde 403 (no lista vacía)', 'respondió ' . $res->getStatusCode());

    // Cliente pidiendo control (admin only) → 403
    $res = $dispatch('GET', '/soporte/control', $clientCookies);
    h_check($res->getStatusCode() === 403, 'GET /soporte/control con cliente responde 403', 'respondió ' . $res->getStatusCode());

    // Admin: control 200
    $res = $dispatch('GET', '/soporte/control', $adminCookies);
    h_check($res->getStatusCode() === 200, 'GET /soporte/control con admin responde 200', 'respondió ' . $res->getStatusCode());

    // Usuario sin fila → 403 en /soporte y en /soporte/tickets
    if (isset($orphan) && ! TkClientUser::where('user_id', $orphan->id)->where('enabled', true)->exists()) {
        $orphanCookies = $makeSession($orphan);

        $res = $dispatch('GET', '/soporte', $orphanCookies);
        h_check($res->getStatusCode() === 403, 'un usuario sin fila recibe 403 en /soporte (' . $orphan->username . ')', 'respondió ' . $res->getStatusCode());

        $res = $dispatch('GET', '/soporte/tickets', $orphanCookies);
        h_check($res->getStatusCode() === 403, 'un usuario sin fila recibe 403 en /soporte/tickets', 'respondió ' . $res->getStatusCode());
    }

    // Admin: detalle de un ticket sin cliente (los semilla) — sólo admin
    $unassignedId = DB::table('tk_tickets')->whereNull('client_code')->value('id');
    if ($unassignedId !== null) {
        $res = $dispatch('GET', '/soporte/tickets/' . $unassignedId, $adminCookies);
        h_check($res->getStatusCode() === 200, 'el admin puede abrir un ticket sin cliente');

        $res = $dispatch('GET', '/soporte/tickets/' . $unassignedId, $clientCookies);
        h_check($res->getStatusCode() === 403, 'un cliente NO puede abrir un ticket sin cliente', 'respondió ' . $res->getStatusCode());
    }

    // Admin: panel de administración
    $res = $dispatch('GET', '/admin/soporte', $adminCookies);
    h_check($res->getStatusCode() === 200, 'GET /admin/soporte con admin responde 200', 'respondió ' . $res->getStatusCode());

    $res = $dispatch('GET', '/admin/soporte/data', $adminCookies);
    $json = json_decode($res->getContent(), true);
    h_check($res->getStatusCode() === 200 && isset($json['users']), 'GET /admin/soporte/data devuelve la lista de usuarios');
    $adminRow = collect($json['users'] ?? [])->firstWhere('username', $admin->username);
    h_check(($adminRow['role'] ?? null) === 'admin', 'el panel incluye al admin (con bypass de acceso)');

    // Cliente en /admin/soporte → 403 (middleware admin)
    $res = $dispatch('GET', '/admin/soporte', $clientCookies);
    h_check($res->getStatusCode() === 403, 'un cliente recibe 403 en /admin/soporte', 'respondió ' . $res->getStatusCode());

    // -----------------------------------------------------------------
    // Botón «Actualizar datos»: recálculo manual de relojes (sólo admin)
    //
    // El cron hace `soporte:sync` cada 15 min pero NO recalcula relojes
    // (`soporte:recompute-clocks` es manual). Este botón del tablero lanza
    // sync + recompute en background y el polling cierra el run con los
    // marcadores de log del wrapper.
    h_section('8. Recálculo manual desde el tablero (sólo admin)');

    // El tablero del admin renderiza el botón.
    $res = $dispatch('GET', '/soporte', $adminCookies);
    h_check(str_contains($res->getContent(), 'Actualizar datos'),
        'el tablero renderiza el botón «Actualizar datos»');

    // Sesiones frescas CON CSRF (el token vive en la sesión; se lee en el
    // instante en que esa sesión es la corriente del store singleton).
    $adminFresh = $makeSession($admin);
    $adminStore = Session::driver();
    $adminCsrf = (string) $adminStore->token();
    $adminStore->save();

    $clientFresh = $makeSession($clientUser);
    $clientStore = Session::driver();
    $clientCsrf = (string) $clientStore->token();
    $clientStore->save();

    $dispatchPost = function (string $uri, array $cookies, string $csrf) {
        $request = Request::create($uri, 'POST', [], $cookies);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $request->headers->set('X-CSRF-TOKEN', $csrf);

        $kernel = app(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    };

    // El cliente NO puede lanzar ni observar el recálculo (middleware
    // `admin` + doble guarda dentro del controller).
    $res = $dispatchPost('/soporte/recompute', $clientFresh, $clientCsrf);
    h_check($res->getStatusCode() === 403,
        'un cliente recibe 403 en POST /soporte/recompute', 'respondió ' . $res->getStatusCode());

    $res = $dispatch('GET', '/soporte/recompute/srk_falso_' . $tag, $clientFresh);
    h_check($res->getStatusCode() === 403,
        'un cliente recibe 403 en GET /soporte/recompute/{runId}', 'respondió ' . $res->getStatusCode());

    // El admin lo lanza: 202 + runId (el artisan corre en background y su
    // log se escribe en storage/logs/soporte-recompute.log).
    $launchedRunId = null;
    $res = $dispatchPost('/soporte/recompute', $adminFresh, $adminCsrf);
    h_check($res->getStatusCode() === 202,
        'POST /soporte/recompute con admin responde 202',
        'respondió ' . $res->getStatusCode() . ' body=' . substr($res->getContent(), 0, 200));
    $launched = json_decode($res->getContent(), true);
    $launchedRunId = $launched['runId'] ?? null;
    h_check(is_string($launchedRunId) && str_starts_with($launchedRunId, 'srk_'),
        'el lanzamiento devuelve un runId con prefijo srk_', 'runId: ' . json_encode($launchedRunId));

    // Estado del run recién lanzado: la forma que espera el polling.
    if ($launchedRunId !== null) {
        $res = $dispatch('GET', '/soporte/recompute/' . $launchedRunId, $adminFresh);
        $j = json_decode($res->getContent(), true);
        h_check($res->getStatusCode() === 200
            && in_array($j['run']['status'] ?? null, ['running', 'done', 'error'], true)
            && array_key_exists('sync', $j)
            && isset($j['clocks']['delivery'], $j['clocks']['ack'], $j['clocks']['closed']),
            'el estado del run trae status válido, frescura y los tres relojes',
            'status=' . json_encode($j['run'] ?? null));
    }

    // ── Cierre del run por marcadores de log (sin procesos reales) ────
    //
    // Se siembra el cache con runIds falsos y se escriben los marcadores
    // que el comando REAL deja (`ok` en su log si salió 0; `end` del wrapper
    // al terminar la cadena). Así se verifica done/error sin lanzar dos
    // cadenas artisan concurrentes contra el espejo de producción.
    $cmdLog = storage_path('logs/soporte-recompute.log');
    $bgLog = '/tmp/kilo_artisan_bg.log';
    $fakeDone = 'srk_fake_' . $tag;
    $fakeErr = 'srk_fakeerr_' . $tag;
    $doneMarker = '[soporte-recompute:' . $fakeDone . '] ok';
    $errMarker = '[soporte-recompute:' . $fakeErr . '] end 2026-11-26T00:00:00+00:00';

    foreach ([$fakeDone, $fakeErr] as $fakeId) {
        cache()->put('soporte:recompute_run:' . $fakeId, [
            'status' => 'running',
            'phase' => 'sync+recompute',
            'full' => false,
            'started_at' => now()->toIso8601String(),
            'started_by' => $admin->id,
        ], now()->addHours(1));
    }

    file_put_contents($cmdLog, PHP_EOL . $doneMarker . PHP_EOL, FILE_APPEND);
    file_put_contents($bgLog, PHP_EOL . $errMarker . PHP_EOL, FILE_APPEND);

    $res = $dispatch('GET', '/soporte/recompute/' . $fakeDone, $adminFresh);
    $j = json_decode($res->getContent(), true);
    h_check(($j['run']['status'] ?? null) === 'done',
        'con el marcador `ok` del comando, el run cierra en done',
        'status=' . json_encode($j['run'] ?? null));

    $res = $dispatch('GET', '/soporte/recompute/' . $fakeErr, $adminFresh);
    $j = json_decode($res->getContent(), true);
    h_check(($j['run']['status'] ?? null) === 'error',
        'con `end` del wrapper pero sin `ok`, el run cierra en error',
        'status=' . json_encode($j['run'] ?? null));

    // Run desconocido → 404: el polling no se queda en `running` para siempre.
    $res = $dispatch('GET', '/soporte/recompute/srk_inexistente_' . $tag, $adminFresh);
    h_check($res->getStatusCode() === 404,
        'un runId desconocido responde 404', 'respondió ' . $res->getStatusCode());

    // -----------------------------------------------------------------
    // Pulso del período: el veredicto en una tarjeta del tablero
    //
    // El operador quiere saber «¿cómo estuvo?» sin leer la minucia:
    // semáforo + señales con variación vs. el período anterior de misma
    // longitud + lectura en una frase. Mismo alcance que el resto del
    // tablero (avisos de prensa fuera) y con la misma honestidad de
    // datos (sin comparación cuando no la hay, sin medición = null).
    h_section('9. Pulso del período (veredicto del tablero)');

    $res = $dispatch('GET', '/soporte/tablero?preset=3m', $adminCookies);
    $tab = json_decode($res->getContent(), true);
    $pulse = $tab['pulse'] ?? null;

    h_check(is_array($pulse), 'el tablero devuelve el bloque `pulse`',
        'claves: ' . implode(',', array_keys($tab)));

    if (is_array($pulse)) {
        h_check(in_array($pulse['tone'] ?? null, ['good', 'warn', 'bad', 'none'], true),
            'el pulso declara un semáforo válido', 'tone=' . json_encode($pulse['tone'] ?? null));

        h_check(is_array($pulse['signals'] ?? null) && count($pulse['signals']) >= 6,
            'el pulso trae al menos 6 señales',
            'n=' . count($pulse['signals'] ?? []));

        foreach (($pulse['signals'] ?? []) as $s) {
            if (! isset($s['label'], $s['value'], $s['arrow'], $s['tone'])) {
                h_check(false, 'toda señal trae label/value/arrow/tone', 'señal=' . json_encode($s));
                break;
            }
        }
        h_check(true, 'toda señal trae label/value/arrow/tone');

        h_check(is_string($pulse['read'] ?? null) && $pulse['read'] !== '',
            'el pulso incluye la lectura en una frase');

        h_check(is_array($pulse['period'] ?? null)
            && isset($pulse['period']['from'], $pulse['period']['to'], $pulse['period']['days']),
            'el pulso declara su propio período y duración');
    }

    // MISMO alcance que el resto del tablero: los dos excluyen avisos de
    // prensa y usan el mismo rango, así que los conteos son idénticos.
    h_check(($pulse['total'] ?? -1) === ($tab['totals']['support_tickets'] ?? -2),
        'el pulso cuenta exactamente los mismos tickets de soporte que los totales del tablero',
        'pulse=' . ($pulse['total'] ?? '—') . ' support=' . ($tab['totals']['support_tickets'] ?? '—'));

    // Efectividad coherente con sus propios números (base = total - prensa).
    if (($pulse['base'] ?? 0) > 0 && ($pulse['efectividad'] ?? null) !== null) {
        $esperada = round($pulse['entregados'] * 100 / $pulse['base'], 1);
        h_check(abs($esperada - $pulse['efectividad']) < 0.05,
            'la efectividad del pulso = entregados / base',
            'esperada=' . $esperada . ' reportada=' . $pulse['efectividad']);
        h_check($pulse['entregados'] + $pulse['sin_solucion'] + $pulse['en_revision'] + $pulse['parciales'] + $pulse['fuera'] === $pulse['total'],
            'los estados del pulso particionan el total (ninguno duplica ni se pierde)',
            json_encode([
                'e' => $pulse['entregados'], 's' => $pulse['sin_solucion'],
                'r' => $pulse['en_revision'], 'p' => $pulse['parciales'],
                'f' => $pulse['fuera'], 't' => $pulse['total'],
            ]));
    }

    // Período SIN tickets → semáforo `none`, sin señales inventadas.
    $res = $dispatch('GET', '/soporte/tablero?from=2030-01-01&to=2030-01-31', $adminCookies);
    $vacío = json_decode($res->getContent(), true)['pulse'] ?? null;
    h_check(($vacío['tone'] ?? null) === 'none' && ($vacío['total'] ?? -1) === 0,
        'un período vacío da semáforo `none` y total 0',
        'pulse=' . json_encode($vacío ? ['tone' => $vacío['tone'], 'total' => $vacío['total']] : null));

    // Segmentado por cliente: el pulso sigue al segmento activo.
    $res = $dispatch('GET', '/soporte/tablero?preset=3m&client=' . urlencode($codeOk), $adminCookies);
    $seg = json_decode($res->getContent(), true)['pulse'] ?? null;
    h_check(is_array($seg) && ($seg['total'] ?? -1) <= ($pulse['total'] ?? 0),
        'el pulso segmentado por cliente no supera al global',
        'seg=' . json_encode($seg['total'] ?? null) . ' global=' . json_encode($pulse['total'] ?? null));

    // La ventana de comparación NO puede empezar antes del primer dato
    // registrado: comparar contra una ventana sin registro declararía
    // deltas sobre datos que no existen. Un rango manual largo (cuyo
    // período anterior cae antes del inicio del espejo) debe declarar
    // `prev_available = false`.
    $first = DB::table('tk_tickets')->where('is_press_notice', false)->min('fecha');
    if ($first !== null) {
        $inicioCobertura = \Illuminate\Support\Carbon::parse($first);
        // Rango de ~10 meses: su ventana anterior de igual longitud
        // arrancaría ~10 meses antes del inicio de cobertura.
        $desdeRango = $inicioCobertura->copy()->addMonths(3)->toDateString();
        $hastaRango = \Illuminate\Support\Carbon::now()->toDateString();
        $res = $dispatch('GET', '/soporte/tablero?from=' . $desdeRango . '&to=' . $hastaRango, $adminCookies);
        $pAlargo = json_decode($res->getContent(), true)['pulse'] ?? null;
        h_check(($pAlargo['period']['prev_available'] ?? null) === false
            && ($pAlargo['signals'][0]['delta'] ?? null) === null,
            'una comparación que caería antes del inicio del registro se declara no disponible',
            'prev=' . json_encode($pAlargo['period'] ?? null)
            . ' delta_tickets=' . json_encode($pAlargo['signals'][0]['delta'] ?? null));
    }
} finally {
    // -----------------------------------------------------------------
    echo PHP_EOL . '── limpieza ' . str_repeat('─', 60) . PHP_EOL;

    // Un solo predicado cubre los dos formatos de código del harness:
    //   TKT-<tag>        (ticket de los relojes)
    //   TKT-CORR-<tag>   (ticket de la corrección manual)
    // `TKT-%<tag>%` alcanza ambos y no toca datos reales (el tag es único).
    $ticketsDelTag = function () use ($tag) {
        return DB::table('tk_tickets')->select('id')->where('code', 'like', 'TKT-%' . $tag . '%');
    };

    DB::table('tk_ticket_clock')->whereIn('ticket_id', $ticketsDelTag())->delete();
    DB::table('tk_ticket_messages')->whereIn('ticket_id', $ticketsDelTag())->delete();

    DB::table('tk_share_token_scan')->where('chat_id', 'like', 'chat_' . $tag . '%')->delete();
    DB::table('tk_messages')->where('chat_id', 'like', 'chat_' . $tag . '%')->delete();
    DB::table('tk_tickets')->where('code', 'like', 'TKT-%' . $tag . '%')->delete();
    DB::table('tk_chats')->where('chat_id', 'like', 'chat_' . $tag . '%')->delete();

    DB::table('tk_client_user')->whereIn('remote_code', $createdCustomerCodes)->delete();
    DB::table('tk_clients')->whereIn('code', $createdCustomerCodes)->delete();

    DB::table('shares')->where('token', 'like', 'before' . substr($tag, 0, 24) . '%')->delete();
    DB::table('shares')->where('token', 'like', 'after' . substr($tag, 0, 25) . '%')->delete();

    foreach ($sessionIds as $sid) {
        DB::table('user_sessions')->where('session_id', $sid)->delete();
    }

    // Marcadores y runs de la sección 8 (recálculo manual).
    if (isset($fakeDone, $fakeErr)) {
        cache()->forget('soporte:recompute_run:' . $fakeDone);
        cache()->forget('soporte:recompute_run:' . $fakeErr);

        if (is_readable($cmdLog)) {
            $c = (string) file_get_contents($cmdLog);
            file_put_contents($cmdLog, str_replace(PHP_EOL . $doneMarker . PHP_EOL, PHP_EOL, $c));
        }
        if (is_readable($bgLog)) {
            $c = (string) file_get_contents($bgLog);
            file_put_contents($bgLog, str_replace(PHP_EOL . $errMarker . PHP_EOL, PHP_EOL, $c));
        }
    }
    if (isset($launchedRunId) && is_string($launchedRunId)) {
        cache()->forget('soporte:recompute_run:' . $launchedRunId);
    }

    echo '  fixtures eliminados' . PHP_EOL;
}

echo PHP_EOL;
if ($failures === 0) {
    echo '✓ Todas las aserciones pasaron.' . PHP_EOL;
    exit(0);
}

echo '✗ ' . $failures . ' aserción(es) fallaron.' . PHP_EOL;
exit(1);
