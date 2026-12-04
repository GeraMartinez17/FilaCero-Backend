<?php

namespace App\Support;

use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

class JwtTokenService
{
    public function issue(User $user, string $familyId): string
    {
        $privateKeyBase64 = config('jwt.private_key_base64');

        if (is_string($privateKeyBase64) && trim($privateKeyBase64) !== '') {
            $privateKey = base64_decode(trim($privateKeyBase64), true);

            if (! is_string($privateKey) || $privateKey === '') {
                throw new RuntimeException('JWT private key base64 is invalid.');
            }
        } else {
            $keyPath = $this->resolvePath((string) config('jwt.private_key_path'));

            if (! is_file($keyPath) || ($privateKey = file_get_contents($keyPath)) === false) {
                throw new RuntimeException('JWT private key is missing or unreadable.');
            }
        }

        $issuedAt = now()->timestamp;
        $expiresAt = now()->addMinutes(config('jwt.ttl_minutes'))->timestamp;
        $jti = (string) Str::uuid();

        $token = JWT::encode([
            'sub' => (string) $user->getKey(),
            'role' => $user->role,
            'name' => $user->name,
            'email' => $user->email,
            'iss' => config('jwt.issuer'),
            'aud' => config('jwt.audience'),
            'iat' => $issuedAt,
            'exp' => $expiresAt,
            'jti' => $jti,
        ], $privateKey, 'RS256', (string) config('jwt.kid'));

        Cache::put(
            'jwt_family:'.$jti,
            $familyId,
            now()->addMinutes(config('jwt.ttl_minutes') + 5)
        );

        return $token;
    }

    private function resolvePath(string $path): string
    {
        if (preg_match('/\A(?:[A-Za-z]:[\\\\\/]|[\\\\\/])/', $path) === 1) {
            return $path;
        }

        return base_path($path);
    }
}
