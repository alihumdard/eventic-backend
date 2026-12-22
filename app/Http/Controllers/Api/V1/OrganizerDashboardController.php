<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Screen 21: the organizer's dashboard. Every figure comes from the organizer's own
 * events and paid orders (FCFA integers); nothing is estimated or invented.
 */
class OrganizerDashboardController extends Controller
{
    private const PERIODS = [7, 30, 90];

    public function show(Request $request): JsonResponse
    {
        $organizer = $request->user()->organizer;
        abort_if(! $organizer, 404);

        $days = in_array((int) $request->query('days'), self::PERIODS, true) ? (int) $request->query('days') : 30;
        $locale = app()->getLocale();
        $eventIds = $organizer->events()->pluck('id');

        $paid = Order::whereIn('event_id', $eventIds)->where('status', 'paid');

        $gross = (int) (clone $paid)->sum('subtotal');
        $commission = (int) (clone $paid)->sum('commission_amount');
        $tickets = (int) DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.event_id', $eventIds)
            ->where('orders.status', 'paid')
            ->sum('order_items.quantity');

        // Daily sales over the chosen period (Africa/Niamey days), zero-filled.
        $from = Carbon::today()->subDays($days - 1);
        $byDay = (clone $paid)->where('paid_at', '>=', $from)
            ->selectRaw('DATE(paid_at) as day, SUM(subtotal) as revenue, COUNT(*) as orders')
            ->groupBy('day')->get()->keyBy('day');
        $series = [];
        for ($d = $from->copy(); $d->lte(Carbon::today()); $d->addDay()) {
            $row = $byDay->get($d->toDateString());
            $series[] = ['date' => $d->toDateString(), 'revenue' => (int) ($row->revenue ?? 0), 'orders' => (int) ($row->orders ?? 0)];
        }

        // Same-length period just before, to show the change in %.
        $previous = (int) (clone $paid)->whereBetween('paid_at', [$from->copy()->subDays($days), $from])->sum('subtotal');
        $current = array_sum(array_column($series, 'revenue'));

        $recentEvents = $organizer->events()
            ->withCount(['orders as paid_orders_count' => fn ($q) => $q->where('status', 'paid')])
            ->orderByRaw('starts_at < ? asc', [now()])   // upcoming first
            ->orderBy('starts_at')
            ->limit(4)->get()
            ->map(fn (Event $e) => [
                'id' => $e->id,
                'slug' => $e->slug,
                'title' => $e->title($locale),
                'starts_at' => $e->starts_at?->toIso8601String(),
                'venue' => $e->venue_name,
                'city' => $e->city,
                'category' => $e->category,
                'status' => $this->displayStatus($e),
                'poster_url' => $e->poster_path ? Storage::disk('public')->url($e->poster_path) : null,
            ]);

        $recentOrders = (clone $paid)->with('event:id,title_fr,title_en')
            ->withSum('items as tickets', 'quantity')
            ->latest('paid_at')->limit(5)->get()
            ->map(fn (Order $o) => [
                'reference' => $o->reference,
                'buyer' => $o->buyer_name,
                'event' => $o->event?->title($locale),
                'tickets' => (int) $o->tickets,
                'total' => (int) $o->total,
                'channel' => $o->channel,
                'paid_at' => $o->paid_at?->toIso8601String(),
            ]);

        return response()->json([
            'organizer' => [
                'name' => $organizer->name,
                'status' => $organizer->status,
                'commission_rate' => $organizer->effectiveCommissionRate(),
            ],
            'stats' => [
                'events' => $eventIds->count(),
                'tickets_sold' => $tickets,
                'gross_revenue' => $gross,
                'net_earnings' => $gross - $commission,
                'balance' => $organizer->balance(),
            ],
            'sales' => [
                'days' => $days,
                'total' => $current,
                'change' => $previous > 0 ? round(($current - $previous) / $previous * 100, 1) : null,
                'series' => $series,
            ],
            'recent_events' => $recentEvents,
            'recent_orders' => $recentOrders,
        ]);
    }

    /** draft | live (published, on sale or running) | upcoming (published, not yet on sale) | ended | cancelled */
    private function displayStatus(Event $e): string
    {
        if (in_array($e->status, ['draft', 'cancelled', 'ended'], true)) {
            return $e->status;
        }
        if ($e->starts_at && $e->starts_at->isPast() && (! $e->ends_at || $e->ends_at->isPast())) {
            return 'ended';
        }

        return $e->isOnSale() ? 'live' : 'upcoming';
    }
}
