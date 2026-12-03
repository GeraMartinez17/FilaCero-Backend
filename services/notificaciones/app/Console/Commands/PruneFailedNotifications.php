<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneFailedNotifications extends Command
{
    protected $signature = 'notifications:prune-failed';

    protected $description = 'Elimina registros de failed_jobs con más de 30 días.';

    public function handle(): int
    {
        $deleted = DB::table('failed_jobs')
            ->where('failed_at', '<', now()->subDays(30))
            ->delete();

        $this->info("Se eliminaron {$deleted} trabajos fallidos antiguos.");

        return self::SUCCESS;
    }
}
