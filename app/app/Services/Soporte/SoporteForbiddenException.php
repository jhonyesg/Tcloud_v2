<?php

namespace App\Services\Soporte;

use RuntimeException;

/**
 * Intento de acceso fuera del alcance del usuario en el módulo de soporte.
 *
 * El handler global la convierte en `403` (o el status que traiga) con
 * `{error: "..."}`. Nunca se traduce a una lista vacía: una colección vacía
 * con status 200 oculta el intento y hace imposible diagnosticar un mapeo
 * mal declarado.
 */
class SoporteForbiddenException extends RuntimeException
{
    public function __construct(string $message, private readonly int $status = 403)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }
}
