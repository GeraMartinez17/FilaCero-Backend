<?php

namespace App\Support;

use App\Models\Ticket;
use Illuminate\Support\Facades\DB;

class TicketPosition
{
    public function calculate(Ticket $ticket): array
    {
        if ($ticket->status === 'waiting') {
            $ahead = Ticket::query()
                ->where('establishment_id', $ticket->establishment_id)
                ->where('queue_date', $ticket->queue_date->format('Y-m-d'))
                ->where('status', 'waiting')
                ->where('number', '<', $ticket->number);

            $peopleAhead = (clone $ahead)->count();
            $estimatedWait = DB::table('tickets')
                ->join('services', 'services.id', '=', 'tickets.service_id')
                ->where('tickets.establishment_id', $ticket->establishment_id)
                ->where('tickets.queue_date', $ticket->queue_date->format('Y-m-d'))
                ->where('tickets.status', 'waiting')
                ->where('tickets.number', '<', $ticket->number)
                ->sum('services.avg_duration_min');

            return [
                'position' => $peopleAhead + 1,
                'people_ahead' => $peopleAhead,
                'estimated_wait_min' => (int) $estimatedWait,
            ];
        }

        if (in_array($ticket->status, ['called', 'in_service'], true)) {
            return ['position' => 0, 'people_ahead' => 0, 'estimated_wait_min' => 0];
        }

        return ['position' => null, 'people_ahead' => null, 'estimated_wait_min' => null];
    }
}
