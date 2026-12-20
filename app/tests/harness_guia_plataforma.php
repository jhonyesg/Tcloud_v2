<?php
/**
 * Harness de validación — change `guia-plataforma-interactiva`.
 *
 * Contrato verificado:
 *  1. La guía existe para admin y cliente, con módulos filtrados por capacidad.
 *  2. Ningún módulo ofrece lo que el usuario no tiene habilitado.
 *  3. Cada paso tiene texto, título y captura real existente en disco.
 *  4. El PDF viejo ya no se referencia en los dashboards (pero el archivo sigue).
 *  5. El reproductor tiene autoplay, flechas, Esc y narración pregrabada (sin síntesis).
 *  8. El guion de narración cubre cada paso, es pronunciable, y el guion NO viaja al front.
 *
 * Uso: cd app && php tests/harness_guia_plataforma.php
 * Exit: 0 = OK, 1 = alguna aserción falló.
 */

require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\User;
use App\Services\Guias\GuiaPlataformaService;

$failures = 0;
$skips = [];

function h_ok(string $msg): void { echo "  ✓ $msg\n"; }
function h_fail(string $msg): void { echo "  ✗ $msg\n"; $GLOBALS['failures']++; }
function h_section(string $msg): void { echo "\n=== $msg ===\n"; }
function h_skip(string $msg): void { echo "  SKIP  $msg\n"; $GLOBALS['skips'][] = $msg; }
function h_check(bool $cond, string $ok, string $fail): void {
    if ($cond) h_ok($ok); else h_fail($fail);
}

echo "Harness guia-plataforma-interactiva\n";

$config = config('guia_plataforma');
$adminView = file_get_contents(__DIR__ . '/../resources/views/dashboard/admin.blade.php');
$clientView = file_get_contents(__DIR__ . '/../resources/views/dashboard/user.blade.php');
$partial = file_get_contents(__DIR__ . '/../resources/views/dashboard/partials/_guia_plataforma.blade.php');
$js = file_get_contents(__DIR__ . '/../public/js/guia-plataforma.js');
$controller = file_get_contents(__DIR__ . '/../app/Http/Controllers/DashboardController.php');

h_section('1. Configuración y capturas');
$modulesConfig = $config['modules'] ?? [];
h_check(count($modulesConfig) >= 15, 'catálogo con ' . count($modulesConfig) . ' módulos', 'catálogo incompleto');
$missingImages = [];
$emptySteps = [];
foreach ($modulesConfig as $id => $module) {
    foreach ($module['steps'] ?? [] as $step) {
        if (empty($step['title']) || empty($step['text'])) {
            $emptySteps[] = $id;
        }
        if (!empty($step['image']) && !file_exists(public_path(ltrim($step['image'], '/')))) {
            $missingImages[] = $step['image'];
        }
        if (!empty($module['admin_image']) && !file_exists(public_path(ltrim($module['admin_image'], '/')))) {
            $missingImages[] = $module['admin_image'];
        }
    }
}
h_check($emptySteps === [], 'todos los pasos tienen título y texto', 'pasos vacíos: ' . implode(',', array_unique($emptySteps)));
h_check($missingImages === [], 'todas las capturas existen en disco', 'capturas faltantes: ' . implode(',', array_unique($missingImages)));
h_check(($config['autoplay_ms'] ?? 0) >= 12000, 'autoplay >= 12s si se activa manualmente', 'autoplay demasiado rápido');
h_check(($config['autoplay_default'] ?? true) === false, 'ritmo pausado por defecto (sin avance automático)', 'avanza solo al abrir');
$conHighlight = 0;
foreach ($modulesConfig as $module) {
    foreach ($module['steps'] ?? [] as $step) {
        if (!empty($step['highlight']['label'])) $conHighlight++;
    }
}
h_check($conHighlight >= 5, 'pasos con resaltado "mira acá / clic acá"', 'faltan resaltados de interacción');

h_section('2. Usuarios reales (solo lectura)');
$admin = User::where('role', 'admin')->orderBy('id')->first();
$client = User::where('username', 'prueba')->first();
if (!$admin || !$client) {
    h_fail('no hay usuarios admin/prueba para el chequeo de integración');
} else {
    $adminModules = array_column(GuiaPlataformaService::modulos($admin), 'id');
    $clientModules = array_column(GuiaPlataformaService::modulos($client), 'id');
    h_check(in_array('admin_usuarios', $adminModules, true) && in_array('admin_backup', $adminModules, true), 'admin ve módulos de administración', 'admin no ve módulos de administración');
    h_check(!in_array('admin_usuarios', $clientModules, true), 'cliente NO ve módulos de administración', 'cliente ve módulos de administración');
    h_check(in_array('archivos', $clientModules, true) && in_array('backup', $clientModules, true), 'cliente ve archivos y backup', 'cliente no ve módulos básicos');
    h_check(count($adminModules) >= count($clientModules), 'admin ve al menos los mismos módulos que el cliente', 'admin ve menos módulos');
    h_check(count($adminModules) === count(array_unique($adminModules)), 'sin módulos duplicados', 'módulos duplicados');
}

h_section('3. Capacidades deshabilitadas (sin DB)');
$restricted = new class extends User {
    public bool $adminFlag = false;
    public bool $editorFlag = false;
    public function isAdmin(): bool { return $this->adminFlag; }
    public function canUseMediaEditor(): bool { return $this->editorFlag; }
    public function hasStoragePermission(int $storageId, string $permission): bool { return false; }
};
$restricted->setRelation('alertsInteligente', (object) ['enabled' => false]);
$restrictedModules = array_column(GuiaPlataformaService::modulos($restricted), 'id');
foreach (['editor', 'mis_avisos', 'soporte', 'backup'] as $id) {
    h_check(!in_array($id, $restrictedModules, true), "sin capacidad NO ofrece '$id'", "ofrece '$id' sin capacidad");
}
$clientFull = array_column(GuiaPlataformaService::modulos($client ?? $admin), 'id');
$puntualSteps = [];
foreach (GuiaPlataformaService::modulos($client ?? $admin) as $module) {
    if ($module['id'] === 'puntual') {
        $puntualSteps = array_column($module['steps'], 'title');
    }
}
h_check(!in_array('Control por cliente (admin)', $puntualSteps, true), 'paso admin no aparece para cliente', 'paso admin filtrado mal');

h_section('4. Contrato de vistas');
foreach (['admin' => $adminView, 'cliente' => $clientView] as $label => $view) {
    h_check(str_contains($view, 'data-dashboard-partial="guia-plataforma"'), "$label incluye la tarjeta de la guía", "$label no incluye la tarjeta");
    h_check(!str_contains($view, 'openInstructivo'), "$label ya no abre el PDF", "$label todavía abre el PDF");
    h_check(!str_contains($view, 'Click para abrir') && !str_contains($view, 'Guías e Instructivos'), "$label ya no muestra la tarjeta PDF", "$label todavía muestra la tarjeta PDF");
}
h_check(str_contains($partial, 'x-data="guiaPlataforma('), 'partial usa el reproductor', 'partial no usa el reproductor');
h_check(str_contains($partial, "'top-full mt-1'") && str_contains($partial, "'bottom-full mb-1'"), 'la etiqueta del resaltado se coloca fuera del recuadro', 'la etiqueta tapa el icono');
h_check(substr_count($js, 'this.cerrar();') >= 2 && str_contains($js, 'Finalizar y cerrar'), 'Finalizar cierra tanto en módulo individual como en recorrido', 'Finalizar no cierra la ventana');
h_check(!str_contains($partial, 'slice(0, 4)'), 'el preview no trunca los módulos a 4', 'el preview sigue mostrando solo 4 módulos');
h_check(str_contains($partial, 'data-guia-preview') && str_contains($partial, 'overflow-y-auto'), 'preview muestra todos con scroll', 'preview no muestra todos los módulos');
h_check(str_contains($controller, 'GuiaPlataformaService::paraFrontend'), 'controller inyecta la guía por usuario', 'controller no inyecta la guía');

h_section('5. Reproductor y seguridad');
foreach (['setInterval', 'highlightStyle', 'ArrowRight', 'Escape', 'Siguiente punto', 'chooser', 'iniciarCompleto', 'etiquetaSiguiente'] as $needle) {
    h_check(str_contains($js . $partial, $needle), "reproductor implementa $needle", "reproductor no implementa $needle");
}
h_check(!str_contains($partial, 'id="guia-modulo"'), 'sin desplegable: Abrir guía muestra el panel de módulos', 'queda el desplegable que el usuario no usa');
h_check(!str_contains($js . $partial, 'speechSynthesis') && !str_contains($js . $partial, 'Activar voz'), 'sin voz: no se sintetiza audio', 'queda lógica de voz');

h_section('6. Casos de uso y vista tabla');
$archivos = null;
foreach ($modulesConfig as $module) {
    if (($module['title'] ?? '') === 'Mis Archivos') $archivos = $module;
}
$pasoBackup = null;
foreach (($archivos['steps'] ?? []) as $step) {
    if (str_contains((string) ($step['title'] ?? ''), 'Cuándo pedir un backup')) $pasoBackup = $step;
}
h_check($pasoBackup !== null && str_contains((string) ($pasoBackup['image'] ?? ''), 'tabla'),
    'el paso de backup usa la vista tabla (90% de usuarios)', 'el paso de backup sigue en cuadrícula');
h_check(($pasoBackup['highlight']['x'] ?? 0) >= 85,
    'el resaltado cae sobre la columna ACCIONES', 'el resaltado no apunta al icono real');
$backupTitles = array_column($modulesConfig['backup']['steps'] ?? [], 'title');
foreach (['Cómo entrar a tus solicitudes', 'Cómo abrir la ventana para pedir', 'Cómo pedirlo'] as $titulo) {
    h_check(in_array($titulo, $backupTitles, true), "Backup explica '$titulo'", "falta el paso '$titulo'");
}
foreach (['puntual', 'grabacion', 'soporte'] as $id) {
    h_check(isset($modulesConfig[$id]), "módulo '$id' incluido en la guía", "falta el módulo '$id'");
}
foreach (['cliente-puntual-ejemplo.png', 'cliente-archivos-tabla-contenido.png', 'cliente-soporte.png'] as $img) {
    h_check(file_exists(public_path('images/guia-plataforma/' . $img)), "captura $img existe", "falta $img");
}

h_section('7. Archivo, video y ejemplo de grabación');
foreach (['archivos', 'grabacion', 'editor', 'medios_puntuales', 'admin_sistema'] as $id) {
    h_check(isset($modulesConfig[$id]), "módulo '$id' incluido", "falta '$id'");
}
foreach (['video-lista-archivos.png', 'video-visor.png', 'video-editor-corte.png', 'grabacion-ejemplo-paso1.png', 'grabacion-ejemplo-confirmar.png', 'grab-paso2-mediahora.png', 'grab-paso3-confirmar.png', 'grab-paso4-listo.png', 'grab-paso5-historial.png', 'backup-historial-ready.png', 'editor-cupo.png', 'editor-lineas.png', 'editor-resultado.png', 'editor-lineas.gif', 'editor-resultado.gif', 'sistema-submenu-scroll.png', 'sistema-sesiones.png', 'sistema-redis.png', 'sistema-postgres.png', 'sistema-correo.png', 'sistema-sites.png', 'puntual-ia-formulario.png', 'puntual-ia-confirmacion.png', 'medios-puntuales-modulo.png', 'medios-puntuales-crear.png', 'puntual-ia-flujo.gif', 'puntual-ia-guardar.png'] as $img) {
    h_check(file_exists(public_path('images/guia-plataforma/' . $img)), "captura $img existe", "falta $img");
}
$videoSteps = array_column($modulesConfig['archivos']['steps'] ?? [], 'title');
foreach ((['Paso 1 · La puerta de entrada', 'Paso 2 · Cómo está distribuido', 'Paso 3 · La ruta te ubica', 'Paso 5 · Opciones del storage', 'Paso 6 · Opciones de cada archivo', 'Paso 7 · Abre el archivo', 'Paso 8 · Reproduce', 'Paso 9 · Descarga el archivo']) as $titulo) {
    h_check(in_array($titulo, $videoSteps, true), "Mis Archivos explica '$titulo'", "falta el paso '$titulo'");
}
$sistemaTitles = array_column($modulesConfig['admin_sistema']['steps'] ?? [], 'title');
foreach (['Paso 1 · Cómo abrir el submenú', 'Paso 2 · Sesiones', 'Paso 3 · Redis', 'Paso 4 · PostgreSQL', 'Paso 5 · Correo', 'Paso 6 · Sites Externos'] as $titulo) {
    h_check(in_array($titulo, $sistemaTitles, true), "Sistema explica '$titulo'", "falta el paso '$titulo'");
}
$puntualesTitles = array_column($modulesConfig['medios_puntuales']['steps'] ?? [], 'title');
foreach (['Paso 4 · Cómo agregar un canal', 'Paso 5 · El formulario de creación', 'Paso 6 · Entra a editar y pega el link', 'Paso 7 · Lee las palomitas', 'Paso 8 · Actualizar o mantener', 'Paso 9 · Guardar y Sincronizar'] as $titulo) {
    h_check(in_array($titulo, $puntualesTitles, true), "Medios Puntuales (admin) explica '$titulo'", "falta el paso '$titulo'");
}
foreach (['Paso 1 · Tu cupo de 10 slots', 'Paso 2 · Grabación autónoma', 'Paso 3 · Ahorro frente a demanda'] as $titulo) {
    h_check(in_array($titulo, $puntualesTitles, true), "Medios Puntuales explica '$titulo'", "falta el paso '$titulo'");
}
$editorHighlight = null;
foreach ($modulesConfig['editor']['steps'] ?? [] as $step) {
    if (str_contains((string) ($step['title'] ?? ''), 'Tu cupo')) $editorHighlight = $step['highlight'] ?? null;
}
h_check(($editorHighlight['x'] ?? 0) >= 60, 'el resaltado del cupo cae sobre la tarjeta correcta', 'el resaltado del cupo está mal ubicado');
$mpPasos = array_column($modulesConfig['medios_puntuales']['steps'] ?? [], 'title');
h_check(count($mpPasos) >= 9, 'Medios Puntuales tiene 9 pasos visibles', 'el módulo sigue con pocos pasos');
h_check(empty(array_filter($modulesConfig['medios_puntuales']['steps'] ?? [], fn($s) => !empty($s['admin_only']))), 'los pasos de agregar/editar se muestran a todos los perfiles', 'los pasos siguen ocultos para clientes');
$mpTexto = json_encode($modulesConfig['medios_puntuales'], JSON_UNESCAPED_UNICODE);
h_check(str_contains((string) $mpTexto, 'medios-puntuales-modulo.png') && !str_contains((string) $mpTexto, "'medios_puntuales' =>"), 'Medios Puntuales usa capturas de su propio módulo', 'el módulo usa capturas ajenas');
h_check(
    str_contains(json_encode($modulesConfig['editor'], JSON_UNESCAPED_UNICODE), '.gif'),
    'el editor usa GIF para mostrar Inicio/Fin y el resultado',
    'el editor sigue con imágenes estáticas'
);
$editorTitles = array_column($modulesConfig['editor']['steps'] ?? [], 'title');
foreach (['Paso 1 · Tu cupo', 'Paso 2 · Toma un video de la raíz', 'Paso 3 · Mueve las líneas', 'Paso 4 · Guarda el recorte'] as $titulo) {
    h_check(in_array($titulo, $editorTitles, true), "Editor explica '$titulo'", "falta el paso '$titulo'");
}
$puntualTexto = json_encode($modulesConfig['puntual'], JSON_UNESCAPED_UNICODE);
h_check(str_contains((string) $puntualTexto, 'cobertura') && str_contains((string) $puntualTexto, 'no tienes asignados') && str_contains((string) $puntualTexto, 'fuera de nuestra cobertura')
    && !str_contains((string) $puntualTexto, 'cupo mensual') && !str_contains((string) $puntualTexto, 'slots'),
    'Puntual aclara que ofrece medios en cobertura que no tienes asignados (no usa cupo de slots)', 'la guía explica cobertura/asignación de forma incorrecta');
$link = null;
foreach ($modulesConfig['grabacion']['steps'] ?? [] as $step) {
    if (!empty($step['link'])) $link = $step['link'];
}
h_check($link !== null && str_contains(urldecode((string) $link), 'onlineradiobox.com/co/lamaxima'), 'ejemplo de grabación abre con la URL real', 'sin enlace de ejemplo');
h_check(str_contains((string) file_get_contents(resource_path('views/grabacion_demanda/index.blade.php')), "URLSearchParams(window.location.search).get('url')"), 'el módulo precarga la URL del ejemplo', 'no hay precarga');
$allText = json_encode($modulesConfig, JSON_UNESCAPED_UNICODE);
h_check(!str_contains($allText, 'url_stream') && !str_contains($allText, 'http://') && !str_contains($allText, 'https://'), 'la guía no expone URLs de streaming', 'la guía expone URLs externas');
h_check(!str_contains($allText, 'password') && !str_contains($allText, 'Bearer'), 'la guía no contiene secretos', 'la guía contiene secretos');
h_check(file_exists(base_path('../instructivos/Instructivo Manejo Plataforma Tcloud V2.pdf')), 'PDF original intacto en disco', 'PDF original borrado');

h_section('8. Guion de narración (change guia-plataforma-narracion)');
$narracion = config('guia_narracion');
h_check(is_array($narracion) && !empty($narracion['modulos']), 'el guion de narración carga', 'no carga config/guia_narracion.php (corre php artisan config:cache)');

$guiosPorModulo = $narracion['modulos'] ?? [];
$sinGuion = [];
$guiosHuerfanos = [];
$fueraDeRango = [];
$prohibido = [];
$archivosDuplicados = [];
$patternRuta = '~^[a-z0-9_]+/[0-9]{2}-[a-z0-9][a-z0-9-]*\.mp3$~';

foreach ($modulesConfig as $id => $module) {
    $guios = $guiosPorModulo[$id] ?? [];
    $porTitulo = array_column($guios, null, 'for');
    $vistos = [];
    foreach (($module['steps'] ?? []) as $step) {
        $titulo = (string) ($step['title'] ?? '');
        $g = $porTitulo[$titulo] ?? null;
        if ($g === null) { $sinGuion[] = $id . ' · ' . $titulo; continue; }
        $voz = (string) ($g['voice'] ?? '');
        $pal = count(preg_split('/\s+/u', trim($voz), -1, PREG_SPLIT_NO_EMPTY));
        if ($pal < (int) ($narracion['palabras_min'] ?? 20) || $pal > (int) ($narracion['palabras_max'] ?? 60)) {
            $fueraDeRango[] = $id . ' · ' . $titulo . ' (' . $pal . ' palabras)';
        }
        if (preg_match('~https?://|«|»|</|<i~i', $voz)) $prohibido[] = $id . ' · ' . $titulo . ' (URL/comillas/etiquetas)';
        if (preg_match('~password|Bearer|xi-api|/www/|/home/|/mnt/~i', $voz)) $prohibido[] = $id . ' · ' . $titulo . ' (ruta o secreto)';
        $file = (string) ($g['file'] ?? '');
        if (!preg_match($patternRuta, $file)) $archivosDuplicados[] = $id . ' · ruta inválida: ' . $file;
        if (isset($vistos[$file])) $archivosDuplicados[] = $id . ' · archivo repetido: ' . $file;
        $vistos[$file] = true;
    }
    foreach ($guios as $g) {
        if (!in_array((string) ($g['for'] ?? ''), array_column($module['steps'] ?? [], 'title'), true)) {
            $guiosHuerfanos[] = $id . ' · ' . (string) ($g['for'] ?? '');
        }
    }
}

h_check($sinGuion === [], 'cada paso de los ' . count($modulesConfig) . ' módulos tiene su narración', 'pasos sin guion: ' . implode(' | ', $sinGuion));
h_check($guiosHuerfanos === [], 'ningún guion queda huérfano (títulos exactos)', 'guiones sin paso: ' . implode(' | ', $guiosHuerfanos));
h_check($fueraDeRango === [], 'todas las narraciones miden 20 a 60 palabras', 'fuera de rango: ' . implode(' | ', $fueraDeRango));
h_check($prohibido === [], 'ninguna narración tiene URLs, rutas, comillas angulares ni secretos', 'vocabulario prohibido: ' . implode(' | ', $prohibido));
h_check($archivosDuplicados === [], 'cada narración apunta a un mp3 único con ruta válida', 'rutas: ' . implode(' | ', $archivosDuplicados));
h_check(($narracion['voz'] ?? '') === 'dQ0C8BEdKF2odmELvNee', 'la voz del proyecto es David (elevenlabs-api-voz.md §3)', 'voz distinta de la validada: ' . ($narracion['voz'] ?? '?'));
h_check(($narracion['modelo'] ?? '') === 'eleven_multilingual_v2', 'el modelo es multilingual_v2 (narración larga en español)', 'modelo distinto: ' . ($narracion['modelo'] ?? '?'));
h_check((int) ($narracion['cola_ms'] ?? 0) >= 800 && (int) ($narracion['fallback_ms'] ?? 0) >= 12000, 'cola de narración y temporizador de fallback sensatos', 'cola/fallback demasiado cortos');

// El guion se queda en el servidor: el front recibe la ruta del mp3, nunca el texto.
$adminUser = $admin ?? User::where('role', 'admin')->orderBy('id')->first();
$clientUser = $client ?? $adminUser;
$fugas = [];
foreach ([$adminUser, $clientUser] as $u) {
    if (!$u) continue;
    foreach (GuiaPlataformaService::modulos($u) as $m) {
        foreach ($m['steps'] as $s) {
            if (array_key_exists('voice', $s)) $fugas[] = $m['id'] . ' expone voice';
            if (!array_key_exists('audio', $s)) $fugas[] = $m['id'] . ' no expone audio';
            $a = $s['audio'] ?? null;
            if ($a !== null) {
                if (!is_string($a) || !str_ends_with($a, '.mp3')) $fugas[] = $m['id'] . ' audio no es ruta mp3: ' . var_export($a, true);
                elseif (!is_file(public_path(ltrim($a, '/')))) $fugas[] = $m['id'] . ' audio apunta a un archivo inexistente: ' . $a;
            }
        }
    }
}
h_check($fugas === [], 'el payload no lleva el guion (voice) y solo lleva audio si existe en disco', 'fugas: ' . implode(' | ', array_unique($fugas)));

$front = GuiaPlataformaService::paraFrontend($adminUser);
h_check(isset($front['cola_ms'], $front['fallback_ms'], $front['narracion_autoplay']), 'el front recibe el ritmo gobernado por la narración', 'faltan cola_ms/fallback_ms/narracion_autoplay');

// Reproductor: el avance lo decide el audio, y cerrarlo no deja narrando de fondo.
foreach (['data-guia-narracion', 'atarAudio', '_alTerminarNarracion', '_alFallarAudio', 'colaMs', 'toggleSilencio', 'repetirNarracion', 'fallbackMs'] as $needle) {
    h_check(str_contains($js, $needle) || str_contains($partial, $needle), "reproductor implementa $needle", "el reproductor no implementa $needle");
}
h_check(str_contains($js, "cerrar: function () {") && str_contains(substr($js, strpos($js, 'cerrar: function () {'), 400), '_pararAudio'),
    'cerrar detiene la narración (Esc no deja audio de fondo)', 'cerrar() no para el audio');
h_check(str_contains($js, "_montarPaso") && substr_count($js, '_montarPaso();') >= 4,
    'cada cambio de punto rearma el audio (iniciar/irA/anterior/togglePlay/siguiente)', 'hay caminos que entran a un punto sin soltar el audio previo');
h_check(!str_contains($js, 'speechSynthesis'), 'la narración es pregrabada: no hay síntesis del navegador', 'quedó síntesis en el navegador');
// El botón del último punto en módulo individual se llama «Finalizar» y debe cerrar.
$ramaIndividual = null;
if (preg_match('/if\s*\(!this\.recorridoCompleto\)\s*\{(.*?)\n\s*\}/s', $js, $m)) {
    $ramaIndividual = $m[1];
}
h_check(is_string($ramaIndividual) && str_contains($ramaIndividual, 'this.cerrar()'),
    '«Finalizar» en módulo individual cierra la ventana (no solo para el temporizador)',
    'el botón «Finalizar» no cierra el diálogo: promete lo que no hace');
// Etiqueta y acción tienen que describir el mismo caso, si no el botón miente.
$etiquetas = null;
if (preg_match('/get etiquetaSiguiente\(\)\s*\{(.*?)\n\s*\},/s', $js, $m2)) {
    $etiquetas = $m2[1];
}
h_check(is_string($etiquetas)
    && str_contains($etiquetas, "if (this.esUltimoPaso) return 'Finalizar';")
    && str_contains($etiquetas, "if (this.recorridoCompleto && this.esUltimoPaso && this.esUltimoModulo) return 'Finalizar y cerrar';"),
    'la etiqueta distingue módulo individual («Finalizar») de recorrido completo («Finalizar y cerrar»)',
    'las etiquetas de cierre están desalineadas con la acción');

// Conducto del guion: el generador existe, es reanudable y no quema créditos a ciegas.
$gen = __DIR__ . '/../scripts/guia-narracion-generar.php';
h_check(is_file($gen), 'existe el generador de narración (scripts/guia-narracion-generar.php)', 'falta el generador');
if (is_file($gen)) {
    $fuente = (string) file_get_contents($gen);
    h_check(str_contains($fuente, 'array_key_exists') && str_contains($fuente, "--informe"),
        'el generador distingue el informe sin red (--informe) de la generación', 'el modo informe no está separado de la generación');
    h_check(str_contains($fuente, 'is_file($t[\'ruta\'])') || str_contains($fuente, 'is_file($t["ruta"])'),
        'el generador es reanudable: un punto con mp3 no se re-genera (cada re-roll paga créditos)',
        'el generador podría re-grabar puntos ya hechos');
    h_check(str_contains($fuente, 'character_limit') && str_contains($fuente, 'EXCEDE el cupo'),
        'el generador valida el cupo del mes antes de gastar', 'no hay guarda de presupuesto');
    h_check(str_contains($fuente, 'lote cortado por error HTTP'),
        'el generador corta el lote en el primer 4xx (no quema 78 llamadas con un error sistemático)',
        'un 4xx sistemático seguiría girando todo el lote');
    // La key nunca debe aparecer en una salida. Se mide por LÍNEA: con /s, un
    // `.*` saltaría de la cabecera del request hasta cualquier echo posterior
    // y diría "fuga" donde no la hay.
    $exponeKey = false;
    foreach (preg_split('/\R/', $fuente) as $linea) {
        if (preg_match('~\$(key|cfg\[.api_key.\])~', $linea) && preg_match('~\b(echo|print|printf|fwrite|var_dump|logger|Log::)~', $linea)) {
            $exponeKey = true;
            break;
        }
    }
    h_check(!$exponeKey, 'la key no se imprime ni se loguea', 'la key podría terminar en un log');
}
h_check(!preg_match('~sk_[A-Za-z0-9]{20,}~', (string) file_get_contents(__DIR__ . '/../config/guia_narracion.php')),
    'el config de narración no trae la key embebida', 'hay una key en config/guia_narracion.php');

// La key del operador vive solo en app/.env (gitignored). Barrido sobre lo versionado:
// si aparece en un archivo rastreado, ya está expuesta en el historial.
$fugaKey = null;
$raizRepo = dirname(__DIR__, 2);
$cmd = sprintf('git -C %s grep -Il --untracked -e %s 2>/dev/null',
    escapeshellarg($raizRepo), escapeshellarg('sk_[A-Za-z0-9]'));
$salida = (string) @shell_exec($cmd);
foreach (array_filter(explode("\n", trim($salida))) as $linea) {
    if (preg_match('~sk_[A-Za-z0-9]{20,}~', (string) @file_get_contents($raizRepo . '/' . $linea))) {
        $fugaKey = $linea;
        break;
    }
}
h_check($fugaKey === null, 'ningún archivo del repo contiene la key de ElevenLabs', "la key quedó versionada en: {$fugaKey}");

// ── Regresiones cazadas por el verificador independiente (L13) ─────────────
// (a) El estado del audio NO puede ser un booleano sobrecargado. La versión anterior
//     usaba `audioListo`: `playing` lo ponía true y el watchdog lo leía como "ya
//     terminó". Una pausa del usuario apenas arrancaba el mp3 (currentTime 0) dejaba
//     la bandera en true, el watchdog se auto-suprimía y `ended` nunca llegaba:
//     recorrido automático COLGADO y en silencio.
h_check(str_contains($js, 'estadoAudio') && !preg_match('~\baudioListo\b(?!\s*(,|;))~', preg_replace('~^\s*\*.*$~m', '', $js) ?? ''),
    'el reproductor usa un estado explícito, no la bandera booleana que se sobrecargaba',
    'quedó la bandera `audioListo` fuera del comentario histórico');
foreach (["case 'sonando'", "case 'pausado'", "case 'terminado'", "case 'error'"] as $estado) {
    h_check(str_contains($js, $estado), "el estado {$estado} está modelado", "falta el estado {$estado}");
}
h_check(str_contains($js, "if (self.estadoAudio === 'sonando' || self.estadoAudio === 'pausado') return;"),
    'la pausa deliberada del usuario respeta el punto (no se salta por encima)',
    'el watchdog avanza aunque el usuario haya pausado: la pausa no significa nada');
h_check(str_contains($js, 'pausado · el punto espera'),
    'la pausa se muestra: el punto espera y la interfaz lo dice (nunca queda colgado en silencio)',
    'la etiqueta no informa que el punto está esperando por pausa');

// (b) Esc cierra también el panel de elección: el botón dice «Cerrar (Esc)».
h_check(str_contains($js, "if (!this.abierto) return;\n                // Esc cierra SIEMPRE")
    || str_contains($js, "if (e.key === 'Escape') { e.preventDefault(); this.cerrar(); return; }"),
    'Esc cierra la guía estando abierta, incluido el chooser (la etiqueta del botón lo promete)',
    'Esc sigue ignorado en el panel de elección mientras el botón dice «Cerrar (Esc)»');

// (c) El generador no puede cobrar dos veces el mismo punto.
if (is_file($gen)) {
    h_check(str_contains($fuente, 'flock($cerrojo, LOCK_EX | LOCK_NB)'),
        'el generador excluye corridas concurrentes (dos pagando los mismos puntos)',
        'el generador no tiene lock: dos corridas concurrentes cobran dos veces');
    h_check(str_contains($fuente, "rename(\$tmp, \$t['ruta'])"),
        'la escritura es atómica (tmp + rename): un mp3 truncado no pasa por "ya generado"',
        'el generador escribe directo al destino: un write truncado se creería terminado');
    h_check(str_contains($fuente, 'guia-narracion-creditos.json') && str_contains($fuente, "'pagado' => true"),
        'existe libro de créditos pagados: un pago sin archivo es ruidoso, no se re-paga en silencio',
        'el generador puede re-cobrar un punto cuyo archivo se perdió tras pagar');
    h_check(str_contains($fuente, "storage_path('app/guia-narracion-creditos.json')"),
        'el libro de créditos vive fuera de public/ (contabilidad, no material servible)',
        'el libro quedó bajo el docroot y se podría descargar');
}

// (d) El runbook de una operación que gasta créditos no puede apuntar a un comando inexistente.
$fugaRunbook = (string) @shell_exec(sprintf(
    'grep -rln %s %s %s %s 2>/dev/null',
    escapeshellarg('artisan guia:narracion'),
    escapeshellarg(dirname(__DIR__) . '/config'),
    escapeshellarg(dirname(__DIR__) . '/app'),
    escapeshellarg(dirname(__DIR__) . '/resources')
));
$hijaDoc = (string) @shell_exec(sprintf('grep -ln %s %s 2>/dev/null',
    escapeshellarg('artisan guia:narracion'), escapeshellarg($raizRepo . '/AGENTS.md')));
h_check(trim($fugaRunbook) === '' && trim($hijaDoc) === '',
    'ningún documento apunta al comando inexistente: el conducto real es scripts/guia-narracion-generar.php',
    'documentos apuntan a "php artisan guia:narracion", que no existe: ' . trim($fugaRunbook . ' ' . $hijaDoc));

// (e) El JS reescrito se sirve con bump de caché, y las dos vistas coinciden.
$bumps = [];
foreach (['admin', 'user'] as $vista) {
    $v = (string) @file_get_contents(dirname(__DIR__) . "/resources/views/dashboard/{$vista}.blade.php");
    preg_match('~guia-plataforma\.js\?v=(\d+)~', $v, $m);
    $bumps[$vista] = $m[1] ?? null;
}
h_check($bumps['admin'] !== null && $bumps['admin'] === $bumps['user'] && (int) $bumps['admin'] >= 2,
    'el JS de la guía lleva bump de caché y coincide en ambas vistas (v>=2)',
    'sin bump de caché: los navegadores conservan el reproductor viejo tras el deploy · ' . json_encode($bumps));

// (f) El comportamiento real de la máquina de estados, ejecutado contra el JS del
//     reproductor (no una lectura de texto): fixture con reloj y DOM simulados.
$node = trim((string) @shell_exec('command -v node 2>/dev/null'));
$fixture = __DIR__ . '/fixtures/guia_audio_estados.js';
if ($node === '') {
    h_skip('fixture de estados del audio: no hay node en el host');
} elseif (!is_file($fixture)) {
    h_check(false, 'existe el fixture de estados del audio', 'falta tests/fixtures/guia_audio_estados.js');
} else {
    $salidaFixture = (string) @shell_exec(sprintf('%s %s %s 2>&1',
        escapeshellarg($node), escapeshellarg($fixture), escapeshellarg(__DIR__ . '/../public/js/guia-plataforma.js')));
    h_check(str_contains($salidaFixture, 'máquina de estados del audio correcta'),
        'el reproductor corre bien los 7 estados del audio (pausa respeta, audio muerto avanza, Esc cierra el chooser)',
        'fixture de estados: ' . trim($salidaFixture));
}

// Audio realmente producido: si existe el mp3, tiene que ser audio válido y audible.
$audios = [];
$malos = [];
$silencios = [];
foreach ($guiosPorModulo as $id => $guios) {
    foreach ($guios as $g) {
        $ruta = public_path(trim((string) $narracion['ruta_audio'], '/') . '/' . (string) $g['file']);
        if (!is_file($ruta)) {
            continue; // aún no generado: el payload sirve audio=null, no un reproductor roto
        }
        $audios[$id][] = $ruta;
        if (filesize($ruta) < 20_000) {
            $malos[] = $id . '/' . basename((string) $g['file']) . ' (peso=' . filesize($ruta) . ' bytes, truncado)';
            continue;
        }
        $dur = trim((string) shell_exec('ffprobe -v error -show_entries format=duration -of default=nk=1:nw=1 ' . escapeshellarg($ruta) . ' 2>/dev/null'));
        if (!is_numeric($dur) || (float) $dur < 3.0) {
            $malos[] = $id . '/' . basename((string) $g['file']) . " (duración=" . var_export($dur, true) . ")";
        }
    }
}
h_check($malos === [], 'cada mp3 en disco es audio decodificable de más de 3 segundos' . (count($audios) ? ' (' . array_sum(array_map('count', $audios)) . ' archivos)' : ' (todavía 0 generados)'), 'mp3 inválidos o truncados: ' . implode(' | ', $malos));


if ($skips !== []) {
    echo "\nChecks salteados (" . count($skips) . "):\n";
    foreach ($skips as $s) {
        echo "  - {$s}\n";
    }
}

echo "\n" . ($failures === 0 ? "OK: guía interactiva verificada\n" : "$failures falla(s)\n");
exit($failures === 0 ? 0 : 1);
