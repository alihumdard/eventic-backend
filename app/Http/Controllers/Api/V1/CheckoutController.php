<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Mail\OrderTickets;
use App\Models\Event;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\Ticket;
use App\Payments\PaymentGateway;
use App\Payments\ProviderException;
use App\Services\TicketPdf;
use App\Services\Ticketing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Online purchase (section 8.1): reserve (10-minute hold) → order with buyer details → pay.
 * Guests can buy: an order is read back with its reference and an access key (HMAC of the
 * reference), or by the signed-in buyer who placed it. Free orders are confirmed at once.
 */
class CheckoutController extends Controller
{
    public function __construct(private Ticketing $ticketing, private PaymentGateway $gateway) {}

    /** POST /reservations {event, items: [{category_id, quantity}], replace?} */
    public function reserve(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event' => ['required', 'string', 'max:200'],
            'items' => ['required', 'array', 'min:1', 'max:10'],
            'items.*.category_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:50'],
            'replace' => ['nullable', 'uuid'],
        ]);

        $event = Event::where('slug', $data['event'])->where('status', 'published')->where('visibility', '!=', 'private')
            ->whereDoesntHave('organizer', fn ($q) => $q->where('status', 'suspended'))->firstOrFail();
        $items = collect($data['items'])->mapWithKeys(fn ($i) => [(int) $i['category_id'] => (int) $i['quantity']])->all();

        $reservation = $this->ticketing->reserve($event, $items, auth('sanctum')->user(), $data['replace'] ?? null);

        return response()->json(['data' => $this->reservationData($reservation->load('event.organizer'))], 201);
    }

    /** GET /reservations/{token}: the checkout page reloads its hold (and its timer). */
    public function showReservation(string $token): JsonResponse
    {
        $reservation = Reservation::where('token', $token)->with('event.organizer')->firstOrFail();

        return response()->json(['data' => $this->reservationData($reservation)]);
    }

    /** DELETE /reservations/{token}: the buyer leaves or cancels; the seats go back on sale. */
    public function releaseReservation(string $token): JsonResponse
    {
        Reservation::where('token', $token)->where('status', 'active')->update(['status' => 'released']);

        return response()->json(null, 204);
    }

    /** POST /orders {reservation, name, email, phone}: the pending order (or a paid one when free). */
    public function createOrder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reservation' => ['required', 'uuid'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'phone' => ['required', 'string', 'regex:/^\+?[0-9 ]{8,18}$/'],
        ]);

        $order = DB::transaction(function () use ($data, $request) {
            $reservation = Reservation::where('token', $data['reservation'])->lockForUpdate()->firstOrFail();
            // One order per reservation: a second submit returns the same order.
            if ($existing = Order::where('reservation_id', $reservation->id)->first()) {
                return $existing;
            }
            if (! $this->ticketing->isActive($reservation)) {
                throw ValidationException::withMessages(['reservation' => __('checkout.expired')]);
            }
            $event = $reservation->event()->with('organizer')->first();
            $rate = $event->organizer?->effectiveCommissionRate() ?? (float) config('eventic.commission_rate');
            $amounts = $this->ticketing->amounts($reservation->items, $rate);
            $user = auth('sanctum')->user();

            $order = Order::create([
                'reference' => Order::generateReference(),
                'event_id' => $event->id,
                'reservation_id' => $reservation->id,
                'buyer_id' => $user?->id,
                'buyer_name' => trim($data['name']),
                'buyer_email' => Str::lower(trim($data['email'])),
                'buyer_phone' => preg_replace('/\s+/', '', $data['phone']),
                'locale' => app()->getLocale(),
                'channel' => 'online',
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

            return $order;
        });

        if ($order->total === 0 && $order->status === 'pending') {
            $order = $this->ticketing->markPaid($order);
        }

        return response()->json(['data' => $this->orderData($order)], 201);
    }

    /**
     * GET /orders/{ref}?key=…. The checkout page polls this while a payment is pending; when a check
     * is due the provider is asked here too, so a late or lost callback does not block the buyer.
     */
    public function showOrder(Request $request, string $reference): JsonResponse
    {
        $order = $this->findOrder($request, $reference);
        if ($order->status === 'pending' && $pending = $order->payments()->where('status', 'pending')->latest('id')->first()) {
            $this->gateway->refresh($pending);
            $order = $order->fresh();
        }

        return response()->json(['data' => $this->orderData($order)]);
    }

    /**
     * POST /orders/{ref}/pay {provider, phone}: start a mobile money payment through the gateway
     * (section 9). The answer is usually "pending": the buyer approves on the phone (or opens
     * payment.redirect_url for Wave) while the page polls GET /orders/{ref} until it is paid.
     */
    public function pay(Request $request, string $reference): JsonResponse
    {
        $order = $this->findOrder($request, $reference);
        $data = $request->validate([
            'provider' => ['required', Rule::in(config('eventic.payment_providers'))],
            'phone' => ['required', 'string', 'regex:/^\+?[0-9 ]{8,18}$/'],
        ]);

        if ($order->status === 'paid') {
            return response()->json(['data' => $this->orderData($order)]);
        }
        if ($order->status !== 'pending' || ! $order->reservation || ! $this->ticketing->isActive($order->reservation)) {
            throw ValidationException::withMessages(['provider' => __('checkout.expired')]);
        }
        if (! $this->gateway->provider($data['provider'])->isConfigured()) {
            throw ValidationException::withMessages(['provider' => __('checkout.provider_soon')]);
        }

        try {
            $this->gateway->start($order, $data['provider'], preg_replace('/\s+/', '', $data['phone']));
        } catch (ProviderException) {
            throw ValidationException::withMessages(['provider' => __('checkout.provider_error')]);
        }

        return response()->json(['data' => $this->orderData($order->fresh())]);
    }

    /**
     * GET /orders/{ref}/tickets.pdf?key=[&format=thermal]: the PDF tickets of a paid order, as A4
     * e-tickets or as the 80 mm thermal layout the box office prints (N4).
     */
    public function ticketsPdf(Request $request, string $reference, TicketPdf $pdf): Response
    {
        $order = $this->findOrder($request, $reference);
        abort_unless($order->status === 'paid', 404);
        $format = $request->query('format') === 'thermal' ? 'thermal' : 'a4';

        return response($pdf->render($order, $format), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('inline') ? 'inline' : 'attachment').'; filename="'.$pdf->filename($order, $format).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** POST /orders/{ref}/resend?key=: send the e-tickets again to the buyer's e-mail. */
    public function resendTickets(Request $request, string $reference): JsonResponse
    {
        $order = $this->findOrder($request, $reference);
        abort_unless($order->status === 'paid' && $order->buyer_email, 404);
        Mail::to($order->buyer_email, $order->buyer_name)->queue(new OrderTickets($order));

        return response()->json(['message' => __('tickets.resent', ['email' => $order->buyer_email])], 202);
    }

    // ---------------------------------------------------------------------

    private function findOrder(Request $request, string $reference): Order
    {
        $order = Order::where('reference', Str::upper($reference))->firstOrFail();
        $user = auth('sanctum')->user();
        $byKey = hash_equals($this->accessKey($order), (string) $request->query('key', $request->input('key', '')));
        $byOwner = $user && ($order->buyer_id === $user->id || $user->isSuperAdmin());
        abort_unless($byKey || $byOwner, 404);

        return $order;
    }

    public static function accessKey(Order $order): string
    {
        return $order->accessKey();
    }

    private function eventData(Event $e): array
    {
        return [
            'slug' => $e->slug,
            'title' => $e->title(),
            'starts_at' => $e->starts_at?->toIso8601String(),
            'ends_at' => $e->ends_at?->toIso8601String(),
            'venue_name' => $e->venue_name,
            'venue_address' => $e->venue_address,
            'city' => $e->city,
            'category' => $e->category,
            'poster_url' => $e->poster_path ? Storage::disk('public')->url($e->poster_path) : null,
            'organizer' => $e->organizer?->name,
            'max_tickets_per_order' => $e->max_tickets_per_order,
            'refunds_enabled' => (bool) ($e->settings['refunds_enabled'] ?? false),
            'refund_policy' => $e->settings['refund_policy'] ?? null,
        ];
    }

    private function reservationData(Reservation $r): array
    {
        $rate = $r->event->organizer?->effectiveCommissionRate() ?? (float) config('eventic.commission_rate');
        $amounts = $this->ticketing->amounts($r->items, $rate);
        $active = $this->ticketing->isActive($r);

        return [
            'token' => $r->token,
            'status' => $active ? 'active' : ($r->status === 'active' ? 'expired' : $r->status),
            'expires_at' => $r->expires_at->toIso8601String(),
            'seconds_left' => $active ? (int) now()->diffInSeconds($r->expires_at, true) : 0,
            'event' => $this->eventData($r->event),
            'items' => collect($r->items)->map(fn ($l) => $l + ['line_total' => $l['unit_price'] * $l['quantity']])->values(),
            'subtotal' => $amounts['subtotal'],
            'service_fee' => $amounts['service_fee'],
            'total' => $amounts['total'],
            'order' => $r->order ? ['reference' => $r->order->reference, 'status' => $r->order->status, 'key' => self::accessKey($r->order)] : null,
        ];
    }

    private function orderData(Order $o): array
    {
        $o->loadMissing('event.organizer', 'items.ticketCategory', 'tickets.category', 'reservation', 'payments');
        $paid = $o->status === 'paid';
        $payment = $o->payments->where('status', 'success')->last() ?? $o->payments->sortBy('id')->last();

        return [
            'reference' => $o->reference,
            'key' => self::accessKey($o),
            'status' => $o->status,
            'event' => $this->eventData($o->event),
            'buyer' => ['name' => $o->buyer_name, 'email' => $o->buyer_email, 'phone' => $o->buyer_phone],
            'items' => $o->items->map(fn ($i) => [
                'name' => $i->ticketCategory?->name,
                'quantity' => $i->quantity,
                'unit_price' => $i->unit_price,
                'line_total' => $i->line_total,
            ])->values(),
            'subtotal' => $o->subtotal,
            'service_fee' => $o->service_fee,
            'total' => $o->total,
            'expires_at' => $o->reservation?->expires_at?->toIso8601String(),
            'seconds_left' => $o->status === 'pending' && $o->reservation && $this->ticketing->isActive($o->reservation)
                ? (int) now()->diffInSeconds($o->reservation->expires_at, true) : 0,
            'paid_at' => $o->paid_at?->toIso8601String(),
            // The latest attempt (or the one that paid): the checkout page shows "approve on your phone"
            // while it is pending, and opens redirect_url when the provider has an approval page (Wave).
            'payment' => $payment ? [
                'provider' => $payment->provider,
                'reference' => $payment->reference,
                'status' => $payment->status,
                'phone' => $payment->payer_phone,
                'redirect_url' => $payment->status === 'pending' ? ($payment->raw_payload['redirect_url'] ?? null) : null,
                'failed' => in_array($payment->status, ['failed', 'expired'], true) && $payment->failure_reason !== 'superseded',
            ] : null,
            // Providers checkout may offer: the others show as "coming soon".
            'providers' => collect($this->gateway->availability())->map(fn ($ok, $key) => ['key' => $key, 'available' => $ok])->values(),
            // Local/demo: payments are simulated, no money is taken (shown on the payment step).
            'sandbox' => (bool) config('eventic.payments_sandbox'),
            'created_at' => $o->created_at->toIso8601String(),
            'tickets' => $paid ? $o->tickets->map(fn (Ticket $t) => [
                'code' => $t->code,
                'qr' => $this->ticketing->qrPayload($t),
                'category' => $t->category?->name,
                'seat_no' => $t->seat_no,
                'holder_name' => $t->holder_name,
                'status' => $t->status,
            ])->values() : [],
        ];
    }
}
