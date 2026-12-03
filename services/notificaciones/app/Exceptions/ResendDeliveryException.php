<?php

namespace App\Exceptions;

use RuntimeException;

class ResendDeliveryException extends RuntimeException
{
    public function __construct(
        public readonly string $providerCode,
        public readonly int $httpStatus,
    ) {
        parent::__construct('El proveedor no pudo aceptar el correo.');
    }
}
