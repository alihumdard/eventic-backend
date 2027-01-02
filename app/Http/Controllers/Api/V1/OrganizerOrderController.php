<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Payment;
use App\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Screen 28: bookings and orders of the organizer's events (section 10: /organizer/orders, filter and
 * export). Online and box office orders alike. Revenue = subtotal of paid orders (the organizer's
 * sales before the 3% commission), the same figure as the dashboard and My events.
 */
class OrganizerOrderController extends Controller
{
    /** Shown as "cancelled": the order will never be paid. */
    private const CLOSED = ['cancelled', 'expired', 'failed'];

    /** GET /organizer/orders?event=&category=&status=&channel=&from=&to=&q=&page= */
    public function index(Request $request): JsonResponse
    {
        $organizer = $this->organizer($request);
        $base = $this->filtered($request, $organizer, withStatus: false);

        $stats = (clone $base)->toBase()->selectRaw("
            COUNT(*) as total,
            SUM(status = 'paid') as paid,
            SUM(status = 'pending') as pending,
            SUM(status IN ('cancelled','expired','failed')) as cancelled,
            COALESCE(SUM(CASE WHEN status = 'paid' THEN subtotal END), 0) as revenue,
            COALESCE(SUM(CASE WHEN status = 'paid' THEN commission_amount END), 0) as commission
        ")->first();

        $orders = $this->applyStatus($base, $request->query('status'))
            ->with(['event:id,title_fr,title_en,poster_path,category', 'items.ticketCategory:id,name'])
            ->latest('id')
            ->paginate(10);

        return response()->json([
            'data' => $orders->getCollection()->map(fn (Order $o) => $this->row($o))->values(),
            'meta' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'total' => $orders->total(),
                'from' => $orders->firstItem(),
                'to' => $orders->lastItem(),
            ],
            'stats' => [
                'total' => (int) $stats->total,
                'paid' => (int) $stats->paid,
                'pending' => (int) $stats->pending,
                'cancelled' => (int) $stats->cancelled,
                'revenue' => (int) $stats->revenue,
                'commission' => (int) $stats->commission,
            ],
            // Choices for the filters: the organizer's events and their ticket types.
            'events' => $organizer->events()->with('ticketCategories:id,event_id,name')->orderByDesc('starts_at')->get(['id', 'title_fr', 'title_en'])
                ->map(fn ($e) => ['id' => $e->id, 'title' => $e->title(), 'categories' => $e->ticketCategories->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values()])
                ->values(),
        ]);
    }

    /** GET /organizer/orders/{reference}: the full order, its tickets and payments. */
    public function show(Request $request, string $reference): JsonResponse
    {
        $organizer = $this->organizer($request);
        $order = Order::where('reference', Str::upper($reference))
            ->whereIn('event_id', $organizer->events()->select('id'))
            ->with(['event', 'items.ticketCategory:id,name', 'tickets.category:id,name', 'payments', 'posSession.user:id,name'])
            ->firstOrFail();

        return response()->json(['data' => $this->row($order) + [
            'items' => $order->items->map(fn ($i) => ['name' => $i->ticketCategory?->name, 'quantity' => $i->quantity, 'unit_price' => $i->unit_price, 'line_total' => $i->line_total])->values(),
            'service_fee' => $order->service_fee,
            'total' => $order->total,
            'commission_rate' => (float) $order->commission_rate,
            'commission' => $order->commission_amount,
            'net' => $order->subtotal - $order->commission_amount,
            'paid_at' => $order->paid_at?->toIso8601String(),
            'sold_by' => $order->posSession?->user?->name,
            'tickets' => $order->tickets->map(fn (Ticket $t) => [
                'code' => $t->code,
                'category' => $t->category?->name,
                'seat_no' => $t->seat_no,
                'holder_name' => $t->holder_name,
                'status' => $t->status,
            ])->values(),
            'payments' => $order->payments->sortByDesc('id')->map(fn (Payment $p) => [
                'reference' => $p->reference,
                'provider' => $p->provider,
                'method' => $p->method,
                'amount' => $p->amount,
                'status' => $p->status,
                'phone' => $p->payer_phone ? Str::mask($p->payer_phone, '•', 4, -2) : null,
                'at' => ($p->paid_at ?? $p->created_at)->toIso8601String(),
            ])->values(),
        ]]);
    }

    /** GET /organizer/orders/export: the filtered orders as CSV (semicolon, UTF-8 with BOM, opens in Excel). */
    public function export(Request $request): StreamedResponse
    {
        $organizer = $this->organizer($request);
        $query = $this->applyStatus($this->filtered($request, $organizer, withStatus: false), $request->query('status'))
            ->with(['event:id,title_fr,title_en', 'items.ticketCategory:id,name', 'payments' => fn ($q) => $q->where('status', 'success')])
            ->latest('id');
        $fr = app()->getLocale() === 'fr';
        $headers = $fr
            ? ['Référence', 'Date', 'Événement', 'Acheteur', 'E-mail', 'Téléphone', 'Billets', 'Quantité', 'Sous-total (FCFA)', 'Frais (FCFA)', 'Total (FCFA)', 'Commission (FCFA)', 'Net organisateur (FCFA)', 'Statut', 'Canal', 'Paiement']
            : ['Reference', 'Date', 'Event', 'Buyer', 'Email', 'Phone', 'Tickets', 'Quantity', 'Subtotal (FCFA)', 'Fee (FCFA)', 'Total (FCFA)', 'Commission (FCFA)', 'Organizer net (FCFA)', 'Status', 'Channel', 'Payment'];
        $labels = ['wave' => 'Wave', 'airtel' => 'Airtel Money', 'nita' => 'NITA', 'amana' => 'AMANA', 'cash' => $fr ? 'Espèces' : 'Cash'];

        return response()->streamDownload(function () use ($query, $headers, $labels) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers, ';');
            $query->chunk(500, function ($orders) use ($out, $labels) {
                foreach ($orders as $o) {
                    $paid = $o->status === 'paid';
                    $provider = $o->payments->last()?->provider;
                    fputcsv($out, [
                        $o->reference,
                        $o->created_at->setTimezone('Africa/Niamey')->format('Y-m-d H:i'),
                        $o->event?->title(),
                        $o->buyer_name,
                        $o->buyer_email,
                        $o->buyer_phone,
                        $o->items->map(fn ($i) => ($i->ticketCategory?->name ?? '?').' x'.$i->quantity)->implode(', '),
                        $o->items->sum('quantity'),
                        $o->subtotal,
                        $o->service_fee,
                        $o->total,
                        $paid ? $o->commission_amount : 0,
                        $paid ? $o->subtotal - $o->commission_amount : 0,
                        __('orders.status.'.$o->status),
                        __('orders.channel.'.$o->channel),
                        $provider ? ($labels[$provider] ?? $provider) : '',
                    ], ';');
                }
            });
            fclose($out);
        }, 'eventic-orders-'.now('Africa/Niamey')->format('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    // ---------------------------------------------------------------------

    private function filtered(Request $request, Organizer $organizer, bool $withStatus = true): Builder
    {
        $request->validate([
            'event' => ['nullable', 'integer'],
            'category' => ['nullable', 'integer'],
            'channel' => ['nullable', 'in:online,pos'],
            'status' => ['nullable', 'in:paid,pending,cancelled,refunded'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $tz = config('app.timezone');
        $q = trim((string) $request->query('q'));

        $query = Order::query()
            ->whereIn('event_id', $organizer->events()->select('id'))
            ->when($request->filled('event'), fn ($w) => $w->where('event_id', (int) $request->query('event')))
            ->when($request->filled('category'), fn ($w) => $w->whereHas('items', fn ($i) => $i->where('ticket_category_id', (int) $request->query('category'))))
            ->when($request->filled('channel'), fn ($w) => $w->where('channel', $request->query('channel')))
            ->when($request->filled('from'), fn ($w) => $w->where('created_at', '>=', CarbonImmutable::parse($request->query('from'), 'Africa/Niamey')->startOfDay()->setTimezone($tz)))
            ->when($request->filled('to'), fn ($w) => $w->where('created_at', '<=', CarbonImmutable::parse($request->query('to'), 'Africa/Niamey')->endOfDay()->setTimezone($tz)))
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s
                ->where('reference', 'like', '%'.ltrim($q, '#').'%')
                ->orWhere('buyer_name', 'like', "%{$q}%")
                ->orWhere('buyer_email', 'like', "%{$q}%")
                ->orWhere('buyer_phone', 'like', '%'.preg_replace('/\s+/', '', $q).'%')));

        return $withStatus ? $this->applyStatus($query, $request->query('status')) : $query;
    }

    private function applyStatus(Builder $query, ?string $status): Builder
    {
        return match ($status) {
            'cancelled' => $query->whereIn('status', self::CLOSED),
            'paid', 'pending', 'refunded' => $query->where('status', $status),
            default => $query,
        };
    }

    private function row(Order $o): array
    {
        $items = $o->items;

        return [
            'reference' => $o->reference,
            'status' => $o->status,
            'channel' => $o->channel,
            'buyer' => ['name' => $o->buyer_name, 'email' => $o->buyer_email, 'phone' => $o->buyer_phone],
            'event' => ['id' => $o->event_id, 'title' => $o->event?->title(), 'category' => $o->event?->category, 'poster_url' => $o->event?->poster_path ? Storage::disk('public')->url($o->event->poster_path) : null],
            'ticket_types' => $items->map(fn ($i) => $i->ticketCategory?->name)->filter()->unique()->values(),
            'quantity' => (int) $items->sum('quantity'),
            'subtotal' => $o->subtotal,
            'created_at' => $o->created_at->toIso8601String(),
        ];
    }

    private function organizer(Request $request): Organizer
    {
        $organizer = $request->user()->organizer;
        abort_if(! $organizer, 403, __('messages.no_organizer_profile'));

        return $organizer;
    }
}
