<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Due agent schedules — skipped when agent-schedules-enabled=0 inside the command.
Schedule::command('agents:run-schedules')->everyMinute()->withoutOverlapping();
