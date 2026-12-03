<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\Service;
use App\Support\EstablishmentAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ServiceController extends Controller
{
    public function __construct(private readonly EstablishmentAccess $access) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $claims = $request->user();
        $establishment = $this->access->visible($id, $claims);
        $validated = $request->validate([
            'include_inactive' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $includeInactive = (bool) ($validated['include_inactive'] ?? false);

        if ($includeInactive && $claims->role !== 'admin') {
            throw new ApiException(403, 'FORBIDDEN', 'Solo el administrador propietario puede consultar servicios inactivos.');
        }

        $query = Service::query()->where('establishment_id', $establishment->id);

        if (! $includeInactive) {
            $query->where('is_active', true);
        }

        $page = $query->orderBy('name')->paginate($validated['per_page'] ?? 20);

        return response()->json([
            'data' => $page->getCollection()
                ->map(fn (Service $service): array => $this->present($service))
                ->all(),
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
            'name' => ['required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'avg_duration_min' => ['required', 'integer', 'min:1', 'max:65535'],
        ]);
        $service = Service::query()->create([
            ...$validated,
            'establishment_id' => $establishment->id,
            'is_active' => true,
        ]);

        return response()->json(['data' => ['service' => $this->present($service)]], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $service = $this->ownedService($id, $request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['present', 'nullable', 'string', 'max:500'],
            'avg_duration_min' => ['required', 'integer', 'min:1', 'max:65535'],
            'is_active' => ['required', 'boolean'],
        ]);
        $service->update($validated);

        return response()->json(['data' => ['service' => $this->present($service->refresh())]]);
    }

    public function destroy(Request $request, int $id): Response
    {
        $service = $this->ownedService($id, $request);
        $service->update(['is_active' => false]);

        return response()->noContent();
    }

    private function ownedService(int $id, Request $request): Service
    {
        $service = Service::query()->find($id);

        if ($service === null) {
            throw new ApiException(404, 'NOT_FOUND', 'Servicio no encontrado.');
        }

        $this->access->owned((int) $service->establishment_id, $request->user());

        return $service;
    }

    private function present(Service $service): array
    {
        return [
            'id' => (int) $service->id,
            'establishment_id' => (int) $service->establishment_id,
            'name' => $service->name,
            'description' => $service->description,
            'avg_duration_min' => (int) $service->avg_duration_min,
            'is_active' => (bool) $service->is_active,
        ];
    }
}
