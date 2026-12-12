<?php

use App\Services\SupplierPickupPoller;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('log2:supplier-pickups:poll')
    ->cron(config('services.log2.supplier_pickups.poll_interval_seconds') === 120 ? '1-59/2 * * * *' : '* * * * *')
    ->timezone('UTC')
    ->when(SupplierPickupPoller::due(...))
    ->onOneServer();

Schedule::command('fleet:maintenance-reminders')
    ->dailyAt((string) config('fleet_health.maintenance.reminder_time', '06:00'))
    ->timezone((string) config('app.timezone'))
    ->withoutOverlapping()
    ->onOneServer();

// Work folders are local to each server, so every server prunes its own; a lock file in the
// work path keeps two runs on one server apart.
Schedule::command('fleet:secure-pdf:prune-orphans')
    ->hourlyAt(17);
