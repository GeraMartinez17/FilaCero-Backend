<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneTicketData extends Command
{
    protected $signature = 'tickets:prune-counters';

    protected $description = 'Prune old ticket counters and failed queue jobs.';

    public function handle(): int
    {
        $counterCutoff = now()->subDays(90)->toDateString();
        $failedJobCutoff = now()->subDays(30);
        $counters = DB::table('ticket_counters')->where('queue_date', '<', $counterCutoff)->delete();
        $failedJobs = DB::table('failed_jobs')->where('failed_at', '<', $failedJobCutoff)->delete();

        $this->info("Pruned {$counters} counter(s) and {$failedJobs} failed job(s).");

        return self::SUCCESS;
    }
}
