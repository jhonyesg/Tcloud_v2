<?php

namespace App\Services\GrabacionDemanda;

use App\Models\File;
use App\Models\GrabacionReserva;
use App\Models\GrabacionReservaItem;
use App\Models\Share;
use App\Models\StorageProvider;
use App\Services\Ia\BogotaTime;
use App\Services\MountGuard;
use App\Services\StorageSyncService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Entrega del material grabado de una reserva.
 *
 * Es el espejo del motor de `PuntualRequestService`, con una diferencia:
 * aquí el material NO está en el catálogo cuando se hace la solicitud (se
 * está grabando). La entrega ocurre AL CERRAR la ventana y sigue la vía
 * canónica de Mis Archivos para materializar el catálogo:
 * `StorageSyncService::syncFolder`, nunca SQL inline.
 *
 * Convención del grabador (verificado en `core/backup_executor.py`): los
 * archivos caen en `<ruta_descarga>/DDMMAAAA/<codigo>_DDMMYYYY_HHMMSS.ext`.
 * El instante de captura se lee del NOMBRE, no del `path` (conviven rutas
 * relativas al storage y legacy relativas a la raíz Tcloud) ni del mtime
 * (que se reescribe en cada sync).
 *
 * La solicitud es la FUENTE DE VERDAD: los items guardan snapshot de
 * nombre/ruta/bytes y punteros `ON DELETE SET NULL`. Si el depurador purga
 * el material, el enlace muere pero el histórico sigue contando.
 */
class EntregaService
{
    private int $toleranciaSegundos;

    public function __construct(
        private readonly StorageSyncService $sync,
        private readonly MountGuard $mountGuard,
    ) {
        $this->toleranciaSegundos = (int) config('grabacion.tolerancia_borde_segundos', 60);
    }

    /**
     * Cuantifica y entrega los bloques de la ventana de una reserva.
     * Idempotente: los bloques ya entregados (clave reserva+slot_inicio) no
     * se duplican. Sirve tanto para la entrega inicial como para ampliaciones.
     *
     * @return array<string,mixed>
     */
    public function entregar(GrabacionReserva $reserva, string $origen = 'franja'): array
    {
        $reserva->loadMissing(['user', 'canal.grabador', 'items']);
        $ruta = trim((string) ($reserva->ruta_destino ?? ''));

        if ($ruta === '') {
            return $this->sinMaterial($reserva, 'sin_ruta');
        }

        $storage = $this->storageParaRuta($ruta);

        if ($storage === null) {
            return $this->sinMaterial($reserva, 'sin_storage');
        }

        $base = rtrim((string) $storage->base_path, '/');
        $relativo = ltrim(substr($ruta, strlen($base)), '/');
        $dia = $reserva->fecha->format('dmY');
        $relDia = $relativo === '' ? $dia : $relativo . '/' . $dia;

        $this->materializarDia($storage, $relDia);

        $archivos = File::query()
            ->where('storage_provider_id', $storage->id)
            ->where('is_folder', false)
            ->where(function ($q) use ($relDia) {
                $q->where('path', 'like', $relDia . '/%')
                    ->orWhere('path', 'like', '%/' . $relDia . '/%');
            })
            ->orderBy('name')
            ->get();

        $bloques = [];

        foreach ($archivos as $file) {
            $emision = $this->emisionDesdeNombre((string) $file->name);

            if ($emision === null) {
                continue;
            }

            $bloques[] = [
                'file' => $file,
                'inicio' => $emision,
                'fin' => $emision->copy()->addMinutes((int) $this->duracionBloqueMinutos()),
            ];
        }

        usort($bloques, fn (array $a, array $b) => $a['inicio'] <=> $b['inicio']);

        // El fin real de un bloque es el inicio del siguiente (los bloques
        // se solapan ~30-90 s) o la duración configurada si es el último.
        foreach ($bloques as $i => $bloque) {
            if (isset($bloques[$i + 1]) && $bloques[$i + 1]['inicio']->greaterThan($bloque['inicio'])) {
                $bloques[$i]['fin'] = $bloques[$i + 1]['inicio'];
            }
        }

        $entregables = [];
        $tol = $this->toleranciaSegundos;

        foreach ($bloques as $bloque) {
            if ($bloque['inicio']->copy()->subSeconds($tol)->lessThan($reserva->fin)
                && $bloque['fin']->copy()->addSeconds($tol)->greaterThan($reserva->inicio)) {
                $entregables[] = $bloque;
            }
        }

        if ($entregables === []) {
            return $this->sinMaterial($reserva, 'sin_material');
        }

        $expiresAt = $reserva->link_expires_at ?? now()->addDays(GrabacionSettings::linkDays());
        $creados = 0;

        foreach ($entregables as $bloque) {
            /** @var File $file */
            $file = $bloque['file'];
            $existe = GrabacionReservaItem::query()
                ->where('reserva_id', $reserva->id)
                ->where('slot_inicio', $bloque['inicio'])
                ->exists();

            if ($existe) {
                continue;
            }

            $share = Share::create([
                'file_id' => (int) $file->id,
                'path_snapshot' => (string) $file->path,
                'token' => Str::random(32),
                'password_hash' => null,
                'expires_at' => $expiresAt,
                'permissions' => 'read',
                'created_by' => (int) $reserva->user_id,
            ]);

            GrabacionReservaItem::create([
                'reserva_id' => $reserva->id,
                'file_id' => (int) $file->id,
                'share_id' => (int) $share->id,
                'slot_inicio' => $bloque['inicio'],
                'slot_fin' => $bloque['fin'],
                'capture_inicio' => $bloque['inicio'],
                'capture_fin' => $bloque['fin'],
                'name' => (string) $file->name,
                'path' => (string) $file->path,
                'size' => (int) ($file->size ?? 0),
                'origen' => $origen,
            ]);

            $creados++;
        }

        $cobertura = $this->cobertura($reserva, $bloques);
        $items = GrabacionReservaItem::query()->where('reserva_id', $reserva->id)->get();

        $reserva->update([
            'status' => $cobertura['completa'] ? GrabacionReserva::STATUS_LISTA : GrabacionReserva::STATUS_PARCIAL,
            'archivos_total' => $items->count(),
            'bytes_total' => (int) $items->sum('size'),
            'links_total' => $items->whereNotNull('share_id')->count(),
            'link_expires_at' => $expiresAt,
            'cobertura' => $cobertura,
        ]);

        Log::info('grabacion.entrega', [
            'reserva_id' => (int) $reserva->id,
            'storage_id' => (int) $storage->id,
            'bloques' => count($entregables),
            'creados' => $creados,
            'completa' => $cobertura['completa'],
        ]);

        return [
            'estado' => $cobertura['completa'] ? 'completa' : 'parcial',
            'bloques' => count($entregables),
            'creados' => $creados,
            'cobertura' => $cobertura,
        ];
    }

    /**
     * Storage local que contiene físicamente la ruta del grabador: se
     * elige el `base_path` más largo que sea prefijo (el más específico).
     */
    public function storageParaRuta(string $rutaAbsoluta): ?StorageProvider
    {
        $mejor = null;
        $largo = -1;

        foreach (StorageProvider::query()->where('kind', 'local')->get() as $storage) {
            $base = rtrim((string) $storage->base_path, '/');

            if ($base === '' || ! str_starts_with($rutaAbsoluta, $base . '/')) {
                continue;
            }

            if (strlen($base) > $largo) {
                $mejor = $storage;
                $largo = strlen($base);
            }
        }

        return $mejor;
    }

    /**
     * Lleva el catálogo de `files` al día para la carpeta-día del material.
     * Un nivel por llamada, igual que `PuntualResolver::materializeDay`.
     */
    private function materializarDia(StorageProvider $storage, string $relDia): void
    {
        $base = rtrim((string) $storage->base_path, '/');

        if ($base === '' || $this->mountGuard->isNetworkMountDown($base)) {
            return;
        }

        try {
            $segmentos = explode('/', $relDia);
            $padre = null;
            $acumulado = '';

            foreach ($segmentos as $segmento) {
                $acumulado = $acumulado === '' ? $segmento : $acumulado . '/' . $segmento;

                if (! $this->existeCarpeta($storage, $acumulado)) {
                    $this->sync->syncFolder($storage, $padre);
                }

                $carpeta = $this->existeCarpeta($storage, $acumulado);

                if ($carpeta === null) {
                    return;
                }

                $padre = (int) $carpeta->id;
            }

            // El sync del último nivel es el que importa los archivos.
            $this->sync->syncFolder($storage, $padre);
        } catch (\Throwable $e) {
            Log::warning('grabacion.materializar_dia', [
                'storage_id' => (int) $storage->id,
                'path' => $relDia,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function existeCarpeta(StorageProvider $storage, string $path): ?File
    {
        return File::query()
            ->where('storage_provider_id', $storage->id)
            ->where('is_folder', true)
            ->where(function ($q) use ($path) {
                $q->where('path', $path)->orWhere('path', 'like', '%/' . $path);
            })
            ->orderBy('id')
            ->first();
    }

    /**
     * `codigo_DDMMYYYY_HHMMSS.ext` → instante de captura en Bogotá.
     */
    public function emisionDesdeNombre(string $nombre): ?Carbon
    {
        if (preg_match('/_(\d{8})_(\d{6})\.[a-z0-9]+$/i', $nombre, $m) !== 1) {
            return null;
        }

        $fecha = \DateTime::createFromFormat('dmY H:i:s', $m[1] . ' ' . substr($m[2], 0, 2) . ':' . substr($m[2], 2, 2) . ':' . substr($m[2], 4, 2));

        if ($fecha === false) {
            return null;
        }

        return Carbon::instance($fecha)->setTimezone(BogotaTime::TIMEZONE)->startOfSecond();
    }

    /**
     * Cobertura de la ventana nominal contra los bloques descargados.
     *
     * @param  list<array{file:File,inicio:Carbon,fin:Carbon}>  $bloques
     * @return array{estado:string,completa:bool,pct:int,minutos_pedidos:int,minutos_cubiertos:int,huecos:list<array<string,string>>}
     */
    private function cobertura(GrabacionReserva $reserva, array $bloques): array
    {
        $pedidos = max(1, (int) $reserva->inicio->diffInSeconds($reserva->fin));
        $cubiertos = 0;
        $huecos = [];
        $cursor = $reserva->inicio->copy();

        foreach ($bloques as $bloque) {
            $desde = $bloque['inicio']->greaterThan($reserva->inicio) ? $bloque['inicio'] : $reserva->inicio;
            $hasta = $bloque['fin']->lessThan($reserva->fin) ? $bloque['fin'] : $reserva->fin;

            if ($hasta->lessThanOrEqualTo($desde)) {
                continue;
            }

            if ($desde->diffInSeconds($cursor) > $this->toleranciaSegundos) {
                $huecos[] = [
                    'desde' => $cursor->format('H:i:s'),
                    'hasta' => $desde->format('H:i:s'),
                ];
            }

            $cubiertos += $desde->diffInSeconds($hasta);
            $cursor = $hasta->copy();
        }

        if ($reserva->fin->diffInSeconds($cursor) > $this->toleranciaSegundos) {
            $huecos[] = [
                'desde' => $cursor->format('H:i:s'),
                'hasta' => $reserva->fin->format('H:i:s'),
            ];
        }

        $pct = (int) round(min(100, ($cubiertos / $pedidos) * 100));

        return [
            'estado' => $huecos === [] ? 'completa' : 'parcial',
            'completa' => $huecos === [],
            'pct' => $pct,
            'minutos_pedidos' => (int) round($pedidos / 60),
            'minutos_cubiertos' => (int) round($cubiertos / 60),
            'huecos' => $huecos,
        ];
    }

    private function duracionBloqueMinutos(): int
    {
        $partes = explode(':', (string) config('grabacion.duracion_bloque', '00:21:00'));

        return (int) ($partes[0] ?? 0) * 60 + (int) ($partes[1] ?? 21);
    }

    /**
     * @return array<string,mixed>
     */
    private function sinMaterial(GrabacionReserva $reserva, string $motivo): array
    {
        $reserva->update([
            'status' => GrabacionReserva::STATUS_PARCIAL,
            'archivos_total' => 0,
            'bytes_total' => 0,
            'links_total' => 0,
            'cobertura' => [
                'estado' => 'sin_material',
                'completa' => false,
                'pct' => 0,
                'motivo' => $motivo,
                'huecos' => [],
            ],
        ]);

        return ['estado' => 'sin_material', 'motivo' => $motivo, 'bloques' => 0, 'creados' => 0];
    }
}
