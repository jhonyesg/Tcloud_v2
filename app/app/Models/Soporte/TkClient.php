<?php

namespace App\Models\Soporte;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cliente del microservicio de tickets, replicado en `tk_clients`.
 *
 * `code` es la clave natural y estable: es lo que usa `tk_client_user` para el
 * mapeo, NO el `remote_id` (que cambia si el SQLite del origen se reconstruye).
 *
 * Solo lectura para el módulo: lo escribe `soporte:sync`.
 */
class TkClient extends Model
{
    protected $table = 'tk_clients';

    protected $fillable = [
        'remote_id', 'code', 'name', 'description', 'color', 'active',
    ];

    protected $casts = [
        'remote_id' => 'integer',
        'active' => 'boolean',
    ];

    public function chats(): HasMany
    {
        return $this->hasMany(TkChat::class, 'client_code', 'code');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(TkTicket::class, 'client_code', 'code');
    }
}
