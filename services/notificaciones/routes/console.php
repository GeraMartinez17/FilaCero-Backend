<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('notifications:prune-failed')->dailyAt('03:00')->withoutOverlapping();
