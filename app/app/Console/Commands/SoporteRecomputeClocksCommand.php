<?php

namespace App\Console\Commands;

use App\Services\Soporte\ResponseClockService;
use App\Services\Soporte\ShareTokenScanner;
use Illuminate\Console\Command;

/**
 * Recalcula los tres relojes de los tickets (`soporte:recompute-clocks`).
 *
 * Cuándo correrlo:
 *  - Después del sync inicial (los relojes no se calculan en `soporte:sync`
 *    para mantener el sync corto; este paso es explícito).
 *  - Después de declarar un mapeo de medios nuevo (no cambia los relojes, pero
 *    sí lo que la UI puede mostrar).
 *  - Si se corrigió el patrón de token en `config/soporte.php`.
 *
 * Uso:
 *   php artisan soporte:recompute-clocks
 *   php artisan soporte:recompute-clocks --client=punto-cardinal
 *   php artisan soporte:recompute-clocks --from=2026-11-01 --to=2026-11-30
 *   php artisan soporte:recompute-clocks --dry-run
 *
 * Antes de calcular entrega, escanea los tokens de los mensajes pendientes
 * (`ShareTokenScanner::scanPending`), porque la entrega se apoya en ellos.
 */
class SoporteRecomputeClocksCommand extends Command
{
    protected $signature = 'soporte:recompute-clocks
        {--client= : Limitar a un client_code}
        {--from= : Fecha inicial YYYY-MM-DD}
        {--to= : Fecha final YYYY-MM-DD}
        {--dry-run : Contar sin escribir}
        {--skip-scan : No escanear tokens pendientes (usar lo ya escaneado)}';

    protected $description = 'Recalcula los tres relojes (acuse, entrega, cierre) del módulo de soporte';

    public function handle(
        ResponseClockService $clocks,
        ShareTokenScanner $scanner
    ): int {
        $client = $this->option('client') ?: null;
        $from = $this->option('from') ?: null;
        $to = $this->option('to') ?: null;
        $dry = (bool) $this->option('dry-run');

        $this->line(sprintf(
            '<info>soporte:recompute-clocks</info> %s (client=%s, from=%s, to=%s, dry-run=%s)',
            now()->toDateTimeString(),
            $client ?? 'todos',
            $from ?? '—',
            $to ?? '—',
            $dry ? 'sí' : 'no'
        ));

        // 1. Escanear tokens pendientes (la entrega se apoya en ellos).
        if (!$this->option('skip-scan')) {
            $pending = $scanner->pendingCount($client);
            $this->line(sprintf('  mensajes pendientes de escanear: %d', $pending));

            if ($pending > 0 && !$dry) {
                $scan = $scanner->scanPending($client);
                $this->line(sprintf(
                    '  escaneados: %d · con tokens: %d · tokens: %d',
                    $scan['scanned'],
                    $scan['with_tokens'],
                    $scan['tokens_found']
                ));
            }
        }

        // 2. Recalcular relojes.
        $stats = $clocks->recompute($client, $from, $to, $dry);

        $this->line(sprintf(
            '  entrega: %d · acuse: %d · cierre: %d%s',
            $stats['delivery'],
            $stats['ack'],
            $stats['closed'],
            $dry ? '  (dry-run: no se escribió)' : ''
        ));

        // 3. Cobertura del reloj de entrega: el dato que la UI declara junto a
        //    cada cifra agregada.
        $total = \DB::table('tk_tickets')
            ->when($client, fn ($q) => $q->where('client_code', $client))
            ->count();

        if ($total > 0) {
            $this->line(sprintf(
                '  cobertura de entrega: %d/%d (%.0f%%)',
                $stats['delivery'],
                $total,
                $stats['delivery'] * 100 / $total
            ));
        }

        return self::SUCCESS;
    }
}
