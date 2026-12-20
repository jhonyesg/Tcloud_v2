<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Grabación a demanda: el registro de lo que un cliente pidió grabar a
 * partir de la página donde se emite el medio.
 *
 * Es la FUENTE DE VERDAD del flujo (mismo criterio que `SolicitudPuntual`):
 * `shares.file_id` es FK ON DELETE CASCADE y el árbol de origen rota (retención
 * del depurador), así que la solicitud sobrevive y permite reportar material
 * como no disponible y mantener el detalle contable.
 *
 * Vocabulario cerrado de `status` (CHECK en BD):
 *  - `programada` → ventana reservada, aún no grabando.
 *  - `grabando`   → el canal del grabador está activo para esta ventana.
 *  - `lista`      → la ventana cerró y el material cubrió el rango pedido.
 *  - `parcial`    → la ventana cerró y hubo huecos en la cobertura.
 *  - `revocada`   → el solicitante (o el admin) cortó el acceso.
 *  - `fallida`    → no se pudo programar/detectar el canal.
 *  - `liberada`   → los enlaces vencieron y el material deja de estar bajo
 *                   custodia.
 *
 * El slot ocupado es exclusivo por VENTANA (no por siempre): un `EXCLUDE
 * USING gist` en BD impide que dos reservas vivas (`programada`/`grabando`)
 * se solapen sobre el mismo canal. Ese constraint es la garantía operativa
 * del "slot ocupado"; la comprobación previa en el servicio es cortesía.
 *
 * @property int $user_id
 * @property int|null $canal_id
 * @property int|null $grabador_id
 * @property string $slot_nombre
 * @property bool $slot_temporal
 * @property string $url_pagina
 * @property string $url_stream
 * @property string $nombre_medio
 * @property string $media_kind
 * @property string $veredicto
 * @property array|null $veredicto_detalle
 * @property \Illuminate\Support\Carbon $fecha
 * @property \Illuminate\Support\Carbon $inicio
 * @property \Illuminate\Support\Carbon $fin
 * @property int $duracion_minutos
 * @property string $status
 * @property string $motivo
 * @property string|null $ruta_destino
 * @property \Illuminate\Support\Carbon|null $programado_at
 * @property \Illuminate\Support\Carbon|null $desactivado_at
 * @property int $intentos_programacion
 * @property string|null $falla_motivo
 * @property \Illuminate\Support\Carbon|null $link_expires_at
 * @property int $archivos_total
 * @property int $bytes_total
 * @property int $links_total
 * @property array|null $cobertura
 */
class GrabacionReserva extends Model
{
    public const STATUS_PROGRAMADA = 'programada';
    public const STATUS_GRABANDO = 'grabando';
    public const STATUS_LISTA = 'lista';
    public const STATUS_PARCIAL = 'parcial';
    public const STATUS_REVOCADA = 'revocada';
    public const STATUS_FALLIDA = 'fallida';
    public const STATUS_LIBERADA = 'liberada';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_PROGRAMADA,
        self::STATUS_GRABANDO,
        self::STATUS_LISTA,
        self::STATUS_PARCIAL,
        self::STATUS_REVOCADA,
        self::STATUS_FALLIDA,
        self::STATUS_LIBERADA,
    ];

    /** Estados que ocupan el slot (los que cuenta el constraint EXCLUDE). */
    public const STATUSES_VIVOS = [
        self::STATUS_PROGRAMADA,
        self::STATUS_GRABANDO,
    ];

    /** Estados que quedan en el historial con material servido. */
    public const STATUSES_ENTREGADAS = [
        self::STATUS_LISTA,
        self::STATUS_PARCIAL,
    ];

    /** Estados terminales: no se pueden ampliar ni revocar de nuevo. */
    public const STATUSES_TERMINALES = [
        self::STATUS_REVOCADA,
        self::STATUS_FALLIDA,
        self::STATUS_LIBERADA,
    ];

    protected $table = 'grabacion_reservas';

    protected $fillable = [
        'user_id',
        'canal_id',
        'grabador_id',
        'slot_nombre',
        'slot_temporal',
        'url_pagina',
        'url_stream',
        'nombre_medio',
        'media_kind',
        'veredicto',
        'veredicto_detalle',
        'fecha',
        'inicio',
        'fin',
        'duracion_minutos',
        'status',
        'motivo',
        'ruta_destino',
        'programado_at',
        'desactivado_at',
        'intentos_programacion',
        'falla_motivo',
        'link_expires_at',
        'archivos_total',
        'bytes_total',
        'links_total',
        'cobertura',
    ];

    protected $casts = [
        'slot_temporal' => 'boolean',
        'veredicto_detalle' => 'array',
        'fecha' => 'date:Y-m-d',
        'inicio' => 'datetime',
        'fin' => 'datetime',
        'programado_at' => 'datetime',
        'desactivado_at' => 'datetime',
        'link_expires_at' => 'datetime',
        'intentos_programacion' => 'integer',
        'duracion_minutos' => 'integer',
        'archivos_total' => 'integer',
        'bytes_total' => 'integer',
        'links_total' => 'integer',
        'cobertura' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function canal(): BelongsTo
    {
        return $this->belongsTo(Canal::class, 'canal_id');
    }

    public function grabador(): BelongsTo
    {
        return $this->belongsTo(Grabador::class, 'grabador_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(GrabacionReservaItem::class, 'reserva_id');
    }

    public function scopeVivas(Builder $query): Builder
    {
        return $query->whereIn('status', self::STATUSES_VIVOS);
    }

    public function scopeDelUsuario(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    /**
     * ¿Está ocupando el slot en este instante (para los efectos de la
     * exclusividad)?
     */
    public function isViva(): bool
    {
        return in_array($this->status, self::STATUSES_VIVOS, true);
    }

    /**
     * Estado que ve el cliente: el guardado, con el vencimiento derivado.
     * Una solicitud lista cuya vigencia venció se muestra expirada.
     */
    public function estado(): string
    {
        if ($this->status === self::STATUS_LISTA && $this->link_expires_at !== null && $this->link_expires_at->isPast()) {
            return 'expirada';
        }

        return $this->status;
    }

    /**
     * ¿Todavía se puede ampliar? Sí mientras esté viva (programada/grabando)
     * o entregada con enlaces vigentes. Revocada, fallida y liberada no.
     */
    public function ampliable(): bool
    {
        if (in_array($this->status, self::STATUSES_TERMINALES, true)) {
            return false;
        }

        if ($this->status === self::STATUS_LISTA || $this->status === self::STATUS_PARCIAL) {
            return $this->link_expires_at === null || $this->link_expires_at->isFuture();
        }

        return true;
    }

    /**
     * ¿Los enlaces de entrega todavía sirven?
     */
    public function linksVigentes(): bool
    {
        if (! in_array($this->status, self::STATUSES_ENTREGADAS, true)) {
            return false;
        }

        return $this->link_expires_at === null || $this->link_expires_at->isFuture();
    }

    /**
     * Duración de la ventana pedida, en minutos.
     */
    public function duracionEnMinutos(): int
    {
        return (int) $this->inicio->diffInMinutes($this->fin);
    }
}
