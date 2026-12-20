<?php

namespace App\Services\GrabacionDemanda;

use App\Models\Canal;
use App\Models\GrabacionReserva;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Programa los bordes de la ventana en el grabador.
 *
 * El grabador (Sistema_Grabador_Tcloud) corre sus ciclos cada 20 minutos
 * (:00, :20, :40) sobre los canales `activo = true`. No tiene noción de
 * "ventana absoluta": lo que tiene es encender y apagar canales. La ventana
 * del cliente se traduce entonces en DOS mutaciones en el borde:
 *
 *   inicio - pre_roll  →  configurar el canal (link, nombre, ruta, formato),
 *                          activarlo y enviar arranque MANUAL por API
 *                          (POST /api/grabador/iniciar) para no esperar al
 *                          próximo cron del grabador (~14-15 min)
 *   fin + post_roll    →  desactivarlo (y liberar el temporal si no sigue
 *                          otra reserva), entregar el material
 *
 * El `pre_roll` de 5 min es el margen de que el próximo ciclo del cron del
 * grabador agarre el canal antes de la hora pedida; el `post_roll` de 25 min
 * cubre la duración del último bloque (21 min) más margen, para que el
 * archivo quede cerrado (átomo moov) antes de entregarlo.
 *
 * Si dos reservas de franjas CONTIGUAS usan el mismo slot, la segunda
 * mantiene el canal activo: no se desactiva si hay una reserva viva que
 * arranca antes de `fin + post_roll` (evita el hueco entre A 7-8 y B 8-9).
 */
class ProgramadorVentana
{
    public function __construct(
        private readonly EntregaService $entrega,
        private readonly PoolSlotsService $pool,
    ) {
    }

    /**
     * Pasada del tick. Devuelve un informe para el log del comando.
     *
     * @return array<string,int>
     */
    public function tick(?Carbon $ahora = null): array
    {
        $ahora = $ahora ?? now();
        $preRoll = GrabacionSettings::preRollMinutos();
        $postRoll = GrabacionSettings::postRollMinutos();
        $postRollTv = max($postRoll, (int) config('grabacion.post_roll_tv_minutes', 180));

        $informe = ['encendidos' => 0, 'apagados' => 0, 'entregados' => 0, 'fallidos' => 0, 'omisos' => 0, 'mantenidos' => 0];

        // 1) Programar: reservas `programada` cuyo inicio entra en la
        //    ventana de pre-roll. Se reintentan hasta el tope configurado.
        $porProgramar = GrabacionReserva::query()
            ->where('status', GrabacionReserva::STATUS_PROGRAMADA)
            ->whereNull('programado_at')
            ->where('inicio', '<=', $ahora->copy()->addMinutes($preRoll))
            ->where('inicio', '>', $ahora->copy()->subDays(2))
            ->where('intentos_programacion', '<', (int) config('grabacion.pool.reintentos_programacion', 3))
            ->orderBy('inicio')
            ->limit(30)
            ->get();

        foreach ($porProgramar as $reserva) {
            // Si otra reserva viva aún está grabando en el mismo canal, no
            // reconfigurar/encender todavía: se espera a que termine para no
            // cortarle el final (se reintenta en el siguiente tick).
            $ocupado = GrabacionReserva::query()
                ->where('canal_id', (int) $reserva->canal_id)
                ->where('id', '!=', (int) $reserva->id)
                ->whereIn('status', GrabacionReserva::STATUSES_VIVOS)
                ->where('fin', '>', $ahora)
                ->exists();

            if ($ocupado) {
                $informe['omisos']++;

                continue;
            }

            $ok = $this->encender($reserva);

            if ($ok) {
                $informe['encendidos']++;
            } else {
                $informe['fallidos']++;
            }
        }

        // 2) Avanzar el estado: `programada` → `grabando` cuando la ventana
        //    efectivamente empezó.
        GrabacionReserva::query()
            ->where('status', GrabacionReserva::STATUS_PROGRAMADA)
            ->whereNotNull('programado_at')
            ->where('inicio', '<=', $ahora)
            ->where('fin', '>', $ahora)
            ->update(['status' => GrabacionReserva::STATUS_GRABANDO]);

        // 3) Cerrar: reservas vivas cuyo fin + post_roll ya pasó.
        $porCerrar = GrabacionReserva::query()
            ->whereIn('status', [GrabacionReserva::STATUS_PROGRAMADA, GrabacionReserva::STATUS_GRABANDO])
            ->where('fin', '<=', $ahora->copy()->subMinutes($postRoll))
            ->orderBy('fin')
            ->limit(30)
            ->get();

        foreach ($porCerrar as $reserva) {
            $continua = GrabacionReserva::query()
                ->where('canal_id', $reserva->canal_id)
                ->where('id', '!=', $reserva->id)
                ->whereIn('status', GrabacionReserva::STATUSES_VIVOS)
                ->where('inicio', '<', $reserva->fin->copy()->addMinutes($postRoll + $preRoll))
                ->exists();

            $canal = Canal::find((int) $reserva->canal_id);
            $esTv = $reserva->media_kind === 'tv';
            $esRadioPermanente = ! $esTv
                && $canal !== null
                && ! $canal->temporal
                && ($canal->grabador?->tipo === 'radio');

            if (! $continua) {
                if ($esTv) {
                    // TV sigue grabando 3 h adicionales (pool_mantener_hasta);
                    // el tick lo apaga al vencer ese plazo salvo nueva reserva.
                    if ($canal !== null) {
                        $canal->update([
                            'pool_ultimo_uso_at' => now(),
                            'pool_mantener_hasta' => $reserva->fin->copy()->addMinutes($postRollTv),
                        ]);
                    }
                    $informe['omisos']++;
                } elseif ($esRadioPermanente) {
                    // Radio: los nodos no temporales quedan grabando el último
                    // stream usado; se mantienen como máximo 6 activos (LRU).
                    if ($canal !== null) {
                        $canal->update(['pool_ultimo_uso_at' => now()]);
                    }
                    $informe['mantenidos']++;
                } else {
                    $this->apagar($reserva);
                    $informe['apagados']++;
                }
            } else {
                $informe['omisos']++;
            }

            $this->entrega->entregar($reserva, 'franja');
            $informe['entregados']++;

            if ($reserva->slot_temporal && ! $continua && ! $esTv) {
                if ($canal !== null) {
                    $this->pool->liberarTemporal($canal);
                }
            }
        }

        // 3b) TV: apagar nodos cuyo periodo extra (fin + 3 h) ya venció y que
        // no tienen una reserva viva. Liberar temporal si corresponde.
        $tvVencidos = Canal::query()
            ->join('grabadores', 'grabadores.id', '=', 'canales.grabador_id')
            ->where('canales.pool', 'demanda')
            ->where('canales.activo', true)
            ->whereNotNull('canales.pool_mantener_hasta')
            ->where('canales.pool_mantener_hasta', '<=', $ahora)
            ->where('grabadores.tipo', 'tv')
            ->select('canales.*')
            ->with('grabador')
            ->get();

        foreach ($tvVencidos as $canalTv) {
            $viva = GrabacionReserva::query()
                ->where('canal_id', (int) $canalTv->id)
                ->whereIn('status', GrabacionReserva::STATUSES_VIVOS)
                ->exists();

            if ($viva) {
                continue;
            }

            $ultima = GrabacionReserva::query()
                ->where('canal_id', (int) $canalTv->id)
                ->orderByDesc('fin')
                ->first();

            $this->pool->apagarCanal($canalTv);

            if ($ultima !== null && $ultima->desactivado_at === null) {
                $ultima->update(['desactivado_at' => now()]);
            }

            if ($canalTv->temporal) {
                $this->pool->liberarTemporal($canalTv);
            }

            $informe['apagados']++;
        }

        // 3c) Radio: mantener como máximo 6 nodos activos (los últimos usados).
        $informe['apagados'] += $this->pool->mantenerRadioActivos();

        // 4) Liberar: solicitudes entregadas cuyos enlaces vencieron.
        GrabacionReserva::query()
            ->whereIn('status', GrabacionReserva::STATUSES_ENTREGADAS)
            ->whereNotNull('link_expires_at')
            ->where('link_expires_at', '<', $ahora)
            ->update(['status' => GrabacionReserva::STATUS_LIBERADA]);

        return $informe;
    }

    /**
     * Configura el canal en el grabador y lo activa para esta reserva.
     */
    private function encender(GrabacionReserva $reserva): bool
    {
        $canal = Canal::find((int) $reserva->canal_id);

        if ($canal === null || $canal->grabador === null) {
            $this->marcarFalla($reserva, 'El slot no existe o no tiene grabador.');

            return false;
        }

        $api = app(\App\Services\GrabacionesPuntuales\TcloudApiService::class);
        $formato = (string) ($reserva->veredicto_detalle['formato_salida'] ?? $reserva->veredicto_detalle['sonda']['formato_salida'] ?? ($canal->formato_salida ?: '.mp3'));
        $transcodificar = (bool) ($reserva->veredicto_detalle['transcodificar'] ?? false);
        $mantenerHasta = $reserva->media_kind === 'tv'
            ? $reserva->fin->copy()->addMinutes((int) config('grabacion.post_roll_tv_minutes', 180))
            : null;

        $payload = [
            'nombre' => (string) $reserva->nombre_medio,
            'link_origen' => (string) $reserva->url_stream,
            'ruta_descarga' => (string) $reserva->ruta_destino,
            'duracion_grabacion' => (string) config('grabacion.duracion_bloque', '00:21:00'),
            'formato_salida' => $formato,
            'ffmpeg_args_post' => $transcodificar
                ? ($reserva->media_kind === 'tv'
                    ? '-c:v libx264 -preset veryfast -crf 23 -c:a aac -b:a 128k'
                    : '-acodec libmp3lame -b:a 128k')
                : '-c copy',
            'detalle' => $this->detalleGrabador($reserva),
            'activo' => 1,
            'categoria' => $reserva->media_kind === 'tv' ? 'nacional' : 'radio',
        ];

        try {
            // Si el nodo ya estaba grabando (radio permanente o cola extra de
            // TV), detener el ffmpeg actual antes de cambiarle el stream; si
            // no, seguiría con el link viejo hasta terminar el bloque.
            if ($canal->api_canal_id && $canal->activo) {
                try {
                    $paradaPrevia = $api->detenerGrabacion($canal->grabador, (int) $canal->api_canal_id);

                    if (! ($paradaPrevia['success'] ?? false)) {
                        $errParada = (string) ($paradaPrevia['error'] ?? '');

                        if (stripos($errParada, 'no se encontró') === false && stripos($errParada, 'no encontrada') === false) {
                            Log::warning('grabacion.tick.detener_previo_fallo', [
                                'reserva_id' => (int) $reserva->id,
                                'canal_id' => (int) $canal->id,
                                'error' => mb_substr($errParada, 0, 300),
                            ]);
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('grabacion.tick.detener_previo_excepcion', [
                        'reserva_id' => (int) $reserva->id,
                        'canal_id' => (int) $canal->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($canal->api_canal_id) {
                $resultado = $api->actualizarCanal($canal->grabador, $canal, $payload);
            } else {
                $canal->update([
                    'link_origen' => $payload['link_origen'],
                    'ruta_destino' => $payload['ruta_descarga'],
                    'formato_salida' => $payload['formato_salida'],
                ]);

                $resultado = $api->crearCanal($canal->grabador, $canal);

                if (($resultado['success'] ?? false) && isset($resultado['api_canal_id'])) {
                    $canal->update(['api_canal_id' => (int) $resultado['api_canal_id']]);
                }
            }

            if (! ($resultado['success'] ?? false)) {
                throw new \RuntimeException((string) ($resultado['error'] ?? 'Error desconocido'));
            }

            $canal->update([
                'activo' => true,
                'detalle' => $payload['detalle'],
                'link_origen' => $payload['link_origen'],
                'ruta_destino' => $payload['ruta_descarga'],
                'formato_salida' => $payload['formato_salida'],
                'duracion_grabacion' => $payload['duracion_grabacion'],
                'ffmpeg_args_post' => $payload['ffmpeg_args_post'],
                'pool_ultimo_uso_at' => now(),
                'pool_mantener_hasta' => $mantenerHasta,
            ]);

            $reserva->update([
                'programado_at' => now(),
                'intentos_programacion' => 0,
                'falla_motivo' => null,
                'desactivado_at' => null,
            ]);

            if ($reserva->status === GrabacionReserva::STATUS_PROGRAMADA && $reserva->inicio->lessThanOrEqualTo(now())) {
                $reserva->update(['status' => GrabacionReserva::STATUS_GRABANDO]);
            }

            // Arranque manual por API: el cron automático del grabador corre
            // cada ~14-15 min; si la ventana empieza antes del próximo ciclo,
            // sin este POST el ffmpeg no arrancaría a tiempo. Una vez arrancado,
            // el cron automático lo retoma/omite como grabación activa.
            if ($canal->api_canal_id) {
                try {
                    $arranque = $api->iniciarGrabacion($canal->grabador, (int) $canal->api_canal_id);

                    if (! ($arranque['success'] ?? false)) {
                        $errorArranque = (string) ($arranque['error'] ?? 'desconocido');

                        if (stripos($errorArranque, 'activa') === false) {
                            Log::warning('grabacion.tick.inicio_manual_fallo', [
                                'reserva_id' => (int) $reserva->id,
                                'canal_id' => (int) $canal->id,
                                'api_canal_id' => $canal->api_canal_id,
                                'error' => mb_substr($errorArranque, 0, 300),
                            ]);
                        }
                    } else {
                        Log::info('grabacion.tick.inicio_manual', [
                            'reserva_id' => (int) $reserva->id,
                            'canal_id' => (int) $canal->id,
                            'api_canal_id' => $canal->api_canal_id,
                        ]);
                    }
                } catch (\Throwable $e) {
                    Log::warning('grabacion.tick.inicio_manual_excepcion', [
                        'reserva_id' => (int) $reserva->id,
                        'canal_id' => (int) $canal->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            Log::info('grabacion.tick.encendido', [
                'reserva_id' => (int) $reserva->id,
                'canal_id' => (int) $canal->id,
                'api_canal_id' => $canal->api_canal_id,
            ]);

            return true;
        } catch (\Throwable $e) {
            $this->marcarFalla($reserva, $e->getMessage());

            return false;
        }
    }

    /**
     * Detalle humano que viaja al canal del grabador (campo `detalle` de la
     * API): incluye el cliente y el motivo que escribió en el paso 3.
     */
    public function detalleGrabador(GrabacionReserva $reserva): string
    {
        $detalle = 'Grabación a demanda · ' . ($reserva->user?->username ?? '—');
        $motivo = trim((string) $reserva->motivo);

        if ($motivo !== '') {
            $detalle .= ' · ' . $motivo;
        }

        return mb_substr($detalle, 0, 255);
    }

    /**
     * Desactiva el canal en el grabador (no borra el material).
     */
    private function apagar(GrabacionReserva $reserva): void
    {
        $canal = Canal::find((int) $reserva->canal_id);

        if ($canal === null) {
            return;
        }

        $this->pool->apagarCanal($canal);

        $reserva->update(['desactivado_at' => now()]);

        Log::info('grabacion.tick.apagado', [
            'reserva_id' => (int) $reserva->id,
            'canal_id' => (int) $canal->id,
        ]);
    }

    private function marcarFalla(GrabacionReserva $reserva, string $motivo): void
    {
        $intentos = (int) $reserva->intentos_programacion + 1;
        $tope = (int) config('grabacion.pool.reintentos_programacion', 3);

        $reserva->update([
            'intentos_programacion' => $intentos,
            'falla_motivo' => mb_substr($motivo, 0, 500),
            'status' => $intentos >= $tope ? GrabacionReserva::STATUS_FALLIDA : $reserva->status,
        ]);

        Log::warning('grabacion.tick.programacion_fallida', [
            'reserva_id' => (int) $reserva->id,
            'intentos' => $intentos,
            'motivo' => $motivo,
        ]);
    }

    /**
     * Cobertura estimada de una ventana: cuántos bloques va a haber y
     * qué rango real cubren. Es el "material real estimado" de la
     * pantalla de confirmación (spec: mostrar la cobertura antes de
     * confirmar).
     *
     * @return array{bloques:int,cobertura_desde:string,cobertura_hasta:string}
     */
    public function coberturaEstimada(Carbon $inicio, Carbon $fin): array
    {
        $preRoll = GrabacionSettings::preRollMinutos();
        $postRoll = GrabacionSettings::postRollMinutos();

        $desde = $inicio->copy()->subMinutes($preRoll);
        $hasta = $fin->copy()->addMinutes($postRoll);

        $bloques = (int) ceil($desde->diffInMinutes($hasta) / 20);

        return [
            'bloques' => max(1, $bloques),
            'cobertura_desde' => $desde->format('H:i'),
            'cobertura_hasta' => $hasta->format('H:i'),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function estado(): array
    {
        return [
            'programadas' => GrabacionReserva::where('status', GrabacionReserva::STATUS_PROGRAMADA)->count(),
            'grabando' => GrabacionReserva::where('status', GrabacionReserva::STATUS_GRABANDO)->count(),
            'fallidas' => GrabacionReserva::where('status', GrabacionReserva::STATUS_FALLIDA)->count(),
        ];
    }
}
