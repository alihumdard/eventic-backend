<?php

namespace App\Services;

use App\Models\Event;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Reservation;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\User;
use App\Mail\OrderTickets;
use App\Notifications\InAppNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Inventory and ticket issuing (sections 6, 7 and 8.1).
 *
 * Stock of a category = quota − sold − held, where "held" is what active, unexpired reservations
 * keep for 10 minutes during checkout. Every change locks the category rows (SELECT … FOR UPDATE)
 * inside a transaction, so two buyers can never take the same last seat and sold never exceeds quota.
 * Tickets are created only when an order is paid (online) or recorded by staff (box office).
 */
class Ticketing
{
    /** Most tickets in one box office sale. */
    public const BOX_OFFICE_MAX = 50;

    /** Quantities held by active reservations, keyed by category id. */
    public function held(int $eventId, ?int $exceptReservationId = null): array
    {
        $held = [];
        Reservation::where('event_id', $eventId)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->when($exceptReservationId, fn ($q) => $q->where('id', '!=', $exceptReservationId))
            ->pluck('items')
            ->each(function ($items) use (&$held) {
                foreach ($items as $item) {
                    $held[$item['category_id']] = ($held[$item['category_id']] ?? 0) + $item['quantity'];
                }
            });

        return $held;
    }

    /**
     * Hold tickets for checkout. $items: [category_id => quantity]. A previous reservation of the
     * same buyer ($replace token) is released in the same transaction, so changing the quantity on
     * the checkout page never counts the buyer's own hold against them.
     */
    public function reserve(Event $event, array $items, ?User $user = null, ?string $replace = null, bool $boxOffice = false): Reservation
    {
        $items = array_filter(array_map('intval', $items), fn ($q) => $q > 0);
        if (! $items) {
            throw ValidationException::withMessages(['items' => __('checkout.choose_tickets')]);
        }
        // The box office also sells at the door once the event has started, until it ends.
        if ($boxOffice ? ! $event->isOpenForBoxOffice() : ! $event->isOnSale()) {
            throw ValidationException::withMessages(['items' => __('checkout.not_on_sale')]);
        }
        $max = $boxOffice ? self::BOX_OFFICE_MAX : $event->max_tickets_per_order;
        if (array_sum($items) > $max) {
            throw ValidationException::withMessages(['items' => __('checkout.max_per_order', ['max' => $max])]);
        }

        return DB::transaction(function () use ($event, $items, $user, $replace) {
            $categories = TicketCategory::where('event_id', $event->id)
                ->whereIn('id', array_keys($items))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $old = $replace ? Reservation::where('token', $replace)->where('event_id', $event->id)->where('status', 'active')->first() : null;
            $held = $this->held($event->id, $old?->id);

            $lines = [];
            foreach ($items as $categoryId => $quantity) {
                $category = $categories->get($categoryId);
                if (! $category || ! $category->is_active) {
                    throw ValidationException::withMessages(['items' => __('checkout.category_unavailable')]);
                }
                $left = $category->quota - $category->sold - ($held[$categoryId] ?? 0);
                if ($quantity > $left) {
                    throw ValidationException::withMessages(['items' => $left > 0
                        ? __('checkout.only_left', ['count' => $left, 'name' => $category->name])
                        : __('checkout.sold_out', ['name' => $category->name])]);
                }
                $lines[] = [
                    'category_id' => $category->id,
                    'name' => $category->name,
                    'quantity' => $quantity,
                    'unit_price' => $category->price,
                ];
            }

            $old?->update(['status' => 'released']);

            return Reservation::create([
                'token' => (string) Str::uuid(),
                'event_id' => $event->id,
                'user_id' => $user?->id,
                'items' => $lines,
                'status' => 'active',
                'expires_at' => now()->addMinutes(config('eventic.reservation_minutes')),
            ]);
        });
    }

    public function isActive(Reservation $reservation): bool
    {
        return $reservation->status === 'active' && $reservation->expires_at->isFuture();
    }

    /** Subtotal, service fee, total and commission (FCFA integers) for reservation lines. */
    public function amounts(array $lines, float $commissionRate): array
    {
        $subtotal = (int) collect($lines)->sum(fn ($l) => $l['unit_price'] * $l['quantity']);
        $fee = $subtotal > 0 ? (int) \App\Models\Setting::get('service_fee', config('eventic.service_fee')) : 0;

        return [
            'subtotal' => $subtotal,
            'service_fee' => $fee,
            'total' => $subtotal + $fee,
            'commission_rate' => $commissionRate,
            'commission_amount' => (int) round($subtotal * $commissionRate / 100),
        ];
    }

    /**
     * Mark an order paid and issue its tickets, once (repeated calls change nothing).
     * Seats are numbered per category (prefix + running number); each ticket gets a random code
     * and an HMAC-SHA256 signature that the scanner checks before the ticket status.
     */
    public function markPaid(Order $order): Order
    {
        $issued = DB::transaction(function () use ($order) {
            $order = Order::whereKey($order->id)->lockForUpdate()->first();
            if ($order->status === 'paid') {
                return false;
            }
            $order->load('items', 'event.organizer');

            $categories = TicketCategory::whereIn('id', $order->items->pluck('ticket_category_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($order->items as $item) {
                $category = $categories->get($item->ticket_category_id);
                if ($category->sold + $item->quantity > $category->quota) {
                    // Only possible when a payment arrives after its hold expired and the seats were sold.
                    throw new \RuntimeException("Category {$category->id} would be oversold by order {$order->reference}.");
                }
                for ($i = 0; $i < $item->quantity; $i++) {
                    $code = $this->newCode();
                    Ticket::create([
                        'order_id' => $order->id,
                        'event_id' => $order->event_id,
                        'ticket_category_id' => $category->id,
                        'code' => $code,
                        'qr_signature' => $this->sign($code, $order->event_id),
                        'holder_name' => $order->buyer_name,
                        'seat_no' => ($category->seat_prefix ?: '').str_pad((string) $category->next_seat_no, 3, '0', STR_PAD_LEFT),
                        'status' => 'valid',
                    ]);
                    $category->next_seat_no++;
                }
                $category->sold += $item->quantity;
                $category->save();
            }

            $order->update(['status' => 'paid', 'paid_at' => now()]);
            $order->reservation?->update(['status' => 'converted']);

            // Ledger (section 9: commission written at order time). The organizer row is locked so two
            // orders paid at the same moment cannot both read the same running balance.
            if ($order->subtotal > 0 && $order->event->organizer_id && $organizer = Organizer::whereKey($order->event->organizer_id)->lockForUpdate()->first()) {
                $balance = $organizer->balance();
                LedgerEntry::create(['organizer_id' => $organizer->id, 'order_id' => $order->id, 'type' => 'sale', 'amount' => $order->subtotal, 'balance_after' => $balance += $order->subtotal, 'description' => $order->reference]);
                if ($order->commission_amount > 0) {
                    LedgerEntry::create(['organizer_id' => $organizer->id, 'order_id' => $order->id, 'type' => 'commission', 'amount' => -$order->commission_amount, 'balance_after' => $balance - $order->commission_amount, 'description' => $order->reference]);
                }
            }

            return true;
        });

        $order = $order->fresh(['items', 'tickets']);
        // Step 6: e-tickets by e-mail, once, after the commit (queued; box office orders have no e-mail).
        if ($issued && $order->buyer_email) {
            Mail::to($order->buyer_email, $order->buyer_name)->queue(new OrderTickets($order));
        }
        if ($issued && $user = $order->accountHolder()) {
            $order->loadMissing('event');
            $user->notify(new InAppNotice('booking', 'booking_confirmed', [
                'event_fr' => $order->event->title('fr'),
                'event_en' => $order->event->title('en'),
                'ref' => $order->reference,
                'count' => $order->tickets->count(),
            ], '/orders/'.$order->reference.'/success?key='.$order->accessKey()));
        }
        if ($issued) {
            app(SalesAlerts::class)->orderIssued($order);
        }

        return $order;
    }

    /** The QR payload: "EVT1.{code}.{signature}". */
    public function qrPayload(Ticket $ticket): string
    {
        return "EVT1.{$ticket->code}.{$ticket->qr_signature}";
    }

    public function sign(string $code, int $eventId): string
    {
        return hash_hmac('sha256', $code.'|'.$eventId, (string) (config('eventic.qr_secret') ?: config('app.key')));
    }

    public function verify(string $code, int $eventId, string $signature): bool
    {
        return hash_equals($this->sign($code, $eventId), $signature);
    }

    /** Releases reservations whose hold is over. Returns how many were expired. */
    public function expireReservations(): int
    {
        $ids = Reservation::where('status', 'active')->where('expires_at', '<=', now())->pluck('id');
        Reservation::whereIn('id', $ids)->update(['status' => 'expired']);
        // Pending orders whose hold is gone (expired, or released when the buyer changed the tickets).
        Order::where('status', 'pending')
            ->whereHas('reservation', fn ($q) => $q->whereIn('status', ['expired', 'released']))
            ->update(['status' => 'expired']);

        return $ids->count();
    }

    private function newCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (Ticket::where('code', $code)->exists());

        return $code;
    }
}
