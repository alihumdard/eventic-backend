<?php

namespace App\Services;

use App\Mail\SalesAlert;
use App\Models\Event;
use App\Models\Order;
use App\Models\User;
use App\Notifications\InAppNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Section 8 "Notifications": sales alerts to organizers.
 * - every online sale: an in-app notice (box office sales are made by the organizer's own staff);
 * - 50 %, 80 % and 100 % of the event sold, and a category sold out: in-app notice plus an e-mail
 *   when the organizer keeps "sales alerts" on (profile preferences).
 * Each milestone is sent once per event: the ones already sent sit in events.settings.alerts.
 */
class SalesAlerts
{
    public const MILESTONES = [50, 80, 100];

    /** Called once an order's tickets are issued (after the commit). Never throws. */
    public function orderIssued(Order $order): void
    {
        try {
            $this->handle($order);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function handle(Order $order): void
    {
        $order->loadMissing('event.organizer.user', 'tickets');
        $event = $order->event;
        $user = $event?->organizer?->user;
        if (! $user || $user->status !== 'active') {
            return;
        }
        $titles = ['event_fr' => $event->title('fr'), 'event_en' => $event->title('en')];

        if ($order->channel === 'online') {
            $user->notify(new InAppNotice('sales', 'sale_new', $titles + [
                'count' => $order->tickets->count(),
                'amount' => self::fcfa((int) $order->subtotal),
                'ref' => $order->reference,
            ], '/organizer/orders?q='.$order->reference));
        }

        foreach ($this->newMilestones($event->id) as $alert) {
            $params = $titles + $alert['params'];
            $user->notify(new InAppNotice('sales', $alert['key'], $params, '/organizer/events'));
            if ($user->notificationPrefs()['sales_alerts'] && $user->email) {
                Mail::to($user->email)->queue(new SalesAlert($event, $alert['key'], $params, $user->locale));
            }
        }
    }

    /**
     * Milestones reached and not sent yet, marked as sent under a row lock so two orders paid at the
     * same moment do not both send them. When several are crossed at once only the highest is sent.
     *
     * @return list<array{key: string, params: array}>
     */
    private function newMilestones(int $eventId): array
    {
        return DB::transaction(function () use ($eventId) {
            $event = Event::whereKey($eventId)->lockForUpdate()->with('ticketCategories')->first();
            $cats = $event->ticketCategories->where('quota', '>', 0);
            $capacity = (int) $cats->sum('quota');
            if ($capacity === 0) {
                return [];
            }
            $sold = (int) $cats->sum('sold');
            $settings = $event->settings ?? [];
            $sent = $settings['alerts'] ?? ['milestones' => [], 'categories' => []];
            $out = [];

            $reached = array_values(array_filter(self::MILESTONES, fn ($m) => $sold * 100 >= $m * $capacity && ! in_array($m, $sent['milestones'] ?? [], true)));
            if ($reached) {
                $top = max($reached);
                $sent['milestones'] = array_values(array_unique(array_merge($sent['milestones'] ?? [], $reached)));
                $out[] = $top === 100
                    ? ['key' => 'sold_out', 'params' => ['sold' => $sold]]
                    : ['key' => 'sales_milestone', 'params' => ['pct' => $top, 'sold' => $sold, 'capacity' => $capacity]];
            }

            foreach ($cats as $c) {
                if ($c->sold >= $c->quota && ! in_array($c->id, $sent['categories'] ?? [], true)) {
                    $sent['categories'][] = $c->id;
                    // A category that fills the last seats is already told by "sold out".
                    if (! in_array(100, $reached, true)) {
                        $out[] = ['key' => 'category_sold_out', 'params' => ['category' => $c->name, 'quota' => (int) $c->quota]];
                    }
                }
            }

            if ($out || $reached) {
                $settings['alerts'] = $sent;
                $event->forceFill(['settings' => $settings])->save();
            }

            return $out;
        });
    }

    public static function fcfa(int $n): string
    {
        return number_format($n, 0, ',', ' ').' FCFA';
    }
}
