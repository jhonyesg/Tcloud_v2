<?php

namespace App\Console\Commands;

use App\Services\MisArchivos\MedioCatalogService;
use Illuminate\Console\Command;

/**
 * Refresca el escaneo de las raíces del catálogo de medios.
 *
 * POR QUÉ EXISTE: el escaneo recorre el disco de los contenedores de
 * medios, y dos de ellos están en montajes NFS **hard** (`Disco_E/RD4` y
 * `Disco_H/Emisoras`). En un NFS hard, un `scandir()` no falla: ESPERA. Si
 * el remoto está lento, la pantalla de administración puede tardar dezenas
 * de segundos.
 *
 * Por eso el escaneo NO se hace en el request. Este comando lo calcula en
 * background y lo deja cacheado; la pantalla solo lee la cache.
 *
 *   php artisan medios:refresh-roots
 *   php artisan medios:refresh-roots --dry-run
 */
class MediosRefreshRoots extends Command
{
    protected $signature = 'medios:refresh-roots
                            {--dry-run : Calcula y muestra el resultado sin escribir la cache}';

    protected $description = 'Refresca la cache del escaneo de raíces del catálogo de medios.';

    public function handle(MedioCatalogService $catalog): int
    {
        $inicio = microtime(true);

        if ($this->option('dry-run')) {
            $this->line('Calculando el escaneo (sin escribir la cache)…');

            $raices = $catalog->scanRoots();

            $this->table(
                ['raíz', 'tipo', 'detectados', 'huérfanos'],
                array_map(fn (array $r) => [
                    $r['nombre'],
                    implode(',', $r['tipos']),
                    count($r['outlets']),
                    count($r['huerfanos']),
                ], $raices),
            );

            $this->info(sprintf('Escaneo en %.0f ms (no se escribió la cache).', (microtime(true) - $inicio) * 1000));

            return Command::SUCCESS;
        }

        $raices = $catalog->refreshRoots();

        if ($raices === null) {
            $this->warn('No se pudo calcular el escaneo.');

            return Command::FAILURE;
        }

        $this->info(sprintf(
            'Escaneo de raíces actualizado: %d raíces, %d outlets, en %.0f ms.',
            count($raices),
            array_sum(array_map(fn (array $r) => count($r['outlets']), $raices)),
            (microtime(true) - $inicio) * 1000,
        ));

        return Command::SUCCESS;
    }
}
