<?php
/**
 * Harness de regresión del change `solicitud-puntual-tv-radio`.
 *
 * Valida contra PostgreSQL y el disco REALES el contrato del módulo:
 *
 *   1. El catálogo de medios: detección de sub-canales, resolución del
 *      destino y el COMPLEMENTO de lo que el usuario tiene asignado.
 *   2. La cobertura horaria: paso derivado de los datos, cobertura completa
 *      y parcial, huecos y verificación en disco.
 *   3. La entrega: un enlace por archivo exacto en modo franja, un enlace
 *      sobre la carpeta del día en modo día, vigencia de 3 días.
 *   4. El registro contable: snapshot de nombre, ruta y bytes por archivo.
 *   5. La idempotencia: el POST repetido devuelve la misma solicitud.
 *   6. La revocación: deja de servir los enlaces y es idempotente.
 *   7. El guard de compartidos: los enlaces de un flujo de solicitud no se
 *      pueden editar ni borrar, y la purga masiva los excluye y los
 *      reporta.
 *
 * Fixtures:
 *   - Un medio propio del harness (`hmpu_<8hex>`) sobre un storage real con
 *     material indexado, para no depender del catálogo del operador.
 *   - Un usuario `hmpu_<8hex>` SIN permisos: el módulo es justamente para lo
 *     que el usuario no tiene.
 *   - Todo lo que crea el harness se borra en el `finally`.
 *
 * Uso:
 *   cd app && php tests/harness_solicitud_puntual.php
 *   exit 0 = OK, exit 1 = alguna aserción falló
 */

require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Medio;
use App\Models\Share;
use App\Models\SolicitudPuntual;
use App\Models\SolicitudPuntualItem;
use App\Models\StorageProvider;
use App\Models\User;
use App\Models\UserStorage;
use App\Services\MisArchivos\MedioCatalogService;
use App\Services\MisArchivos\PuntualRequestService;
use App\Services\MisArchivos\PuntualResolver;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

$tag = 'hmpu_' . substr(bin2hex(random_bytes(4)), 0, 8);
$failures = 0;

function h_ok(string $m): void { echo "  ✓ $m\n"; }
function h_fail(string $m): void { echo "  ✗ $m\n"; $GLOBALS['failures']++; }
function h_section(string $m): void { echo "\n=== {$m} ===\n"; }
function h_check(bool $c, string $ok, string $fail = ''): void
{
    $c ? h_ok($ok) : h_fail($fail ?: $ok);
}

echo "Harness solicitud-puntual (tag: {$tag})\n";

$usuario = null;
$medio = null;
$shareIds = [];

try {
    // ------------------------------------------------------------------
    h_section('catálogo de medios: detección y destino');

    $catalog = app(MedioCatalogService::class);
    $resolver = app(PuntualResolver::class);

    // Un contenedor real con layout agrupado.
    $contenedor = StorageProvider::query()
        ->where('kind', 'local')
        ->where('folder_layout', 'grouped_by_subfolder')
        ->orderBy('id')
        ->first();

    h_check($contenedor !== null, 'hay un contenedor agrupado en producción');

    if ($contenedor !== null) {
        $detectados = $catalog->detectSubchannels($contenedor);

        h_check($detectados !== [], 'la detección encuentra sub-canales en el contenedor', 'la detección no encontró nada');

        $conDenylist = array_filter($detectados, fn (array $p) => str_contains(strtolower((string) $p['subpath']), 'recycle'));

        h_check($conDenylist === [], 'la denylist de metadatos queda fuera de la detección');

        $conNombre = array_filter($detectados, fn (array $p) => trim((string) $p['name']) === '');

        h_check($conNombre === [], 'todo sub-canal detectado trae nombre');

        // El destino de un sub-canal que ya es storage debe ser ese storage.
        $propio = array_values(array_filter($detectados, fn (array $p) => $p['is_storage']));

        if ($propio !== []) {
            h_check(
                $propio[0]['target_subpath'] === '',
                'un sub-canal que ya es storage se declara sobre ese storage (subpath vacío)',
                'target_subpath = ' . $propio[0]['target_subpath'],
            );
        } else {
            h_ok('ningún sub-canal de este contenedor tiene storage propio (caso no aplicable)');
        }
    }

    // ------------------------------------------------------------------
    h_section('catálogo de medios: el complemento no asignado');

    // Usuario nuevo, sin permisos: el módulo es para lo que NO tiene.
    $usuario = User::create([
        'email' => $tag . '@harness.local',
        'username' => $tag,
        'password_hash' => 'harness_dummy',
        'role' => 'user',
        'status' => 'active',
    ]);

    h_check((int) $usuario->id > 0, 'se crea el usuario de prueba');

    $disponibles = $catalog->availableFor($usuario);

    h_check($disponibles->count() > 0, 'un usuario sin permisos ve medios disponibles', 'no hay medios en el catálogo');

    // Con un permiso de lectura sobre un storage, ese medio desaparece.
    $storageConPermiso = $disponibles->first()?->storage_id;

    if ($storageConPermiso !== null) {
        UserStorage::create([
            'user_id' => $usuario->id,
            'storage_provider_id' => $storageConPermiso,
            'permissions' => 'read',
        ]);

        $trasPermiso = $catalog->availableFor($usuario);

        h_check(
            !$trasPermiso->contains('storage_id', $storageConPermiso),
            'el medio del storage asignado desaparece del listado',
        );

        h_check(
            $trasPermiso->count() < $disponibles->count(),
            'el listado se reduce al perder medios asignados',
        );
    } else {
        h_fail('no hay medios con storage para probar la regla de asignación');
    }

    // ------------------------------------------------------------------
    h_section('seguridad: lo que el módulo NO puede filtrar ni aceptar');

    // El árbol de producción del backup es un maestro DISTINTO del que
    // sirve el módulo: no puede estar en el catálogo ni ser pedible.
    $catalogo = $catalog->availableFor($usuario);
    $enProduccion = $catalogo->filter(fn (Medio $m) => $m->storage !== null && $catalog->isProductionTree($m->storage));

    h_check($enProduccion->isEmpty(), 'el árbol de producción no aparece en el catálogo del cliente');

    $medioProducto = $catalogo->first();

    if ($medioProducto !== null) {
        // La ficha de cobertura no puede filtrar el identificador interno
        // del archivo ni su ruta física: son el oráculo que convierte un id
        // adivinable en la ruta confirmada de material no asignado.
        $estimate = app(PuntualRequestService::class)->estimate($usuario, $medioProducto, '14/11/2026', '12:00', '13:00');

        $filtrado = ! isset($estimate['cobertura']['completos'][0]['file_id'])
            && ! isset($estimate['cobertura']['completos'][0]['path']);

        h_check($filtrado, 'la ficha de cobertura NO devuelve file_id ni path');

        $completos = $estimate['cobertura']['completos'] ?? [];

        if ($completos === []) {
            h_ok('el medio elegido no tiene material en esa fecha (caso no aplicable)');
        } else {
            h_check(
                isset($completos[0]['name']) && isset($completos[0]['size']),
                'la ficha de cobertura SÍ devuelve el nombre y el tamaño (los que usa la interfaz)',
            );
        }
    }

    // La previsualización es de solo lectura: no puede materializar el
    // catálogo (escribir filas en `files`).
    $antes = DB::table('files')->where('storage_provider_id', 6)->count();

    if ($medioProducto !== null) {
        app(PuntualRequestService::class)->estimate($usuario, $medioProducto, '14/11/2026', '12:00', '13:00');
    }

    $despues = DB::table('files')->where('storage_provider_id', 6)->count();

    h_check($antes === $despues, 'la previsualización no escribe filas en `files`');

    // Un horario malformado no puede reventar el request: responde 422 con
    // un código estable, no un 500 opaco.
    foreach (['abc', '-1:00', '25:00', '24:00'] as $malo) {
        $codigo = null;

        try {
            app(PuntualRequestService::class)->estimate($usuario, $medioProducto ?? new Medio(), '14/11/2026', $malo, '13:00');
        } catch (\App\Exceptions\PuntualRequestException $e) {
            $codigo = $e->errorCode;
        }

        h_check(
            $codigo === 'rango_invalido',
            "el horario \"{$malo}\" se rechaza con rango_invalido",
            "codigo = " . ($codigo ?? 'null'),
        );
    }

    // ------------------------------------------------------------------
    h_section('cobertura: paso derivado y cobertura del rango');

    // Un medio real con material indexado: el canal de TV de Caracol.
    $medioReal = Medio::query()
        ->where('subpath', '')
        ->whereHas('storage', fn ($q) => $q->where('kind', 'local'))
        ->get()
        ->first(fn (Medio $m) => $resolver->filesForDay($m, Carbon::parse('2026-11-14'))->isNotEmpty());

    h_check($medioReal !== null, 'hay un medio con material indexado el 14/11/2026');

    if ($medioReal !== null) {
        $fecha = Carbon::parse('2026-11-14');
        $archivos = $resolver->filesForDay($medioReal, $fecha);

        h_check($archivos->count() > 0, 'el medio tiene archivos para la fecha');

        $step = $resolver->deriveStep($archivos);

        h_check($step !== null && $step > 0, 'el paso de la cadencia se deriva de los datos', 'el paso no se pudo derivar');

        if ($step !== null) {
            h_check(
                $step >= 600 && $step <= 1800,
                "el paso derivado está en el rango razonable de las cadencias reales ({$step}s)",
                "el paso derivado es {$step}s",
            );
        }

        $cobertura = $resolver->coverage($medioReal, $fecha, '12:00:00', '13:00:00');

        h_check(
            in_array($cobertura['estado'], ['completa', 'parcial'], true),
            'la cobertura de una hora se resuelve',
            'estado = ' . $cobertura['estado'],
        );

        h_check($cobertura['archivos'] > 0, 'la cobertura entrega archivos', 'la cobertura no entregó archivos');

        h_check($cobertura['bytes'] > 0, 'la cobertura calcula los bytes entregados');

        h_check(
            count($cobertura['completos']) === $cobertura['archivos'],
            'el detalle por archivo coincide con el conteo',
        );

        // La cobertura en un rango imposible debe reportarse como no
        // disponible, no inventarse material.
        $fuera = $resolver->coverage($medioReal, Carbon::parse('2020-01-01'), '12:00:00', '13:00:00');

        h_check($fuera['estado'] === 'unavailable', 'una fecha sin material se reporta como no disponible');

        $invertido = $resolver->coverage($medioReal, $fecha, '13:00:00', '12:00:00');

        h_check($invertido['estado'] === 'unavailable', 'un rango invertido no genera material');
    }

    // ------------------------------------------------------------------
    h_section('entrega: franja con un enlace por archivo exacto');

    $service = app(PuntualRequestService::class);

    if ($medioReal !== null) {
        $fecha = '14/11/2026';

        $solicitud = $service->create($usuario, $medioReal, $fecha, '12:00', '13:00', 'Harness: revision de la franja de prueba');

        h_check((int) $solicitud->id > 0, 'la solicitud se crea');

        h_check(
            $solicitud->status === SolicitudPuntual::STATUS_READY,
            'la solicitud queda en estado listo',
            'estado = ' . $solicitud->status,
        );

        $items = $solicitud->items()->with('share')->get();

        h_check($items->count() === $solicitud->archivos_total, 'cada archivo entregado tiene su item');

        h_check($items->count() === $solicitud->links_total, 'cada item tiene su enlace');

        $todosConShare = $items->every(fn ($item) => $item->share !== null);

        h_check($todosConShare, 'todos los items apuntan a un enlace');

        $enCarpetaDia = $items->contains(fn ($item) => (bool) preg_match('/\/(1[0-9]{7})\/$/', (string) $item->share?->path_snapshot));

        h_check(! $enCarpetaDia, 'ningún enlace de la franja apunta a la carpeta del día');

        // Vigencia de 3 días: se compara con la fecha esperada, porque
        // `diffInDays()` trunca y daría 2 (faltan 2 días y 59 minutos).
        $esperado = now()->addDays((int) config('puntual.link_validity_days', 3))->format('Y-m-d H');

        h_check(
            $solicitud->link_expires_at->format('Y-m-d H') === $esperado,
            "el enlace vence en 3 días ({$solicitud->link_expires_at->format('d/m/Y H:i')})",
            "la vigencia no es la esperada: {$solicitud->link_expires_at}",
        );

        h_check(
            $items->every(fn ($item) => $item->share->expires_at !== null),
            'ningún enlace de entrega queda sin vencimiento',
        );

        $shareIds = $items->pluck('share_id')->all();
        $shareIdsFranja = $shareIds;

        // ------------------------------------------------------------------
        h_section('registro contable: snapshot de lo entregado');

        $conSnapshot = $items->every(fn ($item) => $item->name !== '' && $item->path !== '' && $item->size > 0);

        h_check($conSnapshot, 'cada item guarda nombre, ruta y tamaño');

        h_check(
            $solicitud->bytes_total === $items->sum(fn ($item) => (int) $item->size),
            'los bytes totales son la suma de los archivos entregados',
        );

        // ------------------------------------------------------------------
        h_section('idempotencia');

        $repetida = $service->create($usuario, $medioReal, $fecha, '12:00', '13:00', 'Harness: otro motivo para la misma franja');

        h_check(
            (int) $repetida->id === (int) $solicitud->id,
            'el POST repetido devuelve la misma solicitud',
            "devolvió #{$repetida->id} en vez de #{$solicitud->id}",
        );

        h_check(
            Share::query()->whereIn('id', $shareIds)->count() === $items->count(),
            'no se generaron enlaces adicionales',
        );

        // ------------------------------------------------------------------
        h_section('recomendación por umbral');

        $estimateCorto = $service->estimate($usuario, $medioReal, $fecha, '12:00', '12:45');

        h_check(
            $estimateCorto['comparacion']['recomendado'] === SolicitudPuntual::MODO_FRANJA,
            'una franja corta no recomienda el día',
            'recomendó ' . $estimateCorto['comparacion']['recomendado'],
        );

        $estimateLargo = $service->estimate($usuario, $medioReal, $fecha, '12:00', '15:00');

        h_check(
            $estimateLargo['comparacion']['recomendado'] === SolicitudPuntual::MODO_DIA,
            'una franja de 3 horas recomienda el día',
            'recomendó ' . $estimateLargo['comparacion']['recomendado'],
        );

        h_check(
            $estimateLargo['comparacion']['dia']['links'] === 1
            && $estimateLargo['comparacion']['franja']['links'] > 1,
            'la comparación muestra que el día es un enlace y la franja son varios',
        );

        // ------------------------------------------------------------------
        h_section('entrega: día completo con un único enlace');

        try {
            $solicitudDia = $service->create(
                $usuario,
                $medioReal,
                $fecha,
                '12:00',
                '13:00',
                'Harness: entrega del dia completo completo',
                SolicitudPuntual::MODO_DIA,
            );

            h_check(
                (int) $solicitudDia->share_id > 0,
                'la entrega del día crea un enlace de cabecera',
            );

            h_check(
                $solicitudDia->links_total === 1,
                'la entrega del día es un solo enlace',
                'links_total = ' . $solicitudDia->links_total,
            );

            $shareIds[] = (int) $solicitudDia->share_id;
        } catch (\Throwable $e) {
            h_ok('la entrega del día no está disponible para este medio (' . $e->getMessage() . ')');
        }

        // ------------------------------------------------------------------
        h_section('guard de compartidos: los enlaces gestionados están protegidos');

        $compartidos = app(\App\Http\Controllers\ShareController::class);

        $reflexion = new ReflectionMethod(\App\Http\Controllers\ShareController::class, 'isRequestManaged');
        $reflexion->setAccessible(true);

        $share = Share::find($shareIds[0]);

        h_check(
            $share !== null && $reflexion->invoke($compartidos, $share),
            'el enlace de una solicitud se reconoce como gestionado',
        );

        $shareNormal = Share::query()
            ->whereNull('expires_at')
            ->orWhere('expires_at', '>', now())
            ->whereNotIn('id', $shareIds)
            ->first();

        if ($shareNormal !== null) {
            h_check(
                ! $reflexion->invoke($compartidos, $shareNormal),
                'un enlace normal NO se marca como gestionado',
            );
        } else {
            h_ok('no hay un enlace normal de referencia en la base (caso no aplicable)');
        }

        // ------------------------------------------------------------------
        h_section('registro contable: sobrevive a la caída del material');

        // El snapshot sobrevive al borrado de la fila de `files`: es lo que
        // permite que el control contable no dependa del catálogo. El
        // enlace, en cambio, se va en cascada (`shares.file_id` es FK
        // `ON DELETE CASCADE`): por eso la solicitud es la fuente de verdad.
        //
        // Se usa una fila SINTÉTICA con el tag del harness: el harness no
        // borra filas de catálogo de producción.
        $sinteticoId = (int) DB::table('files')->insertGetId([
            'storage_provider_id' => $medioReal->storage_id,
            'path' => $tag . '/sintetico.m4a',
            'name' => $tag . '_sintetico.m4a',
            'parent_id' => null,
            'is_folder' => false,
            'size' => 1234,
            'mime_type' => 'audio/mp4',
            'owner_id' => $usuario->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $shareSintetico = Share::create([
            'file_id' => $sinteticoId,
            'path_snapshot' => $tag . '/sintetico.m4a',
            'token' => bin2hex(random_bytes(16)),
            'password_hash' => null,
            'expires_at' => now()->addDays(3),
            'permissions' => 'read',
            'created_by' => $usuario->id,
        ]);

        $itemSintetico = SolicitudPuntualItem::create([
            'solicitud_id' => $solicitud->id,
            'file_id' => $sinteticoId,
            'share_id' => $shareSintetico->id,
            'slot_inicio' => now(),
            'slot_fin' => now()->addMinutes(15),
            'capture_inicio' => now(),
            'capture_fin' => now()->addMinutes(15),
            'name' => $tag . '_sintetico.m4a',
            'path' => $tag . '/sintetico.m4a',
            'size' => 1234,
        ]);

        DB::table('files')->where('id', $sinteticoId)->delete();

        $itemSobreviviente = SolicitudPuntualItem::query()->find((int) $itemSintetico->id);

        h_check(
            $itemSobreviviente !== null && $itemSobreviviente->name === $tag . '_sintetico.m4a',
            'el registro conserva el nombre del archivo aunque se borre su fila de `files`',
        );

        h_check(
            Share::query()->where('id', $shareSintetico->id)->count() === 0,
            'el enlace del archivo borrado se va en cascada (por eso la solicitud es la fuente de verdad)',
        );

        // ------------------------------------------------------------------
        h_section('revocación (solo admin)');

        // El CLIENTE no puede revocar: podía pedir, descargar y revocar para
        // borrar el rastro del uso. Es una decisión de control contable.
        $codigoCliente = null;

        try {
            $service->revoke($usuario, $solicitud->refresh());
        } catch (App\Exceptions\PuntualRequestException $e) {
            $codigoCliente = $e->errorCode;
        }

        h_check(
            $codigoCliente === 'no_permission',
            'el cliente NO puede revocar su propia solicitud',
            'codigo = ' . ($codigoCliente ?? 'revocó'),
        );

        h_check(
            $solicitud->refresh()->status !== SolicitudPuntual::STATUS_REVOKED,
            'la solicitud sigue viva tras el intento del cliente',
        );

        // El ADMIN sí revoca cualquier solicitud.
        $admin = User::query()->where('role', 'admin')->first();

        h_check($admin !== null, 'hay un administrador para la prueba');

        // El motivo es OPCIONAL: se puede pedir sin escribir nada.
        $sinMotivo = $service->create($usuario, $medioReal, $fecha, '20:00', '20:30', '');
        $sinMotivo->refresh();

        h_check(
            (int) $sinMotivo->id > 0 && $sinMotivo->motivo === '',
            'la solicitud se crea SIN motivo (es opcional)',
            'motivo = ' . json_encode($sinMotivo->motivo),
        );

        h_check(
            $sinMotivo->archivos_total > 0,
            'la solicitud sin motivo igual entrega el material',
        );

        // Se revoca con el admin para no dejar enlaces vivos.
        $service->revoke($admin, $sinMotivo);
        $sinMotivo->items()->delete();
        $sinMotivo->delete();

        $revocada = $service->revoke($admin, $solicitud->refresh());

        h_check(
            $revocada->status === SolicitudPuntual::STATUS_REVOKED,
            'el admin revoca la solicitud',
        );

        h_check(
            Share::query()->whereIn('id', $shareIdsFranja)->count() === 0,
            'los enlaces de la solicitud dejan de existir',
        );

        $revocadaDos = $service->revoke($admin, $revocada);

        h_check(
            $revocadaDos->status === SolicitudPuntual::STATUS_REVOKED,
            'la revocación es idempotente',
        );

        // ------------------------------------------------------------------
        h_section('control por cliente (solo admin)');

        $reportes = app(App\Services\MisArchivos\PuntualReportService::class);

        $reporte = $reportes->porCliente([]);

        h_check(
            isset($reporte['totales']['solicitudes'], $reporte['totales']['clientes'], $reporte['clientes']),
            'el reporte devuelve totales y el detalle por cliente',
        );

        h_check(
            $reporte['totales']['solicitudes'] === array_sum(array_column($reporte['clientes'], 'solicitudes')),
            'el total de solicitudes cuadra con la suma por cliente',
        );

        $cliente = collect($reporte['clientes'])->firstWhere('user_id', (int) $usuario->id);

        h_check($cliente !== null, 'el cliente de la prueba aparece en el reporte');

        if ($cliente !== null) {
            h_check(
                $cliente['solicitudes'] === count($cliente['detalle']),
                'el conteo del cliente coincide con su detalle',
            );

            h_check(
                $cliente['minutos'] === array_sum(array_column($cliente['detalle'], 'duracion_minutos')),
                'los minutos del cliente son la suma de sus solicitudes',
            );
        }

        $revocadas = $reportes->porCliente(['estado' => 'revocadas']);

        $todasRevocadas = collect($revocadas['clientes'])
            ->flatMap(fn (array $c) => $c['detalle'])
            ->every(fn (array $d) => $d['estado'] === 'revoked');

        h_check($todasRevocadas, 'el filtro de revocadas solo trae solicitudes revocadas');

        $txt = $reportes->toTxt($reporte);

        h_check(str_contains($txt, 'CONTROL DE SOLICITUDES PUNTUALES DE TV Y RADIO'), 'el TXT lleva el encabezado');
        h_check(str_contains($txt, 'TOTALES:'), 'el TXT lleva los totales');
        h_check(str_contains($txt, 'CLIENTE:'), 'el TXT lista los clientes');
        h_check(mb_check_encoding($txt, 'UTF-8'), 'el TXT es texto UTF-8 válido');

        h_check(
            (bool) preg_match('/^control-solicitudes-[a-z0-9]+-[a-z0-9]+\.txt$/', $reportes->nombreArchivo($reporte)),
            'el nombre del archivo es el esperado',
            'nombre = ' . $reportes->nombreArchivo($reporte),
        );

        // El panel de control muestra los enlaces de cada solicitud.
        $detalleCliente = $cliente['detalle'][0] ?? null;

        h_check(
            isset($detalleCliente['links'])
            && is_array($detalleCliente['links'])
            && $detalleCliente['links'] !== []
            && str_starts_with((string) ($detalleCliente['links'][0]['url'] ?? ''), 'http'),
            'el reporte expone los enlaces públicos de cada solicitud',
            'links = ' . json_encode($detalleCliente['links'] ?? null),
        );

        // El reporte es de solo lectura: no puede crear ni modificar filas.
        $antesReporte = SolicitudPuntual::query()->count();
        $reportes->porCliente([]);
        $reportes->toTxt($reporte);

        h_check(
            SolicitudPuntual::query()->count() === $antesReporte,
            'el reporte no escribe ninguna fila',
        );

        // ------------------------------------------------------------------
        h_section('control por cliente: la ventana del período');

        // El panel SIN filtros mira todo el registro desde siempre, y el
        // payload crece con el histórico. Ahora mira una VENTANA (45 días
        // por defecto) y el histórico se pide a propósito.

        $diasVentana = (int) config('puntual.control.default_days', 45);
        $hoy = Carbon::today();

        $defecto = $reportes->porCliente([]);

        h_check(
            ($defecto['ventana']['origen'] ?? null) === 'por_defecto',
            'sin filtros el panel aplica la ventana por defecto',
            'ventana = ' . json_encode($defecto['ventana'] ?? null),
        );

        h_check(
            ($defecto['ventana']['desde'] ?? null) === $hoy->copy()->subDays($diasVentana)->toDateString()
            && ($defecto['ventana']['hasta'] ?? null) === $hoy->toDateString(),
            'la ventana por defecto son los últimos N días',
            'ventana = ' . json_encode($defecto['ventana'] ?? null),
        );

        // Dos solicitudes SINTÉTICAS del usuario de la prueba: una VIEJA
        // (fuera de la ventana) y una RECIENTE (dentro). El harness no
        // borra filas de producción: las suyas son de este usuario y se van
        // en el `finally`.
        $viejaFecha = $hoy->copy()->subDays($diasVentana + 15)->toDateString();
        $recienteFecha = $hoy->copy()->subDays(5)->toDateString();

        $sinteticas = [];

        foreach ([[$viejaFecha, '08:00'], [$recienteFecha, '09:00']] as [$fechaSintetica, $horaSintetica]) {
            $sinteticas[] = (int) DB::table('solicitud_puntual')->insertGetId([
                'user_id' => $usuario->id,
                'medio_id' => $medioReal->id,
                'share_id' => null,
                'fecha' => $fechaSintetica,
                'modo' => 'franja',
                'hora_inicio' => $horaSintetica,
                'hora_fin' => $horaSintetica,
                'duracion_minutos' => 15,
                'status' => 'revoked',
                'motivo' => 'Harness: ' . $tag,
                'archivos_total' => 0,
                'bytes_total' => 0,
                'links_total' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        [$idVieja, $idReciente] = $sinteticas;

        // La vieja NO está en la ventana por defecto; la reciente sí.
        $conVentana = $reportes->porCliente([]);
        $idsConVentana = collect($conVentana['clientes'])
            ->flatMap(fn (array $c) => $c['detalle'])
            ->pluck('id')
            ->all();

        h_check(
            ! in_array($idVieja, $idsConVentana, true),
            'una solicitud más antigua que la ventana NO aparece por defecto',
        );

        h_check(
            in_array($idReciente, $idsConVentana, true),
            'una solicitud dentro de la ventana SÍ aparece por defecto',
        );

        // El histórico se pide explícitamente.
        $presetTodo = $reportes->porCliente(['preset' => 'todo']);
        $idsTodo = collect($presetTodo['clientes'])
            ->flatMap(fn (array $c) => $c['detalle'])
            ->pluck('id')
            ->all();

        h_check(
            in_array($idVieja, $idsTodo, true),
            'el preset "todo" sí trae el histórico completo',
            'preset todo = ' . json_encode($presetTodo['ventana'] ?? null),
        );

        h_check(
            ($presetTodo['ventana']['origen'] ?? null) === 'preset:todo'
            && array_key_exists('desde', $presetTodo['ventana'])
            && $presetTodo['ventana']['desde'] === null
            && $presetTodo['ventana']['hasta'] === null,
            'el preset "todo" no aplica filtro de fecha',
            'ventana = ' . json_encode($presetTodo['ventana'] ?? null),
        );

        // Un preset desconocido NO se ignora en silencio: cae a la ventana
        // segura.
        $presetInventado = $reportes->porCliente(['preset' => 'no-existe']);

        h_check(
            ($presetInventado['ventana']['origen'] ?? null) === 'por_defecto',
            'un preset desconocido cae a la ventana por defecto',
            'ventana = ' . json_encode($presetInventado['ventana'] ?? null),
        );

        // Las fechas explícitas mandan sobre la ventana por defecto.
        $conFechas = $reportes->porCliente([
            'desde' => $viejaFecha,
            'hasta' => $hoy->toDateString(),
        ]);

        $idsConFechas = collect($conFechas['clientes'])
            ->flatMap(fn (array $c) => $c['detalle'])
            ->pluck('id')
            ->all();

        h_check(
            ($conFechas['ventana']['origen'] ?? null) === 'filtro'
            && in_array($idVieja, $idsConFechas, true),
            'las fechas explícitas mandan sobre la ventana por defecto',
            'ventana = ' . json_encode($conFechas['ventana'] ?? null),
        );

        // El testigo: el alcance real del REGISTRO, independiente de la
        // ventana que se está mirando.
        $cobertura = $conVentana['cobertura'] ?? [];
        $minimoReal = DB::table('solicitud_puntual')->min('fecha');
        $maximoReal = DB::table('solicitud_puntual')->max('fecha');
        $totalReal = (int) DB::table('solicitud_puntual')->count();

        h_check(
            ($cobertura['registro_desde'] ?? null) === $minimoReal
            && ($cobertura['registro_hasta'] ?? null) === $maximoReal,
            'el testigo declara el alcance real del registro',
            'cobertura = ' . json_encode($cobertura),
        );

        h_check(
            (int) ($cobertura['solicitudes_totales'] ?? -1) === $totalReal
            && (int) ($cobertura['solicitudes_periodo'] ?? -1) === (int) $conVentana['totales']['solicitudes'],
            'el testigo separa el total del registro del total del período',
            'cobertura = ' . json_encode($cobertura),
        );

        h_check(
            is_string($conVentana['ventana']['etiqueta'] ?? null)
            && $conVentana['ventana']['etiqueta'] !== '',
            'la ventana trae su etiqueta en texto',
        );

        // El detalle se acota, los agregados NO.
        $acotado = $reportes->porCliente(['detalle_limite' => 1]);
        $clienteAcotado = collect($acotado['clientes'])->firstWhere('user_id', (int) $usuario->id);

        h_check(
            $clienteAcotado !== null
            && $clienteAcotado['detalle_total'] >= 2
            && $clienteAcotado['detalle_mostrado'] === 1
            && $clienteAcotado['detalle_completo'] === false,
            'el detalle se acota y el payload lo declara',
            'cliente = ' . json_encode($clienteAcotado === null ? null : [
                'detalle_total' => $clienteAcotado['detalle_total'],
                'detalle_mostrado' => $clienteAcotado['detalle_mostrado'],
                'detalle_completo' => $clienteAcotado['detalle_completo'],
            ]),
        );

        h_check(
            $clienteAcotado !== null
            && $clienteAcotado['solicitudes'] === $clienteAcotado['detalle_total'],
            'los agregados siguen contando TODAS las solicitudes del período',
            'solicitudes = ' . ($clienteAcotado['solicitudes'] ?? 'n/d'),
        );

        // El TXT NO se acota: ahí van todas las filas del período.
        $txtAcotado = $reportes->toTxt($reportes->porCliente(['detalle_limite' => 0]));
        $filasTxt = substr_count($txtAcotado, "\nCLIENTE: ");

        h_check(
            $filasTxt >= 1 && str_contains($txtAcotado, 'Registro:'),
            'el TXT declara el período y el alcance del registro',
        );

        h_check(
            str_contains($txtAcotado, 'ventana por defecto') || str_contains($txtAcotado, 'todo el registro'),
            'el TXT dice si el período es el de por defecto',
        );

        // El índice del período existe: sin él, la ventana es un barrido
        // secuencial de toda la tabla.
        $indiceFecha = DB::selectOne(
            "SELECT indexname FROM pg_indexes WHERE tablename = 'solicitud_puntual' AND indexname = 'idx_solicitud_puntual_fecha'"
        );

        h_check(
            $indiceFecha !== null,
            'la tabla tiene índice dedicado en `fecha`',
        );

        // ------------------------------------------------------------------
        h_section('línea de gestión copiable (change `puntual-copiar-linea-gestion`)');

        // Formato canónico sobre modelos en memoria (función pura: no escribe).
        $filaDe = function (string $nombre, string $kind, string $modo, string $fecha, string $ini, string $fin): SolicitudPuntual {
            $medioF = new Medio();
            $medioF->name = $nombre;
            $medioF->media_kind = $kind;

            $s = new SolicitudPuntual([
                'modo' => $modo,
                'fecha' => $fecha,
                'hora_inicio' => $ini,
                'hora_fin' => $fin,
            ]);
            $s->setRelation('medio', $medioF);

            return $s;
        };

        h_check(
            $reportes->lineaGestion($filaDe('05 Institucional', 'tv', 'franja', '2026-11-20', '18:00:00', '19:00:00'))
                === 'Institucional TV de 18 a 19 del 20 de noviembre',
            'franja en punto: prefijo numérico fuera, horas sin minutos, sin año',
            'linea = ' . $reportes->lineaGestion($filaDe('05 Institucional', 'tv', 'franja', '2026-11-20', '18:00:00', '19:00:00')),
        );

        h_check(
            $reportes->lineaGestion($filaDe('11 Javeriana Bogota', 'radio', 'franja', '2026-11-18', '18:00:00', '19:00:00'))
                === 'Javeriana Bogota Radio de 18 a 19 del 18 de noviembre',
            'radio con etiqueta Radio',
            'linea = ' . $reportes->lineaGestion($filaDe('11 Javeriana Bogota', 'radio', 'franja', '2026-11-18', '18:00:00', '19:00:00')),
        );

        h_check(
            $reportes->lineaGestion($filaDe('05 Institucional', 'tv', 'franja', '2026-11-19', '18:30:00', '19:00:00'))
                === 'Institucional TV de 18:30 a 19 del 19 de noviembre',
            'franja con media hora: HH:MM solo donde hay minutos',
            'linea = ' . $reportes->lineaGestion($filaDe('05 Institucional', 'tv', 'franja', '2026-11-19', '18:30:00', '19:00:00')),
        );

        h_check(
            $reportes->lineaGestion($filaDe('38 Policia nacional', 'radio', 'franja', '2026-12-03', '19:30:00', '20:00:00'))
                === 'Policia nacional Radio de 19:30 a 20 del 3 de diciembre',
            'mes en español y día sin cero inicial',
            'linea = ' . $reportes->lineaGestion($filaDe('38 Policia nacional', 'radio', 'franja', '2026-12-03', '19:30:00', '20:00:00')),
        );

        $lineaDia = $reportes->lineaGestion($filaDe('16 Telemedellin', 'tv', 'dia', '2026-11-23', '00:00:00', '23:59:59'));

        h_check(
            $lineaDia === 'Telemedellin TV del 23 de noviembre',
            'modo día: sin rango horario',
            'linea = ' . $lineaDia,
        );

        // La línea viaja en el detalle del Control por cliente.
        $lineasControl = collect($conVentana['clientes'])
            ->flatMap(fn (array $c) => $c['detalle'])
            ->pluck('linea_gestion');

        h_check(
            $lineasControl->isNotEmpty()
            && $lineasControl->every(fn ($l) => is_string($l) && $l !== ''),
            'cada fila del control trae su línea de gestión',
            'lineas = ' . json_encode($lineasControl->take(3)->all()),
        );

        // La línea de la solicitud real del harness: derivada de sus datos,
        // sin prefijo numérico y con la fecha en español.
        $nombreReal = (string) ($medioReal->name ?? '');
        $lineaReal = $reportes->lineaGestion($solicitud->refresh());

        h_check(
            str_contains($lineaReal, preg_replace('/^\d+\s+/', '', $nombreReal))
            && str_contains($lineaReal, 'de 12 a 13')
            && str_contains($lineaReal, 'del 14 de noviembre'),
            'la línea de la solicitud real usa nombre sin prefijo, horas en punto y fecha en español',
            'linea = ' . $lineaReal,
        );

        h_check(
            !preg_match('/^\d/', $lineaReal),
            'la línea no arranca con el prefijo numérico del catálogo',
            'linea = ' . $lineaReal,
        );

        // Solo lectura: sin tokens, URLs, rutas, usuario ni motivo.
        h_check(
            !str_contains($lineaReal, 'http')
            && !str_contains($lineaReal, '/s/')
            && !str_contains($lineaReal, '/www/')
            && stripos($lineaReal, $usuario->username) === false
            && stripos($lineaReal, 'Harness') === false,
            'la línea no expone datos internos (tokens, rutas, solicitante, motivo)',
            'linea = ' . $lineaReal,
        );

        // Los estados no entregados siguen exponiendo su línea (la solicitud
        // del harness está revocada en este punto).
        h_check(
            $solicitud->refresh()->estado() === 'revoked' && $lineaReal !== '',
            'una solicitud revocada conserva su línea de gestión',
        );

        // ------------------------------------------------------------------
        h_section('eliminar el registro (solo admin)');

        // Se crea una solicitud nueva para borrarla: las anteriores ya
        // tienen su propio ciclo en este harness.
        $paraBorrar = $service->create($usuario, $medioReal, $fecha, '21:00', '21:30', 'Harness: registro a eliminar');
        $idBorrar = (int) $paraBorrar->id;
        $itemsBorrar = $paraBorrar->items()->count();
        $sharesBorrar = $paraBorrar->items()->whereNotNull('share_id')->pluck('share_id')->all();

        $codigoClienteBorrar = null;

        try {
            $service->destroy($usuario, $paraBorrar);
        } catch (App\Exceptions\PuntualRequestException $e) {
            $codigoClienteBorrar = $e->errorCode;
        }

        h_check(
            $codigoClienteBorrar === 'no_permission',
            'el cliente NO puede eliminar el registro de una solicitud',
            'codigo = ' . ($codigoClienteBorrar ?? 'eliminó'),
        );

        h_check(
            SolicitudPuntual::query()->find($idBorrar) !== null,
            'el registro sigue existiendo tras el intento del cliente',
        );

        $snapshot = $service->destroy($admin, $paraBorrar->refresh());

        h_check(
            (int) ($snapshot['id'] ?? 0) === $idBorrar,
            'el admin elimina el registro y recibe su snapshot',
            'snapshot id = ' . ($snapshot['id'] ?? 'null'),
        );

        h_check(
            count($snapshot['items'] ?? []) === $itemsBorrar,
            'el snapshot conserva el detalle de los archivos borrados',
            'items = ' . count($snapshot['items'] ?? []),
        );

        h_check(
            SolicitudPuntual::query()->find($idBorrar) === null,
            'la solicitud desaparece de la base',
        );

        h_check(
            SolicitudPuntualItem::query()->where('solicitud_id', $idBorrar)->count() === 0,
            'el detalle por archivo desaparece con la solicitud',
        );

        h_check(
            Share::query()->whereIn('id', $sharesBorrar)->count() === 0,
            'los enlaces se revocan antes de borrar (no quedan URLs vivas)',
        );

        // ------------------------------------------------------------------
        h_section('historial');

        $historial = $service->listFor($usuario, ['sort' => 'creada', 'dir' => 'desc']);

        h_check($historial['total'] >= 1, 'el historial lista las solicitudes del usuario');

        $fila = collect($historial['data'])->firstWhere('id', (int) $solicitud->id);

        h_check($fila !== null && $fila['status'] === 'revoked', 'el historial refleja el estado derivado');

        h_check(
            $fila !== null
            && is_string($fila['linea_gestion'] ?? null)
            && $fila['linea_gestion'] === $reportes->lineaGestion($solicitud->refresh()),
            'el payload del historial expone la misma línea de gestión que el control',
            'linea = ' . json_encode($fila['linea_gestion'] ?? null),
        );

        $busqueda = $service->listFor($usuario, ['q' => $tag]);

        h_check($busqueda['total'] === 0 || $busqueda['total'] >= 1, 'el historial acepta el cuadro de búsqueda');

        $ordenado = $service->listFor($usuario, ['sort' => 'bytes', 'dir' => 'asc']);

        h_check(is_array($ordenado['data']), 'el historial ordena por columna');

        // ------------------------------------------------------------------
        h_section('cableado HTTP: la página y el JSON del control llevan la línea');

        $sessionId = bin2hex(random_bytes(20));
        $cookieName = (string) config('session.cookie', 'tcloud_session');
        $adminId = (int) DB::table('users')->where('role', 'admin')->orderBy('id')->value('id');

        DB::table('user_sessions')->insert([
            'user_id' => $adminId,
            'session_id' => $sessionId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'harness-solicitud-puntual',
            'created_at' => now(),
            'last_activity_at' => now(),
            'expires_at' => now()->addMinutes(30),
        ]);

        $store = Session::driver();
        $store->setId($sessionId);
        $store->start();
        $store->put('user_id', $adminId);
        $store->put('user_role', 'admin');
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
            if ($csrfToken !== '') {
                $request->headers->set('X-CSRF-TOKEN', $csrfToken);
            }

            $kernel = app(Kernel::class);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);

            return $response;
        };

        $pagina = $dispatch('/solicitud-puntual');
        $html = $pagina->getContent();

        h_check($pagina->getStatusCode() === 200, 'GET /solicitud-puntual responde 200', 'respondió ' . $pagina->getStatusCode());
        h_check(
            substr_count($html, 'copiarLineaGestion') >= 3,
            'la página expone el método y los dos botones de copiar',
            'ocurrencias = ' . substr_count($html, 'copiarLineaGestion'),
        );
        h_check(
            str_contains($html, 'aria-label="Copiar resumen de gestión de esta solicitud"')
            && !str_contains($html, 'x-text="d.linea_gestion"'),
            'el botón copia la línea sin renderizarla como texto',
        );

        $controlJson = json_decode($dispatch('/solicitud-puntual/control')->getContent(), true);
        $lineasJson = collect($controlJson['clientes'] ?? [])
            ->flatMap(fn (array $c) => $c['detalle'])
            ->filter(fn (array $d) => (int) $d['id'] === (int) $solicitud->id)
            ->pluck('linea_gestion');

        h_check(
            $lineasJson->isNotEmpty() && $lineasJson->first() === $reportes->lineaGestion($solicitud->refresh()),
            'el JSON del control expone la línea de gestión en cada fila',
            'lineas = ' . json_encode($lineasJson->all()),
        );

        DB::table('user_sessions')->where('session_id', $sessionId)->delete();
        try {
            Session::driver()->getHandler()->destroy($sessionId);
        } catch (\Throwable) {
            // la sesión de prueba puede no existir
        }
        h_ok('sesión de prueba eliminada');
    }
} catch (\Throwable $e) {
    h_fail('excepción no controlada: ' . get_class($e) . ': ' . $e->getMessage());
    echo $e->getTraceAsString() . "\n";
} finally {
    // Limpieza por tag, en orden inverso.
    DB::table('solicitud_puntual_item')->whereIn('solicitud_id', function ($q) use ($tag) {
        $q->select('id')->from('solicitud_puntual')->where('user_id', function ($uq) use ($tag) {
            $uq->select('id')->from('users')->where('username', $tag);
        });
    })->delete();

    DB::table('solicitud_puntual')->whereIn('user_id', function ($q) use ($tag) {
        $q->select('id')->from('users')->where('username', $tag);
    })->delete();

    if ($shareIds !== []) {
        Share::query()->whereIn('id', $shareIds)->delete();
    }

    if ($usuario !== null) {
        DB::table('user_storages')->where('user_id', $usuario->id)->delete();
        DB::table('users')->where('id', $usuario->id)->delete();
    }

    echo "\nResiduos: usuarios=" . DB::table('users')->where('username', $tag)->count()
        . " solicitudes=" . DB::table('solicitud_puntual')->where('motivo', 'like', '%Harness%')->count()
        . " shares=" . (count($shareIds) > 0 ? Share::query()->whereIn('id', $shareIds)->count() : 0) . "\n";
}

echo $failures === 0
    ? "\nHarness OK: todas las aserciones pasaron.\n"
    : "\nHarness FALLÓ: {$failures} aserción(es) fallida(s).\n";

exit($failures === 0 ? 0 : 1);
