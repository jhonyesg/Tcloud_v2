<?php

namespace App\Models\Soporte;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Consulta/chat del origen, replicada en `tk_chats`.
 *
 * `client_code` es el dueño del chat, y es la ÚNICA fuente de atribución de
 * un ticket a un cliente: `tk_tickets.client_id` del origen viene nulo en el
 * 100% de las filas.
 *
 * `press_dominant` marca los chats de prensa, donde los mensajes salientes son
 * avisos de publicación (PDF a las 03:00) y no respuestas a un requerimiento.
 * Se excluyen del reloj de acuse.
 */
class TkChat extends Model
{
    protected $table = 'tk_chats';

    protected $fillable = [
        'remote_id', 'chat_id', 'name', 'description', 'client_code',
        'press_dominant', 'include_in_dashboard', 'message_count',
        'last_sync_status', 'last_message_at', 'last_synced_at', 'last_error',
    ];

    protected $casts = [
        'press_dominant' => 'boolean',
        'include_in_dashboard' => 'boolean',
        'message_count' => 'integer',
        'last_message_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(TkClient::class, 'client_code', 'code');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(TkTicket::class, 'chat_id', 'chat_id');
    }
}
