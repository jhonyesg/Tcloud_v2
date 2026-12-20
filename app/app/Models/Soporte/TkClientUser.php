<?php

namespace App\Models\Soporte;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Habilitación Y mapeo del módulo de soporte (`tk_client_user`).
 *
 * La existencia de esta fila con `enabled=true` ES el acceso al módulo. No hay
 * un flag separado en `users` que pueda desincronizarse.
 *
 * La identidad es `user_id` (rename-safe). `users.username` es la ETIQUETA
 * visible y es editable: cambiarlo no rompe el acceso ni los tickets, porque
 * nada referencia el nombre.
 *
 * `remote_code` es string, no FK numérica: sobrevive a una reconstrucción del
 * SQLite del origen.
 */
class TkClientUser extends Model
{
    protected $table = 'tk_client_user';

    protected $fillable = [
        'user_id', 'remote_code', 'enabled', 'note', 'created_by',
    ];

    protected $casts = [
        'enabled' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
