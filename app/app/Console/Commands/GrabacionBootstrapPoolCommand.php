<?php

namespace App\Console\Commands;

use App\Models\Canal;
use App\Models\Grabador;
use App\Services\GrabacionesPuntuales\TcloudApiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Siembra el pool de slots de Grabación a demanda.
 *
 * Crea slots base del pool (`Solicitudes_NN` radio / `Solicitudes_TV_NN` TV)
 * en el grabador y en `canales`, INACTIVOS (`activo=false`; los enciende el
 * tick solo durante su ventana). Cada reserva reconfigura el canal que le
 * toca (link, ruta, formato), así que el mismo slot sirve a clientes distintos
 * en ventanas distintas.
 *
 * Cuenta solo los slots `pool_rol='base'` (los `'extra'` adoptados y los
 * temporales no cuentan para el mínimo base). El pool de radio ya fue tomado
 * de `Solicitudes_01..08`; este comando agrega los siguientes si se pide más
 * cantidad (ej. `--radio=8` → `Solicitudes_09`, `Solicitudes_10`).
 */
class GrabacionBootstrapPoolCommand extends Command
{
    protected $signature = 'grabacion:bootstrap-pool
        {--apply : Escribir los cambios (por defecto informe)}
        {--yes : Sin confirmación}
        {--radio=6 : Cuántos slots base de radio tener (Solicitudes_NN)}
        {--tv=3 : Cuántos slots base de TV tener (Solicitudes_TV_NN)}';

    protected $description = 'Siembra el pool dedicado de slots de Grabación a demanda (informe por defecto)';

    public function handle(TcloudApiService $api): int
    {
        $apply = (bool) $this->option('apply');

        $plan = [
            [
                'tipo' => 'radio',
                'grabador' => 'radio',
                'cantidad' => (int) $this->option('radio'),
                'patron' => '/^Solicitudes_(\d+)$/',
                'tpl' => 'Solicitudes_%02d',
            ],
            [
                'tipo' => 'tv',
                'grabador' => 'tv',
                'cantidad' => (int) $this->option('tv'),
                'patron' => '/^Solicitudes_TV_(\d+)$/',
                'tpl' => 'Solicitudes_TV_%02d',
            ],
        ];

        $base = rtrim((string) config('grabacion.pool.ruta_base'), '/');
        $lineas = [];

        foreach ($plan as $item) {
            $grabador = Grabador::query()
                ->where('tipo', $item['tipo'])
                ->where('activo', true)
                ->orderBy('id')
                ->first();

            if ($grabador === null) {
                $lineas[] = [$item['tipo'], '—', 'sin grabador activo', ''];

                continue;
            }

            $existentes = Canal::query()
                ->where('grabador_id', $grabador->id)
                ->where('pool', 'demanda')
                ->where('temporal', false)
                ->where(function ($q) {
                    $q->whereNull('pool_rol')->orWhere('pool_rol', 'base');
                })
                ->count();
            $faltan = max(0, $item['cantidad'] - $existentes);

            $maxNum = 0;

            foreach (Canal::query()->where('grabador_id', $grabador->id)->pluck('slot_nombre') as $nombre) {
                if (preg_match($item['patron'], (string) $nombre, $m)) {
                    $maxNum = max($maxNum, (int) $m[1]);
                }
            }

            for ($i = 0; $i < $faltan; $i++) {
                do {
                    $maxNum++;
                    $slot = sprintf($item['tpl'], $maxNum);
                } while (Canal::query()->where('grabador_id', $grabador->id)->where('slot_nombre', $slot)->exists());

                if ($apply) {
                    // Adopta un slot con ese nombre si ya existe (vino de un
                    // rollback que limpió `pool`, o de una corrida previa).
                    // Nunca se re-crea: `(grabador_id, slot_nombre)` es único.
                    $preexistente = Canal::query()
                        ->where('grabador_id', $grabador->id)
                        ->where('slot_nombre', $slot)
                        ->first();

                    if ($preexistente !== null) {
                        $preexistente->update([
                            'pool' => 'demanda',
                            'pool_rol' => 'base',
                            'temporal' => false,
                            'activo' => false,
                        ]);

                        $lineas[] = [$item['tipo'], $slot, 'adoptado', "grabador {$grabador->id} ({$grabador->nombre})"];

                        continue;
                    }

                    $canal = Canal::create([
                        'grabador_id' => $grabador->id,
                        'usuario_id' => null,
                        'slot_nombre' => $slot,
                        'link_origen' => 'http://127.0.0.1:9/placeholder',
                        'ruta_destino' => "{$base}/{$slot}",
                        'detalle' => 'Slot del pool de Grabación a demanda',
                        'duracion_grabacion' => (string) config('grabacion.duracion_bloque', '00:21:00'),
                        'formato_salida' => $item['tipo'] === 'tv' ? '.mp4' : '.mp3',
                        'ffmpeg_args_pre' => '-re',
                        'ffmpeg_args_post' => $item['tipo'] === 'tv' ? '-c copy' : '-acodec libmp3lame -b:a 128k',
                        'activo' => false,
                        'pool' => 'demanda',
                        'pool_rol' => 'base',
                        'temporal' => false,
                    ]);

                    $resultado = $api->crearCanal($grabador, $canal);

                    if (($resultado['success'] ?? false)) {
                        $canal->update(['api_canal_id' => (int) $resultado['api_canal_id']]);
                    } else {
                        $this->warn("Slot {$slot}: el grabador rechazó la creación — " . ($resultado['error'] ?? 'desconocido'));

                        Log::warning('grabacion.bootstrap.slot_fallido', [
                            'slot' => $slot,
                            'error' => $resultado['error'] ?? null,
                        ]);

                        // Si el grabador lo rechazó, el canal NO debe quedar en
                        // el pool: un slot sin contraparte remota es invisible
                        // para el grabador y el tick lo reintentaría para siempre.
                        $canal->delete();

                        continue;
                    }
                }

                $lineas[] = [$item['tipo'], $slot, $apply ? 'creado' : 'pendiente', "grabador {$grabador->id} ({$grabador->nombre})"];
            }
        }

        if ($lineas === []) {
            $this->info('El pool ya está completo según la cantidad pedida.');

            return self::SUCCESS;
        }

        $this->table(['tipo', 'slot', 'acción', 'grabador'], $lineas);

        if (! $apply) {
            $this->line('');
            $this->line('Informe. Corré con --apply --yes para crear los slots.');
        }

        return self::SUCCESS;
    }
}
