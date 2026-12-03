<?php

namespace App\Services;

use App\Exceptions\ApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class UserDirectory
{
    public function employeeForAdministrator(int $userId, object $administrator, string $requestId): array
    {
        try {
            $response = Http::acceptJson()
                ->withHeaders([
                    'X-Internal-Key' => (string) config('services.filacero_users.internal_key'),
                    'X-Service-Name' => 'turnos',
                    'X-Parent-Request-Id' => $requestId,
                ])
                ->connectTimeout(1)
                ->timeout(3)
                ->get(rtrim((string) config('services.filacero_users.base_url'), '/').'/internal/users/'.$userId);
        } catch (ConnectionException) {
            throw new ApiException(503, 'USERS_UNAVAILABLE', 'El servicio de Usuarios no está disponible.');
        }

        if ($response->status() === 404) {
            throw new ApiException(404, 'EMPLOYEE_NOT_FOUND', 'No se encontró el empleado.');
        }

        if ($response->status() >= 500 || $response->status() !== 200) {
            throw new ApiException(503, 'USERS_UNAVAILABLE', 'El servicio de Usuarios no está disponible.');
        }

        $user = $response->json('data');

        if (
            ! is_array($user)
            || ! isset($user['id'], $user['name'], $user['role'], $user['is_active'])
            || ! array_key_exists('created_by_user_id', $user)
        ) {
            throw new ApiException(503, 'USERS_UNAVAILABLE', 'La respuesta del servicio de Usuarios no es válida.');
        }

        if (
            $user['role'] !== 'employee'
            || $user['is_active'] !== true
            || (string) $user['created_by_user_id'] !== (string) $administrator->sub
        ) {
            throw new ApiException(422, 'EMPLOYEE_NOT_ELIGIBLE', 'El usuario no es un empleado activo de este administrador.');
        }

        return [
            'id' => (int) $user['id'],
            'name' => (string) $user['name'],
        ];
    }
}
