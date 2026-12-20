<?php

namespace App\Console\Commands;

use App\Services\Soporte\MirrorSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Replica el microservicio de tickets en el espejo local (`soporte:sync`).
 *
 * Se ejecuta en background cada 15 min (routes/console.php) y nunca bloquea
 * un request. La huella (`/admin/sync/status`, ~20 ms) evita descargar los
 * 14 k mensajes cuando no hubo cambios.
 *
 * Uso:
 *   php artisan soporte:sync                 # incremental por huella
 *   php artisan soporte:sync --full          # ignora la huella, descarga todo
 *   php artisan soporte:sync --dry-run       # informa sin escribir
 *   php artisan soporte:sync --only=tickets,messages
 *
 * Exit: 0 en `ok`/`unchanged`/`dry-run`, 1 en `failed`/`skipped`.
 */
class SoporteSyncCommand extends Command
{
    protected $signature = 'soporte:sync
        {--full : Ignorar la huella y descargar todo}
        {--dry-run : Reportar sin escribir en el espejo}
        {--only= : Limitar a clients,chats,tickets,messages,changes,vocabulary (coma-separado)}';

    protected $description = 'Replica el microservicio de tickets en el espejo local (tk_*)';

    public function handle(MirrorSyncService $sync): int
    {
        $full = (bool) $this->option('full');
        $dry = (bool) $this->option('dry-run');
        $only = $this->parseOnly($this->option('only'));

        $this->line(sprintf(
            '<info>soporte:sync</info> inicio %s (full=%s, dry-run=%s, only=%s)',
            now()->toDateTimeString(),
            $full ? 'sí' : 'no',
            $dry ? 'sí' : 'no',
            $only === null ? 'todas' : implode(',', $only)
        ));

        $result = $sync->run($full, $dry, $only);

        $this->line(sprintf(
            '  estado: <comment>%s</comment> · huella %s · %d ms',
            $result['status'],
            $result['fingerprint_changed'] ? 'cambió' : 'sin cambios',
            $result['duration_ms']
        ));

        foreach ($result['counts'] as $key => $value) {
            $this->line(sprintf('  %-16s %s', $key . ':', is_array($value) ? json_encode($value) : $value));
        }

        foreach ($result['warnings'] as $w) {
            $this->warn('  aviso: ' . $w);
        }

        Log::channel('single')->info('soporte.sync.finished', [
            'status' => $result['status'],
            'counts' => $result['counts'],
            'duration_ms' => $result['duration_ms'],
            'warnings' => $result['warnings'],
            'full' => $full,
            'dry_run' => $dry,
            'only' => $only,
        ]);

        return in_array($result['status'], ['ok', 'unchanged', 'dry-run'], true)
            ? self::SUCCESS
            : self::FAILURE;
    }

    /**
     * @return array<string>|null  null = todas
     */
    private function parseOnly(?string $value): ?array
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $allowed = ['clients', 'chats', 'tickets', 'messages', 'changes', 'vocabulary'];
        $parts = array_filter(array_map('trim', explode(',', $value)));

        $valid = [];
        foreach ($parts as $p) {
            if (in_array($p, $allowed, true)) {
                $valid[] = $p;
            }
        }

        return $valid === [] ? null : $valid;
    }
}
