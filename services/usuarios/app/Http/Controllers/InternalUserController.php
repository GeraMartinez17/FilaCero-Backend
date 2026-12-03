<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class InternalUserController extends Controller
{
    public function show(int $id): JsonResponse
    {
        $user = User::query()->find($id);

        if ($user === null) {
            throw new ApiException(404, 'NOT_FOUND', 'Recurso no encontrado.');
        }

        return response()->json([
            'data' => [
                'id' => (int) $user->getKey(),
                'name' => $user->name,
                'role' => $user->role,
                'is_active' => (bool) $user->is_active,
                'created_by_user_id' => $user->created_by_user_id === null
                    ? null
                    : (int) $user->created_by_user_id,
            ],
        ]);
    }
}
