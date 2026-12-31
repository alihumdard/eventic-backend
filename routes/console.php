<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Releases checkout holds whose 10 minutes are over (section 8.1). Runs with `php artisan schedule:work`.
// Pending payments are polled first, so a payment approved at the last second still issues its tickets.
Artisan::command('reservations:expire', function (App\Services\Ticketing $ticketing, App\Payments\PaymentGateway $gateway) {
    $gateway->pollPending();
    $this->info($ticketing->expireReservations().' reservation(s) expired.');
})->purpose('Release expired ticket reservations');

// Payment fallback (section 9): ask the provider about pending payments whose callback is late.
Artisan::command('payments:poll', function (App\Payments\PaymentGateway $gateway) {
    $this->info($gateway->pollPending().' pending payment(s) checked.');
})->purpose('Poll providers for pending payments');

Illuminate\Support\Facades\Schedule::command('payments:poll')->everyMinute()->withoutOverlapping();

// Daily reconciliation report per provider (section 9), for yesterday by default (Africa/Niamey).
Artisan::command('payments:reconcile {date? : YYYY-MM-DD, default yesterday} {--provider= : one provider only}', function (App\Payments\PaymentGateway $gateway) {
    $day = $this->argument('date')
        ? Carbon\CarbonImmutable::parse($this->argument('date'), 'Africa/Niamey')
        : Carbon\CarbonImmutable::now('Africa/Niamey')->subDay();
    $rows = [];
    foreach ($this->option('provider') ? [$this->option('provider')] : config('eventic.payment_providers') as $key) {
        $r = $gateway->reconcile($key, $day);
        $rows[] = [$key, $r->date->toDateString(), $r->payments_count, $r->success_count, $r->success_total, $r->checked_count, $r->status, count($r->mismatches ?? [])];
    }
    $this->table(['provider', 'date', 'payments', 'success', 'total FCFA', 'checked', 'status', 'issues'], $rows);
})->purpose('Check yesterday\'s payments against each provider');

Illuminate\Support\Facades\Schedule::command('payments:reconcile')->dailyAt('06:00')->timezone('Africa/Niamey')->withoutOverlapping();

// Which providers are connected (credentials set) and which mode is on.
Artisan::command('payments:providers', function (App\Payments\PaymentGateway $gateway) {
    $this->line('Mode: '.(config('eventic.payments_sandbox') ? 'SANDBOX (simulated, no money moves)' : 'live'));
    $this->table(['provider', 'connected'], collect($gateway->availability())->map(fn ($ok, $k) => [$k, $ok ? 'yes' : 'no'])->values()->all());
})->purpose('Show the payment providers and whether they are connected');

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
