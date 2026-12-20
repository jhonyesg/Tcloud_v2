<?php

namespace App\Services\Soporte;

use RuntimeException;

/**
 * Fallo al comunicarse con el microservicio de tickets.
 *
 * Lleva el status HTTP y el path para que el comando de sync pueda registrar
 * un motivo útil y el módulo siga sirviendo el último espejo bueno.
 *
 * Caso especial: `status = 0` significa que la petición no llegó a cursar
 * (sin conexión, DNS, timeout) o que falta configuración.
 */
class SoporteApiException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $status = 0,
        private readonly string $path = '',
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $status, $previous);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * ¿Vale la pena reintentar? 4xx (salvo 429) es permanente: un 401 por
     * clave mal puesta no mejora reintentando y multiplicaría la carga.
     */
    public function isRetryable(): bool
    {
        return $this->status === 0 || $this->status >= 500 || $this->status === 429;
    }
}
