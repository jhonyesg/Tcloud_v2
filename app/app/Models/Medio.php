<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Medio direccionable de TV, Radio o Prensa.
 *
 * Un medio NO es un `storage_providers`: es un índice sobre
 * `(storage_id, subpath)` que permite pedir una franja horaria concreta de
 * un canal o tener catalogado un medio de prensa.
 *
 * Por qué no un storage: los sub-canales de los contenedores Emisoras
 * 01/02/03/04 (RD1, RD4, RD6, Radios/Bogota — ~84) viven dentro del
 * `base_path` del storage que los contiene. Crearles un storage propio hace
 * que el cron `storage:sync --all` (cada 15 min) los vuelva a catalogar
 * bajo el contenedor: el mismo archivo quedaría en dos catálogos paralelos y
 * la navegación BD-first quedaría huérfana. Precedente: el change
 * `solicitud-backup-mis-archivos` ya descartó ese patrón.
 *
 * `subpath` vacío = el medio ES el storage completo (canales planos como
 * `01 Caracol Tv`). `subpath` con valor = el canal cuelga de una carpeta
 * interna del storage (`Antioquia/BLU` dentro de `02 Emisoras 01 Reg`).
 *
 * El tipo (`media_kind`) tiene tres valores. `prensa` es un tipo de
 * CATÁLOGO, no de entrega: la prensa se declara y se ve en administración,
 * pero no es solicitable por el cliente. El motivo está en
 * `Medio::scopeSolicitables()`.
 *
 * @property int $storage_id
 * @property string $subpath
 * @property string $name
 * @property string $media_kind
 * @property string|null $region
 * @property bool $activo
 */
class Medio extends Model
{
    public const KIND_TV = 'tv';
    public const KIND_RADIO = 'radio';
    public const KIND_PRENSA = 'prensa';

    /** @var list<string> */
    public const KINDS = [
        self::KIND_TV,
        self::KIND_RADIO,
        self::KIND_PRENSA,
    ];

    /**
     * Tipos que el cliente puede pedir en el módulo de Solicitud Puntual.
     *
     * `prensa` NO está en la lista, y es deliberado: la entrega de un medio
     * solicitable se valida contra una grilla de slots derivada del instante
     * que el grabador escribe en el nombre del archivo (`_DDMMYYYY_HHMMSS`).
     * El material de prensa se fecha a nivel de DÍA —un PDF fechado, o una
     * carpeta de día— y no tiene esa estructura: "media hora del Espectador
     * del martes" no existe como unidad.
     *
     * @var list<string>
     */
    public const KINDS_SOLICITABLES = [
        self::KIND_TV,
        self::KIND_RADIO,
    ];

    protected $fillable = [
        'storage_id',
        'subpath',
        'name',
        'media_kind',
        'region',
        'activo',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function storage(): BelongsTo
    {
        return $this->belongsTo(StorageProvider::class, 'storage_id');
    }

    public function solicitudes(): HasMany
    {
        return $this->hasMany(SolicitudPuntual::class, 'medio_id');
    }

    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('activo', true);
    }

    /**
     * Medios que el cliente puede pedir en el módulo de Solicitud Puntual.
     *
     * Excluye `prensa`: es material catalogado y administrable, pero no
     * entregable por franja horaria. Ver `Medio::KINDS_SOLICITABLES`.
     */
    public function scopeSolicitables(Builder $query): Builder
    {
        return $query->whereIn('media_kind', self::KINDS_SOLICITABLES);
    }

    public function scopeDeStorage(Builder $query, int $storageId): Builder
    {
        return $query->where('storage_id', $storageId);
    }

    /**
     * ¿Este medio es de prensa?
     */
    public function esPrensa(): bool
    {
        return $this->media_kind === self::KIND_PRENSA;
    }

    /**
     * ¿Este medio se puede pedir en Solicitud Puntual?
     */
    public function esSolicitable(): bool
    {
        return in_array((string) $this->media_kind, self::KINDS_SOLICITABLES, true);
    }

    /**
     * Ruta física del medio: la del storage más su ruta interna.
     *
     * Es la ruta contra la que se decide si un usuario "ya tiene" el medio:
     * si tiene lectura sobre un storage ancestro de esta ruta, puede entrar
     * al canal en Mis Archivos y el medio no le aparece en el módulo.
     */
    public function physicalPath(): string
    {
        $base = rtrim((string) $this->storage?->base_path, '/');
        $sub = trim((string) $this->subpath, '/');

        if ($sub === '') {
            return $base;
        }

        return $base . '/' . $sub;
    }

    /**
     * ¿El medio es el storage completo (sin carpeta regional)?
     */
    public function isRootLevel(): bool
    {
        return trim((string) $this->subpath, '/') === '';
    }
}
