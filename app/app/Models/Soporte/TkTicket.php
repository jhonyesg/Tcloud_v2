<?php

namespace App\Models\Soporte;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Ticket replicado en `tk_tickets`.
 *
 * `client_code` es DERIVADO del chat en el sync. El campo `client_id` del
 * origen siempre viene nulo: no se replica ni se usa.
 *
 * `first_response_seconds` y `resolution_seconds` son valores del SISTEMA DE
 * ORIGEN, calculados por reglas de texto (verificado: 925 tickets con "primera
 * respuesta" y cero mensajes salientes). NO son los relojes del módulo: esos
 * viven en `tk_ticket_clock` y se calculan con evidencia de Tcloud.
 */
class TkTicket extends Model
{
    protected $table = 'tk_tickets';

    /** El id es el del origen: no autoincremental. */
    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'id', 'code', 'chat_id', 'client_code', 'fecha', 'requester_name',
        'requester_phone', 'entity', 'medium', 'medium_norm', 'channel',
        'time_slot', 'requirement', 'response_time_text',
        'first_response_seconds', 'resolution_seconds', 'state',
        'state_detail', 'status', 'source', 'ai_backend', 'ai_confidence',
        'flags', 'validated_by', 'validated_at', 'requirement_type',
        'is_press_notice', 'reviewed', 'ticket_kind', 'case_class', 'novelty',
        'started_by', 'ended_by', 'analyzed_at', 'closed_at',
        'created_at', 'updated_at',
    ];

    protected $casts = [
        'fecha' => 'datetime',
        'validated_at' => 'datetime',
        'analyzed_at' => 'datetime',
        'closed_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'is_press_notice' => 'boolean',
        'reviewed' => 'boolean',
        'ai_confidence' => 'float',
        'first_response_seconds' => 'integer',
        'resolution_seconds' => 'integer',
    ];

    public function chat(): BelongsTo
    {
        return $this->belongsTo(TkChat::class, 'chat_id', 'chat_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(TkClient::class, 'client_code', 'code');
    }

    public function clock(): HasOne
    {
        return $this->hasOne(TkTicketClock::class, 'ticket_id', 'id');
    }
}
