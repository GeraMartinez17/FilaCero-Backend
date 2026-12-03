<?php

namespace App\Console\Commands;

use App\Models\Establishment;
use App\Models\Ticket;
use Illuminate\Console\Command;

class ExpireDailyTickets extends Command
{
    protected $signature = 'tickets:expire-daily';

    protected $description = 'Expire active tickets from previous local queue dates.';

    public function handle(): int
    {
        $expired = 0;

        Establishment::query()->select(['id', 'timezone'])->chunkById(100, function ($establishments) use (&$expired): void {
            foreach ($establishments as $establishment) {
                $localDate = now($establishment->timezone)->toDateString();
                $expired += Ticket::query()
                    ->where('establishment_id', $establishment->id)
                    ->where('queue_date', '<', $localDate)
                    ->whereIn('status', ['waiting', 'called', 'in_service'])
                    ->update([
                        'status' => 'expired',
                        'updated_at' => now(),
                    ]);
            }
        });

        $this->info("Expired {$expired} ticket(s).");

        return self::SUCCESS;
    }
}
