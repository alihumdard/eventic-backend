<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Screen 31 (section 6, Reporting): sales by channel and box office, revenue and attendance over a
 * period, for the JSON page and the CSV and PDF exports. Only paid orders count. Days are Niger days.
 */
class OrganizerReport
{
    public const TZ = 'Africa/Niamey';

    public readonly CarbonImmutable $from;

    public readonly CarbonImmutable $to;

    public function __construct(
        public readonly Organizer $organizer,
        ?string $from = null,
        ?string $to = null,
        public readonly ?int $eventId = null,
    ) {
        $today = CarbonImmutable::now(self::TZ)->startOfDay();
        $end = $this->date($to) ?? $today;
        $start = $this->date($from) ?? $end->subDays(29);
        if ($start->gt($end)) {
            [$start, $end] = [$end, $start];
        }
        // At most one year per report.
        $this->from = $start->lt($end->subDays(365)) ? $end->subDays(365) : $start;
        $this->to = $end;
    }

    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    /** day up to two months, month beyond. */
    public function granularity(): string
    {
        return $this->days() <= 62 ? 'day' : 'month';
    }

    public function data(): array
    {
        $current = $this->totals($this->from, $this->to);
        $prevTo = $this->from->subDay();
        $previous = $this->totals($prevTo->subDays($this->days() - 1), $prevTo);
        $change = fn (string $k) => $previous[$k] > 0 ? round(($current[$k] - $previous[$k]) / $previous[$k] * 100, 1) : null;

        $events = $this->events();
        $series = $this->series();
        $best = collect($series)->sortByDesc('revenue')->first();
        // Attendance only for events whose doors have opened, or it would count future events as no-shows.
        $started = collect($events)->whereNotNull('attendance');
        $issued = $started->sum('tickets');

        return [
            'period' => ['from' => $this->from->toDateString(), 'to' => $this->to->toDateString(), 'days' => $this->days(), 'granularity' => $this->granularity()],
            'stats' => $current + ['change' => [
                'orders' => $change('orders'),
                'tickets' => $change('tickets'),
                'revenue' => $change('revenue'),
                'net' => $change('net'),
            ]],
            'series' => $series,
            'categories' => $this->categories(),
            'channels' => $this->channels(),
            'payments' => $this->payments(),
            'events' => $events,
            'insights' => [
                'average_order' => $current['orders'] ? intdiv($current['revenue'], $current['orders']) : null,
                'attendance_rate' => $issued ? round($started->sum('checked_in') / $issued * 100, 1) : null,
                'best_period' => $best && $best['revenue'] > 0 ? $best : null,
                'top_event' => collect($events)->sortByDesc('revenue')->first(fn ($e) => $e['revenue'] > 0),
            ],
            'commission_rate' => $this->organizer->effectiveCommissionRate(),
        ];
    }

    // ---------------------------------------------------------------------

    private function date(?string $value): ?CarbonImmutable
    {
        if (! $value || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value, self::TZ)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Start and end of the Niger days, in the app timezone the database stores. */
    private function bounds(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tz = config('app.timezone');

        return [$from->startOfDay()->setTimezone($tz), $to->endOfDay()->setTimezone($tz)];
    }

    private function eventIds()
    {
        $q = $this->organizer->events()->select('id');

        return $this->eventId ? $q->whereKey($this->eventId) : $q;
    }

    private function paid(?CarbonImmutable $from = null, ?CarbonImmutable $to = null)
    {
        return Order::whereIn('orders.event_id', $this->eventIds())->where('orders.status', 'paid')
            ->whereBetween('orders.paid_at', $this->bounds($from ?? $this->from, $to ?? $this->to));
    }

    private function totals(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $o = $this->paid($from, $to)->toBase()
            ->selectRaw('COUNT(*) as orders, COALESCE(SUM(subtotal), 0) as revenue, COALESCE(SUM(commission_amount), 0) as commission')
            ->first();
        $t = DB::table('tickets')->whereIn('order_id', $this->paid($from, $to)->select('orders.id'))
            ->where('status', '!=', 'void')
            ->selectRaw("COUNT(*) as tickets, SUM(CASE WHEN status = 'used' THEN 1 ELSE 0 END) as checked_in")
            ->first();

        return [
            'orders' => (int) $o->orders,
            'tickets' => (int) $t->tickets,
            'checked_in' => (int) $t->checked_in,
            'revenue' => (int) $o->revenue,
            'commission' => (int) $o->commission,
            'net' => (int) $o->revenue - (int) $o->commission,
        ];
    }

    private function series(): array
    {
        $month = $this->granularity() === 'month';
        $buckets = [];
        for ($d = $this->from; $d->lte($this->to); $d = $month ? $d->startOfMonth()->addMonth() : $d->addDay()) {
            $key = $d->format($month ? 'Y-m' : 'Y-m-d');
            $buckets[$key] = ['date' => $key, 'revenue' => 0, 'net' => 0, 'orders' => 0, 'tickets' => 0];
        }
        $orders = $this->paid()->withSum('items as qty', 'quantity')->get(['id', 'paid_at', 'subtotal', 'commission_amount']);
        foreach ($orders as $o) {
            $key = $o->paid_at->setTimezone(self::TZ)->format($month ? 'Y-m' : 'Y-m-d');
            if (! isset($buckets[$key])) {
                continue;
            }
            $buckets[$key]['revenue'] += $o->subtotal;
            $buckets[$key]['net'] += $o->subtotal - $o->commission_amount;
            $buckets[$key]['orders']++;
            $buckets[$key]['tickets'] += (int) $o->qty;
        }

        return array_values($buckets);
    }

    /** Tickets per category name (same name across events adds up). */
    private function categories(): array
    {
        $rows = DB::table('order_items')
            ->join('ticket_categories', 'ticket_categories.id', '=', 'order_items.ticket_category_id')
            ->whereIn('order_items.order_id', $this->paid()->select('orders.id'))
            ->groupBy('ticket_categories.name')
            ->selectRaw('ticket_categories.name as name, SUM(order_items.quantity) as tickets, SUM(order_items.line_total) as revenue')
            ->orderByDesc('tickets')
            ->get();

        $top = $rows->take(4)->map(fn ($r) => ['name' => $r->name, 'tickets' => (int) $r->tickets, 'revenue' => (int) $r->revenue])->values()->all();
        $rest = $rows->slice(4);
        if ($rest->isNotEmpty()) {
            $top[] = ['name' => null, 'tickets' => (int) $rest->sum('tickets'), 'revenue' => (int) $rest->sum('revenue')];
        }

        return $top;
    }

    /** Online vs box office (POS). */
    private function channels(): array
    {
        $rows = $this->paid()->withSum('items as qty', 'quantity')->get(['id', 'channel', 'subtotal'])->groupBy('channel');
        $out = [];
        foreach (['online', 'pos'] as $c) {
            $list = $rows->get($c, collect());
            $out[$c] = ['orders' => $list->count(), 'tickets' => (int) $list->sum('qty'), 'revenue' => (int) $list->sum('subtotal')];
        }

        return $out;
    }

    /** Successful payments per provider (wave, airtel, nita, amana, cash…). */
    private function payments(): array
    {
        return DB::table('payments')
            ->whereIn('order_id', $this->paid()->select('orders.id'))
            ->where('status', 'success')
            ->groupBy('provider')
            ->selectRaw('provider, COUNT(*) as count, SUM(amount) as amount')
            ->orderByDesc('amount')
            ->get()
            ->map(fn ($r) => ['provider' => $r->provider, 'count' => (int) $r->count, 'amount' => (int) $r->amount])
            ->all();
    }

    private function events(): array
    {
        $ids = $this->paid()->select('orders.id');
        $sales = $this->paid()->toBase()->groupBy('event_id')
            ->selectRaw('event_id, COUNT(*) as orders, SUM(subtotal) as revenue, SUM(commission_amount) as commission')
            ->get()->keyBy('event_id');
        $tickets = DB::table('tickets')->whereIn('order_id', $ids)->where('status', '!=', 'void')->groupBy('event_id')
            ->selectRaw("event_id, COUNT(*) as tickets, SUM(CASE WHEN status = 'used' THEN 1 ELSE 0 END) as checked_in")
            ->get()->keyBy('event_id');

        $query = $this->organizer->events()->withSum('ticketCategories as capacity', 'quota')->withSum('ticketCategories as sold', 'sold');
        if ($this->eventId) {
            $query->whereKey($this->eventId);
        }

        return $query->get()
            ->map(function (Event $e) use ($sales, $tickets) {
                $s = $sales->get($e->id);
                $t = $tickets->get($e->id);
                $issued = (int) ($t->tickets ?? 0);
                $started = $e->starts_at && $e->starts_at->isPast();

                return [
                    'id' => $e->id,
                    'title' => $e->title(),
                    'category' => $e->category,
                    'poster_url' => $e->poster_path ? Storage::disk('public')->url($e->poster_path) : null,
                    'starts_at' => $e->starts_at?->toIso8601String(),
                    'status' => $e->status,
                    'capacity' => (int) $e->capacity,
                    'sold_total' => (int) $e->sold,
                    'orders' => (int) ($s->orders ?? 0),
                    'tickets' => $issued,
                    'revenue' => (int) ($s->revenue ?? 0),
                    'net' => (int) ($s->revenue ?? 0) - (int) ($s->commission ?? 0),
                    'checked_in' => (int) ($t->checked_in ?? 0),
                    // Only meaningful once the doors have opened.
                    'attendance' => $started && $issued ? round(($t->checked_in ?? 0) / $issued * 100, 1) : null,
                ];
            })
            ->sortBy([['revenue', 'desc'], ['starts_at', 'asc']])
            ->values()
            ->all();
    }
}
