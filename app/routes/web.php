<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Correo\Http\Controllers\CorreoConfigController;
use App\Modules\Correo\Http\Controllers\CorreoPlantillaController;
use App\Modules\Correo\Http\Controllers\CorreoLogController;

Route::get('/', fn() => redirect('/login'));

Route::get('/login', [App\Http\Controllers\AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [App\Http\Controllers\AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/logout', [App\Http\Controllers\AuthController::class, 'logout'])->middleware('auth');
Route::get('/auth/me', [App\Http\Controllers\AuthController::class, 'me'])->middleware('auth');
Route::post('/auth/ping', [App\Http\Controllers\AuthController::class, 'ping'])->middleware('auth');
Route::get('/auth/forgot-password', [App\Http\Controllers\AuthController::class, 'showForgotPassword'])->name('forgot-password');
Route::post('/auth/forgot-password', [App\Http\Controllers\AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::get('/auth/reset-password/{token}', [App\Http\Controllers\AuthController::class, 'showResetPassword'])->name('reset-password');
Route::post('/auth/reset-password', [App\Http\Controllers\AuthController::class, 'resetPassword'])->middleware('throttle:5,1');
Route::get('/auth/setup-password/{token}', [App\Http\Controllers\AuthController::class, 'showSetupPassword'])->name('setup-password');
Route::post('/auth/setup-password', [App\Http\Controllers\AuthController::class, 'setupPassword'])->middleware('throttle:5,1');

Route::get('/dashboard', [App\Http\Controllers\DashboardController::class, 'index'])->middleware('auth')->name('dashboard');

Route::middleware(['auth', 'admin'])->prefix('admin')->group(function () {
    Route::get('/users/search', [App\Http\Controllers\StorageProviderController::class, 'searchUsers']);
    Route::resource('users', App\Http\Controllers\UserController::class);
    Route::resource('storages', App\Http\Controllers\StorageProviderController::class);
    Route::get('/users/{user}/storages', [App\Http\Controllers\UserStorageController::class, 'index']);
    Route::post('/users/{user}/storages', [App\Http\Controllers\UserStorageController::class, 'store']);
    Route::put('/users/{user}/storages/{storage}', [App\Http\Controllers\UserStorageController::class, 'update']);
    Route::delete('/users/{user}/storages/{storage}', [App\Http\Controllers\UserStorageController::class, 'destroy']);
    Route::get('/storages/{storage}/users', [App\Http\Controllers\StorageProviderController::class, 'users']);
    Route::post('/storages/{storage}/users', [App\Http\Controllers\StorageProviderController::class, 'assignUser']);
    Route::put('/storages/{storage}/users/{user}', [App\Http\Controllers\StorageProviderController::class, 'updateUserAssignment']);
    Route::delete('/storages/{storage}/users/{user}', [App\Http\Controllers\StorageProviderController::class, 'removeUserAssignment']);
    Route::post('/storages/{storage}/users/assign-all', [App\Http\Controllers\StorageProviderController::class, 'assignAll']);
    Route::delete('/storages/{storage}/users/all/remove', [App\Http\Controllers\StorageProviderController::class, 'removeAll']);
    Route::get('/storages/{storage}/test', [App\Http\Controllers\StorageProviderController::class, 'test']);
    Route::post('/storages/{storage}/reconcile', [App\Http\Controllers\StorageProviderController::class, 'reconcile']);

    // Mapeo de storages al arbol de backup ("Produccion").
    // Configuracion de ADMINISTRACION: el cliente nunca ve estas rutas.
    Route::get('/backups', [App\Http\Controllers\Admin\BackupMappingController::class, 'index'])->name('admin.backups.index');
    Route::get('/backups/folders', [App\Http\Controllers\Admin\BackupMappingController::class, 'folders'])->name('admin.backups.folders');
    // Control administrativo de las solicitudes de backup POR CLIENTE.
    // El cliente NO ve estas rutas: su historial (`/files/backup-requests`)
    // esta filtrado por `user_id`. Se declaran antes que las rutas con
    // `{storage}` para que ningun comodin se coma el prefijo `control`.
    Route::get('/backups/control', [App\Http\Controllers\Admin\BackupRequestController::class, 'control'])->middleware('throttle:60,1')->name('admin.backups.control');
    Route::get('/backups/control/clientes', [App\Http\Controllers\Admin\BackupRequestController::class, 'clientes'])->middleware('throttle:60,1')->name('admin.backups.control-clientes');
    Route::get('/backups/control/exportar', [App\Http\Controllers\Admin\BackupRequestController::class, 'exportar'])->middleware('throttle:20,1')->name('admin.backups.control-exportar');
    Route::post('/backups', [App\Http\Controllers\Admin\BackupMappingController::class, 'store'])->name('admin.backups.store');
    Route::get('/backups/{storage}/repair-candidates', [App\Http\Controllers\Admin\BackupMappingController::class, 'repairCandidates'])->whereNumber('storage')->name('admin.backups.repair-candidates');
    Route::get('/backups/repair-scan', [App\Http\Controllers\Admin\BackupMappingController::class, 'repairScan'])->name('admin.backups.repair-scan');
    Route::post('/backups/{storage}/repair', [App\Http\Controllers\Admin\BackupMappingController::class, 'repairPath'])->whereNumber('storage')->name('admin.backups.repair');
    Route::delete('/backups/{storage}', [App\Http\Controllers\Admin\BackupMappingController::class, 'destroy'])->whereNumber('storage')->name('admin.backups.destroy');

    // Catalogo de medios (TV, Radio y Prensa).
    // Configuracion de ADMINISTRACION: el cliente ve el complemento de lo
    // que no tiene asignado, nunca esta pantalla.
    Route::get('/medios', [App\Http\Controllers\Admin\MedioController::class, 'index'])->name('admin.medios.index');
    Route::get('/medios/detect', [App\Http\Controllers\Admin\MedioController::class, 'detect'])->name('admin.medios.detect');
    Route::post('/medios', [App\Http\Controllers\Admin\MedioController::class, 'store'])->name('admin.medios.store');
    Route::post('/medios/remapear', [App\Http\Controllers\Admin\MedioController::class, 'remapear'])->name('admin.medios.remapear');
    Route::put('/medios/{medio}', [App\Http\Controllers\Admin\MedioController::class, 'update'])->whereNumber('medio')->name('admin.medios.update');
    Route::delete('/medios/{medio}', [App\Http\Controllers\Admin\MedioController::class, 'destroy'])->whereNumber('medio')->name('admin.medios.destroy');
    Route::post('/users/{user}/toggle-media-editor', [App\Http\Controllers\UserController::class, 'toggleMediaEditor']);
    Route::get('/media-editor', [App\Http\Controllers\MediaEditorAdminController::class, 'index']);
    Route::get('/media-editor/users', [App\Http\Controllers\MediaEditorAdminController::class, 'users']);
    Route::get('/media-editor/stats', [App\Http\Controllers\MediaEditorAdminController::class, 'stats']);
    Route::post('/media-editor/users/{user}', [App\Http\Controllers\MediaEditorAdminController::class, 'updateUser']);
    Route::get('/postgres', [App\Http\Controllers\PostgresAdminController::class, 'index']);
    Route::post('/postgres/config', [App\Http\Controllers\PostgresAdminController::class, 'saveConfig']);
    Route::post('/postgres/test', [App\Http\Controllers\PostgresAdminController::class, 'testConnection']);
    Route::get('/postgres/schema', [App\Http\Controllers\PostgresAdminController::class, 'getSchema']);
    Route::post('/postgres/query', [App\Http\Controllers\PostgresAdminController::class, 'executeQuery']);
    Route::get('/postgres/backup', [App\Http\Controllers\PostgresAdminController::class, 'backupLocal']);
    Route::post('/postgres/ftp/config', [App\Http\Controllers\PostgresAdminController::class, 'saveFtpConfig']);
    Route::post('/postgres/ftp/backup', [App\Http\Controllers\PostgresAdminController::class, 'backupFtp']);

    Route::get('/correo/config', [CorreoConfigController::class, 'show']);
    Route::post('/correo/config', [CorreoConfigController::class, 'store']);
    Route::post('/correo/config/test', [CorreoConfigController::class, 'testConnection']);
    Route::get('/correo/plantillas', [CorreoPlantillaController::class, 'index']);
    Route::get('/correo/plantillas/{name}', [CorreoPlantillaController::class, 'show']);
    Route::post('/correo/plantillas', [CorreoPlantillaController::class, 'store']);
    Route::put('/correo/plantillas/{plantilla}', [CorreoPlantillaController::class, 'update']);
    Route::delete('/correo/plantillas/{plantilla}', [CorreoPlantillaController::class, 'destroy']);
    Route::get('/correo/logs', [CorreoLogController::class, 'index']);
    Route::post('/correo/plantillas/{plantilla}/preview', [CorreoPlantillaController::class, 'preview']);
    Route::post('/correo/plantillas/{plantilla}/send-test', [CorreoPlantillaController::class, 'sendTest']);

    // Sessions management
    Route::get('/sessions', [App\Http\Controllers\SessionController::class, 'index']);
    Route::delete('/sessions/{session}', [App\Http\Controllers\SessionController::class, 'destroy']);
    Route::delete('/sessions/user/{user}', [App\Http\Controllers\SessionController::class, 'destroyByUser']);
    Route::post('/sessions/settings', [App\Http\Controllers\SessionController::class, 'updateGlobalSettings']);

    // Redis monitor
    Route::get('/redis', [App\Http\Controllers\RedisMonitorController::class, 'index']);
    Route::get('/redis/status', [App\Http\Controllers\RedisMonitorController::class, 'status']);
    Route::get('/redis/config', [App\Http\Controllers\RedisMonitorController::class, 'currentConfig']);
    Route::post('/redis/config/test', [App\Http\Controllers\RedisMonitorController::class, 'testConfig']);
    Route::post('/redis/config/save', [App\Http\Controllers\RedisMonitorController::class, 'saveConfig']);
    Route::post('/redis/toggle-driver', [App\Http\Controllers\RedisMonitorController::class, 'toggleSessionDriver']);
    Route::post('/redis/clean-expired', [App\Http\Controllers\RedisMonitorController::class, 'cleanExpired']);
    Route::post('/redis/clean-orphans', [App\Http\Controllers\RedisMonitorController::class, 'cleanOrphans']);

    // Sites Externos
    Route::get('/external-sites', [App\Http\Controllers\ExternalSiteController::class, 'index']);    Route::post('/external-sites', [App\Http\Controllers\ExternalSiteController::class, 'store']);
    Route::put('/external-sites/{externalSite}', [App\Http\Controllers\ExternalSiteController::class, 'update']);
    Route::delete('/external-sites/{externalSite}', [App\Http\Controllers\ExternalSiteController::class, 'destroy']);
    Route::get('/external-sites/{externalSite}/users', [App\Http\Controllers\ExternalSiteController::class, 'users']);
    Route::post('/external-sites/{externalSite}/users', [App\Http\Controllers\ExternalSiteController::class, 'assignUser']);
    Route::delete('/external-sites/{externalSite}/users/{user}', [App\Http\Controllers\ExternalSiteController::class, 'removeUser']);


    // ── Soporte y Tiempos de Respuesta (change `soporte-tiempos-respuesta`) ──
    //
    // Panel de administración del módulo. Aquí el operador DECLARA el mapeo
    // usuario ↔ cliente remoto y medio ↔ storage. El sync y la UI de cliente
    // nunca escriben estas tablas.
    Route::prefix('soporte')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\SoporteAdminController::class, 'index'])->name('admin.soporte.index');
        Route::get('/data', [App\Http\Controllers\Admin\SoporteAdminController::class, 'data'])->name('admin.soporte.data');
        Route::get('/sugerencias', [App\Http\Controllers\Admin\SoporteAdminController::class, 'suggestions'])->name('admin.soporte.suggestions');
        Route::get('/medios', [App\Http\Controllers\Admin\SoporteAdminController::class, 'media'])->name('admin.soporte.media');
        Route::post('/medios', [App\Http\Controllers\Admin\SoporteAdminController::class, 'storeMediaLink'])->name('admin.soporte.media.store');
        Route::delete('/medios/{mediumNorm}', [App\Http\Controllers\Admin\SoporteAdminController::class, 'destroyMediaLink'])->where('mediumNorm', '.*')->name('admin.soporte.media.destroy');
        Route::post('/asignaciones', [App\Http\Controllers\Admin\SoporteAdminController::class, 'store'])->name('admin.soporte.store');
        Route::patch('/asignaciones/{id}', [App\Http\Controllers\Admin\SoporteAdminController::class, 'update'])->whereNumber('id')->name('admin.soporte.update');
        Route::delete('/asignaciones/{id}', [App\Http\Controllers\Admin\SoporteAdminController::class, 'destroy'])->whereNumber('id')->name('admin.soporte.destroy');
        Route::post('/sincronizar', [App\Http\Controllers\Admin\SoporteAdminController::class, 'sync'])->name('admin.soporte.sync');
        Route::get('/sincronizar/{runId}', [App\Http\Controllers\Admin\SoporteAdminController::class, 'syncStatus'])->name('admin.soporte.sync.status');
    });

});

Route::middleware(['auth', 'admin'])->group(function () {
    Route::get('/correo', [App\Http\Controllers\CorreoAdminController::class, 'index']);
});

// Background jobs indicator (add-bg-job-indicator-widget)
Route::middleware(['auth', 'admin'])->get('/bg-jobs/active', [App\Http\Controllers\BgJobsController::class, 'active'])->name('bg-jobs.active');

// mis-avisos-admin-preview: lista de usuarios impersonables por el admin.
Route::middleware(['auth', 'admin'])->get('/admin/preview/impersonatable-users', [App\Http\Controllers\Admin\AdminPreviewController::class, 'impersonatableUsers']);

Route::middleware('auth')->group(function () {
    // User self-service sessions
    Route::get('/user/sessions', [App\Http\Controllers\UserSessionController::class, 'index']);
    Route::delete('/user/sessions/others', [App\Http\Controllers\UserSessionController::class, 'destroyOthers']);
    Route::delete('/user/sessions/{session}', [App\Http\Controllers\UserSessionController::class, 'destroy']);

    Route::get('/profile', [App\Http\Controllers\UserController::class, 'profile']);
    Route::put('/profile', [App\Http\Controllers\UserController::class, 'profile']);
    Route::get('/profile/show', [App\Http\Controllers\UserController::class, 'profileShow'])->name('profile.show');
    Route::get('/profile/edit', [App\Http\Controllers\UserController::class, 'profileEdit'])->name('profile.edit');

    Route::post('/files/upload', [App\Http\Controllers\FileController::class, 'upload']);
    Route::post('/files/download-multi', [App\Http\Controllers\FileController::class, 'downloadMulti']);

    // Solicitud de backup (change `solicitud-backup-mis-archivos`).
    //
    // Se registran ANTES de `Route::resource('files')` a propósito: el resource
    // declara `GET /files/{file}` (show) y ese comodín se tragaría
    // `GET /files/backup-requests`. Laravel resuelve por orden de registro,
    // así que el literal tiene que declararse primero. NO reordenar estas
    // líneas por debajo del resource.
    Route::get('/files/backup-requests/eligibility', [App\Http\Controllers\MisArchivos\BackupRequestController::class, 'eligibility']);
    Route::get('/files/backup-requests', [App\Http\Controllers\MisArchivos\BackupRequestController::class, 'index']);
    Route::post('/files/backup-requests', [App\Http\Controllers\MisArchivos\BackupRequestController::class, 'store']);
    Route::delete('/files/backup-requests/{id}', [App\Http\Controllers\MisArchivos\BackupRequestController::class, 'destroy']);

    // Solicitud puntual de TV y Radio (cara del cliente).
    // El cliente pide una franja horaria o el dia completo de un medio que NO
    // tiene asignado y recibe enlaces publicos con vigencia.
    Route::get('/solicitud-puntual', [App\Http\Controllers\SolicitudPuntualController::class, 'index'])->name('solicitud-puntual.index');
    Route::get('/solicitud-puntual/catalogo', [App\Http\Controllers\SolicitudPuntualController::class, 'catalogo'])->middleware('throttle:60,1');
    Route::get('/solicitud-puntual/dias', [App\Http\Controllers\SolicitudPuntualController::class, 'dias'])->middleware('throttle:60,1');
    Route::post('/solicitud-puntual/estimate', [App\Http\Controllers\SolicitudPuntualController::class, 'estimate'])->middleware('throttle:30,1');
    Route::post('/solicitud-puntual', [App\Http\Controllers\SolicitudPuntualController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/solicitud-puntual/historial', [App\Http\Controllers\SolicitudPuntualController::class, 'historial'])->middleware('throttle:60,1');

    // Control administrativo: el cliente NO tiene esta pestana. El operador
    // lleva el cobro a mano y necesita el reporte por cliente y su TXT.
    Route::get('/solicitud-puntual/control', [App\Http\Controllers\SolicitudPuntualController::class, 'control'])->middleware('throttle:60,1');
    Route::get('/solicitud-puntual/control/clientes', [App\Http\Controllers\SolicitudPuntualController::class, 'clientes'])->middleware('throttle:60,1');
    Route::get('/solicitud-puntual/control/exportar', [App\Http\Controllers\SolicitudPuntualController::class, 'exportar'])->middleware('throttle:20,1');
    Route::delete('/solicitud-puntual/{solicitud}', [App\Http\Controllers\SolicitudPuntualController::class, 'destroy'])->whereNumber('solicitud')->middleware('throttle:30,1');

    // Eliminar el REGISTRO (no revocar): solo admin, destructivo e
    // irreversible. Deja un snapshot en el log antes de borrar.
    Route::delete('/solicitud-puntual/{solicitud}/registro', [App\Http\Controllers\SolicitudPuntualController::class, 'eliminar'])->whereNumber('solicitud')->middleware('throttle:20,1');

    // ── Grabación a demanda (change `grabacion-a-demanda`) ──────────────
    //
    // El cliente pega la página donde se emite un medio, el sistema resuelve
    // el stream, dice si es grabable, reserva una franja en un slot libre del
    // grabador y entrega enlaces de solo lectura del material de ESA franja.
    // Sin flag ni mapa de habilitación: está disponible para todo usuario
    // autenticado. Los enlaces del módulo son gestionados por su solicitud
    // (ShareController::isRequestManaged los incluye).
    Route::get('/grabacion-a-demanda', [App\Http\Controllers\GrabacionDemandaController::class, 'index'])->name('grabacion-a-demanda.index');
    Route::post('/grabacion-a-demanda/analizar', [App\Http\Controllers\GrabacionDemandaController::class, 'analizar'])->middleware('throttle:30,1');
    Route::post('/grabacion-a-demanda/analizar-progreso', [App\Http\Controllers\GrabacionDemandaController::class, 'analizarProgreso'])->middleware('throttle:30,1');
    Route::get('/grabacion-a-demanda/busquedas', [App\Http\Controllers\GrabacionDemandaController::class, 'busquedas'])->middleware('throttle:60,1')->name('grabacion-a-demanda.busquedas');
    Route::get('/grabacion-a-demanda/preview/{token}/{child?}', [App\Http\Controllers\GrabacionDemandaController::class, 'preview'])
        ->where(['token' => '[A-Za-z0-9]+', 'child' => '[A-Za-z0-9]+'])
        ->middleware('throttle:600,1')
        ->name('grabacion-a-demanda.preview');
    Route::get('/grabacion-a-demanda/disponibilidad', [App\Http\Controllers\GrabacionDemandaController::class, 'disponibilidad'])->middleware('throttle:60,1');
    Route::post('/grabacion-a-demanda/reservas', [App\Http\Controllers\GrabacionDemandaController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/grabacion-a-demanda/reservas', [App\Http\Controllers\GrabacionDemandaController::class, 'historial'])->middleware('throttle:60,1');
    Route::post('/grabacion-a-demanda/reservas/{reserva}/ampliar', [App\Http\Controllers\GrabacionDemandaController::class, 'ampliar'])->whereNumber('reserva')->middleware('throttle:20,1');
    Route::delete('/grabacion-a-demanda/reservas/{reserva}', [App\Http\Controllers\GrabacionDemandaController::class, 'destroy'])->whereNumber('reserva')->middleware('throttle:30,1');

    // Control administrativo: el cliente NO tiene esta pestaña (mismo
    // patrón que Solicitud Puntual).
    Route::get('/grabacion-a-demanda/control', [App\Http\Controllers\GrabacionDemandaController::class, 'control'])->middleware('throttle:60,1');
    Route::get('/grabacion-a-demanda/control/clientes', [App\Http\Controllers\GrabacionDemandaController::class, 'clientes'])->middleware('throttle:60,1');
    Route::get('/grabacion-a-demanda/control/exportar', [App\Http\Controllers\GrabacionDemandaController::class, 'exportar'])->middleware('throttle:20,1');

    // ── Configuración del módulo (change `grabacion-ia-extractor`) ───────
    //
    // SOLO ADMIN, guard doble: middleware `admin` + isAdmin() dentro del
    // controller. El gateway LiteLLM, los modelos y las tecnologías del
    // extractor con IA se configuran desde aquí; la virtual key nunca viaja
    // en claro (se enmascara).
    Route::middleware('admin')->group(function () {
        Route::get('/grabacion-a-demanda/config', [App\Http\Controllers\GrabacionDemandaController::class, 'config']);
        Route::get('/grabacion-a-demanda/config/nodos', [App\Http\Controllers\GrabacionDemandaController::class, 'configNodos']);
        Route::post('/grabacion-a-demanda/config/nodos/{canal}/activar', [App\Http\Controllers\GrabacionDemandaController::class, 'activarNodo'])->whereNumber('canal')->middleware('throttle:30,1');
        Route::post('/grabacion-a-demanda/config/nodos/{canal}/desactivar', [App\Http\Controllers\GrabacionDemandaController::class, 'desactivarNodo'])->whereNumber('canal')->middleware('throttle:30,1');
        Route::post('/grabacion-a-demanda/config', [App\Http\Controllers\GrabacionDemandaController::class, 'guardarConfig'])->middleware('throttle:30,1');
        Route::get('/grabacion-a-demanda/config/modelos', [App\Http\Controllers\GrabacionDemandaController::class, 'modelos'])->middleware('throttle:20,1');
        Route::post('/grabacion-a-demanda/config/probar', [App\Http\Controllers\GrabacionDemandaController::class, 'probar'])->middleware('throttle:10,1');
        Route::get('/grabacion-a-demanda/skills', [App\Http\Controllers\GrabacionDemandaController::class, 'skills']);
        Route::post('/grabacion-a-demanda/skills/{host}/desactivar', [App\Http\Controllers\GrabacionDemandaController::class, 'desactivarSkill'])->middleware('throttle:30,1');
        Route::post('/grabacion-a-demanda/skills/{host}/re-entrenar', [App\Http\Controllers\GrabacionDemandaController::class, 'reentrenarSkill'])->middleware('throttle:30,1');
    });

    // ── Soporte y Tiempos de Respuesta (change `soporte-tiempos-respuesta`) ──
    //
    // El módulo NO consulta el microservicio en el request: todas las
    // pantallas leen del espejo local `tk_*`. El middleware `soporte` exige
    // una fila habilitada en `tk_client_user` (o rol admin, que tiene bypass
    // deliberado). El alcance por cliente se aplica SIEMPRE en el servidor.
    Route::middleware(['soporte'])->prefix('soporte')->group(function () {
        Route::get('/', [App\Http\Controllers\SoporteController::class, 'index'])->name('soporte.index');
        Route::get('/tablero', [App\Http\Controllers\SoporteController::class, 'dashboard'])->middleware('throttle:120,1')->name('soporte.dashboard');
        Route::get('/tickets', [App\Http\Controllers\SoporteController::class, 'tickets'])->middleware('throttle:120,1')->name('soporte.tickets');
        Route::get('/tickets/{id}', [App\Http\Controllers\SoporteController::class, 'ticket'])->whereNumber('id')->middleware('throttle:120,1')->name('soporte.ticket');
        Route::get('/filtros', [App\Http\Controllers\SoporteController::class, 'filters'])->middleware('throttle:120,1')->name('soporte.filters');
        Route::get('/reportes', [App\Http\Controllers\SoporteController::class, 'reports'])->middleware('throttle:120,1')->name('soporte.reports');

        // Control por cliente: SOLO admin. La guarda se repite dentro del
        // controller ademas del middleware.
        // Doble guarda: middleware `admin` + comprobacion dentro del controller.
        Route::get('/control', [App\Http\Controllers\SoporteController::class, 'control'])->middleware(['admin', 'throttle:60,1'])->name('soporte.control');
        Route::get('/control/exportar', [App\Http\Controllers\SoporteController::class, 'export'])->middleware(['admin', 'throttle:20,1'])->name('soporte.control.export');

        // Correccion manual del tiempo: la UNICA escritura del modulo, y la
        // unica que sale hacia el origen (PATCH ticket). Solo admin.
        Route::patch('/tickets/{id}/correccion', [App\Http\Controllers\SoporteController::class, 'correctTicket'])
            ->whereNumber('id')->middleware(['admin', 'throttle:30,1'])->name('soporte.tickets.correct');
        Route::delete('/tickets/{id}/correccion', [App\Http\Controllers\SoporteController::class, 'clearTicketCorrection'])
            ->whereNumber('id')->middleware(['admin', 'throttle:30,1'])->name('soporte.tickets.correct.clear');

        // UNICO endpoint que consulta el origen, y solo cuando un admin lo
        // pide explicitamente.
        Route::get('/sync-status', [App\Http\Controllers\SoporteController::class, 'syncStatus'])->middleware(['admin', 'throttle:30,1'])->name('soporte.sync.status');

        // Recálculo manual de relojes desde el tablero (solo admin): lanza
        // `soporte:recompute-clocks` (+ sync --full opcional) en background
        // y devuelve un runId para el polling. La guarda `admin` se repite
        // dentro del controller (doble guarda, patrón de /control).
        Route::post('/recompute', [App\Http\Controllers\SoporteController::class, 'recompute'])->middleware(['admin', 'throttle:10,1'])->name('soporte.recompute');
        Route::get('/recompute/{runId}', [App\Http\Controllers\SoporteController::class, 'recomputeStatus'])->middleware(['admin', 'throttle:60,1'])->name('soporte.recompute.status');
    });

    Route::resource('files', App\Http\Controllers\FileController::class)->only(['index', 'store', 'show', 'update', 'destroy']);

    // Papelera removida en change restore-mis-archivos-august
    // (la columna files.is_trashed ya no existe).

    Route::get('/user/storages', [App\Http\Controllers\FileController::class, 'storages']);
    Route::get('/files/{file}/download', [App\Http\Controllers\FileController::class, 'download']);
    Route::get('/files/{file}/download-folder', [App\Http\Controllers\FileController::class, 'downloadFolder']);
    Route::get('/files/{file}/preview', [App\Http\Controllers\FileController::class, 'preview']);
    Route::get('/files/{file}/view', [App\Http\Controllers\FileController::class, 'view']);
    Route::post('/files/{file}/rotate', [App\Http\Controllers\FileController::class, 'rotate']);
    Route::post('/files/{file}/copy', [App\Http\Controllers\FileController::class, 'copy']);
    Route::post('/files/{file}/move', [App\Http\Controllers\FileController::class, 'move']);
    Route::get('/files/{file}/text-content', [App\Http\Controllers\FileController::class, 'textContent']);
    Route::put('/files/{file}/text-content', [App\Http\Controllers\FileController::class, 'saveTextContent']);
    Route::get('/files/{file}/transcription', [App\Http\Controllers\FileController::class, 'transcription']);

    Route::get('/media/{file}/preview', [App\Http\Controllers\MediaPreviewController::class, 'preview']);
    Route::get('/media/{file}/thumbnail', [App\Http\Controllers\MediaPreviewController::class, 'thumbnail']);

    Route::resource('shares', App\Http\Controllers\ShareController::class)->only(['index', 'store', 'show', 'update', 'destroy']);
    Route::post('/shares/bulk-preview', [App\Http\Controllers\ShareController::class, 'bulkPreview'])->name('shares.bulk-preview');
    Route::post('/shares/bulk-delete', [App\Http\Controllers\ShareController::class, 'bulkDelete'])->name('shares.bulk-delete');
    Route::post('/shares/availability/verify', [App\Http\Controllers\ShareController::class, 'verifyAvailability'])->name('shares.availability.verify');
    Route::post('/files/{file}/clip', [App\Http\Controllers\MediaClipController::class, 'clip']);
    Route::get('/media-clip/history', [App\Http\Controllers\MediaClipController::class, 'history']);
    Route::get('/media-clip/{jobId}/reclip', [App\Http\Controllers\MediaClipController::class, 'reclip']);
    Route::get('/media/clip-preview/{token}', [App\Http\Controllers\MediaClipController::class, 'serveTemp']);
    Route::get('/files/{id}/clip-thumbs', [App\Http\Controllers\MediaClipController::class, 'thumbnails']);
    Route::get('/files/{id}/clip-thumb/{n}', [App\Http\Controllers\MediaClipController::class, 'thumb']);

    // Grabaciones Puntuales
    Route::prefix('grabaciones-puntuales')->middleware(['auth'])->group(function () {
        Route::get('/grabadores/users', [App\Http\Controllers\GrabacionesPuntuales\GrabadorController::class, 'getUsers'])->name('grabadores.users');
        Route::get('/grabadores/{grabador}/probar', [App\Http\Controllers\GrabacionesPuntuales\GrabadorController::class, 'probarConexion'])->name('grabadores.probar');
        Route::post('/grabadores/{grabador}/asignar-usuario', [App\Http\Controllers\GrabacionesPuntuales\GrabadorController::class, 'asignarUsuario'])->name('grabadores.asignar-usuario');
        Route::post('/grabadores/{grabador}/actualizar-asignacion/{user}', [App\Http\Controllers\GrabacionesPuntuales\GrabadorController::class, 'actualizarAsignacion'])->name('grabadores.actualizar-asignacion');
        Route::post('/grabadores/{grabador}/remover-usuario/{user}', [App\Http\Controllers\GrabacionesPuntuales\GrabadorController::class, 'removerUsuario'])->name('grabadores.remover-usuario');
        Route::resource('grabadores', App\Http\Controllers\GrabacionesPuntuales\GrabadorController::class);

        Route::post('/canales/sincronizar', [App\Http\Controllers\GrabacionesPuntuales\CanalController::class, 'sincronizar'])->name('canales.sincronizar');
        Route::post('/canales/adoptar', [App\Http\Controllers\GrabacionesPuntuales\CanalController::class, 'adoptar'])->name('canales.adoptar');
        Route::get('/canales/detectar/{grabador}', [App\Http\Controllers\GrabacionesPuntuales\CanalController::class, 'detectar'])->name('canales.detectar');
        Route::resource('canales', App\Http\Controllers\GrabacionesPuntuales\CanalController::class)->parameters([
            'canales' => 'canal',
        ]);
        Route::post('/canales/{canal}/ejecutar', [App\Http\Controllers\GrabacionesPuntuales\CanalController::class, 'ejecutar'])->name('canales.ejecutar');
        Route::get('/canales/{canal}/detalle', [App\Http\Controllers\GrabacionesPuntuales\CanalController::class, 'detalle'])->name('canales.detalle');
        Route::post('/canales/{canal}/extraer-link', [App\Http\Controllers\GrabacionesPuntuales\CanalController::class, 'extraerLink'])->middleware('throttle:30,1')->name('canales.extraer-link');
        Route::get('/estado-grabaciones', [App\Http\Controllers\GrabacionesPuntuales\CanalController::class, 'estado'])->name('grabaciones.estado');
    });
});

Route::middleware('auth')->get('/sites/{externalSite}', [App\Http\Controllers\ExternalSiteViewController::class, 'show']);

Route::get('/s/{token}', [App\Http\Controllers\PublicShareController::class, 'show'])->name('share.show');
Route::post('/s/{token}/authenticate', [App\Http\Controllers\PublicShareController::class, 'authenticate'])->name('share.authenticate');
Route::get('/s/{token}/folder/{folder_id}', [App\Http\Controllers\PublicShareController::class, 'folder'])->name('share.folder');
Route::get('/s/{token}/download', [App\Http\Controllers\PublicShareController::class, 'download'])->name('share.download');
Route::get('/s/{token}/download/{file_id}', [App\Http\Controllers\PublicShareController::class, 'download'])->name('share.file-download');
Route::get('/s/{token}/media/{file_id}/preview', [App\Http\Controllers\PublicShareController::class, 'mediaPreview'])->name('share.media-preview');
Route::post('/s/{token}/upload', [App\Http\Controllers\PublicShareController::class, 'upload'])->name('share.upload');
Route::post('/s/{token}/create-folder', [App\Http\Controllers\PublicShareController::class, 'createFolder'])->name('share.create-folder');
Route::post('/s/{token}/rename/{file_id}', [App\Http\Controllers\PublicShareController::class, 'rename'])->name('share.rename');
Route::post('/s/{token}/delete/{file_id}', [App\Http\Controllers\PublicShareController::class, 'delete'])->name('share.delete');
Route::get('/s/{token}/preview/{file_id}', [App\Http\Controllers\PublicShareController::class, 'preview'])->name('share.preview');

// Modulo IA — admin (M1, M2, M4)
Route::middleware(['auth', 'admin'])->prefix('ia')->group(function () {
    // M1: API Transcriptor — simplificado a Storages + Configuración
    // (`simplify-api-transcriptor-to-storage-and-config`).
    Route::get('/api-transcriptor', [App\Http\Controllers\Ia\ApiTranscriptorController::class, 'index']);
    // El interruptor de transcripción de un storage vive aquí, en su propio
    // módulo. Entre el 18 y el 20 de agosto estuvo en Avisos Inteligentes (como
    // bandera derivada por cliente); fue un acoplamiento equivocado y costó una
    // caída de 44 horas. Ver ApiTranscriptorController::toggleStorage().
    // Bulk dispatch directo a la cola PG (transcriptor-pg-native-queue).
    // Reemplaza al antiguo POST /jobs/bulk-dispatch que encolaba a Redis via
    // la clase de job del transcriptor eliminada. Ver TranscriptionBulkDispatchService.
    Route::post('/api-transcriptor/jobs/bulk-dispatch', [App\Http\Controllers\Ia\ApiTranscriptorController::class, 'bulkDispatch'])->middleware('throttle:30,1');

    // Procesamiento personalizado (modal "Procesar históricos"): estimación
    // previa (solo lectura), lanzamiento en background y polling de progreso.
    // El descubrimiento + encolado sigue pasando por el regulador; estos
    // endpoints no lo saltan.
    Route::post('/api-transcriptor/scan/estimate', [App\Http\Controllers\Ia\ApiTranscriptorController::class, 'estimateScan'])->middleware('throttle:60,1');
    Route::post('/api-transcriptor/scan/run', [App\Http\Controllers\Ia\ApiTranscriptorController::class, 'runScan'])->middleware('throttle:10,1');
    Route::get('/api-transcriptor/scan/status/{runId}', [App\Http\Controllers\Ia\ApiTranscriptorController::class, 'scanStatus'])->where('runId', '[A-Za-z0-9_\-]+');

    Route::get('/api-transcriptor/storages/{id}/snapshot', [App\Http\Controllers\Ia\ApiTranscriptorController::class, 'storageSnapshot'])->whereNumber('id');

    // Configuracion en caliente del pipeline (pestaña "Configuracion").
    Route::get('/api-transcriptor/settings', [App\Http\Controllers\Ia\TranscriptorSettingsController::class, 'index']);
    Route::post('/api-transcriptor/settings', [App\Http\Controllers\Ia\TranscriptorSettingsController::class, 'update'])->middleware('throttle:30,1');
    Route::post('/api-transcriptor/settings/reset', [App\Http\Controllers\Ia\TranscriptorSettingsController::class, 'reset'])->middleware('throttle:30,1');

    // M2: Avisos Inteligentes
    Route::get('/avisos-inteligentes', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'index']);
    // Escaneo de menciones (avisos-scan-configuration) — antes de /{userId}
    // para que "scan" no colisione con el parámetro.
    Route::get('/avisos-inteligentes/scan', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'scanStatus']);
    Route::put('/avisos-inteligentes/scan/settings', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'saveScanSettings'])->middleware('throttle:10,1');
    // El drenaje secuencial encadena tandas de 50 sin recargar: el límite
    // debe permitir ~1 request/segundo sostenido durante la secuencia.
    Route::post('/avisos-inteligentes/scan/run', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'runScan'])->middleware('throttle:60,1');
    // Runner en background (avisos-scan-bg-runner): sobrevive recargas y
    // cortes de red; la UI hace polling del runId.
    Route::post('/avisos-inteligentes/scan/run-bg', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'runScanBackground'])->middleware('throttle:10,1');
    Route::post('/avisos-inteligentes/scan/run-bg/preview', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'runScanBackgroundPreview'])->middleware('throttle:30,1');
    Route::get('/avisos-inteligentes/scan/run-bg/active', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'scanRunActive']);
    Route::get('/avisos-inteligentes/scan/run-bg/{runId}', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'scanRunStatus'])->where('runId', '[A-Za-z0-9_\-]+');
    Route::post('/avisos-inteligentes/scan/run-bg/{runId}/stop', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'scanRunStop'])->middleware('throttle:10,1')->where('runId', '[A-Za-z0-9_\-]+');

    Route::get('/avisos-inteligentes/scan/coverage', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'coverage']);
    Route::post('/avisos-inteligentes/scan/rewind', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'rewindWatermark'])->middleware(['throttle:10,1', 'audit.admin.action']);
    Route::post('/avisos-inteligentes/scan/full', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'runFullScan'])->middleware(['throttle:10,1', 'audit.admin.action']);
    Route::post('/avisos-inteligentes/scan/full-bg', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'runFullScanBackground'])->middleware(['throttle:5,1', 'audit.admin.action']);
    Route::get('/avisos-inteligentes/scan/full-bg/{runId}', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'fullScanStatus'])->where('runId', '[A-Za-z0-9_\-]+');
    Route::post('/avisos-inteligentes/scan/full-bg/{runId}/stop', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'fullScanStop'])->middleware('throttle:10,1')->where('runId', '[A-Za-z0-9_\-]+');
    Route::post('/avisos-inteligentes/scan/reconcile', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'runReconcile'])->middleware('throttle:5,1');
    Route::get('/avisos-inteligentes/scan/audit', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'auditLog']);
    Route::get('/avisos-inteligentes/scan/audit/export', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'auditLogExport']);
    Route::get('/avisos-inteligentes/scan/audit/export-xlsx', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'auditLogExportXlsx']);
    Route::get('/avisos-inteligentes/scan/coverage/stats', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'coverageStats']);
    Route::get('/avisos-inteligentes/storages', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'storages']);
    Route::get('/avisos-inteligentes/scan/dashboard', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'dashboard']);
    Route::get('/avisos-inteligentes/scan/audit/heatmap', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'auditHeatmap']);
    Route::post('/avisos-inteligentes/scan/retention', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'setRetention'])->middleware('throttle:5,1');

    // Mis Avisos (cliente): cobertura del propio usuario.
    Route::middleware(['auth', 'misavisos'])->prefix('mis-avisos')->group(function () {
        Route::get('/coverage', [App\Http\Controllers\MisAvisosCoverageController::class, 'index']);
        Route::post('/rewind', [App\Http\Controllers\MisAvisosCoverageController::class, 'rewind'])->middleware('throttle:5,1');
    });
    Route::get('/avisos-inteligentes/{userId}', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'show']);
    Route::post('/avisos-inteligentes/{userId}', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'updateUser']);
    Route::post('/avisos-inteligentes/{userId}/emails', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'storeEmail']);
    Route::delete('/avisos-inteligentes/{userId}/emails/{email}', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'destroyEmail'])
        ->where('email', '.+');
    Route::post('/avisos-inteligentes/{userId}/keywords', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'storeKeyword']);
    Route::delete('/avisos-inteligentes/{userId}/keywords/{keywordId}', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'destroyKeyword'])->whereNumber('userId')->whereNumber('keywordId');
    // Gestión admin del set base (add-keyword-categories).
    Route::get('/avisos-inteligentes/admin/categories', [App\Http\Controllers\Ia\AvisosCategoriesAdminController::class, 'index']);
    Route::get('/avisos-inteligentes/admin/categories/page', [App\Http\Controllers\Ia\AvisosCategoriesAdminController::class, 'showPage']);
    Route::post('/avisos-inteligentes/admin/categories', [App\Http\Controllers\Ia\AvisosCategoriesAdminController::class, 'store']);
    Route::patch('/avisos-inteligentes/admin/categories/{id}', [App\Http\Controllers\Ia\AvisosCategoriesAdminController::class, 'update'])->whereNumber('id');
    Route::delete('/avisos-inteligentes/admin/categories/{id}', [App\Http\Controllers\Ia\AvisosCategoriesAdminController::class, 'destroy'])->whereNumber('id');
    Route::post('/avisos-inteligentes/{userId}/emails/{email}/test', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'testEmail'])
        ->where('email', '.+');
    Route::get('/avisos-inteligentes/{userId}/matches', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'matches']);
    Route::post('/avisos-inteligentes/{userId}/storages/{storageId}/transcription-access', [App\Http\Controllers\Ia\AvisosInteligentesController::class, 'toggleStorageAccess'])
        ->whereNumber('userId')->whereNumber('storageId');
    // Aquí NO se decide qué se transcribe. Avisos Inteligentes consume el
    // contenido que produce API Transcriptor (keywords sobre transcripciones ya
    // hechas); encender o apagar un canal es una decisión operativa de ese otro
    // módulo, en /ia/api-transcriptor.

    // M4: Correcciones
    Route::get('/correcciones', [App\Http\Controllers\Ia\CorreccionesController::class, 'index']);
    Route::get('/correcciones/transcription-review', [App\Http\Controllers\Ia\CorreccionesController::class, 'transcriptionReviewList']);
    Route::get('/correcciones/transcription-review/{id}', [App\Http\Controllers\Ia\CorreccionesController::class, 'transcriptionReviewDetail'])->whereNumber('id');
    Route::patch('/correcciones/transcription-review/{id}', [App\Http\Controllers\Ia\CorreccionesController::class, 'transcriptionReviewUpdate'])->whereNumber('id');
    Route::get('/correcciones/pending', [App\Http\Controllers\Ia\CorreccionesController::class, 'pending']);
    Route::get('/correcciones/approved', [App\Http\Controllers\Ia\CorreccionesController::class, 'approved']);
    // Export CSV (original + corrección) para validación fuera del navegador.
    Route::get('/correcciones/export', [App\Http\Controllers\Ia\CorreccionesController::class, 'export']);
    Route::get('/correcciones/ai-suggest-results', [App\Http\Controllers\Ia\CorreccionesController::class, 'aiSuggestResults']);
    // Ejemplos de dónde dispara una corrección, para moderarla con contexto.
    Route::get('/correcciones/{id}/contexto', [App\Http\Controllers\Ia\CorreccionesController::class, 'contextExamples'])->whereNumber('id');
    // Detalle del segmento origen (changes/2026-08-12-corrections-pending-segment-context).
    // Abre el modal "Contexto del segmento" desde el snippet en la tabla.
    Route::get('/correcciones/{id}/source-segment', [App\Http\Controllers\Ia\CorreccionesController::class, 'sourceSegment'])->whereNumber('id');
    Route::get('/correcciones/protected-terms', [App\Http\Controllers\Ia\CorreccionesController::class, 'protectedTermsIndex']);
    Route::post('/correcciones/protected-terms', [App\Http\Controllers\Ia\CorreccionesController::class, 'protectedTermsStore']);
    Route::delete('/correcciones/protected-terms/{id}', [App\Http\Controllers\Ia\CorreccionesController::class, 'protectedTermsArchive'])->whereNumber('id');
    Route::post('/correcciones/protected-terms/{id}/restore', [App\Http\Controllers\Ia\CorreccionesController::class, 'protectedTermsRestore'])->whereNumber('id');
    Route::post('/correcciones/{id}/approve', [App\Http\Controllers\Ia\CorreccionesController::class, 'approve']);
    Route::post('/correcciones/{id}/reject', [App\Http\Controllers\Ia\CorreccionesController::class, 'reject']);
    Route::post('/correcciones', [App\Http\Controllers\Ia\CorreccionesController::class, 'store']);
    Route::patch('/correcciones/{id}', [App\Http\Controllers\Ia\CorreccionesController::class, 'update'])->whereNumber('id');
    Route::delete('/correcciones/{id}', [App\Http\Controllers\Ia\CorreccionesController::class, 'destroy'])->whereNumber('id');
    // Atomicity + dictionary audit + context-shift (2026-08-02-corrections-dictionary-atomicity)
    Route::get('/correcciones/{id}/atomicity-suggestions', [App\Http\Controllers\Ia\CorreccionesController::class, 'atomicitySuggestions'])->whereNumber('id');
    Route::post('/correcciones/{id}/atomicity-suggestions/bulk-add', [App\Http\Controllers\Ia\CorreccionesController::class, 'bulkCreateAtomicityFromCorrection'])->whereNumber('id');
    Route::patch('/correcciones/{id}/risk-level', [App\Http\Controllers\Ia\CorreccionesController::class, 'setRiskLevel'])->whereNumber('id');
    Route::post('/correcciones/bulk-destroy-inactive', [App\Http\Controllers\Ia\CorreccionesController::class, 'bulkDestroyInactive']);
    Route::get('/correcciones/dictionary-audit', [App\Http\Controllers\Ia\CorreccionesController::class, 'auditReport']);
    Route::post('/correcciones/apply-retroactive', [App\Http\Controllers\Ia\CorreccionesController::class, 'applyRetroactive']);
    Route::post('/correcciones/apply-retroactive/preview', [App\Http\Controllers\Ia\CorreccionesController::class, 'previewApplyRetroactive']);
    Route::get('/correcciones/apply-retroactive/{runId}', [App\Http\Controllers\Ia\CorreccionesController::class, 'runStatus']);
    // Variation Finder (cambia corrections-variation-finder) — discovery de
    // variantes literales por palabra + scope. 100% SQL, sin IA.
    Route::post('/correcciones/variations/find', [App\Http\Controllers\Ia\CorreccionesController::class, 'findVariations']);
    Route::post('/correcciones/variations/ai-suggest', [App\Http\Controllers\Ia\CorreccionesController::class, 'variationsAiSuggest']);
    Route::post('/correcciones/variations/bulk-create', [App\Http\Controllers\Ia\CorreccionesController::class, 'bulkCreateFromVariations']);
    Route::get('/correcciones/apply-retroactive-active', [App\Http\Controllers\Ia\CorreccionesController::class, 'activeApplyRun']);
    // Bulk moderation + undo (2026-07-30-corrections-bulk-moderation)
    Route::post('/correcciones/bulk-approve', [App\Http\Controllers\Ia\CorreccionesController::class, 'bulkApprove']);
    Route::post('/correcciones/bulk-reject', [App\Http\Controllers\Ia\CorreccionesController::class, 'bulkReject']);
    Route::post('/correcciones/bulk-destroy', [App\Http\Controllers\Ia\CorreccionesController::class, 'bulkDestroy']);
    Route::post('/correcciones/bulk-destroy-pending', [App\Http\Controllers\Ia\CorreccionesController::class, 'bulkDestroyPending']);
    Route::post('/correcciones/undo/{bulkActionId}', [App\Http\Controllers\Ia\CorreccionesController::class, 'undoBulkAction'])
        ->where('bulkActionId', '[A-Za-z0-9_-]+');
    // Miner EN↔ES status (2026-07-30-corrections-en-es-mix-miner)
    Route::get('/correcciones/mining-status', [App\Http\Controllers\Ia\CorreccionesController::class, 'miningStatus']);
    // AI suggester LLM-powered status (2026-08-01-corrections-ai-suggest-context-aware)
    Route::get('/correcciones/ai-suggest-status', [App\Http\Controllers\Ia\CorreccionesController::class, 'aiSuggestStatus']);
    // AI suggester invocación on-demand desde el botón del header (gasto controlado por admin).
    Route::post('/correcciones/ai-suggest-now', [App\Http\Controllers\Ia\CorreccionesController::class, 'aiSuggestNow']);
    // AI suggester save-on-preview: reusa los candidatos ya mostrados en el modal sin re-llamar al LLM.
    Route::post('/correcciones/ai-suggest-save', [App\Http\Controllers\Ia\CorreccionesController::class, 'aiSuggestSave']);
    // AI suggester configuración editable desde UI (modelo, base_url, defaults) — sin deploy.
    Route::get('/correcciones/ai-suggest-settings', [App\Http\Controllers\Ia\CorreccionesController::class, 'aiSuggestSettings']);
    Route::post('/correcciones/ai-suggest-settings', [App\Http\Controllers\Ia\CorreccionesController::class, 'aiSuggestSettingsUpdate']);
    Route::delete('/correcciones/ai-suggest-settings', [App\Http\Controllers\Ia\CorreccionesController::class, 'aiSuggestSettingsReset']);
    // Forzar refetch de modelos disponibles desde el gateway.
    Route::post('/correcciones/ai-suggest-settings/refresh-models', [App\Http\Controllers\Ia\CorreccionesController::class, 'aiSuggestSettingsRefreshModels']);
    // Setear API key cifrada (alternativa al .env para LLM_API_KEY).
    Route::post('/correcciones/ai-suggest-settings/api-key', [App\Http\Controllers\Ia\CorreccionesController::class, 'aiSuggestSettingsApiKey']);

    // Triage en capas de pendientes (cambios/2026-08-18-corrections-coherence-learn-fix-and-pending-triage).
    Route::post('/correcciones/triage-pending', [App\Http\Controllers\Ia\CorreccionesController::class, 'triagePending']);
    Route::get('/correcciones/triage-pending/{runId}', [App\Http\Controllers\Ia\CorreccionesController::class, 'triageRunStatus'])
        ->where('runId', '[A-Za-z0-9_-]+');

    // Corrección IA inline por ejemplo en el modal de contexto
    // (changes/2026-09-05-corrections-ai-context-correct-inline). Manual-only,
    // mismo master switch que ai-suggest-now.
    Route::post('/correcciones/{correctionId}/examples/{exampleId}/ai-context-correct',
        [App\Http\Controllers\Ia\CorreccionesAiContextCorrectController::class, 'suggest'])
        ->whereNumber('correctionId')->whereNumber('exampleId');
    Route::post('/correcciones/{correctionId}/examples/{exampleId}/ai-context-correct/approve',
        [App\Http\Controllers\Ia\CorreccionesAiContextCorrectController::class, 'approve'])
        ->whereNumber('correctionId')->whereNumber('exampleId');

// Curación de marcas protegidas desde el modal de contexto
     // (changes/2026-09-05-corrections-ai-context-aware-with-mark-curation).
     Route::post('/correcciones/protected-terms',
         [App\Http\Controllers\Ia\ProtectedTermsInlineController::class, 'store']);
     Route::post('/correcciones/protected-terms/unprotect',
         [App\Http\Controllers\Ia\ProtectedTermsInlineController::class, 'destroy']);
     Route::get('/correcciones/protected-terms/list',
         [App\Http\Controllers\Ia\ProtectedTermsInlineController::class, 'index']);
     Route::post('/correcciones/brands/suggest',
         [App\Http\Controllers\Ia\ProtectedTermsInlineController::class, 'suggestBrands']);

    // Corrección IA con contexto ampliado (vecinos ±5) — remplaza al flow
    // básico de ai-context-correct-inline una vez adoptada por la UI.
    // Coexiste con el endpoint anterior (con semantics "sin vecinos") hasta
    // que la UI migre totalmente.
    Route::post('/correcciones/{correctionId}/examples/{exampleId}/ai-context-correct-context',
        [App\Http\Controllers\Ia\CorreccionesAiContextAwareController::class, 'suggest'])
        ->whereNumber('correctionId')->whereNumber('exampleId');
    Route::post('/correcciones/{correctionId}/examples/{exampleId}/ai-context-correct-context/approve',
        [App\Http\Controllers\Ia\CorreccionesAiContextAwareController::class, 'approve'])
        ->whereNumber('correctionId')->whereNumber('exampleId');
});

// Modulo IA — cliente (M3): Mis Avisos + propuestas de corrección
Route::middleware(['auth', 'misavisos', App\Http\Middleware\AdminPreviewSwap::class])->group(function () {
    Route::get('/mis-avisos', [App\Http\Controllers\MisAvisosController::class, 'index']);
    Route::post('/mis-avisos/keywords', [App\Http\Controllers\MisAvisosController::class, 'storeKeyword']);
    Route::delete('/mis-avisos/keywords/{keywordId}', [App\Http\Controllers\MisAvisosController::class, 'destroyKeyword'])->whereNumber('keywordId');
    // Categorías (add-keyword-categories): set base admin ∪ categorías propias del cliente.
    Route::get('/mis-avisos/categories', [App\Http\Controllers\MisAvisosController::class, 'indexCategories']);
    Route::post('/mis-avisos/categories', [App\Http\Controllers\MisAvisosController::class, 'storeCategory']);
    Route::patch('/mis-avisos/categories/{categoryId}', [App\Http\Controllers\MisAvisosController::class, 'updateCategory'])->whereNumber('categoryId');
    Route::delete('/mis-avisos/categories/{categoryId}', [App\Http\Controllers\MisAvisosController::class, 'destroyCategory'])->whereNumber('categoryId');
    // Asignar / cambiar categoría de una keyword propia.
    Route::patch('/mis-avisos/keywords/{keywordId}', [App\Http\Controllers\MisAvisosController::class, 'updateKeyword'])->whereNumber('keywordId');
    Route::get('/mis-avisos/corrections/mine', [App\Http\Controllers\CorreccionPropuestaController::class, 'mine']);
    Route::post('/mis-avisos/corrections', [App\Http\Controllers\CorreccionPropuestaController::class, 'store']);

    // mis-avisos-menciones: feed en vivo, alcance keyword→store, preferencias
    Route::get('/mis-avisos/feed', [App\Http\Controllers\MisAvisosController::class, 'feed'])->middleware('throttle:30,1');
    Route::get('/mis-avisos/storages', [App\Http\Controllers\MisAvisosController::class, 'storages']);
    Route::put('/mis-avisos/keywords/{keywordId}/scope', [App\Http\Controllers\MisAvisosController::class, 'updateKeywordScope']);
    Route::get('/mis-avisos/preferences', [App\Http\Controllers\MisAvisosController::class, 'preferences']);
    Route::put('/mis-avisos/preferences', [App\Http\Controllers\MisAvisosController::class, 'preferences']);

    // mis-avisos-mentions-viewer: transcripción anclada a la mención
    Route::get('/mis-avisos/transcriptions/{transcriptionId}', [App\Http\Controllers\MisAvisosController::class, 'transcription'])
        ->whereNumber('transcriptionId')->middleware('throttle:20,1');
    Route::get('/mis-avisos/transcriptions/{transcriptionId}/segments', [App\Http\Controllers\MisAvisosController::class, 'transcriptionSegments'])
        ->whereNumber('transcriptionId')->middleware('throttle:20,1');

    // mis-avisos-menciones: histórico 60 días + export CSV/Excel
    // change fix-mis-avisos-history-throttle-429: throttle subido de 10/min a 30/min
    // (alineado con /mis-avisos/feed) tras reproducir 429 con 7 interacciones
    // legítimas en <60s. El debounce 250ms en searchHistory() coalesca clics
    // rápidos; este límite cubre uso intensivo sin permitir scraping real.
    Route::get('/mis-avisos/history', [App\Http\Controllers\MisAvisosController::class, 'history'])->middleware('throttle:30,1');
    Route::post('/mis-avisos/exports', [App\Http\Controllers\MisAvisosController::class, 'requestExport'])->middleware('throttle:6,1');
    Route::get('/mis-avisos/exports/{exportId}', [App\Http\Controllers\MisAvisosController::class, 'exportStatus']);
    Route::post('/mis-avisos/exports/{exportId}/email', [App\Http\Controllers\MisAvisosController::class, 'emailExport'])->middleware('throttle:4,1');
    Route::get('/mis-avisos/exports/{export}/download', [App\Http\Controllers\MisAvisosController::class, 'downloadExport'])
        ->name('mis-avisos.exports.download')->middleware('signed');
});
