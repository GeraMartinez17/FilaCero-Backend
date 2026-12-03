<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\Establishment;
use App\Models\Ticket;
use App\Support\EstablishmentAccess;
use App\Support\EstablishmentPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EstablishmentController extends Controller
{
    public function __construct(
        private readonly EstablishmentAccess $access,
        private readonly EstablishmentPresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['sometimes', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $claims = $request->user();
        $query = $this->access->listFor($claims);

        if (isset($validated['q']) && $validated['q'] !== '') {
            $query->where(function ($builder) use ($validated) {
                $builder->where('name', 'like', '%'.$validated['q'].'%')
                    ->orWhere('address', 'like', '%'.$validated['q'].'%');
            });
        }

        $page = $query->orderBy('name')->paginate($validated['per_page'] ?? 20);
        $presenter = $this->presenter;

        return response()->json([
            'data' => $page->getCollection()
                ->map(fn (Establishment $establishment): array => $presenter->present($establishment))
                ->all(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $establishment = $this->access->visible($id, $request->user());

        return response()->json([
            'data' => [
                'establishment' => $this->presenter->present($establishment, true),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'address' => ['required', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'timezone' => ['sometimes', 'string', 'max:40', 'timezone'],
        ]);
        $validated['owner_user_id'] = (int) $request->user()->sub;
        $validated['timezone'] ??= config('turnos.default_timezone');
        $validated['accepting_tickets'] = true;
        $validated['is_active'] = true;
        $establishment = Establishment::query()->create($validated);

        return response()->json([
            'data' => [
                'establishment' => $this->presenter->present($establishment),
            ],
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $establishment = $this->access->owned($id, $request->user());
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'address' => ['sometimes', 'required', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'timezone' => ['sometimes', 'required', 'string', 'max:40', 'timezone'],
        ]);

        if ($validated === []) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Debes enviar al menos un campo editable.', [
                'establishment' => ['Debes enviar al menos un campo editable.'],
            ]);
        }

        $establishment->update($validated);

        return response()->json([
            'data' => [
                'establishment' => $this->presenter->present($establishment->refresh()),
            ],
        ]);
    }

    public function destroy(Request $request, int $id): Response
    {
        $ownerId = (int) $request->user()->sub;
        DB::transaction(function () use ($id, $ownerId): void {
            $establishment = Establishment::query()
                ->whereKey($id)
                ->where('owner_user_id', $ownerId)
                ->lockForUpdate()
                ->first();

            if ($establishment === null) {
                throw new ApiException(404, 'NOT_FOUND', 'Establecimiento no encontrado.');
            }

            $hasActiveTickets = Ticket::query()
                ->where('establishment_id', $establishment->id)
                ->whereIn('status', ['waiting', 'called', 'in_service'])
                ->exists();

            if ($hasActiveTickets) {
                throw new ApiException(409, 'ESTABLISHMENT_HAS_ACTIVE_TICKETS', 'No se puede desactivar un establecimiento con turnos activos.');
            }

            $establishment->update(['is_active' => false]);
        });

        return response()->noContent();
    }

    public function accepting(Request $request, int $id): JsonResponse
    {
        $establishment = $this->access->staffOrOwner($id, $request->user());
        $validated = $request->validate([
            'accepting_tickets' => ['required', 'boolean'],
        ]);
        $establishment->update(['accepting_tickets' => $validated['accepting_tickets']]);

        return response()->json([
            'data' => [
                'establishment' => $this->presenter->present($establishment->refresh()),
            ],
        ]);
    }
}
