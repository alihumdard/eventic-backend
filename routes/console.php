<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Releases checkout holds whose 10 minutes are over (section 8.1). Runs with `php artisan schedule:work`.
Artisan::command('reservations:expire', function (App\Services\Ticketing $ticketing) {
    $this->info($ticketing->expireReservations().' reservation(s) expired.');
})->purpose('Release expired ticket reservations');

Illuminate\Support\Facades\Schedule::command('reservations:expire')->everyMinute()->withoutOverlapping();
