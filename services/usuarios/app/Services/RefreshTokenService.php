<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\RefreshToken;
use App\Models\User;
use App\Support\JwtTokenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RefreshTokenService
{
    public function __construct(private readonly JwtTokenService $jwt) {}

    public function createFamily(User $user, string $clientType, Request $request): array
    {
        $familyId = (string) Str::uuid();
        $rawToken = $this->newToken();

        RefreshToken::create([
            'user_id' => $user->getKey(),
            'family_id' => $familyId,
            'client_type' => $clientType,
            'token_hash' => hash('sha256', $rawToken),
            'user_agent' => $this->userAgent($request),
            'expires_at' => now()->addDays(config('jwt.refresh_ttl_days')),
            'created_at' => now(),
        ]);

        return [
            'access_token' => $this->jwt->issue($user, $familyId),
            'refresh_token' => $rawToken,
            'expires_in' => config('jwt.ttl_minutes') * 60,
        ];
    }

    public function rotate(string $rawToken, string $clientType, Request $request): array
    {
        $tokenHash = hash('sha256', $rawToken);

        $result = DB::transaction(function () use ($tokenHash, $clientType, $request): array {
            $token = RefreshToken::query()
                ->where('token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if ($token === null || $token->client_type !== $clientType || $token->revoked_at !== null) {
                return ['status' => 'invalid'];
            }

            if ($token->rotated_at !== null) {
                $ageSeconds = now()->timestamp - $token->rotated_at->timestamp;

                if ($ageSeconds <= config('jwt.reuse_grace_seconds')) {
                    $encrypted = Cache::get($this->rotationCacheKey($tokenHash));
                    $replacement = $token->replacement;

                    if (
                        ! is_string($encrypted)
                        || $replacement === null
                        || $replacement->revoked_at !== null
                        || $replacement->expires_at->isPast()
                    ) {
                        return ['status' => 'invalid'];
                    }

                    $replacementToken = Crypt::decryptString($encrypted);

                    if (! hash_equals($replacement->token_hash, hash('sha256', $replacementToken))) {
                        return ['status' => 'invalid'];
                    }

                    return [
                        'status' => 'ok',
                        'user' => $replacement->user,
                        'family_id' => $replacement->family_id,
                        'refresh_token' => $replacementToken,
                    ];
                }

                RefreshToken::query()
                    ->where('family_id', $token->family_id)
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => now()]);

                return ['status' => 'reuse'];
            }

            if ($token->expires_at->isPast()) {
                return ['status' => 'invalid'];
            }

            $user = $token->user;

            if ($user === null) {
                return ['status' => 'invalid'];
            }

            if (! $user->is_active) {
                return ['status' => 'disabled'];
            }

            $replacementToken = $this->newToken();
            $replacement = RefreshToken::create([
                'user_id' => $token->user_id,
                'family_id' => $token->family_id,
                'client_type' => $token->client_type,
                'token_hash' => hash('sha256', $replacementToken),
                'user_agent' => $this->userAgent($request),
                'expires_at' => now()->addDays(config('jwt.refresh_ttl_days')),
                'created_at' => now(),
            ]);

            $token->forceFill([
                'rotated_at' => now(),
                'replaced_by_id' => $replacement->getKey(),
            ])->save();

            Cache::put(
                $this->rotationCacheKey($tokenHash),
                Crypt::encryptString($replacementToken),
                now()->addSeconds(config('jwt.reuse_grace_seconds'))
            );

            return [
                'status' => 'ok',
                'user' => $user,
                'family_id' => $token->family_id,
                'refresh_token' => $replacementToken,
            ];
        });

        if ($result['status'] === 'reuse') {
            throw new ApiException(401, 'REFRESH_INVALID', 'El token de renovación ya fue utilizado.');
        }

        if ($result['status'] === 'disabled') {
            throw new ApiException(403, 'ACCOUNT_DISABLED', 'La cuenta está desactivada.');
        }

        if ($result['status'] !== 'ok') {
            throw new ApiException(401, 'REFRESH_INVALID', 'El token de renovación no es válido.');
        }

        return [
            'access_token' => $this->jwt->issue($result['user'], $result['family_id']),
            'refresh_token' => $result['refresh_token'],
            'expires_in' => config('jwt.ttl_minutes') * 60,
        ];
    }

    public function revokeFamilyByToken(string $rawToken, ?string $clientType = null, ?int $userId = null): bool
    {
        return DB::transaction(function () use ($rawToken, $clientType, $userId): bool {
            $query = RefreshToken::query()
                ->where('token_hash', hash('sha256', $rawToken));

            if ($clientType !== null) {
                $query->where('client_type', $clientType);
            }

            if ($userId !== null) {
                $query->where('user_id', $userId);
            }

            $token = $query->lockForUpdate()->first();

            if ($token === null) {
                return false;
            }

            RefreshToken::query()
                ->where('family_id', $token->family_id)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            return true;
        });
    }

    private function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function userAgent(Request $request): ?string
    {
        $userAgent = $request->userAgent();

        return $userAgent === null ? null : mb_substr($userAgent, 0, 255);
    }

    private function rotationCacheKey(string $tokenHash): string
    {
        return 'refresh_rotation:'.$tokenHash;
    }
}
