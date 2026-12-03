<?php

namespace App\Support;

use Closure;

class PasswordPolicy
{
    public function ruleForEmail(string $email): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($email): void {
            if (! is_string($value)) {
                return;
            }

            if (
                mb_strlen($value) < 8
                || mb_strlen($value) > 64
                || preg_match('/\p{L}/u', $value) !== 1
                || preg_match('/[0-9]/', $value) !== 1
            ) {
                $fail('Debe tener entre 8 y 64 caracteres, al menos una letra y un número.');
            }

            if (mb_strtolower($value, 'UTF-8') === mb_strtolower($email, 'UTF-8')) {
                $fail('La contraseña no puede ser igual al correo electrónico.');
            }
        };
    }
}
