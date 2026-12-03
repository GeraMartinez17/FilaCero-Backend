<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('tickets:expire-daily')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('tickets:prune-counters')->dailyAt('02:00')->withoutOverlapping();
