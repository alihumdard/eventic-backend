<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Order;
use App\Models\Payment;
use App\Services\EventCancellation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * N1, section 4 permission matrix ("All"): the super admin sees every organizer's events with their
 * sales, can cancel one (same rules as the organizer, App\Services\EventCancellation), and records the
 * refunds of a cancelled event as they are made (automated refunds are a later release, section 13).
 */
class AdminEventController extends Controller
{
    private const FILTERS = ['upcoming', 'draft', 'cancelled', 'past'];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(self::FILTERS)],
            'q' => ['nullable', 'string', 'max:100'],
            'organizer' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = $this->filtered(Event::query(), $data['status'] ?? null)
            ->with('organizer:id,name,status')
            ->withSum('ticketCategories as capacity', 'quota')
            ->withSum('ticketCategories as sold', 'sold')
            ->when($data['organizer'] ?? null, fn ($q, $id) => $q->where('organizer_id', $id))
            ->when($data['q'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q->where('title_fr', 'like', "%$term%")
                ->orWhere('title_en', 'like', "%$term%")->orWhere('venue_name', 'like', "%$term%")->orWhere('city', 'like', "%$term%")
                ->orWhereHas('organizer', fn ($o) => $o->where('name', 'like', "%$term%"))))
            ->orderByRaw("FIELD(status, 'published', 'draft', 'cancelled')")->orderBy('starts_at');

        $page = $query->paginate(15);
        $sales = $this->sales(collect($page->items())->pluck('id')->all());

        $counts = [];
        foreach (self::FILTERS as $f) {
            $counts[$f] = $this->filtered(Event::query(), $f)->count();
        }
        $counts['all'] = Event::count();

        return response()->json([
            'data' => collect($page->items())->map(fn (Event $e) => $this->row($e, $sales->get($e->id)))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem()],
            'counts' => $counts,
            'refunds_due' => (int) Order::where('status', 'paid')->where('total', '>', 0)->whereHas('event', fn ($q) => $q->where('status', 'cancelled'))->count(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $e = Event::with(['organizer:id,name,status,email,phone', 'ticketCategories' => fn ($q) => $q->orderBy('sort_order')])
            ->withSum('ticketCategories as capacity', 'quota')->withSum('ticketCategories as sold', 'sold')->findOrFail($id);
        $channels = DB::table('orders')->where('event_id', $e->id)->where('status', 'paid')->groupBy('channel')
            ->selectRaw('channel, COUNT(*) as orders, SUM(subtotal) as gross')->get()->keyBy('channel');
        $cancel = $e->settings['cancellation'] ?? null;

        return response()->json(['data' => [
            ...$this->row($e, $this->sales([$e->id])->get($e->id)),
            'categories' => $e->ticketCategories->map(fn ($c) => ['name' => $c->name, 'price' => (int) $c->price, 'quota' => (int) $c->quota, 'sold' => (int) $c->sold])->values(),
            'channels' => [
                'online' => ['orders' => (int) ($channels['online']->orders ?? 0), 'gross' => (int) ($channels['online']->gross ?? 0)],
                'pos' => ['orders' => (int) ($channels['pos']->orders ?? 0), 'gross' => (int) ($channels['pos']->gross ?? 0)],
            ],
            'organizer_contact' => ['email' => $e->organizer?->email, 'phone' => $e->organizer?->phone],
            'cancellation' => $cancel ? [
                'reason' => $cancel['reason'] ?? null,
                'at' => $cancel['at'] ?? null,
                'by' => isset($cancel['by']) ? \App\Models\User::whereKey($cancel['by'])->value('name') : null,
            ] : null,
            'refunds' => $e->status === 'cancelled' ? $this->refunds($e) : [],
        ]]);
    }

    /** POST /admin/events/{id}/cancel {reason} */
    public function cancel(Request $request, int $id, EventCancellation $cancellation): JsonResponse
    {
        $event = Event::findOrFail($id);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $stats = $cancellation->cancel($event, $request->user(), trim($data['reason']));

        return response()->json([
            ...$this->show($id)->getData(true),
            'stats' => $stats,
            'message' => __('event_cancel.done', ['tickets' => $stats['tickets_voided'], 'orders' => $stats['orders_paid']]),
        ]);
    }

    /**
     * POST /admin/orders/{reference}/refunded {transaction_ref, note?}: the money of an order of a
     * cancelled event was sent back to the buyer. The order becomes "refunded" (buyer's Cancelled tab),
     * its payment "refunded". The ledger was already corrected when the event was cancelled.
     */
    public function refunded(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'transaction_ref' => ['required', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $order = DB::transaction(function () use ($reference, $data) {
            $order = Order::where('reference', Str::upper($reference))->lockForUpdate()->firstOrFail();
            if ($order->status !== 'paid' || $order->event()->value('status') !== 'cancelled') {
                throw ValidationException::withMessages(['transaction_ref' => __('admin.events.not_refundable')]);
            }
            $order->update(['status' => 'refunded']);
            Payment::where('order_id', $order->id)->where('status', 'success')->update(['status' => 'refunded']);
            AuditLog::record('order.refunded', $order, ['amount' => $order->total, 'transaction_ref' => trim($data['transaction_ref']), 'note' => $data['note'] ?? null]);

            return $order;
        });

        return response()->json([...$this->show($order->event_id)->getData(true), 'message' => __('admin.events.refunded', ['ref' => $order->reference])]);
    }

    // ---------------------------------------------------------------------

    private function filtered($q, ?string $filter)
    {
        $over = 'COALESCE(ends_at, starts_at) < ?';

        return match ($filter) {
            'upcoming' => $q->where('status', 'published')->whereRaw("NOT ($over)", [now()]),
            'draft' => $q->where('status', 'draft'),
            'cancelled' => $q->where('status', 'cancelled'),
            'past' => $q->where('status', 'published')->whereRaw($over, [now()]),
            default => $q,
        };
    }

    private function sales(array $ids)
    {
        $paid = DB::table('orders')->whereIn('event_id', $ids)->whereIn('status', ['paid', 'refunded'])->groupBy('event_id')
            ->selectRaw("event_id, SUM(CASE WHEN status = 'paid' THEN subtotal ELSE 0 END) as gross, SUM(CASE WHEN status = 'paid' THEN commission_amount ELSE 0 END) as commission")
            ->get()->keyBy('event_id');
        $used = DB::table('tickets')->whereIn('event_id', $ids)->where('status', 'used')->groupBy('event_id')
            ->selectRaw('event_id, COUNT(*) as n')->pluck('n', 'event_id');

        return collect($ids)->mapWithKeys(fn ($id) => [$id => (object) [
            'gross' => (int) ($paid[$id]->gross ?? 0),
            'commission' => (int) ($paid[$id]->commission ?? 0),
            'checked_in' => (int) ($used[$id] ?? 0),
        ]]);
    }

    private function row(Event $e, ?object $sales): array
    {
        $over = ($e->ends_at ?? $e->starts_at)?->isPast() ?? false;

        return [
            'id' => $e->id,
            'slug' => $e->slug,
            'title' => $e->title(),
            'category' => $e->category,
            'status' => $e->status === 'published' && $over ? 'ended' : $e->status,
            'visibility' => $e->visibility,
            'starts_at' => $e->starts_at?->toIso8601String(),
            'venue' => trim(implode(', ', array_filter([$e->venue_name, $e->city]))),
            'poster_url' => $e->poster_path ? Storage::disk('public')->url($e->poster_path) : null,
            'organizer' => $e->organizer ? ['id' => $e->organizer->id, 'name' => $e->organizer->name, 'status' => $e->organizer->status] : null,
            'capacity' => (int) ($e->capacity ?? 0),
            'sold' => (int) ($e->sold ?? 0),
            'gross' => $sales->gross ?? 0,
            'commission' => $sales->commission ?? 0,
            'checked_in' => $sales->checked_in ?? 0,
            'cancellable' => ! in_array($e->status, ['cancelled'], true) && ! $over,
        ];
    }

    /** Paid and refunded orders of a cancelled event, with what the admin needs to send the money back. */
    private function refunds(Event $e): array
    {
        $orders = Order::where('event_id', $e->id)->whereIn('status', ['paid', 'refunded'])->where('total', '>', 0)
            ->with(['payments' => fn ($q) => $q->whereIn('status', ['success', 'refunded'])])->orderBy('status')->orderBy('id')->get();
        $done = AuditLog::where('action', 'order.refunded')->where('subject_type', (new Order)->getMorphClass())
            ->whereIn('subject_id', $orders->pluck('id'))->get()->keyBy('subject_id');

        return $orders->map(function (Order $o) use ($done) {
            $payment = $o->payments->last();
            $log = $done->get($o->id);

            return [
                'reference' => $o->reference,
                'buyer' => $o->buyer_name,
                'phone' => $o->buyer_phone,
                'email' => $o->buyer_email,
                'channel' => $o->channel,
                'provider' => $payment?->provider,
                'payer_phone' => $payment?->payer_phone,
                'total' => (int) $o->total,
                'status' => $o->status === 'refunded' ? 'refunded' : 'due',
                'transaction_ref' => $log?->context['transaction_ref'] ?? null,
                'refunded_at' => $log?->created_at?->toIso8601String(),
            ];
        })->values()->all();
    }
}
