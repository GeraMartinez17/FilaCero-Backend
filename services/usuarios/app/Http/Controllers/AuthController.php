<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\RefreshTokenService;
use App\Support\PasswordPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Cookie;

class AuthController extends Controller
{
    public function __construct(
        private readonly RefreshTokenService $refreshTokens,
        private readonly PasswordPolicy $passwordPolicy,
    ) {}

    public function registerWeb(Request $request): JsonResponse
    {
        return $this->register($request, 'admin', 'web');
    }

    public function registerMobile(Request $request): JsonResponse
    {
        return $this->register($request, 'client', 'mobile');
    }

    public function loginWeb(Request $request): JsonResponse
    {
        return $this->login($request, ['admin', 'employee'], 'web');
    }

    public function loginMobile(Request $request): JsonResponse
    {
        return $this->login($request, ['client'], 'mobile');
    }

    public function refreshMobile(Request $request): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'refresh_token' => ['required', 'string', 'max:256'],
        ], [
            'refresh_token.required' => 'El token de renovación es obligatorio.',
            'refresh_token.string' => 'El token de renovación no es válido.',
        ])->validate();

        $tokens = $this->refreshTokens->rotate($validated['refresh_token'], 'mobile', $request);

        return response()->json([
            'data' => [
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'],
                'token_type' => 'Bearer',
                'expires_in' => $tokens['expires_in'],
            ],
        ]);
    }

    public function refreshWeb(Request $request): JsonResponse
    {
        $this->validateWebCsrf($request);
        $refreshToken = $request->cookie(config('jwt.refresh_cookie_name'));

        if (! is_string($refreshToken) || $refreshToken === '') {
            throw new ApiException(401, 'REFRESH_INVALID', 'El token de renovación no es válido.');
        }

        $tokens = $this->refreshTokens->rotate($refreshToken, 'web', $request);

        return response()->json([
            'data' => [
                'access_token' => $tokens['access_token'],
                'token_type' => 'Bearer',
                'expires_in' => $tokens['expires_in'],
            ],
        ])->withCookie($this->refreshCookie($tokens['refresh_token']))
            ->withCookie($this->csrfCookie($this->newCsrfToken()));
    }

    public function logoutMobile(Request $request): Response
    {
        $validated = Validator::make($request->all(), [
            'refresh_token' => ['required', 'string', 'max:256'],
        ], [
            'refresh_token.required' => 'El token de renovación es obligatorio.',
        ])->validate();

        $claims = $request->attributes->get('auth_user');
        $revoked = $this->refreshTokens->revokeFamilyByToken(
            $validated['refresh_token'],
            'mobile',
            (int) $claims->sub
        );

        if (! $revoked) {
            throw new ApiException(401, 'REFRESH_INVALID', 'El token de renovación no es válido.');
        }

        return response()->noContent();
    }

    public function logoutWeb(Request $request): Response
    {
        $this->validateWebCsrf($request);
        $refreshToken = $request->cookie(config('jwt.refresh_cookie_name'));

        if (is_string($refreshToken) && $refreshToken !== '') {
            $this->refreshTokens->revokeFamilyByToken($refreshToken, 'web');
        }

        return response()->noContent()
            ->withCookie($this->expiredCookie(config('jwt.refresh_cookie_name'), '/api/v1/auth/web', true))
            ->withCookie($this->expiredCookie('fc_csrf', '/', false));
    }

    private function register(Request $request, string $role, string $clientType): JsonResponse
    {
        $email = mb_strtolower(trim((string) $request->input('email')), 'UTF-8');
        $validated = Validator::make(array_merge($request->all(), ['email' => $email]), [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'password' => [
                'required',
                'string',
                'min:8',
                'max:64',
                'confirmed',
                $this->passwordPolicy->ruleForEmail($email),
            ],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
        ], [
            'name.required' => 'El nombre es obligatorio.',
            'name.max' => 'El nombre no puede superar 120 caracteres.',
            'email.required' => 'El correo electrónico es obligatorio.',
            'email.email' => 'El correo electrónico no es válido.',
            'email.max' => 'El correo electrónico no puede superar 190 caracteres.',
            'password.required' => 'La contraseña es obligatoria.',
            'password.min' => 'Debe tener entre 8 y 64 caracteres, al menos una letra y un número.',
            'password.max' => 'Debe tener entre 8 y 64 caracteres, al menos una letra y un número.',
            'password.confirmed' => 'La confirmación de contraseña no coincide.',
            'phone.max' => 'El teléfono no puede superar 20 caracteres.',
        ])->validate();

        if (User::query()->where('email', $email)->exists()) {
            throw new ApiException(409, 'EMAIL_TAKEN', 'El correo electrónico ya está registrado.');
        }

        try {
            [$user, $tokens] = DB::transaction(function () use ($validated, $email, $role, $clientType, $request) {
                $user = User::create([
                    'name' => $validated['name'],
                    'email' => $email,
                    'password' => Hash::make($validated['password']),
                    'role' => $role,
                    'phone' => $validated['phone'] ?? null,
                    'is_active' => true,
                ]);

                return [$user, $this->refreshTokens->createFamily($user, $clientType, $request)];
            });
        } catch (QueryException $exception) {
            if ($this->isEmailConflict($exception)) {
                throw new ApiException(409, 'EMAIL_TAKEN', 'El correo electrónico ya está registrado.');
            }

            throw $exception;
        }

        return $this->sessionResponse($user, $tokens, $clientType, 201);
    }

    private function login(Request $request, array $allowedRoles, string $clientType): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'email' => ['required', 'email:rfc', 'max:190'],
            'password' => ['required', 'string'],
        ], [
            'email.required' => 'El correo electrónico es obligatorio.',
            'email.email' => 'El correo electrónico no es válido.',
            'password.required' => 'La contraseña es obligatoria.',
        ])->validate();

        $user = User::query()
            ->where('email', mb_strtolower(trim($validated['email']), 'UTF-8'))
            ->first();

        if ($user === null || ! Hash::check($validated['password'], $user->password)) {
            throw new ApiException(401, 'INVALID_CREDENTIALS', 'El correo o la contraseña no son válidos.');
        }

        if (! in_array($user->role, $allowedRoles, true)) {
            throw new ApiException(403, 'ROLE_NOT_ALLOWED', 'Este rol no puede iniciar sesión desde esta aplicación.');
        }

        if (! $user->is_active) {
            throw new ApiException(403, 'ACCOUNT_DISABLED', 'La cuenta está desactivada.');
        }

        $tokens = DB::transaction(function () use ($user, $clientType, $request) {
            $user->forceFill(['last_login_at' => now()])->save();

            return $this->refreshTokens->createFamily($user, $clientType, $request);
        });

        return $this->sessionResponse($user, $tokens, $clientType, 200);
    }

    private function sessionResponse(User $user, array $tokens, string $clientType, int $status): JsonResponse
    {
        $data = [
            'user' => [
                'id' => (int) $user->getKey(),
                'name' => $user->name,
                'role' => $user->role,
            ],
            'access_token' => $tokens['access_token'],
            'token_type' => 'Bearer',
            'expires_in' => $tokens['expires_in'],
        ];

        if ($clientType === 'mobile') {
            $data['refresh_token'] = $tokens['refresh_token'];

            return response()->json(['data' => $data], $status);
        }

        return response()->json(['data' => $data], $status)
            ->withCookie($this->refreshCookie($tokens['refresh_token']))
            ->withCookie($this->csrfCookie($this->newCsrfToken()));
    }

    private function validateWebCsrf(Request $request): void
    {
        $origin = rtrim((string) $request->header('Origin'), '/');
        $expectedOrigin = rtrim((string) config('jwt.web_origin'), '/');
        $cookieToken = (string) $request->cookie('fc_csrf', '');
        $headerToken = (string) $request->header('X-CSRF-Token', '');

        if (
            $origin === ''
            || $expectedOrigin === ''
            || ! hash_equals($expectedOrigin, $origin)
            || $cookieToken === ''
            || $headerToken === ''
            || ! hash_equals($cookieToken, $headerToken)
        ) {
            throw new ApiException(403, 'CSRF_MISMATCH', 'La validación CSRF no coincide.');
        }
    }

    private function refreshCookie(string $token): Cookie
    {
        return cookie(
            config('jwt.refresh_cookie_name'),
            $token,
            config('jwt.refresh_ttl_days') * 24 * 60,
            '/api/v1/auth/web',
            null,
            (bool) config('jwt.cookie_secure'),
            true,
            false,
            config('jwt.cookie_same_site')
        );
    }

    private function csrfCookie(string $token): Cookie
    {
        return cookie(
            'fc_csrf',
            $token,
            config('jwt.refresh_ttl_days') * 24 * 60,
            '/',
            null,
            (bool) config('jwt.cookie_secure'),
            false,
            false,
            config('jwt.cookie_same_site')
        );
    }

    private function expiredCookie(string $name, string $path, bool $httpOnly): Cookie
    {
        return cookie(
            $name,
            '',
            -1,
            $path,
            null,
            (bool) config('jwt.cookie_secure'),
            $httpOnly,
            false,
            config('jwt.cookie_same_site')
        );
    }

    private function newCsrfToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function isEmailConflict(QueryException $exception): bool
    {
        return str_contains(mb_strtolower($exception->getMessage()), 'email')
            && in_array($exception->errorInfo[1] ?? null, [19, 1062], true);
    }
}
