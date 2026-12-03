<?php

namespace App\Jobs;

use App\Models\Ticket;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;

class DispatchTicketNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 10;

    public array $backoff = [10, 30, 120, 600, 1800];

    public int $timeout = 10;

    public function __construct(
        public readonly int $ticketId,
        public readonly string $type,
        public readonly string $requestId,
        public readonly string $expiresAt,
        public readonly ?int $position = null,
    ) {
        $this->onQueue('avisos');
    }

    public function handle(): void
    {
        $ticket = Ticket::query()->with('establishment')->findOrFail($this->ticketId);

        if ($this->type === 'ticket_near' && $ticket->status !== 'waiting') {
            return;
        }

        $response = Http::acceptJson()
            ->withHeaders([
                'X-Internal-Key' => (string) config('services.filacero_notifications.internal_key'),
                'X-Service-Name' => 'turnos',
                'X-Parent-Request-Id' => $this->requestId,
            ])
            ->connectTimeout(1)
            ->timeout(5)
            ->post(rtrim((string) config('services.filacero_notifications.base_url'), '/').'/internal/notifications', [
                'ticket_id' => (int) $ticket->id,
                'user_id' => (int) $ticket->client_user_id,
                'type' => $this->type,
                'recipient_email' => $ticket->client_email,
                'recipient_name' => $ticket->client_name,
                'data' => [
                    'establishment_name' => $ticket->establishment->name,
                    'code' => str_pad((string) $ticket->number, 3, '0', STR_PAD_LEFT),
                    'position' => $this->position,
                ],
                'expires_at' => $this->expiresAt,
            ]);

        $response->throw();
    }
}
