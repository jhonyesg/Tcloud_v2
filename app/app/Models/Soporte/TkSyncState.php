<?php

namespace App\Models\Soporte;

use Illuminate\Database\Eloquent\Model;

/**
 * Estado de la sincronización del espejo de tickets (`tk_sync_state`).
 *
 * Fila única (`id = 1`). La escribe sólo `MirrorSyncService::recordState()`.
 *
 * `last_ok_at` es la referencia de FRESCURA: la interfaz avisa cuando
 * `now() - last_ok_at` supera `config('soporte.stale_after_minutes')`.
 * Una corrida fallida actualiza `last_run_at`/`last_error` pero NO toca
 * `last_ok_at`: el módulo sigue sirviendo el último estado bueno y el
 * operador ve hace cuánto fue.
 */
class TkSyncState extends Model
{
    protected $table = 'tk_sync_state';

    protected $fillable = [
        'id',
        'fingerprint',
        'last_run_at',
        'last_ok_at',
        'last_status',
        'last_error',
        'last_duration_ms',
        'skipped_runs',
        'totals',
    ];

    protected $casts = [
        'last_run_at' => 'datetime',
        'last_ok_at' => 'datetime',
        'last_duration_ms' => 'integer',
        'skipped_runs' => 'integer',
    ];
}
