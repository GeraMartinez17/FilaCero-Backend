<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\RefreshToken;
use App\Models\User;
use App\Support\PasswordPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function __construct(private readonly PasswordPolicy $passwordPolicy) {}

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => ['user' => $this->profile($this->currentUser($request))]]);
    }

    public function updateMe(Request $request): JsonResponse
    {
        if ($request->exists('email')) {
            throw ValidationException::withMessages([
                'email' => ['El correo electrónico no se puede modificar.'],
            ]);
        }

        $validated = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['present', 'nullable', 'string', 'max:20'],
        ], [
            'name.required' => 'El nombre es obligatorio.',
            'name.max' => 'El nombre no puede superar 120 caracteres.',
            'phone.present' => 'El teléfono debe estar presente, aunque sea null.',
            'phone.max' => 'El teléfono no puede superar 20 caracteres.',
        ])->validate();

        $user = $this->currentUser($request);
        $user->forceFill([
            'name' => $validated['name'],
            'phone' => $validated['phone'],
        ])->save();

        return response()->json(['data' => ['user' => $this->profile($user->refresh())]]);
    }

    public function updateMyPassword(Request $request): Response
    {
        $user = $this->currentUser($request);
        $validated = Validator::make($request->all(), [
            'current_password' => ['required', 'string'],
            'new_password' => [
                'required',
                'string',
                'min:8',
                'max:64',
                'confirmed',
                $this->passwordPolicy->ruleForEmail($user->email),
            ],
        ], [
            'current_password.required' => 'La contraseña actual es obligatoria.',
            'new_password.required' => 'La contraseña nueva es obligatoria.',
            'new_password.min' => 'Debe tener entre 8 y 64 caracteres, al menos una letra y un número.',
            'new_password.max' => 'Debe tener entre 8 y 64 caracteres, al menos una letra y un número.',
            'new_password.confirmed' => 'La confirmación de contraseña no coincide.',
        ])->validate();

        if (! Hash::check($validated['current_password'], $user->password)) {
            throw new ApiException(401, 'INVALID_CREDENTIALS', 'La contraseña actual no es válida.');
        }

        if (Hash::check($validated['new_password'], $user->password)) {
            throw ValidationException::withMessages([
                'new_password' => ['La contraseña nueva debe ser distinta de la actual.'],
            ]);
        }

        $claims = $request->attributes->get('auth_user');
        $currentFamilyId = Cache::get('jwt_family:'.$claims->jti);

        if (! is_string($currentFamilyId)) {
            throw new ApiException(401, 'UNAUTHENTICATED', 'La sesión actual no es válida.');
        }

        DB::transaction(function () use ($user, $validated, $currentFamilyId): void {
            $user->forceFill(['password' => Hash::make($validated['new_password'])])->save();

            RefreshToken::query()
                ->where('user_id', $user->getKey())
                ->where('family_id', '<>', $currentFamilyId)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
        });

        return response()->noContent();
    }

    public function storeEmployee(Request $request): JsonResponse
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
                $this->passwordPolicy->ruleForEmail($email),
            ],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
        ], [
            'name.required' => 'El nombre es obligatorio.',
            'email.required' => 'El correo electrónico es obligatorio.',
            'email.email' => 'El correo electrónico no es válido.',
            'password.required' => 'La contraseña es obligatoria.',
            'password.min' => 'Debe tener entre 8 y 64 caracteres, al menos una letra y un número.',
            'password.max' => 'Debe tener entre 8 y 64 caracteres, al menos una letra y un número.',
        ])->validate();

        if (User::query()->where('email', $email)->exists()) {
            throw new ApiException(409, 'EMAIL_TAKEN', 'El correo electrónico ya está registrado.');
        }

        $claims = $request->attributes->get('auth_user');

        try {
            $employee = User::create([
                'name' => $validated['name'],
                'email' => $email,
                'password' => Hash::make($validated['password']),
                'role' => 'employee',
                'phone' => $validated['phone'] ?? null,
                'is_active' => true,
                'created_by_user_id' => (int) $claims->sub,
            ]);
        } catch (QueryException $exception) {
            if ($this->isEmailConflict($exception)) {
                throw new ApiException(409, 'EMAIL_TAKEN', 'El correo electrónico ya está registrado.');
            }

            throw $exception;
        }

        return response()->json(['data' => ['user' => $this->profile($employee)]], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = Validator::make($request->query(), [
            'q' => ['sometimes', 'nullable', 'string', 'max:190'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ], [
            'q.max' => 'La búsqueda no puede superar 190 caracteres.',
            'page.integer' => 'La página debe ser un entero positivo.',
            'per_page.max' => 'El máximo es 50 resultados por página.',
        ])->validate();

        $query = $this->employeesForAdmin($request);

        if (isset($request->query()['ids'])) {
            $ids = $request->query('ids');
            $ids = is_array($ids) ? $ids : explode(',', (string) $ids);
            foreach ($ids as $index => $id) {
                if (! is_string($id) && ! is_int($id)) {
                    throw ValidationException::withMessages([
                        'ids' => ['El filtro ids debe contener identificadores enteros.'],
                    ]);
                }

                $ids[$index] = trim((string) $id);
            }

            $idsValidation = Validator::make(['ids' => $ids], [
                'ids' => ['required', 'array', 'min:1'],
                'ids.*' => ['required', 'integer', 'min:1'],
            ], [
                'ids.*.integer' => 'Cada id debe ser un entero positivo.',
                'ids.*.min' => 'Cada id debe ser un entero positivo.',
            ])->validate();
            $query->whereIn('id', $idsValidation['ids']);
        }

        if ($request->query->has('is_active')) {
            $activeValue = $request->query('is_active');

            if (! in_array($activeValue, ['true', 'false', '1', '0', 1, 0, true, false], true)) {
                throw ValidationException::withMessages([
                    'is_active' => ['El filtro is_active debe ser true o false.'],
                ]);
            }

            $query->where('is_active', filter_var($activeValue, FILTER_VALIDATE_BOOLEAN));
        }

        if (($validated['q'] ?? '') !== '') {
            $search = '%'.$validated['q'].'%';
            $query->where(function ($builder) use ($search) {
                $builder->where('name', 'like', $search)
                    ->orWhere('email', 'like', $search);
            });
        }

        $pageSize = (int) ($validated['per_page'] ?? 15);
        $paginator = $query->orderBy('id')->paginate($pageSize)->appends($request->query());

        return response()->json([
            'data' => $paginator->getCollection()
                ->map(fn (User $employee) => $this->profile($employee))
                ->values(),
            'meta' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function showEmployee(Request $request, int $id): JsonResponse
    {
        return response()->json([
            'data' => ['user' => $this->profile($this->employeeForAdmin($request, $id))],
        ]);
    }

    public function updateEmployee(Request $request, int $id): JsonResponse
    {
        if ($request->exists('email')) {
            throw ValidationException::withMessages([
                'email' => ['El correo electrónico no se puede modificar.'],
            ]);
        }

        $validated = Validator::make($request->all(), [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'name.required' => 'El nombre no puede estar vacío.',
            'name.max' => 'El nombre no puede superar 120 caracteres.',
            'is_active.boolean' => 'El estado debe ser verdadero o falso.',
        ])->validate();

        if ($validated === []) {
            throw ValidationException::withMessages([
                'name' => ['Indica al menos un campo para actualizar.'],
            ]);
        }

        $employee = $this->employeeForAdmin($request, $id);
        DB::transaction(function () use ($employee, $validated): void {
            $employee->fill($validated)->save();

            if (array_key_exists('is_active', $validated) && ! $employee->is_active) {
                $this->revokeAllRefreshTokens($employee);
            }
        });

        return response()->json(['data' => ['user' => $this->profile($employee->refresh())]]);
    }

    public function resetEmployeePassword(Request $request, int $id): Response
    {
        $claims = $request->attributes->get('auth_user');
        $rateLimitKey = 'employee-password-reset:'.$claims->sub;

        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            throw new ApiException(429, 'TOO_MANY_REQUESTS', 'Demasiados intentos. Intenta de nuevo en un minuto.');
        }

        RateLimiter::hit($rateLimitKey, 60);
        $employee = $this->employeeForAdmin($request, $id);

        $validated = Validator::make($request->all(), [
            'new_password' => [
                'required',
                'string',
                'min:8',
                'max:64',
                'confirmed',
                $this->passwordPolicy->ruleForEmail($employee->email),
            ],
        ], [
            'new_password.required' => 'La contraseña nueva es obligatoria.',
            'new_password.min' => 'Debe tener entre 8 y 64 caracteres, al menos una letra y un número.',
            'new_password.max' => 'Debe tener entre 8 y 64 caracteres, al menos una letra y un número.',
            'new_password.confirmed' => 'La confirmación de contraseña no coincide.',
        ])->validate();

        if (Hash::check($validated['new_password'], $employee->password)) {
            throw ValidationException::withMessages([
                'new_password' => ['La contraseña nueva debe ser distinta de la actual.'],
            ]);
        }

        DB::transaction(function () use ($employee, $validated): void {
            $employee->forceFill(['password' => Hash::make($validated['new_password'])])->save();
            $this->revokeAllRefreshTokens($employee);
        });

        Log::info('Employee password reset by administrator', [
            'admin_id' => (int) $claims->sub,
            'employee_id' => (int) $employee->getKey(),
            'request_id' => $request->attributes->get('request_id'),
        ]);

        return response()->noContent();
    }

    private function currentUser(Request $request): User
    {
        return User::query()->findOrFail((int) $request->attributes->get('auth_user')->sub);
    }

    private function employeesForAdmin(Request $request): Builder
    {
        return User::query()
            ->where('role', 'employee')
            ->where('created_by_user_id', (int) $request->attributes->get('auth_user')->sub);
    }

    private function employeeForAdmin(Request $request, int $id): User
    {
        $employee = $this->employeesForAdmin($request)->whereKey($id)->first();

        if ($employee === null) {
            throw new ApiException(404, 'NOT_FOUND', 'Recurso no encontrado.');
        }

        return $employee;
    }

    private function revokeAllRefreshTokens(User $user): void
    {
        RefreshToken::query()
            ->where('user_id', $user->getKey())
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    private function profile(User $user): array
    {
        return [
            'id' => (int) $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'phone' => $user->phone,
            'is_active' => (bool) $user->is_active,
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }

    private function isEmailConflict(QueryException $exception): bool
    {
        return str_contains(mb_strtolower($exception->getMessage()), 'email')
            && in_array($exception->errorInfo[1] ?? null, [19, 1062], true);
    }
}
