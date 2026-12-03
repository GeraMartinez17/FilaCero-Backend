<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Jobs\DispatchTicketNotificationJob;
use App\Models\Establishment;
use App\Models\Service;
use App\Models\Ticket;
use App\Support\EstablishmentAccess;
use App\Support\TicketPresenter;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TicketController extends Controller
{
    private const ACTIVE_STATUSES = ['waiting', 'called', 'in_service'];

    private const ALL_STATUSES = ['waiting', 'called', 'in_service', 'completed', 'cancelled', 'no_show', 'expired'];

    public function __construct(
        private readonly EstablishmentAccess $access,
        private readonly TicketPresenter $presenter,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'establishment_id' => ['required', 'integer', 'min:1'],
            'service_id' => ['required', 'integer', 'min:1'],
        ]);
        $client = $request->user();
        $establishment = Establishment::query()->find($validated['establishment_id']);

        if ($establishment === null || ! $establishment->is_active) {
            throw new ApiException(404, 'NOT_FOUND', 'Establecimiento no encontrado.');
        }

        if (! $establishment->accepting_tickets) {
            throw new ApiException(409, 'RECEPTION_CLOSED', 'El establecimiento no está recibiendo turnos.');
        }

        $service = Service::query()
            ->whereKey($validated['service_id'])
            ->where('establishment_id', $establishment->id)
            ->first();

        if ($service === null) {
            throw new ApiException(404, 'NOT_FOUND', 'Servicio no encontrado en este establecimiento.');
        }

        if (! $service->is_active) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'El servicio no está activo.', [
                'service_id' => ['El servicio seleccionado no está activo.'],
            ]);
        }

        $this->expirePreviousTickets((int) $client->sub);
        $existing = Ticket::query()
            ->where('establishment_id', $establishment->id)
            ->where('client_user_id', $client->sub)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->first();

        if ($existing !== null) {
            throw new ApiException(409, 'ACTIVE_TICKET_EXISTS', 'Ya tienes un turno activo en este establecimiento.', [
                'ticket_id' => (int) $existing->id,
            ]);
        }

        try {
            $this->setLockWaitTimeout();
            $ticket = DB::transaction(function () use ($client, $establishment, $service): Ticket {
                $lockedEstablishment = Establishment::query()
                    ->whereKey($establishment->id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedEstablishment === null || ! $lockedEstablishment->is_active) {
                    throw new ApiException(404, 'NOT_FOUND', 'Establecimiento no encontrado.');
                }

                if (! $lockedEstablishment->accepting_tickets) {
                    throw new ApiException(409, 'RECEPTION_CLOSED', 'El establecimiento no está recibiendo turnos.');
                }

                $lockedService = Service::query()
                    ->whereKey($service->id)
                    ->where('establishment_id', $lockedEstablishment->id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedService === null) {
                    throw new ApiException(404, 'NOT_FOUND', 'Servicio no encontrado en este establecimiento.');
                }

                if (! $lockedService->is_active) {
                    throw new ApiException(422, 'VALIDATION_ERROR', 'El servicio no está activo.', [
                        'service_id' => ['El servicio seleccionado no está activo.'],
                    ]);
                }

                $this->expirePreviousTickets((int) $client->sub);
                $activeTicketId = Ticket::query()
                    ->where('establishment_id', $lockedEstablishment->id)
                    ->where('client_user_id', $client->sub)
                    ->whereIn('status', self::ACTIVE_STATUSES)
                    ->value('id');

                if ($activeTicketId !== null) {
                    throw new ApiException(409, 'ACTIVE_TICKET_EXISTS', 'Ya tienes un turno activo en este establecimiento.', [
                        'ticket_id' => (int) $activeTicketId,
                    ]);
                }

                $queueDate = now($lockedEstablishment->timezone)->toDateString();
                $number = $this->nextNumber((int) $lockedEstablishment->id, $queueDate);

                return Ticket::query()->create([
                    'establishment_id' => $lockedEstablishment->id,
                    'service_id' => $lockedService->id,
                    'client_user_id' => (int) $client->sub,
                    'client_name' => $client->name,
                    'client_email' => $client->email,
                    'queue_date' => $queueDate,
                    'number' => $number,
                    'status' => 'waiting',
                    'created_at' => now(),
                ]);
            }, 3);
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception, 'uq_active_client')) {
                $activeTicketId = Ticket::query()
                    ->where('establishment_id', $establishment->id)
                    ->where('client_user_id', $client->sub)
                    ->whereIn('status', self::ACTIVE_STATUSES)
                    ->value('id');

                throw new ApiException(409, 'ACTIVE_TICKET_EXISTS', 'Ya tienes un turno activo en este establecimiento.', [
                    'ticket_id' => $activeTicketId === null ? null : (int) $activeTicketId,
                ]);
            }

            throw $exception;
        }

        $ticketData = $this->presenter->present($ticket);
        $this->dispatchTicketNotification(
            $ticket,
            'ticket_created',
            (int) config('turnos.notification_info_ttl_minutes'),
            (string) $request->attributes->get('request_id'),
            $ticketData['position'],
        );

        return response()->json(['data' => $ticketData], 201);
    }

    public function mine(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'string', Rule::in(self::ALL_STATUSES)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $query = Ticket::query()->where('client_user_id', $request->user()->sub);

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        return $this->ticketPage($query, $validated['per_page'] ?? 20);
    }

    public function active(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $query = Ticket::query()
            ->where('client_user_id', $request->user()->sub)
            ->whereIn('status', self::ACTIVE_STATUSES);

        return $this->ticketPage($query, $validated['per_page'] ?? 20);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $ticket = $this->authorizedTicket($id, $request->user());

        return response()->json(['data' => $this->presenter->present($ticket, $request->user()->role !== 'client')]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $ticket = $this->authorizedTicket($id, $request->user());
        $validated = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        if (! in_array($ticket->status, ['waiting', 'called'], true)) {
            throw new ApiException(409, 'INVALID_STATE', 'El turno no se puede cancelar desde su estado actual.');
        }

        [$cancelledTicket, $nearTicket] = DB::transaction(function () use ($ticket, $validated): array {
            $wasWaiting = $ticket->status === 'waiting';
            $updated = Ticket::query()
                ->whereKey($ticket->id)
                ->where('status', $ticket->status)
                ->update([
                    'status' => 'cancelled',
                    'cancel_reason' => $validated['reason'] ?? null,
                    'cancelled_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($updated !== 1) {
                throw new ApiException(409, 'INVALID_STATE', 'El turno no se puede cancelar desde su estado actual.');
            }

            $cancelledTicket = $ticket->fresh();
            $timezone = $ticket->establishment->timezone;
            $today = now($timezone)->toDateString();
            $nearTicket = null;

            if ($wasWaiting && $ticket->queue_date->format('Y-m-d') === $today) {
                $nearTicket = Ticket::query()
                    ->where('establishment_id', $ticket->establishment_id)
                    ->where('queue_date', $ticket->queue_date->format('Y-m-d'))
                    ->where('status', 'waiting')
                    ->orderBy('number')
                    ->skip(config('turnos.near_turn_position') - 1)
                    ->first();
            }

            return [$cancelledTicket, $nearTicket];
        });

        if ($nearTicket !== null) {
            $this->dispatchTicketNotification(
                $nearTicket,
                'ticket_near',
                (int) config('turnos.notification_urgent_ttl_minutes'),
                (string) $request->attributes->get('request_id'),
                (int) config('turnos.near_turn_position'),
            );
        }

        return response()->json([
            'data' => $this->presenter->present($cancelledTicket),
        ]);
    }

    public function queue(Request $request, int $id): JsonResponse
    {
        $establishment = $this->access->staffOrOwner($id, $request->user());
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $queueDate = now($establishment->timezone)->toDateString();
        $query = Ticket::query()
            ->with('service')
            ->where('establishment_id', $establishment->id)
            ->where('queue_date', $queueDate)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->orderBy('number');
        $totalWaiting = (clone $query)->where('status', 'waiting')->count();
        $totalAttention = (clone $query)->whereIn('status', ['called', 'in_service'])->count();
        $page = $query->paginate($validated['per_page'] ?? 20);
        $inAttention = [];
        $waiting = [];

        foreach ($page->getCollection() as $ticket) {
            if ($ticket->status === 'waiting') {
                $waiting[] = [
                    'id' => (int) $ticket->id,
                    'code' => $this->code($ticket->number),
                    'status' => $ticket->status,
                    'client_name' => $ticket->client_name,
                    'service' => $ticket->service->name,
                    'waiting_since' => $ticket->created_at
                        ? Carbon::parse($ticket->created_at)->setTimezone($establishment->timezone)->toIso8601String()
                        : null,
                ];
            } else {
                $inAttention[] = [
                    'id' => (int) $ticket->id,
                    'code' => $this->code($ticket->number),
                    'status' => $ticket->status,
                    'client_name' => $ticket->client_name,
                    'service' => $ticket->service->name,
                    'attended_by_user_id' => (int) $ticket->attended_by_user_id,
                    'attended_by_name' => $ticket->attended_by_name,
                ];
            }
        }

        return response()->json([
            'data' => [
                'in_attention' => $inAttention,
                'waiting' => $waiting,
                'totals' => [
                    'waiting' => $totalWaiting,
                    'in_attention' => $totalAttention,
                ],
            ],
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function callNext(Request $request, int $id): JsonResponse
    {
        $establishment = $this->access->staffOrOwner($id, $request->user());
        $claims = $request->user();
        $queueDate = now($establishment->timezone)->toDateString();

        try {
            $this->setLockWaitTimeout();
            [$calledTicket, $nearTicket] = DB::transaction(function () use ($establishment, $claims, $queueDate): array {
                $ticket = Ticket::query()
                    ->where('establishment_id', $establishment->id)
                    ->where('queue_date', $queueDate)
                    ->where('status', 'waiting')
                    ->orderBy('number')
                    ->lock('for update skip locked')
                    ->first();

                if ($ticket === null) {
                    throw new ApiException(409, 'QUEUE_EMPTY', 'No hay turnos en espera.');
                }

                $now = now();
                $updated = Ticket::query()
                    ->whereKey($ticket->id)
                    ->where('status', 'waiting')
                    ->update([
                        'status' => 'called',
                        'called_at' => $now,
                        'attended_by_user_id' => (int) $claims->sub,
                        'attended_by_name' => $claims->name,
                        'updated_at' => $now,
                    ]);

                if ($updated !== 1) {
                    throw new ApiException(409, 'INVALID_STATE', 'El turno ya no está en espera.');
                }

                $nearTicket = Ticket::query()
                    ->where('establishment_id', $establishment->id)
                    ->where('queue_date', $queueDate)
                    ->where('status', 'waiting')
                    ->orderBy('number')
                    ->skip(config('turnos.near_turn_position') - 1)
                    ->first();

                return [$ticket->fresh(), $nearTicket];
            }, 3);
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception, 'uq_active_staff')) {
                throw new ApiException(409, 'STAFF_ALREADY_ATTENDING', 'Ya tienes otro turno activo en atención.');
            }

            throw $exception;
        }

        $this->dispatchTicketNotification(
            $calledTicket,
            'ticket_called',
            (int) config('turnos.notification_urgent_ttl_minutes'),
            (string) $request->attributes->get('request_id'),
            0,
        );

        if ($nearTicket !== null) {
            $this->dispatchTicketNotification(
                $nearTicket,
                'ticket_near',
                (int) config('turnos.notification_urgent_ttl_minutes'),
                (string) $request->attributes->get('request_id'),
                (int) config('turnos.near_turn_position'),
            );
        }

        return response()->json(['data' => $this->presenter->present($calledTicket, true)]);
    }

    public function start(Request $request, int $id): JsonResponse
    {
        $ticket = $this->authorizedTicket($id, $request->user());
        $this->transition($ticket, 'called', 'in_service', [
            'started_at' => now(),
        ]);

        return response()->json(['data' => $this->presenter->present($ticket->fresh(), true)]);
    }

    public function complete(Request $request, int $id): JsonResponse
    {
        $ticket = $this->authorizedTicket($id, $request->user());
        $this->transition($ticket, 'in_service', 'completed', [
            'finished_at' => now(),
        ]);

        return response()->json(['data' => $this->presenter->present($ticket->fresh(), true)]);
    }

    public function noShow(Request $request, int $id): JsonResponse
    {
        $ticket = $this->authorizedTicket($id, $request->user());
        $this->transition($ticket, 'called', 'no_show');

        return response()->json(['data' => $this->presenter->present($ticket->fresh(), true)]);
    }

    public function establishmentHistory(Request $request, int $id): JsonResponse
    {
        $establishment = $this->access->staffOrOwner($id, $request->user());
        $validated = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'status' => ['sometimes', 'string', Rule::in(self::ALL_STATUSES)],
            'service_id' => ['sometimes', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $this->validateDateOrder($validated);
        $query = Ticket::query()->where('establishment_id', $establishment->id);

        if (isset($validated['from'])) {
            $query->where('queue_date', '>=', $validated['from']);
        }

        if (isset($validated['to'])) {
            $query->where('queue_date', '<=', $validated['to']);
        }

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (isset($validated['service_id'])) {
            $query->where('service_id', $validated['service_id']);
        }

        return $this->ticketPage($query, $validated['per_page'] ?? 20, true);
    }

    public function stats(Request $request, int $id): JsonResponse
    {
        $establishment = $this->access->owned($id, $request->user());
        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $base = Ticket::query()
            ->where('tickets.establishment_id', $establishment->id)
            ->whereBetween('tickets.queue_date', [$validated['from'], $validated['to']]);
        $total = (clone $base)->count();
        $totals = ['created' => $total];

        foreach (self::ALL_STATUSES as $status) {
            $totals[$status] = (clone $base)->where('status', $status)->count();
        }

        $waitMinutes = (clone $base)
            ->whereNotNull('called_at')
            ->get(['created_at', 'called_at'])
            ->map(fn (Ticket $ticket): float => $ticket->created_at->diffInSeconds($ticket->called_at) / 60)
            ->all();
        $serviceMinutes = (clone $base)
            ->where('status', 'completed')
            ->whereNotNull('started_at')
            ->whereNotNull('finished_at')
            ->get(['started_at', 'finished_at'])
            ->map(fn (Ticket $ticket): float => $ticket->started_at->diffInSeconds($ticket->finished_at) / 60)
            ->all();
        $byDay = (clone $base)
            ->where('status', 'completed')
            ->selectRaw('queue_date as date, COUNT(*) as completed')
            ->groupBy('queue_date')
            ->orderBy('queue_date')
            ->get()
            ->map(fn ($row): array => ['date' => $row->date, 'completed' => (int) $row->completed])
            ->all();
        $byService = (clone $base)
            ->join('services', 'services.id', '=', 'tickets.service_id')
            ->where('tickets.establishment_id', $establishment->id)
            ->where('tickets.status', 'completed')
            ->selectRaw('tickets.service_id, services.name, COUNT(*) as completed')
            ->groupBy('tickets.service_id', 'services.name')
            ->orderBy('services.name')
            ->get()
            ->map(fn ($row): array => [
                'service_id' => (int) $row->service_id,
                'name' => $row->name,
                'completed' => (int) $row->completed,
            ])->all();

        return response()->json([
            'data' => [
                'range' => ['from' => $validated['from'], 'to' => $validated['to']],
                'totals' => $totals,
                'avg_wait_min' => $this->average($waitMinutes),
                'avg_service_min' => $this->average($serviceMinutes),
                'by_day' => $byDay,
                'by_service' => $byService,
            ],
        ]);
    }

    private function ticketPage($query, int $perPage, bool $includeClient = false): JsonResponse
    {
        $page = $query->with(['establishment', 'service'])
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return response()->json([
            'data' => $page->getCollection()
                ->map(fn (Ticket $ticket): array => $this->presenter->present($ticket, $includeClient))
                ->all(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    private function dispatchTicketNotification(
        Ticket $ticket,
        string $type,
        int $ttlMinutes,
        string $requestId,
        ?int $position,
    ): void {
        $ticket->loadMissing('establishment');
        $expiresAt = now($ticket->establishment->timezone)
            ->addMinutes($ttlMinutes)
            ->toIso8601String();

        DispatchTicketNotificationJob::dispatch(
            (int) $ticket->id,
            $type,
            $requestId,
            $expiresAt,
            $position,
        )->afterCommit();
    }

    private function authorizedTicket(int $id, object $claims): Ticket
    {
        $ticket = Ticket::query()->with('establishment')->find($id);

        if ($ticket === null) {
            throw new ApiException(404, 'NOT_FOUND', 'Turno no encontrado.');
        }

        if ($claims->role === 'client') {
            if ((string) $ticket->client_user_id !== (string) $claims->sub) {
                throw new ApiException(404, 'NOT_FOUND', 'Turno no encontrado.');
            }
        } elseif ($claims->role === 'admin') {
            if ((string) $ticket->establishment->owner_user_id !== (string) $claims->sub) {
                throw new ApiException(404, 'NOT_FOUND', 'Turno no encontrado.');
            }
        } elseif (
            $claims->role !== 'employee'
            || ! $ticket->establishment->staff()->where('user_id', $claims->sub)->exists()
        ) {
            throw new ApiException(404, 'NOT_FOUND', 'Turno no encontrado.');
        }

        return $ticket;
    }

    private function transition(Ticket $ticket, string $expected, string $next, array $attributes = []): void
    {
        $updated = Ticket::query()
            ->whereKey($ticket->id)
            ->where('status', $expected)
            ->update([
                ...$attributes,
                'status' => $next,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new ApiException(409, 'INVALID_STATE', 'El turno no puede cambiar a ese estado.');
        }
    }

    private function nextNumber(int $establishmentId, string $queueDate): int
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                'INSERT INTO ticket_counters (establishment_id, queue_date, last_number) VALUES (?, ?, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE last_number = LAST_INSERT_ID(last_number + 1)',
                [$establishmentId, $queueDate]
            );

            return (int) DB::selectOne('SELECT LAST_INSERT_ID() AS number')->number;
        }

        $counter = DB::table('ticket_counters')
            ->where('establishment_id', $establishmentId)
            ->where('queue_date', $queueDate)
            ->lockForUpdate()
            ->first();

        if ($counter === null) {
            DB::table('ticket_counters')->insert([
                'establishment_id' => $establishmentId,
                'queue_date' => $queueDate,
                'last_number' => 1,
            ]);

            return 1;
        }

        $nextNumber = (int) $counter->last_number + 1;
        DB::table('ticket_counters')
            ->where('establishment_id', $establishmentId)
            ->where('queue_date', $queueDate)
            ->update(['last_number' => $nextNumber]);

        return $nextNumber;
    }

    private function setLockWaitTimeout(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
        }
    }

    private function expirePreviousTickets(int $clientId): void
    {
        $tickets = Ticket::query()
            ->with('establishment')
            ->where('client_user_id', $clientId)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->get();

        foreach ($tickets as $ticket) {
            $localDate = now($ticket->establishment->timezone)->toDateString();

            if ($ticket->queue_date->format('Y-m-d') < $localDate) {
                Ticket::query()
                    ->whereKey($ticket->id)
                    ->whereIn('status', self::ACTIVE_STATUSES)
                    ->update(['status' => 'expired', 'updated_at' => now()]);
            }
        }
    }

    private function isUniqueViolation(QueryException $exception, string $index): bool
    {
        $message = strtolower($exception->getMessage());

        if (str_contains($message, strtolower($index))) {
            return true;
        }

        return match ($index) {
            'uq_active_client' => str_contains($message, 'tickets.establishment_id, tickets.active_client_key'),
            'uq_active_staff' => str_contains($message, 'tickets.active_staff_key'),
            default => false,
        };
    }

    private function validateDateOrder(array $validated): void
    {
        if (
            isset($validated['from'], $validated['to'])
            && $validated['to'] < $validated['from']
        ) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'El rango de fechas no es válido.', [
                'to' => ['La fecha final debe ser igual o posterior a la fecha inicial.'],
            ]);
        }
    }

    private function average(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values), 1);
    }

    private function code(int|string $number): string
    {
        return str_pad((string) $number, 3, '0', STR_PAD_LEFT);
    }
}
