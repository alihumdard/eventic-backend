<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Payout;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * N1: super admin dashboard. Platform-wide sales, commission and active events over a period
 * (7, 30, 90 or 365 days), compared with the period before.
 */
class AdminDashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $days = in_array((int) $request->query('days'), [7, 30, 90, 365], true) ? (int) $request->query('days') : 30;
        $tz = 'Africa/Niamey';
        $to = CarbonImmutable::now($tz)->endOfDay();
        $from = $to->subDays($days - 1)->startOfDay();
        $prevFrom = $from->subDays($days);
        $prevTo = $from->subSecond();

        $totals = fn ($a, $b) => Order::where('status', 'paid')->whereBetween('paid_at', [$a, $b])
            ->selectRaw('COUNT(*) as orders, COALESCE(SUM(subtotal),0) as gross, COALESCE(SUM(commission_amount),0) as commission')->first();
        $tickets = fn ($a, $b) => (int) DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', 'paid')->whereBetween('orders.paid_at', [$a, $b])->sum('order_items.quantity');
        $now = $totals($from, $to);
        $prev = $totals($prevFrom, $prevTo);
        $change = fn ($a, $b) => $b > 0 ? round(($a - $b) / $b * 100, 1) : null;

        // Daily (or monthly for a year) series of sales and commission.
        $monthly = $days > 90;
        $fmt = $monthly ? '%Y-%m' : '%Y-%m-%d';
        $rows = Order::where('status', 'paid')->whereBetween('paid_at', [$from, $to])
            ->selectRaw("DATE_FORMAT(paid_at, '$fmt') as k, SUM(subtotal) as gross, SUM(commission_amount) as commission, COUNT(*) as orders")
            ->groupBy('k')->get()->keyBy('k');
        $series = [];
        for ($d = $from; $d <= $to; $d = $monthly ? $d->addMonth()->startOfMonth() : $d->addDay()) {
            $k = $d->format($monthly ? 'Y-m' : 'Y-m-d');
            $series[$k] = ['date' => $k, 'gross' => (int) ($rows[$k]->gross ?? 0), 'commission' => (int) ($rows[$k]->commission ?? 0), 'orders' => (int) ($rows[$k]->orders ?? 0)];
        }

        $providers = DB::table('payments')->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('payments.status', 'success')->where('orders.status', 'paid')->whereBetween('orders.paid_at', [$from, $to])
            ->selectRaw('payments.provider as provider, COUNT(*) as count, SUM(payments.amount) as amount')
            ->groupBy('payments.provider')->orderByDesc('amount')->get()
            ->map(fn ($r) => ['provider' => $r->provider, 'count' => (int) $r->count, 'amount' => (int) $r->amount]);

        $topEvents = Event::query()
            ->join('orders', fn ($j) => $j->on('orders.event_id', '=', 'events.id')->where('orders.status', 'paid')->whereBetween('orders.paid_at', [$from, $to]))
            ->leftJoin('organizers', 'organizers.id', '=', 'events.organizer_id')
            ->groupBy('events.id', 'events.title_fr', 'events.title_en', 'events.starts_at', 'organizers.name')
            ->selectRaw('events.id, events.title_fr, events.title_en, events.starts_at, organizers.name as organizer, SUM(orders.subtotal) as gross, SUM(orders.commission_amount) as commission, COUNT(orders.id) as orders')
            ->orderByDesc('gross')->limit(5)->get()
            ->map(fn ($e) => [
                'id' => $e->id,
                'title' => app()->getLocale() === 'en' && $e->title_en ? $e->title_en : $e->title_fr,
                'organizer' => $e->organizer,
                'starts_at' => $e->starts_at ? CarbonImmutable::parse($e->starts_at)->toIso8601String() : null,
                'gross' => (int) $e->gross,
                'commission' => (int) $e->commission,
                'orders' => (int) $e->orders,
            ]);

        $topOrganizers = Organizer::query()
            ->join('events', 'events.organizer_id', '=', 'organizers.id')
            ->join('orders', fn ($j) => $j->on('orders.event_id', '=', 'events.id')->where('orders.status', 'paid')->whereBetween('orders.paid_at', [$from, $to]))
            ->groupBy('organizers.id', 'organizers.name')
            ->selectRaw('organizers.id, organizers.name, SUM(orders.subtotal) as gross, SUM(orders.commission_amount) as commission')
            ->orderByDesc('gross')->limit(5)->get()
            ->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'gross' => (int) $o->gross, 'commission' => (int) $o->commission]);

        $recent = Order::with('event:id,title_fr,title_en')->where('status', 'paid')->latest('paid_at')->limit(6)->get()
            ->map(fn (Order $o) => [
                'reference' => $o->reference,
                'event' => $o->event?->title(),
                'buyer' => $o->buyer_name,
                'channel' => $o->channel,
                'total' => (int) $o->total,
                'commission' => (int) $o->commission_amount,
                'paid_at' => $o->paid_at?->toIso8601String(),
            ]);

        return response()->json([
            'period' => ['days' => $days, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'granularity' => $monthly ? 'month' : 'day'],
            'totals' => [
                'gross' => (int) $now->gross,
                'commission' => (int) $now->commission,
                'orders' => (int) $now->orders,
                'tickets' => $tickets($from, $to),
                'change' => [
                    'gross' => $change((int) $now->gross, (int) $prev->gross),
                    'commission' => $change((int) $now->commission, (int) $prev->commission),
                    'orders' => $change((int) $now->orders, (int) $prev->orders),
                ],
            ],
            'platform' => [
                'active_events' => Event::listed()->count(),
                'organizers' => Organizer::where('status', 'verified')->count(),
                'organizers_pending' => Organizer::where('status', 'pending')->count(),
                'payouts_requested' => Payout::where('status', 'requested')->count(),
                'payouts_to_pay' => (int) Payout::whereIn('status', ['requested', 'approved'])->sum('amount'),
                'balances' => (int) DB::table('ledger_entries as l')
                    ->whereRaw('l.id = (select max(id) from ledger_entries where organizer_id = l.organizer_id)')->sum('l.balance_after'),
            ],
            'series' => array_values($series),
            'providers' => $providers,
            'top_events' => $topEvents,
            'top_organizers' => $topOrganizers,
            'recent' => $recent,
        ]);
    }
}
