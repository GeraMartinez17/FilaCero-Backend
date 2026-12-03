<?php

namespace App\Support;

use App\Models\Ticket;
use Carbon\CarbonInterface;

class TicketPresenter
{
    public function __construct(private readonly TicketPosition $position) {}

    public function present(Ticket $ticket, bool $includeClient = false, bool $includePosition = true): array
    {
        $ticket->loadMissing(['establishment', 'service']);
        $timezone = $ticket->establishment->timezone;

        $data = [
            'id' => (int) $ticket->id,
            'number' => (int) $ticket->number,
            'code' => str_pad((string) $ticket->number, 3, '0', STR_PAD_LEFT),
            'status' => $ticket->status,
            'queue_date' => $ticket->queue_date->format('Y-m-d'),
            'establishment' => [
                'id' => (int) $ticket->establishment_id,
                'name' => $ticket->establishment->name,
            ],
            'service' => [
                'id' => (int) $ticket->service_id,
                'name' => $ticket->service->name,
                'avg_duration_min' => (int) $ticket->service->avg_duration_min,
            ],
            'created_at' => $this->localDate($ticket->created_at, $timezone),
            'called_at' => $this->localDate($ticket->called_at, $timezone),
            'started_at' => $this->localDate($ticket->started_at, $timezone),
            'finished_at' => $this->localDate($ticket->finished_at, $timezone),
            'cancelled_at' => $this->localDate($ticket->cancelled_at, $timezone),
            'attended_by_user_id' => $ticket->attended_by_user_id === null ? null : (int) $ticket->attended_by_user_id,
            'attended_by_name' => $ticket->attended_by_name,
        ];

        if ($includeClient) {
            $data['client_name'] = $ticket->client_name;
        }

        return $includePosition
            ? array_merge($data, $this->position->calculate($ticket))
            : $data;
    }

    private function localDate(?CarbonInterface $date, string $timezone): ?string
    {
        return $date?->copy()->setTimezone($timezone)->toIso8601String();
    }
}
