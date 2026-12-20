<?php

namespace App\Http\Controllers;

use App\Exceptions\GrabacionDemandaException;
use App\Models\Canal;
use App\Models\GrabacionReserva;
use App\Models\User;
use App\Services\GrabacionDemanda\GrabacionBusquedaService;
use App\Services\GrabacionDemanda\PoolSlotsService;
use App\Services\GrabacionDemanda\PreviewProxyService;
use App\Services\GrabacionDemanda\PuntualLinkService;
use App\Services\GrabacionDemanda\ProgramadorVentana;
use App\Services\GrabacionDemanda\Ia\GrabacionIaSettings;
use App\Services\GrabacionDemanda\Ia\IaUso;
use App\Services\GrabacionDemanda\Ia\LiteLLMClient;
use App\Services\GrabacionDemanda\Ia\SkillRepository;
use App\Services\GrabacionDemanda\ReporteDemandaService;
use App\Services\GrabacionDemanda\ReservaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Módulo de Grabación a demanda (cara del cliente).
 *
 * El cliente pega la página donde se emite un medio, el sistema resuelve el
 * stream y dice si es grabable, reserva una franja horaria en un slot
 * libre del grabador y, al terminar, recibe enlaces de solo lectura del
 * material de ESA franja.
 *
 * Autorización: la reserva es del cliente (`user_id` de la sesión) y los
 * enlaces nacen con la vigencia del flujo (3 días). NO se otorgan
 * `user_storages`: el acceso es por enlace, igual que Solicitud Puntual.
 *
 * Rutas (routes/web.php), todas bajo `auth`:
 *   GET    /grabacion-a-demanda
 *   POST   /grabacion-a-demanda/analizar
 *   GET    /grabacion-a-demanda/disponibilidad
 *   POST   /grabacion-a-demanda/reservas
 *   GET    /grabacion-a-demanda/reservas
 *   POST   /grabacion-a-demanda/reservas/{id}/ampliar
 *   DELETE /grabacion-a-demanda/reservas/{id}
 *   GET    /grabacion-a-demanda/control           (admin)
 *   GET    /grabacion-a-demanda/control/clientes  (admin)
 *   GET    /grabacion-a-demanda/control/exportar  (admin)
 */
class GrabacionDemandaController extends Controller
{
    public function __construct(
        private readonly ReservaService $reservas,
        private readonly ReporteDemandaService $reportes,
        private readonly PoolSlotsService $pool,
        private readonly ProgramadorVentana $ventanas,
        private readonly PreviewProxyService $previews,
        private readonly GrabacionBusquedaService $busquedas,
        private readonly PuntualLinkService $puntualLinks,
    ) {
    }

    public function index(): View
    {
        return view('grabacion_demanda.index');
    }

    /**
     * Analiza la URL pegada: resuelve el stream y lo sondea.
     */
    public function analizar(Request $request): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'url' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $analisis = $this->reservas->analizar($user, (string) $validated['url']);

            return response()->json($this->salidaAnalisis($user, $analisis));
        } catch (GrabacionDemandaException $e) {
            return response()->json([
                'error' => PreviewProxyService::redactarUrls($e->getMessage()),
                'code' => $e->errorCode,
            ], $e->status);
        }
    }

    /**
     * Analiza la URL pegada y transmite el progreso en vivo (NDJSON).
     *
     * El cliente lee el stream con `fetch` + `ReadableStream` y pinta cada
     * paso debajo del formulario. El último evento es `resultado` con el
     * mismo shape que el endpoint síncrono `analizar()`.
     */
    public function analizarProgreso(Request $request)
    {
        $user = $this->getUser();

        if ($user === null) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'url' => ['required', 'string', 'max:1000'],
        ]);

        $url = (string) $validated['url'];
        $usuario = $user;

        return response()->stream(function () use ($usuario, $url) {
            @ini_set('output_buffering', 'off');
            @ini_set('zlib.output_compression', '0');
            @set_time_limit(0);

            while (ob_get_level() > 0) {
                @ob_end_flush();
            }

            $emitir = function (array $evento): void {
                echo json_encode($evento, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

                if (ob_get_level() > 0) {
                    @ob_flush();
                }

                flush();
            };

            try {
                $analisis = $this->reservas->analizar($usuario, $url, function (array $paso) use ($emitir): void {
                    if (isset($paso['texto']) && is_string($paso['texto'])) {
                        $paso['texto'] = PreviewProxyService::redactarUrls($paso['texto']) ?? '';
                    }

                    $emitir(['type' => 'paso'] + $paso);
                });

                $emitir(['type' => 'resultado', 'analisis' => $this->salidaAnalisis($usuario, $analisis)]);
            } catch (GrabacionDemandaException $e) {
                $emitir([
                    'type' => 'error',
                    'error' => PreviewProxyService::redactarUrls($e->getMessage()),
                    'code' => $e->errorCode,
                ]);
            } catch (\Throwable $e) {
                Log::error('grabacion.analizar_progreso.error', ['error' => $e->getMessage()]);
                $emitir(['type' => 'error', 'error' => 'No se pudo analizar el enlace. Intenta de nuevo.']);
            }
        }, 200, [
            'Content-Type' => 'application/x-ndjson; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Últimas búsquedas del cliente (desplegable de reutilización en paso 1).
     */
    public function busquedas(Request $request): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $limite = (int) $request->query('limit', GrabacionBusquedaService::LIMITE_DEFAULT);

        return response()->json([
            'data' => $this->busquedas->recientes($user, $limite),
            'dominios' => $user->isAdmin() ? $this->busquedas->dominiosRecientes($limite) : [],
        ]);
    }

    /**
     * Respuesta pública del análisis: sanea el stream por rol y agrega la
     * sugerencia de Solicitud Puntual si el medio ya está en cobertura.
     *
     * @param  array<string,mixed>  $analisis
     * @return array<string,mixed>
     */
    private function salidaAnalisis(User $user, array $analisis): array
    {
        $urlPagina = (string) ($analisis['url_pagina'] ?? '');
        $sugerencia = $this->puntualLinks->sugerir($user, $analisis, $urlPagina);
        $analisis = $this->previews->sanitizarPara($user, $analisis);
        $analisis['puntual_sugerencia'] = $sugerencia;

        return $analisis;
    }

    /**
     * Proxy de vista previa del stream (token opaco, nunca la URL real).
     *
     * GET /grabacion-a-demanda/preview/{token}[/{child}]
     */
    public function preview(Request $request, string $token, ?string $child = null): Response
    {
        $user = $this->getUser();

        if ($user === null) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        return $this->previews->proxy($request, $user, $token, $child);
    }

    /**
     * Disponibilidad de slots para una ventana (cliente).
     */
    public function disponibilidad(Request $request): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'tipo' => ['required', 'string', 'in:radio,tv'],
            'fecha' => ['required', 'string', 'max:10'],
            'desde' => ['required', 'string', 'max:5'],
            'hasta' => ['required', 'string', 'max:5'],
        ]);

        try {
            $disponibilidad = $this->reservas->disponibilidad(
                (string) $validated['tipo'],
                (string) $validated['fecha'],
                (string) $validated['desde'],
                (string) $validated['hasta'],
            );
        } catch (GrabacionDemandaException $e) {
            return response()->json([
                'error' => PreviewProxyService::redactarUrls($e->getMessage()),
                'code' => $e->errorCode,
            ], $e->status);
        }

        // La disponibilidad se calcula sobre la FECHA pedida, no sobre hoy:
        // preguntar por mañana 07:00 debe leer las reservas de mañana.
        $zona = \App\Services\Ia\BogotaTime::TIMEZONE;
        $dia = Carbon::createFromFormat('d/m/Y', (string) $validated['fecha'], $zona);

        if ($dia === false) {
            return response()->json([
                'error' => 'La fecha no es válida.',
                'code' => 'fecha_invalida',
            ], 422);
        }

        $ventana = $dia->copy()->startOfDay()
            ->setTimeFromTimeString((string) $validated['desde']);

        $fin = $dia->copy()->startOfDay()
            ->setTimeFromTimeString((string) $validated['hasta']);

        if ($fin->lessThanOrEqualTo($ventana)) {
            $fin = $fin->addDay();
        }

        return response()->json($disponibilidad + $this->ventanas->coberturaEstimada($ventana, $fin));
    }

    /**
     * Crea la reserva.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'url' => ['required', 'string', 'max:1000'],
            'nombre' => ['nullable', 'string', 'max:150'],
            'fecha' => ['required', 'string', 'max:10'],
            'desde' => ['required', 'string', 'max:5'],
            'hasta' => ['required', 'string', 'max:5'],
            'motivo' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $reserva = $this->reservas->crear($user, $validated);
        } catch (GrabacionDemandaException $e) {
            return response()->json([
                'error' => PreviewProxyService::redactarUrls($e->getMessage()),
                'code' => $e->errorCode,
            ], $e->status);
        }

        return response()->json(['reserva' => $reserva], 201);
    }

    /**
     * Historial del cliente.
     */
    public function historial(Request $request): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $filtros = [
            'q' => (string) $request->query('q', ''),
            'estado' => (string) $request->query('estado', ''),
            'page' => (int) $request->query('page', 1),
            'por_pagina' => (int) $request->query('por_pagina', (int) config('grabacion.por_pagina', 20)),
        ];

        return response()->json($this->reservas->listFor($user, $filtros));
    }

    /**
     * Amplía una reserva propia.
     */
    public function ampliar(Request $request, GrabacionReserva $reserva): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'hacia' => ['required', 'string', 'in:atras,adelante'],
            'desde' => ['nullable', 'string', 'max:5'],
            'hasta' => ['nullable', 'string', 'max:5'],
        ]);

        try {
            $resultado = $this->reservas->ampliar($user, $reserva, $validated);
        } catch (GrabacionDemandaException $e) {
            return response()->json([
                'error' => PreviewProxyService::redactarUrls($e->getMessage()),
                'code' => $e->errorCode,
            ], $e->status);
        }

        return response()->json(['reserva' => $resultado]);
    }

    /**
     * Revoca una reserva propia (corta el acceso, deja el registro).
     */
    public function destroy(Request $request, GrabacionReserva $reserva): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        try {
            $resultado = $this->reservas->revocar($user, $reserva);
        } catch (GrabacionDemandaException $e) {
            return response()->json([
                'error' => PreviewProxyService::redactarUrls($e->getMessage()),
                'code' => $e->errorCode,
            ], $e->status);
        }

        return response()->json(['reserva' => $resultado]);
    }

    // ------------------------------------------------------------------
    // Control administrativo (solo admin)
    // ------------------------------------------------------------------

    public function control(Request $request): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        if (! $user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        return response()->json($this->reportes->porCliente($this->filtrosReporte($request)));
    }

    public function clientes(): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null || ! $user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $clientes = GrabacionReserva::query()
            ->join('users', 'users.id', '=', 'grabacion_reservas.user_id')
            ->select('users.id', 'users.username', 'users.email')
            ->distinct()
            ->orderBy('users.username')
            ->get()
            ->map(fn ($c) => [
                'id' => (int) $c->id,
                'username' => (string) $c->username,
                'nombre' => (string) $c->username,
                'email' => (string) ($c->email ?? ''),
            ])
            ->values();

        return response()->json(['clientes' => $clientes]);
    }

    public function exportar(Request $request)
    {
        $user = $this->getUser();

        if ($user === null) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        if (! $user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $reporte = $this->reportes->porCliente(
            $this->filtrosReporte($request) + ['detalle_limite' => 0]
        );

        return response($this->reportes->toTxt($reporte), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $this->reportes->nombreArchivo($reporte) . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    // ------------------------------------------------------------------
    // Configuración del extractor con IA (solo admin)
    // ------------------------------------------------------------------

    /**
     * Configuración actual, SIN la virtual key en claro.
     */
    public function config(): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null || ! $user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        return response()->json([
            'config' => GrabacionIaSettings::paraUI(),
            'skills' => app(SkillRepository::class)->listar(),
            'consumo' => IaUso::resumen(),
            'browser' => app(\App\Services\GrabacionDemanda\Ia\BrowserStrategy::class)->estado(),
        ]);
    }

    /**
     * Listado de nodos del pool para Configuración (solo admin).
     */
    public function configNodos(): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null || ! $user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        return response()->json(['nodos' => $this->pool->listarNodos()]);
    }

    /**
     * Activa manualmente un nodo del pool (solo admin).
     */
    public function activarNodo(Canal $canal): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null || ! $user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $resultado = $this->pool->activarNodo($canal);
        $status = ($resultado['success'] ?? false) ? 200 : 422;

        return response()->json($resultado + ['nodos' => $this->pool->listarNodos()], $status);
    }

    /**
     * Desactiva manualmente un nodo del pool (solo admin).
     */
    public function desactivarNodo(Canal $canal): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null || ! $user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $resultado = $this->pool->desactivarNodo($canal);
        $status = ($resultado['success'] ?? false) ? 200 : 422;

        return response()->json($resultado + ['nodos' => $this->pool->listarNodos()], $status);
    }

    /**
     * Guarda cambios. La key vacía conserva la existente (spec).
     */
    public function guardarConfig(Request $request): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null || ! $user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $validado = $request->validate([
            'gateway_url' => ['nullable', 'string', 'max:255'],
            'virtual_key' => ['nullable', 'string', 'max:500'],
            'model_primary' => ['nullable', 'string', 'max:120'],
            'model_fallback' => ['nullable', 'string', 'max:120'],
            'tiempo_max_seg' => ['nullable', 'integer', 'min:5', 'max:300'],
            'ia_activa' => ['nullable', 'boolean'],
            'tecnologias' => ['nullable', 'array', 'max:3'],
            'browser_cmd_playwright' => ['nullable', 'string', 'max:500'],
            'browser_cmd_selenium' => ['nullable', 'string', 'max:500'],
            'max_tokens_input' => ['nullable', 'integer', 'min:2000', 'max:2000000'],
            'skill_umbral_fallos' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $escritas = GrabacionIaSettings::guardar($validado);

        Log::info('grabacion.ia.config.guardado', [
            'actor_id' => (int) $user->id,
            'campos' => $escritas,
        ]);

        return response()->json([
            'ok' => true,
            'campos' => $escritas,
            'config' => GrabacionIaSettings::paraUI(),
        ]);
    }

    /**
     * Modelos disponibles en el gateway (para el selector).
     */
    public function modelos(): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null || ! $user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $resultado = app(LiteLLMClient::class)->modelosDisponibles();

        return response()->json($resultado, $resultado['ok'] ? 200 : 502);
    }

    /**
     * Prueba de conexión al gateway con el modelo principal.
     */
    public function probar(Request $request): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null || ! $user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $modelo = $request->input('modelo') !== null
            ? mb_substr((string) $request->input('modelo'), 0, 120)
            : null;

        $resultado = app(LiteLLMClient::class)->probarConexion($modelo);

        return response()->json($resultado, $resultado['ok'] ? 200 : 502);
    }

    /**
     * Skills + consumo de tokens del extractor con IA.
     */
    public function skills(): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null || ! $user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        return response()->json([
            'skills' => app(SkillRepository::class)->listar(),
            'consumo' => IaUso::resumen(),
        ]);
    }

    /**
     * Desactiva un skill (retirado): la próxima URL de esa plataforma
     * vuelve a pasar por IA.
     */
    public function desactivarSkill(Request $request, string $host): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null || ! $user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $path = (string) $request->input('path_patron', '');
        $ok = app(SkillRepository::class)->desactivar($host, $path);

        return response()->json(['ok' => $ok], $ok ? 200 : 404);
    }

    /**
     * Pide re-entrenamiento: el skill pasa a `revision`.
     */
    public function reentrenarSkill(Request $request, string $host): JsonResponse
    {
        $user = $this->getUser();

        if ($user === null || ! $user->isAdmin()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $path = (string) $request->input('path_patron', '');
        $ok = app(SkillRepository::class)->pedirReentrenamiento($host, $path);

        return response()->json(['ok' => $ok], $ok ? 200 : 404);
    }

    /**
     * @return array{desde:?string,hasta:?string,estado:string,user_id:?int,preset:?string}
     */
    private function filtrosReporte(Request $request): array
    {
        return [
            'desde' => $request->query('desde') !== null ? (string) $request->query('desde') : null,
            'hasta' => $request->query('hasta') !== null ? (string) $request->query('hasta') : null,
            'estado' => (string) $request->query('estado', 'todas'),
            'user_id' => $request->query('user_id') !== null ? (int) $request->query('user_id') : null,
            'preset' => $request->query('preset') !== null ? (string) $request->query('preset') : null,
        ];
    }

    /**
     * El usuario de la sesión.
     *
     * SIEMPRE `session('user_id')`, nunca `auth()->user()`.
     */
    private function getUser(): ?User
    {
        $userId = Session::get('user_id');

        return $userId ? User::find($userId) : null;
    }
}
