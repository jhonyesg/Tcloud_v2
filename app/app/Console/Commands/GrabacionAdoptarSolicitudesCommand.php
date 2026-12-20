<?php

namespace App\Console\Commands;

use App\Models\Canal;
use App\Models\GrabacionReserva;
use App\Models\Grabador;
use App\Services\GrabacionesPuntuales\TcloudApiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Toma posesión de los canales `Solicitudes_*` para el pool de Grabación a
 * demanda, conservando su configuración actual (duración, formato, ffmpeg,
 * ruta, etc.):
 *
 *  - Los primeros N (por defecto 6) quedan como `pool_rol = 'base'`:
 *    permanentes en el pool, siempre disponibles.
 *  - El resto se adopta como `pool_rol = 'extra'`: reutilizables on-demand
 *    cuando los base están ocupados (se activan/actualizan por reserva y se
 *    apagan al terminar, sin borrarlos).
 *  - Los placeholders `Demand_RAD_*` creados por el bootstrap anterior se
 *    retiran del pool (y se borran del grabador si no tienen reservas).
 *  - Los `Demand_TV_*` se marcan como base (no hay Solicitudes_* de TV).
 *
 * En el grabador los canales adoptados quedan con `activo = 0` (el módulo
 * los enciende solo durante su ventana; `activo = 1` significaría grabar
 * continuamente la última señal, consumiendo disco/CPU).
 */
class GrabacionAdoptarSolicitudesCommand extends Command
{
    protected $signature = 'grabacion:adoptar-solicitudes
        {--base-radio= : Cuántos Solicitudes_* quedan como base permanente (default config 6)}
        {--apply : Escribir los cambios (por defecto informe)}
        {--yes : Sin confirmación}';

    protected $description = 'Adopta los canales Solicitudes_* como pool de Grabación a demanda (base + extras)';

    public function handle(TcloudApiService $api): int
    {
        $radio = Grabador::query()->where('tipo', 'radio')->where('activo', true)->orderBy('id')->first();

        if ($radio === null) {
            $this->error('No hay grabador de radio activo.');

            return self::FAILURE;
        }

        $baseConfig = (int) config('grabacion.pool.base_radio_slots', 6);
        $base = $this->option('base-radio') !== null ? (int) $this->option('base-radio') : $baseConfig;
        $base = max(0, $base);

        $solicitudes = Canal::query()
            ->where('grabador_id', $radio->id)
            ->where('slot_nombre', 'like', 'Solicitudes_%')
            ->orderBy('slot_nombre')
            ->get();

        if ($solicitudes->isEmpty()) {
            $this->warn('No hay canales Solicitudes_* en el grabador de radio.');

            return self::SUCCESS;
        }

        $plan = [];
        $indice = 0;

        foreach ($solicitudes as $canal) {
            $rol = $indice < $base ? 'base' : 'extra';
            $indice++;

            $plan[] = [
                'accion' => 'adoptar',
                'slot' => (string) $canal->slot_nombre,
                'rol' => $rol,
                'api_canal_id' => $canal->api_canal_id,
                'detalle' => "pool={$canal->pool} → demanda; activo={$canal->activo} → 0",
            ];
        }

        // Placeholders Demand_RAD_* a retirar (creados por el bootstrap viejo).
        $placeholders = Canal::query()
            ->where('grabador_id', $radio->id)
            ->where('pool', 'demanda')
            ->where('slot_nombre', 'like', 'Demand_RAD_%')
            ->where('temporal', false)
            ->where(function ($q) {
                $q->whereNull('pool_rol')->orWhere('pool_rol', 'base');
            })
            ->orderBy('id')
            ->get();

        foreach ($placeholders as $canal) {
            $conReservas = GrabacionReserva::query()->where('canal_id', $canal->id)->exists();

            $plan[] = [
                'accion' => $conReservas ? 'desvincular' : 'borrar',
                'slot' => (string) $canal->slot_nombre,
                'rol' => '—',
                'api_canal_id' => $canal->api_canal_id,
                'detalle' => $conReservas ? 'tiene reservas: se saca del pool sin borrar' : 'placeholder sin uso: se borra local + remoto',
            ];
        }

        $tvBase = Canal::query()
            ->where('pool', 'demanda')
            ->where('slot_nombre', 'like', 'Demand_TV_%')
            ->where('temporal', false)
            ->get();

        foreach ($tvBase as $canal) {
            $plan[] = [
                'accion' => 'marcar base TV',
                'slot' => (string) $canal->slot_nombre,
                'rol' => 'base',
                'api_canal_id' => $canal->api_canal_id,
                'detalle' => 'pool_rol = base',
            ];
        }

        $this->table(
            ['acción', 'slot', 'rol', 'api_canal_id', 'detalle'],
            array_map(fn ($p) => [$p['accion'], $p['slot'], $p['rol'], $p['api_canal_id'] ?? '—', $p['detalle']], $plan)
        );

        if (! $this->option('apply')) {
            $this->line('');
            $this->line('Informe. Corré con --apply --yes para aplicar.');
            $this->line("Configuración resultante radio: {$base} base + extras (hasta " . config('grabacion.pool.max_temporales_activos', 4) . " extras) = " . ($base + (int) config('grabacion.pool.max_temporales_activos', 4)) . ' slots simultáneos.');

            return self::SUCCESS;
        }

        if (! $this->option('yes') && ! $this->confirm('¿Aplicar la adopción de Solicitudes_*?')) {
            $this->info('Cancelado.');

            return self::SUCCESS;
        }

        $fallos = 0;
        $indice = 0;

        foreach ($solicitudes as $canal) {
            $rol = $indice < $base ? 'base' : 'extra';
            $indice++;
            $canal->refresh();

            $okRemoto = true;

            if ($canal->api_canal_id && $canal->grabador) {
                $res = $api->actualizarCanal($canal->grabador, $canal, ['activo' => 0]);
                $okRemoto = (bool) ($res['success'] ?? false);
            }

            if (! $okRemoto) {
                $fallos++;
                $this->warn("No se pudo desactivar {$canal->slot_nombre} en el grabador; no se adopta.");
                Log::warning('grabacion.adopcion.remoto_fallo', ['canal_id' => (int) $canal->id, 'slot' => $canal->slot_nombre]);

                continue;
            }

            $canal->update([
                'pool' => 'demanda',
                'pool_rol' => $rol,
                'temporal' => false,
                'activo' => false,
            ]);
        }

        foreach ($placeholders as $canal) {
            $conReservas = GrabacionReserva::query()->where('canal_id', $canal->id)->exists();

            if ($conReservas) {
                $canal->update(['pool' => null, 'pool_rol' => null, 'temporal' => false, 'activo' => false]);

                continue;
            }

            $remotoOk = true;

            if ($canal->api_canal_id && $canal->grabador) {
                $res = $api->eliminarCanal($canal->grabador, (int) $canal->api_canal_id);
                $remotoOk = (bool) ($res['success'] ?? false);
            }

            if ($remotoOk) {
                $canal->delete();
            } else {
                $fallos++;
                $canal->update(['pool' => null, 'pool_rol' => null, 'temporal' => false, 'activo' => false]);
                $this->warn("No se pudo borrar el placeholder {$canal->slot_nombre} en el grabador; se desvincula localmente.");
            }
        }

        foreach ($tvBase as $canal) {
            if ($canal->api_canal_id && $canal->grabador) {
                $res = $api->actualizarCanal($canal->grabador, $canal, ['activo' => 0]);

                if (! ($res['success'] ?? false)) {
                    $fallos++;
                    $this->warn("No se pudo desactivar {$canal->slot_nombre} en el grabador; se marca base localmente.");
                }
            }

            $canal->update(['pool_rol' => 'base', 'activo' => false]);
        }

        $this->info("Adopción aplicada. Base radio: {$base}; extras adoptados: " . max(0, $solicitudes->count() - $base) . "; fallos: {$fallos}.");

        return $fallos === 0 ? self::SUCCESS : self::FAILURE;
    }
}
