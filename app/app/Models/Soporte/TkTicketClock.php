<?php

namespace App\Models\Soporte;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Los tres relojes de un ticket (`tk_ticket_clock`), calculados por
 * `ResponseClockService`.
 *
 *  - `ack_at`      → acuse, del chat. SIEMPRE `confidence='low'`: el origen no
 *                    expone el remitente (`messages.sender` nulo en 14.235
 *                    filas) y la dirección no es confiable (439 de 1.854
 *                    "outbound" son eco del inbound).
 *  - `delivery_at` → entrega, VERIFICADA con `shares.created_at` de Tcloud.
 *                    Es el indicador principal del módulo.
 *  - `closed_at`   → cierre, de la bitácora. `closed_is_batch` avisa que el
 *                    valor mide la consolidación, no la atención.
 *
 * `null` significa "sin evidencia", nunca cero.
 */
class TkTicketClock extends Model
{
    protected $table = 'tk_ticket_clock';

    protected $primaryKey = 'ticket_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'ticket_id', 'ack_at', 'ack_confidence', 'ack_source',
        'delivery_at', 'delivery_share_id', 'delivery_file_id',
        'delivery_storage_id', 'delivery_actor_user_id', 'delivery_confidence',
        'closed_at', 'closed_source', 'closed_is_batch', 'computed_at',
    ];

    protected $casts = [
        'ack_at' => 'datetime',
        'delivery_at' => 'datetime',
        'closed_at' => 'datetime',
        'computed_at' => 'datetime',
        'closed_is_batch' => 'boolean',
    ];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(TkTicket::class, 'ticket_id', 'id');
    }
}
