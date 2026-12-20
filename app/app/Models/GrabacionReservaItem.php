<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bloque de material entregado por una grabación a demanda.
 *
 * Es el mismo patrón que `SolicitudPuntualItem`: un SNAPSHOT del bloque
 * (nombre, ruta, tamaño, instante de captura) más punteros opcionales a la
 * fila de `files` y al enlace.
 *
 * Los punteros son `ON DELETE SET NULL` a propósito: cuando el prune del
 * sync borra la fila de `files` (el material salió del disco) o el depurador
 * se lleva el archivo, el ítem sobrevive y el historial puede reportar el
 * material como NO DISPONIBLE en vez de mostrar un enlace roto.
 *
 * `origen` distingue el bloque de la franja original (`franja`) de los
 * añadidos por ampliación (`retro` = hacia atrás, `adelante` = hacia el
 * futuro).
 */
class GrabacionReservaItem extends Model
{
    public const ORIGEN_FRANJA = 'franja';
    public const ORIGEN_RETRO = 'retro';
    public const ORIGEN_ADELANTE = 'adelante';

    protected $table = 'grabacion_reserva_items';

    protected $fillable = [
        'reserva_id',
        'file_id',
        'share_id',
        'slot_inicio',
        'slot_fin',
        'capture_inicio',
        'capture_fin',
        'name',
        'path',
        'size',
        'origen',
    ];

    protected $casts = [
        'slot_inicio' => 'datetime',
        'slot_fin' => 'datetime',
        'capture_inicio' => 'datetime',
        'capture_fin' => 'datetime',
        'size' => 'integer',
    ];

    public function reserva(): BelongsTo
    {
        return $this->belongsTo(GrabacionReserva::class, 'reserva_id');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class, 'file_id');
    }

    public function share(): BelongsTo
    {
        return $this->belongsTo(Share::class, 'share_id');
    }

    /**
     * ¿El material sigue en disco (o al menos en el catálogo)?
     */
    public function disponible(): bool
    {
        return $this->file_id !== null;
    }
}
