<?php

namespace App\Support;

use App\Exceptions\ApiException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use UnexpectedValueException;

class JwtTokenVerifier
{
    public function decode(string $token): stdClass
    {
        $publicKeyBase64 = config('jwt.public_key_base64');

        if (is_string($publicKeyBase64) && trim($publicKeyBase64) !== '') {
            $publicKey = base64_decode(trim($publicKeyBase64), true);

            if (! is_string($publicKey) || $publicKey === '') {
                throw new RuntimeException('JWT public key base64 is invalid.');
            }
        } else {
            $keyPath = $this->resolvePath((string) config('jwt.public_key_path'));

            if (! is_file($keyPath) || ($publicKey = file_get_contents($keyPath)) === false) {
                throw new RuntimeException('JWT public key is missing or unreadable.');
            }
        }

        $kid = (string) config('jwt.kid');
        $headers = new stdClass;

        try {
            $claims = JWT::decode($token, [
                $kid => new Key($publicKey, 'RS256'),
            ], $headers);
        } catch (ExpiredException) {
            throw new ApiException(401, 'TOKEN_EXPIRED', 'El token de acceso ha expirado.');
        } catch (UnexpectedValueException|InvalidArgumentException|\DomainException) {
            throw new ApiException(401, 'UNAUTHENTICATED', 'El token de acceso no es válido.');
        }

        if (($headers->alg ?? null) !== 'RS256' || ($headers->kid ?? null) !== $kid) {
            throw new ApiException(401, 'UNAUTHENTICATED', 'El token de acceso no es válido.');
        }

        $requiredClaims = ['sub', 'role', 'name', 'email', 'iss', 'aud', 'iat', 'exp', 'jti'];

        foreach ($requiredClaims as $claim) {
            if (! property_exists($claims, $claim)) {
                throw new ApiException(401, 'UNAUTHENTICATED', 'El token de acceso no es válido.');
            }
        }

        if (
            ! is_string($claims->sub)
            || ! ctype_digit($claims->sub)
            || (int) $claims->sub < 1
            || ! in_array($claims->role, ['admin', 'employee', 'client'], true)
            || ! is_string($claims->name)
            || ! is_string($claims->email)
            || $claims->iss !== config('jwt.issuer')
            || $claims->aud !== config('jwt.audience')
            || ! is_numeric($claims->iat)
            || ! is_numeric($claims->exp)
            || (int) $claims->exp <= (int) $claims->iat
            || ! is_string($claims->jti)
            || ! Str::isUuid($claims->jti)
        ) {
            throw new ApiException(401, 'UNAUTHENTICATED', 'El token de acceso no es válido.');
        }

        return $claims;
    }

    private function resolvePath(string $path): string
    {
        if (preg_match('/\A(?:[A-Za-z]:[\\\\\/]|[\\\\\/])/', $path) === 1) {
            return $path;
        }

        return base_path($path);
    }
}
