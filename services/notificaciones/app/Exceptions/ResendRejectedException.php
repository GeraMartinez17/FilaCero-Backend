<?php

namespace App\Exceptions;

use RuntimeException;

class ResendRejectedException extends RuntimeException
{
    public function __construct(
        public readonly string $providerCode,
        public readonly int $httpStatus,
    ) {
        parent::__construct('El proveedor rechazó el correo.');
    }
}
