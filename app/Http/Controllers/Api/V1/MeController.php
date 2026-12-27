<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Order;
use App\Services\Ticketing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * The signed-in buyer's own area (screens 16, 17, 19). Only paid, cancelled or refunded orders are
 * listed: unpaid checkouts are not bookings. Orders placed as a guest with the same verified e-mail
 * count as the buyer's too.
 */
class MeController extends Controller
{
    public function __construct(private Ticketing $ticketing) {}

    /** GET /me/orders?tab=upcoming|past|cancelled: bookings with counts per tab (screen 16). */
    public function orders(Request $request): JsonResponse
    {
        $tab = in_array($request->query('tab'), ['upcoming', 'past', 'cancelled'], true) ? $request->query('tab') : 'upcoming';
        $now = now();

        $base = fn () => $this->mine($request);
        $upcoming = fn (Builder $q) => $q->where('orders.status', 'paid')->whereHas('event', fn ($e) => $e->where('status', '!=', 'cancelled')
            ->where(fn ($w) => $w->where('ends_at', '>=', $now)->orWhere(fn ($x) => $x->whereNull('ends_at')->where('starts_at', '>=', $now->copy()->subHours(12)))));
        $past = fn (Builder $q) => $q->where('orders.status', 'paid')->whereHas('event', fn ($e) => $e->where('status', '!=', 'cancelled')
            ->where(fn ($w) => $w->where('ends_at', '<', $now)->orWhere(fn ($x) => $x->whereNull('ends_at')->where('starts_at', '<', $now->copy()->subHours(12)))));
        $cancelled = fn (Builder $q) => $q->where(fn ($w) => $w->whereIn('orders.status', ['cancelled', 'refunded'])
            ->orWhere(fn ($x) => $x->where('orders.status', 'paid')->whereHas('event', fn ($e) => $e->where('status', 'cancelled'))));

        $filters = compact('upcoming', 'past', 'cancelled');
        $query = $filters[$tab]($base())->with(['event.organizer', 'items.ticketCategory', 'tickets'])
            ->orderBy(Event::select('starts_at')->whereColumn('events.id', 'orders.event_id'), $tab === 'upcoming' ? 'asc' : 'desc')
            ->orderByDesc('orders.id');

        $page = $query->paginate(10);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Order $o) => $this->row($o, $tab))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'counts' => collect($filters)->map(fn ($f) => $f($base())->count()),
            ],
        ]);
    }

    private function mine(Request $request): Builder
    {
        $user = $request->user();

        return Order::query()->where(fn ($q) => $q->where('orders.buyer_id', $user->id)
            ->when($user->email_verified_at, fn ($q) => $q->orWhere(fn ($g) => $g->whereNull('orders.buyer_id')->where('orders.buyer_email', $user->email))));
    }

    private function row(Order $o, string $tab): array
    {
        $e = $o->event;
        $first = $o->tickets->first();

        return [
            'reference' => $o->reference,
            'key' => $o->accessKey(),
            'status' => $tab === 'cancelled' ? ($o->status === 'refunded' ? 'refunded' : 'cancelled') : $tab,
            'event' => [
                'slug' => $e->slug,
                'title' => $e->title(),
                'starts_at' => $e->starts_at?->toIso8601String(),
                'ends_at' => $e->ends_at?->toIso8601String(),
                'venue_name' => $e->venue_name,
                'city' => $e->city,
                'category' => $e->category,
                'poster_url' => $e->poster_path ? Storage::disk('public')->url($e->poster_path) : null,
            ],
            'items' => $o->items->map(fn ($i) => ['name' => $i->ticketCategory?->name, 'quantity' => $i->quantity])->values(),
            'tickets_count' => $o->tickets->count(),
            'total' => $o->total,
            'paid_at' => $o->paid_at?->toIso8601String(),
            // One QR as a preview in the list; the confirmation page shows all of them.
            'qr' => $first && $tab !== 'cancelled' ? $this->ticketing->qrPayload($first) : null,
        ];
    }
}
