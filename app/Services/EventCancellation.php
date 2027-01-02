<?php

namespace App\Services;

use App\Mail\EventCancelled;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\Reservation;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\InAppNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Cancelling an event (section 10 "cancel events", section 11 "void on cancellation").
 *
 * - Sales stop: the event is "cancelled", holds are released, unpaid orders are cancelled.
 * - Every valid ticket becomes void, so the scanner refuses it (online, and offline after the next list download).
 * - Paid orders stay "paid": the money was received and is owed back to the buyers. They show in the
 *   buyer's "Cancelled" tab. The organizer's earnings on them are taken back in the ledger
 *   ("refund" −sale, "commission_refund" +commission), so the money to refund cannot be paid out.
 * - Refunds themselves are made by EvenTIC outside the platform for now; automated refunds are a
 *   later release (section 13). Each paid order is listed in the audit log as refund_needed.
 * - Buyers get an e-mail in their language, and an in-app notice when they have an account.
 */
class EventCancellation
{
    public function cancel(Event $event, User $by, string $reason): array
    {
        $stats = DB::transaction(function () use ($event, $by, $reason) {
            $event = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($event->status === 'cancelled') {
                throw ValidationException::withMessages(['reason' => __('event_cancel.already')]);
            }
            $end = $event->ends_at ?? $event->starts_at?->copy()->setTimezone(config('app.timezone'))->endOfDay();
            if ($end && $end->isPast()) {
                throw ValidationException::withMessages(['reason' => __('event_cancel.over')]);
            }

            $event->update([
                'status' => 'cancelled',
                'settings' => array_merge($event->settings ?? [], [
                    'cancellation' => ['reason' => $reason, 'at' => now()->toIso8601String(), 'by' => $by->id],
                ]),
            ]);
            Reservation::where('event_id', $event->id)->where('status', 'active')->update(['status' => 'released']);
            $unpaid = Order::where('event_id', $event->id)->where('status', 'pending')->update(['status' => 'cancelled', 'cancelled_at' => now()]);
            $voided = Ticket::where('event_id', $event->id)->where('status', 'valid')->update(['status' => 'void']);

            $paid = Order::where('event_id', $event->id)->where('status', 'paid')->get();
            if ($event->organizer_id && $paid->where('subtotal', '>', 0)->isNotEmpty()) {
                $organizer = Organizer::whereKey($event->organizer_id)->lockForUpdate()->first();
                $balance = $organizer->balance();
                foreach ($paid->where('subtotal', '>', 0) as $order) {
                    LedgerEntry::create(['organizer_id' => $organizer->id, 'order_id' => $order->id, 'type' => 'refund', 'amount' => -$order->subtotal, 'balance_after' => $balance -= $order->subtotal, 'description' => $order->reference]);
                    if ($order->commission_amount > 0) {
                        LedgerEntry::create(['organizer_id' => $organizer->id, 'order_id' => $order->id, 'type' => 'commission_refund', 'amount' => $order->commission_amount, 'balance_after' => $balance += $order->commission_amount, 'description' => $order->reference]);
                    }
                }
            }

            $stats = [
                'tickets_voided' => $voided,
                'orders_paid' => $paid->count(),
                'orders_unpaid_cancelled' => $unpaid,
                'refund_total' => (int) $paid->sum('total'),
            ];
            AuditLog::record('event.cancelled', $event, $stats + ['reason' => $reason]);
            foreach ($paid->where('total', '>', 0) as $order) {
                AuditLog::record('order.refund_needed', $order, ['reason' => 'event_cancelled', 'amount' => $order->total, 'channel' => $order->channel]);
            }

            return $stats + ['paid_ids' => $paid->pluck('id')->all()];
        });

        $this->tellBuyers($event->fresh(), $stats['paid_ids'], $reason);
        unset($stats['paid_ids']);

        return $stats;
    }

    /** After the commit: one e-mail per paid order, and an in-app notice for buyers with an account. */
    private function tellBuyers(Event $event, array $orderIds, string $reason): void
    {
        Order::whereIn('id', $orderIds)->with('event')->chunkById(100, function ($orders) use ($event, $reason) {
            foreach ($orders as $order) {
                try {
                    if ($order->buyer_email) {
                        Mail::to($order->buyer_email, $order->buyer_name)->queue(new EventCancelled($order, $reason));
                    }
                    $order->accountHolder()?->notify(new InAppNotice('event', 'event_cancelled', [
                        'event_fr' => $event->title('fr'),
                        'event_en' => $event->title('en'),
                        'ref' => $order->reference,
                    ], '/account/bookings?tab=cancelled'));
                } catch (\Throwable $e) {
                    report($e); // a mail failure never undoes the cancellation
                }
            }
        });
    }
}
