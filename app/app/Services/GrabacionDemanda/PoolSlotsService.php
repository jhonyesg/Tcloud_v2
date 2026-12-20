<?php

namespace App\Services\GrabacionDemanda;

use App\Exceptions\GrabacionDemandaException;
use App\Models\Canal;
use App\Models\GrabacionReserva;
use App\Models\Grabador;
use App\Services\GrabacionesPuntuales\TcloudApiService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pool de slots de grabación del módulo Grabación a demanda.
 *
 * Un SLOT es una fila de `canales` que el administrador declaró como
 * `pool = 'demanda'` (los "Solicitudes_*" que hoy son de prueba y sus
 * equivalentes de TV). El módulo NO crea un storage ni un `files` por
 * slot siguiente: canales sigue siendo el taller del grabador.
 *
 * REGLA CENTRAL: un slot NO está ocupado "para siempre": solo durante la
 * VENTANA de una reserva viva (`programada`/`grabando`). Fuera de esa
 * franja vuelve a estar libre. El `EXCLUDE USING gist` de la migración
 * garantiza que dos reservas vivas no se solapen sobre el mismo canal,
 * aunque dos clientes hagan clic al mismo tiempo.
 *
 * Si no hay ningún slot libre y el aprovisionamiento automático está
 * habilitado, se CREA un slot temporal en el grabador (fila local + remota)
 * y se libera al terminar su última reserva. El tope evita llenar el host
 * de canales/ffmpeg.
 */
class PoolSlotsService
{
    public function __construct(private readonly TcloudApiService $api)
    {
    }

    /**
     * Canales que forman el pool del tipo pedido.
     *
     * @return Collection<int,Canal>
     */
    public function slots(string $tipo): Collection
    {
        return Canal::query()
            ->join('grabadores', 'grabadores.id', '=', 'canales.grabador_id')
            ->where('canales.pool', 'demanda')
            ->where('grabadores.tipo', $tipo)
            ->where('grabadores.activo', true)
            ->select('canales.*')
            ->with('grabador')
            // Base primero; los extra se usan cuando los base están ocupados.
            ->orderByRaw("CASE WHEN canales.pool_rol = 'extra' THEN 1 ELSE 0 END")
            ->orderBy('canales.id')
            ->get();
    }

    /**
     * Disponibilidad de los slots para una ventana.
     *
     * `ocupado` devuelve solo tramos horarios, NUNCA el cliente que lo
     * ocupa (la spec: visibilidad sin identidad del ocupante).
     *
     * @return array{
     *     tipo:string,
     *     slots:list<array<string,mixed>>,
     *     libres:int,
     *     asignado:?int,
     *     alternativas:list<array{inicio:string,fin:string}>,
     *     puede_crear_temporal:bool
     * }
     */
    public function disponibilidad(string $tipo, Carbon $inicio, Carbon $fin): array
    {
        $slots = $this->slots($tipo);
        $ids = $slots->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($ids === []) {
            return [
                'tipo' => $tipo,
                'slots' => [],
                'libres' => 0,
                'asignado' => null,
                'alternativas' => [],
                'puede_crear_temporal' => true,
            ];
        }

        // Se cargan las reservas vivas del día (incluye las que empiezan
        // antes y siguen solapando) para mostrar los tramos ocupados de
        // cada slot, aunque no solapen con la franja pedida.
        $vivas = GrabacionReserva::query()
            ->whereIn('canal_id', $ids)
            ->whereIn('status', GrabacionReserva::STATUSES_VIVOS)
            ->where('inicio', '<', $fin->copy()->addDay())
            ->where('fin', '>', $inicio->copy()->subDay())
            ->orderBy('inicio')
            ->get(['id', 'canal_id', 'inicio', 'fin']);

        $porCanal = $vivas->groupBy('canal_id');
        $libres = 0;
        $asignado = null;
        $resultado = [];

        foreach ($slots as $slot) {
            $tramos = ($porCanal->get($slot->id) ?? collect())->map(fn (GrabacionReserva $r) => [
                'inicio' => $r->inicio->format('H:i'),
                'fin' => $r->fin->format('H:i'),
            ])->values()->all();

            $ocupado = ($porCanal->get($slot->id) ?? collect())->contains(
                fn (GrabacionReserva $r) => $r->inicio->lessThan($fin) && $r->fin->greaterThan($inicio)
            );

            if (! $ocupado) {
                $libres++;
                $asignado ??= (int) $slot->id;
            }

            $resultado[] = [
                'canal_id' => (int) $slot->id,
                'slot_nombre' => (string) $slot->slot_nombre,
                'tipo' => (string) ($slot->grabador?->tipo ?? $tipo),
                'libre' => ! $ocupado,
                'temporal' => (bool) $slot->temporal,
                'pool_rol' => $slot->pool_rol,
                'ocupado' => $tramos,
            ];
        }

        return [
            'tipo' => $tipo,
            'slots' => $resultado,
            'libres' => $libres,
            'asignado' => $asignado,
            'alternativas' => $libres > 0 ? [] : $this->alternativas($tipo, $inicio, $fin, $vivas, $ids),
            'puede_crear_temporal' => $this->puedeCrearTemporal($tipo),
        ];
    }

    /**
     * Siguientes ventanas libres (mismo largo que la pedida), en pasos de
     * 20 minutos — la cadencia del grabador. Se ofrecen hasta 3 para no
     * convertir la pantalla en un calendario infinito.
     *
     * @param  Collection<int,GrabacionReserva>  $vivas
     * @param  list<int>  $ids
     * @return list<array{inicio:string,fin:string}>
     */
    private function alternativas(string $tipo, Carbon $inicio, Carbon $fin, Collection $vivas, array $ids): array
    {
        $minutos = max(20, (int) $inicio->diffInMinutes($fin));
        $alternativas = [];
        $candidato = $inicio->copy();

        for ($i = 0; $i < 72 && count($alternativas) < 3; $i++) {
            $candidato->addMinutes(20);
            $candidatoFin = $candidato->copy()->addMinutes($minutos);

            $hayLibre = false;

            foreach ($ids as $canalId) {
                $choque = $vivas->contains(function (GrabacionReserva $r) use ($canalId, $candidato, $candidatoFin) {
                    return (int) $r->canal_id === $canalId
                        && $r->inicio->lessThan($candidatoFin)
                        && $r->fin->greaterThan($candidato);
                });

                if (! $choque) {
                    $hayLibre = true;
                    break;
                }
            }

            if ($hayLibre) {
                $alternativas[] = [
                    'inicio' => $candidato->format('H:i'),
                    'fin' => $candidatoFin->format('H:i'),
                    'fecha' => $candidato->toDateString(),
                ];
            }

            // No amontonar alternativas separadas por 20 min.
            $candidato->addMinutes(40);
        }

        return $alternativas;
    }

    /**
     * Asigna el primer slot libre del tipo, o crea uno temporal si está
     * permitido. Devuelve el canal ya con la configuración de la reserva
     * (link, ruta y formato) escrita localmente, lista para programar.
     *
     * La ELECCIÓN es de la aplicación; la EXCLUSIVIDAD es de la BD: el
     * llamador插入 la reserva y, si PostgreSQL reporta exclusión (23P01),
     * debe reintentar con otro slot o devolver conflicto.
     *
     * @throws GrabacionDemandaException
     */
    public function asignar(
        string $tipo,
        Carbon $inicio,
        Carbon $fin,
        string $urlStream,
        string $formatoSalida,
        string $nombreMedio,
        int $userId,
    ): Canal {
        $disponibilidad = $this->disponibilidad($tipo, $inicio, $fin);

        foreach ($disponibilidad['slots'] as $slot) {
            if (! $slot['libre']) {
                continue;
            }

            $canal = Canal::find((int) $slot['canal_id']);

            if ($canal !== null) {
                return $canal;
            }
        }

        if (! $disponibilidad['puede_crear_temporal']) {
            throw new GrabacionDemandaException(
                'sin_slot',
                'No hay slots libres para esa franja y se alcanzó el tope de slots temporales. Prueba con otra ventana.',
                409,
            );
        }

        return $this->crearSlotTemporal($tipo, $urlStream, $formatoSalida, $nombreMedio, $userId);
    }

    /**
     * Crea un slot temporal (local + remoto). Se usa SOLO cuando no hay
     * ningún slot del pool libre para la franja pedida.
     *
     * @throws GrabacionDemandaException
     */
    private function crearSlotTemporal(
        string $tipo,
        string $urlStream,
        string $formatoSalida,
        string $nombreMedio,
        int $userId,
    ): Canal {
        $grabador = Grabador::query()
            ->where('tipo', $tipo)
            ->where('activo', true)
            ->orderBy('id')
            ->first();

        if ($grabador === null) {
            throw new GrabacionDemandaException(
                'sin_grabador',
                'No hay grabadores activos para ese tipo de medio.',
                503,
            );
        }

        $slug = StreamResolver::slug($nombreMedio);
        $base = rtrim((string) config('grabacion.pool.ruta_base'), '/');

        if ($base === '') {
            throw new GrabacionDemandaException('sin_ruta', 'Falta la ruta base del pool de grabación.', 500);
        }

        $slot = DB::transaction(function () use ($grabador, $slug, $base, $urlStream, $formatoSalida, $nombreMedio, $userId) {
            $n = 1;

            do {
                $slotNombre = 'Dem_' . strtoupper(substr($tipo, 0, 2)) . '_' . str_pad((string) $n, 2, '0', STR_PAD_LEFT);
                $n++;
            } while (Canal::where('grabador_id', $grabador->id)->where('slot_nombre', $slotNombre)->exists());

            $canal = Canal::create([
                'grabador_id' => $grabador->id,
                'usuario_id' => null,
                'slot_nombre' => $slotNombre,
                'link_origen' => $urlStream,
                'ruta_destino' => "{$base}/{$slug}",
                'detalle' => mb_substr("Grabación a demanda · {$nombreMedio}", 0, 255),
                'formato_salida' => $formatoSalida,
                'activo' => false,
                'pool' => 'demanda',
                'pool_rol' => null,
                'temporal' => true,
            ]);

            $resultado = $this->api->crearCanal($grabador, $canal);

            if (! ($resultado['success'] ?? false)) {
                throw new \RuntimeException('No se pudo crear el canal en el grabador: ' . ($resultado['error'] ?? 'desconocido'));
            }

            $canal->update(['api_canal_id' => (int) $resultado['api_canal_id']]);

            Log::info('grabacion.slot_temporal.creado', [
                'canal_id' => (int) $canal->id,
                'grabador_id' => (int) $grabador->id,
                'user_id' => $userId,
                'slot' => $slotNombre,
            ]);

            return $canal->refresh();
        });

        return $slot;
    }

    /**
     * ¿Se puede crear otro slot extra/temporal para ese tipo?
     *
     * Cuenta como "extra" tanto los adoptados con `pool_rol = 'extra'` como
     * los temporales creados por el módulo. El tope es por tipo para que los
     * extras de radio no consuman la capacidad extra de TV (y viceversa).
     */
    public function puedeCrearTemporal(?string $tipo = null): bool
    {
        if (! GrabacionSettings::autoSlot()) {
            return false;
        }

        $query = Canal::query()
            ->where('canales.pool', 'demanda')
            ->where(function ($q) {
                $q->where('canales.temporal', true)
                    ->orWhere('canales.pool_rol', 'extra');
            });

        if ($tipo !== null && $tipo !== '') {
            $query->whereHas('grabador', fn ($q) => $q->where('tipo', $tipo)->where('activo', true));
        }

        return $query->count() < GrabacionSettings::maxTemporalesActivos();
    }

    /**
     * Libera un slot temporal: baja el canal remoto y lo saca del pool.
     * El material grabado NO se toca (sigue en disco hasta la retención).
     */
    public function liberarTemporal(Canal $canal): void
    {
        if (! $canal->temporal) {
            return;
        }

        if ($canal->api_canal_id && $canal->grabador) {
            $this->api->eliminarCanal($canal->grabador, (int) $canal->api_canal_id);
        }

        $canal->update([
            'pool' => null,
            'pool_rol' => null,
            'temporal' => false,
            'activo' => false,
            'api_canal_id' => null,
            'link_origen' => null,
        ]);

        Log::info('grabacion.slot_temporal.liberado', ['canal_id' => (int) $canal->id]);
    }

    /**
     * Salud del pool para el panel de administración (solo lectura).
     *
     * @return array<string,mixed>
     */
    public function salud(): array
    {
        $porTipo = [];

        foreach (['radio', 'tv'] as $tipo) {
            $slots = $this->slots($tipo);
            $porTipo[$tipo] = [
                'total' => $slots->count(),
                'temporales' => $slots->filter(fn (Canal $c) => $c->temporal)->count(),
                'activos_ahora' => $slots->filter(fn (Canal $c) => $c->activo)->count(),
            ];
        }

        $fallidas = GrabacionReserva::query()
            ->where('status', GrabacionReserva::STATUS_FALLIDA)
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (GrabacionReserva $r) => [
                'id' => (int) $r->id,
                'cliente' => (string) ($r->user?->username ?? '—'),
                'medio' => (string) $r->nombre_medio,
                'motivo' => (string) ($r->falla_motivo ?? ''),
                'creada' => $r->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return ['por_tipo' => $porTipo, 'fallidas' => $fallidas];
    }

    /**
     * Incorpora los slots TV existentes (`tv_Siglo_*`) al pool del módulo.
     * informe por defecto, escribe solo con $apply.
     *
     * @return list<array<string,mixed>>
     */
    public function bootstrapTv(bool $apply): array
    {
        $candidatos = Canal::query()
            ->join('grabadores', 'grabadores.id', '=', 'canales.grabador_id')
            ->where('grabadores.tipo', 'tv')
            ->whereNull('canales.pool')
            ->where('canales.slot_nombre', 'like', 'tv\\_%')
            ->select('canales.*')
            ->with('grabador')
            ->orderBy('canales.id')
            ->get();

        $informe = [];

        foreach ($candidatos as $canal) {
            $informe[] = [
                'canal_id' => (int) $canal->id,
                'slot' => (string) $canal->slot_nombre,
                'accion' => $apply ? 'incorporado' : 'pendiente',
            ];

            if ($apply) {
                $canal->update(['pool' => 'demanda']);
            }
        }

        return $informe;
    }

    // ------------------------------------------------------------------
    // Configuración de nodos (panel admin) y grabación permanente
    // ------------------------------------------------------------------

    /**
     * Listado de nodos del pool para la pestaña Configuración (admin).
     *
     * @return list<array<string,mixed>>
     */
    public function listarNodos(): array
    {
        $canales = Canal::query()
            ->join('grabadores', 'grabadores.id', '=', 'canales.grabador_id')
            ->where('canales.pool', 'demanda')
            ->select('canales.*')
            ->with('grabador')
            ->orderBy('grabadores.tipo')
            ->orderByRaw("CASE WHEN canales.pool_rol = 'extra' THEN 1 ELSE 0 END")
            ->orderBy('canales.slot_nombre')
            ->get();

        return $canales->map(function (Canal $canal) {
            $ultima = GrabacionReserva::query()
                ->with('user')
                ->where('canal_id', (int) $canal->id)
                ->orderByDesc('fin')
                ->first();

            return [
                'id' => (int) $canal->id,
                'slot_nombre' => (string) $canal->slot_nombre,
                'tipo' => (string) ($canal->grabador?->tipo ?? '—'),
                'pool_rol' => $canal->pool_rol,
                'temporal' => (bool) $canal->temporal,
                'activo' => (bool) $canal->activo,
                'link_origen' => (string) ($canal->link_origen ?? ''),
                'ruta_destino' => (string) ($canal->ruta_destino ?? ''),
                'duracion_grabacion' => (string) ($canal->duracion_grabacion ?? ''),
                'formato_salida' => (string) ($canal->formato_salida ?? ''),
                'puede_activar' => ! $this->linkEsPlaceholder((string) ($canal->link_origen ?? '')),
                'pool_ultimo_uso_at' => $canal->pool_ultimo_uso_at?->toIso8601String(),
                'pool_mantener_hasta' => $canal->pool_mantener_hasta?->toIso8601String(),
                'ultima_reserva' => $ultima ? [
                    'id' => (int) $ultima->id,
                    'status' => (string) $ultima->status,
                    'nombre_medio' => (string) $ultima->nombre_medio,
                    'usuario' => (string) ($ultima->user?->username ?? ''),
                    'fin' => $ultima->fin?->toIso8601String(),
                ] : null,
            ];
        })->values()->all();
    }

    /**
     * Activa manualmente un nodo (desde Configuración) y arranca la grabación.
     *
     * @return array{success:bool,error?:string,warning?:?string}
     */
    public function activarNodo(Canal $canal): array
    {
        $canal->loadMissing('grabador');

        if ($canal->pool !== 'demanda' || $canal->grabador === null || ! $canal->api_canal_id) {
            return ['success' => false, 'error' => 'El nodo no pertenece al pool o no está vinculado al grabador.'];
        }

        if ($this->linkEsPlaceholder((string) ($canal->link_origen ?? ''))) {
            return ['success' => false, 'error' => 'El nodo no tiene un link de streaming configurado.'];
        }

        // Si ya había un ffmpeg grabando (nodo activo), detenerlo antes de
        // reafirmar/arrancar para no acumular procesos.
        if ($canal->api_canal_id && $canal->grabador) {
            try {
                $this->api->detenerGrabacion($canal->grabador, (int) $canal->api_canal_id);
            } catch (\Throwable $e) {
                Log::warning('grabacion.nodo.detener_previo_fallo', ['canal_id' => (int) $canal->id, 'error' => $e->getMessage()]);
            }
        }

        $res = $this->api->actualizarCanal($canal->grabador, $canal, ['activo' => 1]);

        if (! ($res['success'] ?? false)) {
            return ['success' => false, 'error' => (string) ($res['error'] ?? 'No se pudo activar el nodo en el grabador.')];
        }

        $canal->update([
            'activo' => true,
            'pool_ultimo_uso_at' => now(),
            'pool_mantener_hasta' => null,
        ]);

        $warning = null;
        $arranque = $this->api->iniciarGrabacion($canal->grabador, (int) $canal->api_canal_id);

        if (! ($arranque['success'] ?? false)) {
            $err = (string) ($arranque['error'] ?? '');

            if (stripos($err, 'activa') === false) {
                $warning = $err !== '' ? $err : 'No se pudo iniciar la grabación manual.';
                Log::warning('grabacion.nodo.activar_inicio_fallo', [
                    'canal_id' => (int) $canal->id,
                    'error' => mb_substr($err, 0, 300),
                ]);
            }
        }

        if (($canal->grabador?->tipo ?? '') === 'radio') {
            $this->mantenerRadioActivos();
        }

        Log::info('grabacion.nodo.activado', ['canal_id' => (int) $canal->id, 'slot' => $canal->slot_nombre]);

        return ['success' => true, 'warning' => $warning];
    }

    /**
     * Desactiva manualmente un nodo desde Configuración (detiene ffmpeg).
     *
     * @return array{success:bool,error?:string}
     */
    public function desactivarNodo(Canal $canal): array
    {
        $canal->loadMissing('grabador');

        if ($canal->api_canal_id && $canal->grabador) {
            try {
                $this->api->detenerGrabacion($canal->grabador, (int) $canal->api_canal_id);
            } catch (\Throwable $e) {
                Log::warning('grabacion.nodo.detener_fallo', ['canal_id' => (int) $canal->id, 'error' => $e->getMessage()]);
            }

            $res = $this->api->actualizarCanal($canal->grabador, $canal, ['activo' => 0]);

            if (! ($res['success'] ?? false)) {
                return ['success' => false, 'error' => (string) ($res['error'] ?? 'No se pudo desactivar el nodo.')];
            }
        }

        $canal->update(['activo' => false, 'pool_mantener_hasta' => null]);

        Log::info('grabacion.nodo.desactivado', ['canal_id' => (int) $canal->id, 'slot' => $canal->slot_nombre]);

        return ['success' => true];
    }

    /**
     * Baja el canal remoto (sin borrar material) y lo deja inactivo local.
     * Si $detenerFfmpeg es true, primero detiene el proceso en curso.
     *
     * @return array{success:bool,error?:string}
     */
    public function apagarCanal(Canal $canal, bool $detenerFfmpeg = false): array
    {
        $canal->loadMissing('grabador');
        $ok = true;
        $error = null;

        if ($canal->api_canal_id && $canal->grabador) {
            $api = $this->api;

            if ($detenerFfmpeg) {
                try {
                    $api->detenerGrabacion($canal->grabador, (int) $canal->api_canal_id);
                } catch (\Throwable $e) {
                    Log::warning('grabacion.nodo.detener_fallo', ['canal_id' => (int) $canal->id, 'error' => $e->getMessage()]);
                }
            }

            try {
                $resp = $api->actualizarCanal($canal->grabador, $canal, ['activo' => 0]);
                $ok = (bool) ($resp['success'] ?? false);

                if (! $ok) {
                    $error = (string) ($resp['error'] ?? 'Error desconocido');
                }
            } catch (\Throwable $e) {
                $ok = false;
                $error = $e->getMessage();
            }

            if (! $ok) {
                Log::warning('grabacion.tick.apagar', [
                    'canal_id' => (int) $canal->id,
                    'error' => mb_substr((string) $error, 0, 300),
                ]);
            }
        }

        $canal->update(['activo' => false, 'pool_mantener_hasta' => null]);

        return ['success' => $ok, 'error' => $error];
    }

    /**
     * Mantiene como máximo N nodos de radio activos (los usados más
     * recientemente). No apaga nodos con una reserva viva.
     */
    public function mantenerRadioActivos(?int $max = null): int
    {
        $max = $max ?? max(1, (int) config('grabacion.radio_activos_permanentes', 6));

        $activos = Canal::query()
            ->join('grabadores', 'grabadores.id', '=', 'canales.grabador_id')
            ->where('canales.pool', 'demanda')
            ->where('canales.temporal', false)
            ->where('canales.activo', true)
            ->where('grabadores.tipo', 'radio')
            ->select('canales.*')
            ->with('grabador')
            ->orderByRaw('canales.pool_ultimo_uso_at DESC NULLS LAST')
            ->orderByDesc('canales.id')
            ->get();

        if ($activos->count() <= $max) {
            return 0;
        }

        $apagados = 0;

        foreach ($activos->slice($max) as $canal) {
            $viva = GrabacionReserva::query()
                ->where('canal_id', (int) $canal->id)
                ->whereIn('status', GrabacionReserva::STATUSES_VIVOS)
                ->exists();

            if ($viva) {
                continue;
            }

            $this->apagarCanal($canal);
            $apagados++;
        }

        return $apagados;
    }

    /**
     * Activa los primeros N slots base de radio (arranque inicial del esquema
     * de 6 nodos permanentes).
     *
     * @return list<array<string,mixed>>
     */
    public function activarBaseRadio(): array
    {
        $max = max(1, (int) config('grabacion.radio_activos_permanentes', 6));

        $slots = Canal::query()
            ->join('grabadores', 'grabadores.id', '=', 'canales.grabador_id')
            ->where('canales.pool', 'demanda')
            ->where('canales.pool_rol', 'base')
            ->where('canales.temporal', false)
            ->where('grabadores.tipo', 'radio')
            ->select('canales.*')
            ->with('grabador')
            ->orderBy('canales.slot_nombre')
            ->limit($max)
            ->get();

        $resultados = [];

        foreach ($slots as $canal) {
            $resultados[] = ['slot' => (string) $canal->slot_nombre] + $this->activarNodo($canal);
        }

        return $resultados;
    }

    private function linkEsPlaceholder(string $link): bool
    {
        $link = trim($link);

        return $link === '' || str_contains($link, '127.0.0.1:9/placeholder');
    }
}
