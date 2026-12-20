<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Error de dominio del flujo de grabación a demanda.
 *
 * Mismo patrón que `PuntualRequestException` (y `BackupRequestException`):
 * el servicio lanza esto en vez de responder HTTP, y el controller lo
 * traduce a JSON con el `status` que trae la excepción.
 *
 * `errorCode` es estable y sirve para que el frontend distinga el motivo
 * (`slot_ocupado` vs `url_no_permitida`) sin parsear el texto.
 */
class GrabacionDemandaException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }
}
