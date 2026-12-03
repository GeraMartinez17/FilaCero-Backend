<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\EstablishmentStaff;
use App\Services\UserDirectory;
use App\Support\EstablishmentAccess;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EstablishmentStaffController extends Controller
{
    public function __construct(
        private readonly EstablishmentAccess $access,
        private readonly UserDirectory $users,
    ) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $establishment = $this->access->owned($id, $request->user());
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $page = EstablishmentStaff::query()
            ->where('establishment_id', $establishment->id)
            ->orderBy('employee_name')
            ->paginate($validated['per_page'] ?? 20, ['user_id', 'employee_name', 'assigned_by_user_id', 'created_at']);

        return response()->json([
            'data' => $page->getCollection()->map(fn (EstablishmentStaff $assignment): array => [
                'user_id' => (int) $assignment->user_id,
                'employee_name' => $assignment->employee_name,
                'assigned_by_user_id' => (int) $assignment->assigned_by_user_id,
                'created_at' => $assignment->created_at?->toIso8601String(),
            ])->all(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $establishment = $this->access->owned($id, $request->user());
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
        ]);
        $administrator = $request->user();
        $employee = $this->users->employeeForAdministrator(
            (int) $validated['user_id'],
            $administrator,
            (string) $request->attributes->get('request_id')
        );

        try {
            $assignment = EstablishmentStaff::query()->create([
                'establishment_id' => $establishment->id,
                'user_id' => $employee['id'],
                'employee_name' => $employee['name'],
                'assigned_by_user_id' => (int) $administrator->sub,
                'created_at' => now(),
            ]);
        } catch (QueryException $exception) {
            if ($this->isDuplicateAssignment($exception)) {
                throw new ApiException(409, 'STAFF_ALREADY_ASSIGNED', 'El empleado ya está asignado a este establecimiento.');
            }

            throw $exception;
        }

        return response()->json([
            'data' => [
                'user_id' => (int) $assignment->user_id,
                'employee_name' => $assignment->employee_name,
                'assigned_by_user_id' => (int) $assignment->assigned_by_user_id,
            ],
        ], 201);
    }

    public function destroy(Request $request, int $id, int $userId): Response
    {
        $establishment = $this->access->owned($id, $request->user());
        $assignment = EstablishmentStaff::query()
            ->where('establishment_id', $establishment->id)
            ->where('user_id', $userId)
            ->first();

        if ($assignment === null) {
            throw new ApiException(404, 'NOT_FOUND', 'Asignación de empleado no encontrada.');
        }

        $assignment->delete();

        return response()->noContent();
    }

    private function isDuplicateAssignment(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'uq_establishment_staff')
            || str_contains($message, 'establishment_staff.establishment_id, establishment_staff.user_id');
    }
}
