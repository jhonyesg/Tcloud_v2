<?php

namespace App\Console\Commands;

use App\Services\GrabacionDemanda\ProgramadorVentana;
use Illuminate\Console\Command;

/**
 * Tick del módulo de grabación a demanda (change `grabacion-a-demanda`).
 *
 * Cada minuto revisa las reservas que entran en ventana de pre-roll
 * (configura y activa el canal en el grabador) y las cuya ventana cerró
 * (desactiva el canal, entrega el material con enlaces y libera slots
 * temporales). Sin overlap: el servicio es idempotente, pero el tick no
 * debe encolarse a sí mismo.
 */
class GrabacionTickCommand extends Command
{
    protected $signature = 'grabacion:tick {--dry-run : Solo informa, no muta}';

    protected $description = 'Programa y entrega las ventanas de grabación a demanda (encender/apagar canales)';

    public function handle(ProgramadorVentana $ventanas): int
    {
        if ($this->option('dry-run')) {
            $this->line('[dry-run] Estado actual: ' . json_encode($ventanas->estado()));

            return self::SUCCESS;
        }

        $inicio = now();

        $informe = $ventanas->tick();

        if (array_sum($informe) > 0) {
            $this->info(json_encode($informe) . ' · ' . $inicio->diffInMilliseconds(now()) . ' ms');
        }

        return self::SUCCESS;
    }
}
