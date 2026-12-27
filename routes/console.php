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

// Day-before reminders (screen 19): an in-app notice for each paid booking of an event that starts
// tomorrow, when the organizer left reminders on and the buyer keeps "event updates" on. Sent once.
Artisan::command('events:remind', function () {
    $tomorrow = now()->addDay();
    $sent = 0;
    App\Models\Order::query()
        ->where('status', 'paid')
        ->whereHas('event', fn ($e) => $e->where('status', 'published')->whereDate('starts_at', $tomorrow->toDateString()))
        ->with('event')
        ->each(function (App\Models\Order $order) use (&$sent) {
            $event = $order->event;
            $user = $order->accountHolder();
            if (! $user || ! ($event->settings['reminders_enabled'] ?? true) || ! $user->notificationPrefs()['event_updates']) {
                return;
            }
            $already = $user->notifications()
                ->where('data', 'like', '%"key":"event_reminder"%')
                ->where('data', 'like', '%"ref":"'.$order->reference.'"%')
                ->exists();
            if ($already) {
                return;
            }
            $user->notify(new App\Notifications\InAppNotice('event', 'event_reminder', [
                'event_fr' => $event->title('fr'),
                'event_en' => $event->title('en'),
                'time' => $event->starts_at->format('H:i'),
                'venue' => $event->venue_name,
                'ref' => $order->reference,
            ], '/orders/'.$order->reference.'/success?key='.$order->accessKey()));
            $sent++;
        });
    $this->info("$sent reminder(s) sent.");
})->purpose('Remind buyers of the events they booked for tomorrow');

Illuminate\Support\Facades\Schedule::command('events:remind')->dailyAt('09:00')->withoutOverlapping();
