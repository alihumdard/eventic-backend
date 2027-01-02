<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PosSession;
use App\Models\User;
use App\Payments\PaymentGateway;
use App\Payments\ProviderException;
use App\Services\TicketPdf;
use App\Services\Ticketing;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Screens 33 (box office) and N3 (end-of-day report), section 8.2:
 * 1. staff open a session on an assigned event; 2. pick categories and quantities with live stock;
 * 3. payment is recorded as cash, or collected by mobile money with a prompt to the buyer's phone;
 * 4. tickets are issued with a seat number and printed; 5. closing shows cash and mobile totals.
 * Box office staff act on their assigned events; an organizer may sell on their own events.
 */
class PosController extends Controller
{
    private const MOBILE = ['wave', 'airtel', 'nita', 'amana'];

    public function __construct(private Ticketing $ticketing, private PaymentGateway $gateway) {}

    /** GET /pos: the open session (with stock, totals, recent sales) or the events a session can open on. */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $session = $this->openSession($user);

        return response()->json([
            'session' => $session ? $this->sessionData($session, detailed: true) : null,
            'events' => $session ? [] : $this->events($user)->get()->map(fn (Event $e) => $this->eventData($e))->values(),
            'providers' => collect($this->gateway->availability())->only(self::MOBILE)->map(fn ($ok, $key) => ['key' => $key, 'available' => (bool) $ok])->values(),
            'max_tickets' => Ticketing::BOX_OFFICE_MAX,
        ]);
    }

    /** POST /pos/session {event_id, opening_float} */
    public function open(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'event_id' => ['required', 'integer'],
            'opening_float' => ['nullable', 'integer', 'min:0', 'max:100000000'],
        ]);
        if ($this->openSession($user)) {
            throw ValidationException::withMessages(['event_id' => __('pos.already_open')]);
        }
        $event = $this->events($user)->whereKey($data['event_id'])->first();
        if (! $event) {
            throw ValidationException::withMessages(['event_id' => __('pos.not_assigned')]);
        }
        $session = PosSession::create([
            'user_id' => $user->id,
            'event_id' => $event->id,
            'device_id' => Str::limit((string) $request->userAgent(), 250, ''),
            'opened_at' => now(),
            'opening_float' => (int) ($data['opening_float'] ?? 0),
        ]);
        AuditLog::record('pos.opened', $session, ['event' => $event->id, 'float' => $session->opening_float]);

        return response()->json(['message' => __('pos.opened'), 'session' => $this->sessionData($session, detailed: true)], 201);
    }

    /** POST /pos/orders {items: {category_id: qty}, payment, payer_phone, buyer_name, buyer_phone} */
    public function sell(Request $request): JsonResponse
    {
        $user = $request->user();
        $session = $this->openSession($user);
        if (! $session) {
            throw ValidationException::withMessages(['items' => __('pos.no_session')]);
        }
        $data = $request->validate([
            'items' => ['required', 'array'],
            'items.*' => ['integer', 'min:0', 'max:'.Ticketing::BOX_OFFICE_MAX],
            'payment' => ['required', Rule::in(['cash', ...self::MOBILE])],
            'payer_phone' => [Rule::requiredIf(fn () => $request->input('payment') !== 'cash'), 'nullable', 'string', 'regex:/^\+?[0-9 ]{8,18}$/'],
            'buyer_name' => ['nullable', 'string', 'max:120'],
            'buyer_phone' => ['nullable', 'string', 'regex:/^\+?[0-9 ]{8,18}$/'],
        ]);
        $event = $session->event()->with('organizer')->first();
        $cash = $data['payment'] === 'cash';
        if (! $cash && ! $this->gateway->provider($data['payment'])->isConfigured()) {
            throw ValidationException::withMessages(['payment' => __('checkout.provider_soon')]);
        }

        // Stock is held first (same locks as online), then the order is written against the hold.
        $reservation = $this->ticketing->reserve($event, $data['items'], $user, null, boxOffice: true);
        $rate = $event->organizer?->effectiveCommissionRate() ?? (float) config('eventic.commission_rate');
        $amounts = $this->ticketing->amounts($reservation->items, $rate);
        // No service fee at the counter: the buyer pays the ticket price.
        $amounts['total'] -= $amounts['service_fee'];
        $amounts['service_fee'] = 0;
        $phone = ($data['buyer_phone'] ?? null) ?: ($cash ? null : $data['payer_phone']);

        $order = DB::transaction(function () use ($reservation, $event, $session, $amounts, $data, $phone, $user, $cash) {
            $order = Order::create([
                'reference' => Order::generateReference(),
                'event_id' => $event->id,
                'reservation_id' => $reservation->id,
                'buyer_name' => trim((string) ($data['buyer_name'] ?? '')) ?: __('pos.walk_in'),
                'buyer_phone' => $phone ? preg_replace('/\s+/', '', $phone) : null,
                'locale' => app()->getLocale(),
                'channel' => 'pos',
                'pos_session_id' => $session->id,
                ...$amounts,
                'status' => 'pending',
            ]);
            foreach ($reservation->items as $line) {
                $order->items()->create([
                    'ticket_category_id' => $line['category_id'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'line_total' => $line['unit_price'] * $line['quantity'],
                ]);
            }
            if ($cash) {
                Payment::create([
                    'order_id' => $order->id,
                    'reference' => 'CASH-'.Str::upper(Str::random(10)),
                    'provider' => 'cash',
                    'method' => 'cash',
                    'amount' => $order->total,
                    'currency' => config('eventic.currency'),
                    'status' => 'success',
                    'paid_at' => now(),
                    'recorded_by' => $user->id,
                ]);
            }

            return $order;
        });

        if ($cash) {
            $order = $this->ticketing->markPaid($order);
            AuditLog::record('pos.sale', $order, ['total' => $order->total, 'payment' => 'cash', 'session' => $session->id]);
        } else {
            try {
                $this->gateway->start($order, $data['payment'], preg_replace('/\s+/', '', $data['payer_phone']));
            } catch (ProviderException $e) {
                $this->cancelPending($order, 'provider_error');
                throw ValidationException::withMessages(['payment' => __('checkout.provider_error')]);
            }
        }

        return response()->json(['data' => $this->orderData($order->fresh())], 201);
    }

    /** GET /pos/orders/{reference}: polled while a mobile money prompt waits on the buyer's phone. */
    public function order(Request $request, string $reference): JsonResponse
    {
        $order = $this->ownOrder($request, $reference);
        if ($order->status === 'pending' && $payment = $order->payments()->where('status', 'pending')->latest('id')->first()) {
            $this->gateway->refresh($payment);
            $order->refresh();
        }

        return response()->json(['data' => $this->orderData($order)]);
    }

    /** POST /pos/orders/{reference}/pay {payment, payer_phone}: retry after a refused prompt, or take cash instead. */
    public function pay(Request $request, string $reference): JsonResponse
    {
        $order = $this->ownOrder($request, $reference);
        if ($order->status !== 'pending') {
            throw ValidationException::withMessages(['payment' => __('pos.not_cancellable')]);
        }
        $data = $request->validate([
            'payment' => ['required', Rule::in(['cash', ...self::MOBILE])],
            'payer_phone' => [Rule::requiredIf(fn () => $request->input('payment') !== 'cash'), 'nullable', 'string', 'regex:/^\+?[0-9 ]{8,18}$/'],
        ]);
        if ($order->reservation && ! $this->ticketing->isActive($order->reservation)) {
            $this->cancelPending($order, 'hold_expired');
            throw ValidationException::withMessages(['payment' => __('checkout.expired')]);
        }
        if ($data['payment'] === 'cash') {
            DB::transaction(function () use ($order, $request) {
                $order->payments()->where('status', 'pending')->update(['status' => 'failed', 'failure_reason' => 'paid_cash']);
                Payment::create([
                    'order_id' => $order->id,
                    'reference' => 'CASH-'.Str::upper(Str::random(10)),
                    'provider' => 'cash',
                    'method' => 'cash',
                    'amount' => $order->total,
                    'currency' => config('eventic.currency'),
                    'status' => 'success',
                    'paid_at' => now(),
                    'recorded_by' => $request->user()->id,
                ]);
            });
            $order = $this->ticketing->markPaid($order);
            AuditLog::record('pos.sale', $order, ['total' => $order->total, 'payment' => 'cash', 'session' => $order->pos_session_id]);
        } else {
            if (! $this->gateway->provider($data['payment'])->isConfigured()) {
                throw ValidationException::withMessages(['payment' => __('checkout.provider_soon')]);
            }
            try {
                $this->gateway->start($order, $data['payment'], preg_replace('/\s+/', '', $data['payer_phone']));
            } catch (ProviderException) {
                throw ValidationException::withMessages(['payment' => __('checkout.provider_error')]);
            }
        }

        return response()->json(['data' => $this->orderData($order->fresh())]);
    }

    /** POST /pos/orders/{reference}/cancel: the buyer gave up on the mobile money prompt. */
    public function cancel(Request $request, string $reference): JsonResponse
    {
        $order = $this->ownOrder($request, $reference);
        if ($order->status !== 'pending') {
            throw ValidationException::withMessages(['order' => __('pos.not_cancellable')]);
        }
        $this->cancelPending($order, 'cancelled_at_counter');

        return response()->json(['message' => __('pos.cancelled'), 'data' => $this->orderData($order->fresh())]);
    }

    /** GET /pos/orders/{reference}/tickets.pdf?format=thermal|a4 */
    public function tickets(Request $request, string $reference, TicketPdf $pdf): Response
    {
        $order = $this->ownOrder($request, $reference);
        abort_unless($order->status === 'paid', 404);
        $format = $request->query('format') === 'a4' ? 'a4' : 'thermal';

        return response($pdf->render($order, $format), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdf->filename($order, $format).'"',
        ]);
    }

    /** POST /pos/session/close {counted_cash, note}: totals are frozen and the report is returned. */
    public function close(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'counted_cash' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $session = $this->openSession($user);
        if (! $session) {
            throw ValidationException::withMessages(['counted_cash' => __('pos.no_session')]);
        }
        $pending = $session->orders()->where('status', 'pending')->get();
        foreach ($pending as $order) {
            // A last check of prompts still waiting, then they are dropped so the totals are final.
            if ($payment = $order->payments()->where('status', 'pending')->latest('id')->first()) {
                $this->gateway->refresh($payment, force: true);
            }
            if ($order->fresh()->status === 'pending') {
                $this->cancelPending($order, 'session_closed');
            }
        }
        $t = $this->totals($session);
        $session->update([
            'closed_at' => now(),
            'cash_total' => $t['cash'],
            'mobile_total' => $t['mobile'],
            'tickets_count' => $t['tickets'],
            'counted_cash' => $data['counted_cash'],
            'closing_note' => ($data['note'] ?? null) ? trim($data['note']) : null,
        ]);
        AuditLog::record('pos.closed', $session, ['cash' => $t['cash'], 'mobile' => $t['mobile'], 'counted' => $data['counted_cash']]);

        return response()->json(['message' => __('pos.closed'), 'report' => $this->reportData($session->fresh())]);
    }

    /** GET /pos/sessions: this user's recent sessions. */
    public function sessions(Request $request): JsonResponse
    {
        $sessions = PosSession::where('user_id', $request->user()->id)->with('event')->latest('opened_at')->limit(30)->get();

        return response()->json(['data' => $sessions->map(fn (PosSession $s) => $this->sessionData($s))->values()]);
    }

    /** GET /pos/sessions/{id}/report (N3) */
    public function report(Request $request, int $id): JsonResponse
    {
        $session = PosSession::where('user_id', $request->user()->id)->findOrFail($id);

        return response()->json(['report' => $this->reportData($session)]);
    }

    /** GET /pos/sessions/{id}/report.pdf?format=thermal|a4 */
    public function reportPdf(Request $request, int $id): Response
    {
        $session = PosSession::where('user_id', $request->user()->id)->findOrFail($id);
        $thermal = $request->query('format') !== 'a4';
        $data = $this->reportData($session);
        $pdf = Pdf::loadView('pdf.pos-report', [
            'r' => $data,
            'thermal' => $thermal,
            'fmt' => fn (int $n) => (app()->getLocale() === 'en' ? number_format($n) : number_format($n, 0, ',', ' ')).' FCFA',
            'dt' => fn (?string $iso) => $iso ? \Carbon\CarbonImmutable::parse($iso)->setTimezone('Africa/Niamey')->format('d/m/Y H:i') : '—',
        ])->setPaper($thermal ? [0, 0, 226.77, 700] : 'a4')->setOption(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false, 'isFontSubsettingEnabled' => true]);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="eventic-'.__('pos.report_file').'-'.$session->id.'.pdf"',
        ]);
    }

    // ---------------------------------------------------------------------

    /** Events this user may sell on now: assigned (box office) or own (organizer), open for the door. */
    private function events(User $user): Builder
    {
        $q = Event::query()->where('status', 'published')
            ->where(fn ($q) => $q->where('ends_at', '>', now())->orWhere(fn ($q) => $q->whereNull('ends_at')->where('starts_at', '>=', now()->subDay())))
            ->with(['ticketCategories' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')])
            ->orderBy('starts_at');
        if ($user->role === Role::Organizer) {
            return $q->where('organizer_id', $user->organizer?->id ?? 0);
        }
        if ($user->role === Role::SuperAdmin) {
            return $q;
        }

        return $q->whereHas('staffAssignments', fn ($q) => $q->where('user_id', $user->id)->where('type', 'box_office'));
    }

    private function openSession(User $user): ?PosSession
    {
        return PosSession::where('user_id', $user->id)->whereNull('closed_at')->latest('id')->first();
    }

    private function ownOrder(Request $request, string $reference): Order
    {
        return Order::where('reference', Str::upper($reference))->where('channel', 'pos')
            ->whereHas('posSession', fn ($q) => $q->where('user_id', $request->user()->id))
            ->firstOrFail();
    }

    private function cancelPending(Order $order, string $reason): void
    {
        DB::transaction(function () use ($order, $reason) {
            $order->payments()->where('status', 'pending')->update(['status' => 'failed', 'failure_reason' => $reason]);
            $order->update(['status' => 'cancelled', 'cancelled_at' => now()]);
            $order->reservation?->update(['status' => 'released']);
        });
    }

    /** Paid totals of a session; mobile money counted per provider. */
    private function totals(PosSession $session): array
    {
        $paid = $session->orders()->where('status', 'paid');
        $byProvider = DB::table('payments')->whereIn('order_id', (clone $paid)->select('id'))->where('status', 'success')
            ->groupBy('provider')->selectRaw('provider, COUNT(*) as count, SUM(amount) as amount')->get()->keyBy('provider');
        $cash = (int) ($byProvider->get('cash')->amount ?? 0);
        $all = (int) $byProvider->sum('amount');

        return [
            'orders' => (clone $paid)->count(),
            'tickets' => (int) DB::table('order_items')->whereIn('order_id', (clone $paid)->select('id'))->sum('quantity'),
            'cash' => $cash,
            'mobile' => $all - $cash,
            'total' => $all,
            'providers' => $byProvider->map(fn ($r) => ['provider' => $r->provider, 'count' => (int) $r->count, 'amount' => (int) $r->amount])->values()->all(),
        ];
    }

    private function sessionData(PosSession $s, bool $detailed = false): array
    {
        $s->loadMissing('event.ticketCategories');
        $live = $s->closed_at === null;
        $t = $live || $detailed ? $this->totals($s) : null;
        $out = [
            'id' => $s->id,
            'event' => $this->eventData($s->event, withStock: $detailed),
            'opened_at' => $s->opened_at?->toIso8601String(),
            'closed_at' => $s->closed_at?->toIso8601String(),
            'opening_float' => (int) $s->opening_float,
            'totals' => $t ?? [
                'orders' => $s->orders()->where('status', 'paid')->count(),
                'tickets' => (int) $s->tickets_count,
                'cash' => (int) $s->cash_total,
                'mobile' => (int) $s->mobile_total,
                'total' => (int) $s->cash_total + (int) $s->mobile_total,
            ],
            'counted_cash' => $s->counted_cash !== null ? (int) $s->counted_cash : null,
        ];
        if ($detailed) {
            $out['recent'] = $s->orders()->whereIn('status', ['paid', 'pending'])->with(['items.ticketCategory', 'payments'])->latest('id')->limit(8)->get()
                ->map(fn (Order $o) => $this->orderData($o))->values();
            $out['checked_in'] = (int) DB::table('tickets')->where('event_id', $s->event_id)->where('status', 'used')->count();
        }

        return $out;
    }

    private function eventData(Event $e, bool $withStock = true): array
    {
        $held = $withStock ? $this->ticketing->held($e->id) : [];

        return [
            'id' => $e->id,
            'title' => $e->title(),
            'category' => $e->category,
            'poster_url' => $e->poster_path ? Storage::disk('public')->url($e->poster_path) : null,
            'starts_at' => $e->starts_at?->toIso8601String(),
            'ends_at' => $e->ends_at?->toIso8601String(),
            'venue' => trim(implode(', ', array_filter([$e->venue_name, $e->city]))),
            'capacity' => (int) $e->ticketCategories->sum('quota'),
            'sold' => (int) $e->ticketCategories->sum('sold'),
            'categories' => $withStock ? $e->ticketCategories->where('is_active', true)->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'description' => $c->description,
                'price' => (int) $c->price,
                'left' => max(0, $c->quota - $c->sold - ($held[$c->id] ?? 0)),
            ])->values() : [],
        ];
    }

    private function orderData(Order $o): array
    {
        $o->loadMissing('items.ticketCategory', 'payments');
        $payment = $o->payments->sortByDesc('id')->first();

        return [
            'reference' => $o->reference,
            'status' => $o->status,
            'total' => (int) $o->total,
            'buyer_name' => $o->buyer_name,
            'tickets' => (int) $o->items->sum('quantity'),
            'items' => $o->items->map(fn ($i) => ['name' => $i->ticketCategory?->name, 'quantity' => $i->quantity, 'line_total' => (int) $i->line_total])->values(),
            'payment' => $payment ? [
                'provider' => $payment->provider,
                'status' => $payment->status,
                'phone' => $payment->payer_phone ? Str::mask($payment->payer_phone, '•', 0, max(0, strlen($payment->payer_phone) - 4)) : null,
                'failed' => $payment->status === 'failed' ? ($payment->failure_reason ?: 'failed') : null,
            ] : null,
            'created_at' => $o->created_at->toIso8601String(),
            'paid_at' => $o->paid_at?->toIso8601String(),
        ];
    }

    /** N3: cash and mobile money totals, per category and per provider, and the cash count difference. */
    private function reportData(PosSession $s): array
    {
        $s->loadMissing('event', 'user');
        $t = $this->totals($s);
        $categories = DB::table('order_items')
            ->join('ticket_categories', 'ticket_categories.id', '=', 'order_items.ticket_category_id')
            ->whereIn('order_items.order_id', $s->orders()->where('status', 'paid')->select('id'))
            ->groupBy('ticket_categories.name')
            ->selectRaw('ticket_categories.name as name, SUM(order_items.quantity) as tickets, SUM(order_items.line_total) as amount')
            ->orderByDesc('tickets')->get()
            ->map(fn ($r) => ['name' => $r->name, 'tickets' => (int) $r->tickets, 'amount' => (int) $r->amount])->all();
        $expected = (int) $s->opening_float + $t['cash'];

        return [
            'session' => $s->id,
            'event' => $s->event->title(),
            'venue' => trim(implode(', ', array_filter([$s->event->venue_name, $s->event->city]))),
            'staff' => $s->user->name,
            'opened_at' => $s->opened_at?->toIso8601String(),
            'closed_at' => $s->closed_at?->toIso8601String(),
            'opening_float' => (int) $s->opening_float,
            'orders' => $t['orders'],
            'tickets' => $t['tickets'],
            'cash' => $t['cash'],
            'mobile' => $t['mobile'],
            'total' => $t['total'],
            'providers' => $t['providers'],
            'categories' => $categories,
            'cancelled' => $s->orders()->where('status', 'cancelled')->count(),
            'expected_cash' => $expected,
            'counted_cash' => $s->counted_cash !== null ? (int) $s->counted_cash : null,
            'difference' => $s->counted_cash !== null ? (int) $s->counted_cash - $expected : null,
            'note' => $s->closing_note,
        ];
    }
}
