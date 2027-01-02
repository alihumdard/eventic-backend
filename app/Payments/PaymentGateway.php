<?php

namespace App\Payments;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentReconciliation;
use App\Models\PaymentWebhook;
use App\Payments\Providers\AirtelMoneyProvider;
use App\Payments\Providers\SandboxProvider;
use App\Payments\Providers\UnconnectedProvider;
use App\Payments\Providers\WaveProvider;
use App\Services\Ticketing;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The one payment interface of section 9: initiate · verify · webhook · reconcile (· refund later).
 *
 * Payment states: pending → success | failed | expired (refunded comes with refunds).
 * Idempotency: every payment has a unique reference (PAY-…) that is sent to the provider; a result
 * is applied under a row lock, so repeated callbacks and polls never issue tickets twice
 * (Ticketing::markPaid is itself idempotent). Fallback: when no callback arrives, the provider is
 * polled, with back-off, and once more when the 10-minute hold ends.
 */
class PaymentGateway
{
    /** @var array<string, PaymentProvider> */
    private array $providers = [];

    public function __construct(private Ticketing $ticketing) {}

    public function provider(string $key): PaymentProvider
    {
        if (! in_array($key, config('eventic.payment_providers'), true)) {
            throw new ProviderException("Unknown payment provider {$key}.");
        }

        return $this->providers[$key] ??= config('eventic.payments_sandbox')
            ? new SandboxProvider($key)
            : match ($key) {
                'wave' => new WaveProvider(),
                'airtel' => new AirtelMoneyProvider(),
                default => new UnconnectedProvider($key),
            };
    }

    /** Which providers checkout may offer: [key => bool]. */
    public function availability(): array
    {
        return collect(config('eventic.payment_providers'))
            ->mapWithKeys(fn (string $key) => [$key => $this->provider($key)->isConfigured()])
            ->all();
    }

    /**
     * Start a mobile money payment for a pending order. A repeated click (same provider and number
     * within 90 seconds) returns the payment already started; an older attempt is checked once and
     * then replaced.
     *
     * @throws ProviderException
     */
    public function start(Order $order, string $key, string $phone): Payment
    {
        $provider = $this->provider($key);
        if (! $provider->isConfigured()) {
            throw ProviderException::notConnected($key);
        }

        foreach ($order->payments()->where('status', 'pending')->orderBy('id')->get() as $old) {
            if ($old->provider === $key && $old->payer_phone === $phone && $old->created_at->gt(now()->subSeconds(90))) {
                return $old;
            }
            $old = $this->refresh($old, force: true);
            if ($order->fresh()->status === 'paid') {
                return $old;
            }
            if ($old->status === 'pending') {
                $old->update(['status' => 'failed', 'failure_reason' => 'superseded']);
            }
        }

        $payment = Payment::create([
            'order_id' => $order->id,
            'reference' => $this->newReference(),
            'provider' => $key,
            'method' => 'mobile_money',
            'payer_phone' => $phone,
            'amount' => $order->total,
            'currency' => config('eventic.currency'),
            'status' => 'pending',
        ]);

        try {
            $result = $provider->initiate($payment, $order);
        } catch (ProviderException $e) {
            $payment->update(['status' => 'failed', 'failure_reason' => Str::limit($e->getMessage(), 180)]);
            Log::warning("Payment {$payment->reference} could not start", ['provider' => $key, 'error' => $e->getMessage()]);
            throw $e;
        }

        $payment->update([
            'provider_ref' => $result->providerRef,
            'raw_payload' => array_filter($result->raw + ['redirect_url' => $result->redirectUrl], fn ($v) => $v !== null),
        ]);
        AuditLog::record('payment.started', $payment, ['provider' => $key, 'order' => $order->reference, 'amount' => $payment->amount]);

        return $result->status === ProviderResult::PENDING ? $payment : $this->apply($payment, $result, 'initiate');
    }

    /** Ask the provider for the status of a pending payment, when it is due (or always with $force). */
    public function refresh(Payment $payment, bool $force = false): Payment
    {
        if ($payment->status !== 'pending' || (! $force && ! $this->isDue($payment))) {
            return $payment;
        }
        $payment->forceFill(['checked_at' => now(), 'poll_attempts' => $payment->poll_attempts + 1])->save();
        try {
            $result = $this->provider($payment->provider)->status($payment);
        } catch (ProviderException $e) {
            Log::warning("Payment {$payment->reference}: status check failed", ['error' => $e->getMessage()]);

            return $payment;
        }

        return $this->apply($payment, $result, 'poll');
    }

    /**
     * Apply a provider result. Success issues the tickets (once); a failure only changes a pending
     * payment. A success that arrives after another payment already paid the order, or after the
     * seats were sold, is kept and flagged for a refund in the audit log.
     */
    public function apply(Payment $payment, ProviderResult $result, string $source): Payment
    {
        if ($result->status === ProviderResult::PENDING) {
            if ($result->providerRef && ! $payment->provider_ref) {
                $payment->update(['provider_ref' => $result->providerRef]);
            }

            return $payment;
        }

        $settle = DB::transaction(function () use ($payment, $result, $source) {
            $p = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if ($p->status === $result->status) {
                return false; // repeated callback or poll
            }
            if ($p->status === 'success') {
                AuditLog::record('payment.conflict', $p, ['provider_says' => $result->status, 'source' => $source]);

                return false;
            }
            if ($result->status === ProviderResult::SUCCESS) {
                if ($result->amount !== null && $result->amount !== $p->amount) {
                    $p->update(['failure_reason' => 'amount_mismatch']);
                    AuditLog::record('payment.amount_mismatch', $p, ['expected' => $p->amount, 'received' => $result->amount, 'source' => $source]);

                    return false;
                }
                $p->update([
                    'status' => 'success',
                    'failure_reason' => null,
                    'paid_at' => now(),
                    'provider_ref' => $p->provider_ref ?: $result->providerRef,
                    'raw_payload' => ((array) $p->raw_payload) + ['confirmed_by' => $source, 'confirmation' => $result->raw],
                ]);

                return true;
            }
            if ($p->status === 'pending') {
                $p->update(['status' => 'failed', 'failure_reason' => Str::limit($result->reason ?? 'failed', 180)]);
                AuditLog::record('payment.failed', $p, ['reason' => $result->reason, 'source' => $source]);
            }

            return false;
        });

        $payment = $payment->fresh();
        if ($settle) {
            $this->settleOrder($payment, $source);
        }

        return $payment;
    }

    private function settleOrder(Payment $payment, string $source): void
    {
        $order = $payment->order;
        AuditLog::record('payment.success', $payment, ['order' => $order->reference, 'amount' => $payment->amount, 'source' => $source]);
        if ($order->status === 'paid') {
            AuditLog::record('payment.refund_needed', $payment, ['reason' => 'order_already_paid', 'order' => $order->reference]);

            return;
        }
        // The order was cancelled meanwhile (event cancelled, or the box office gave up): no ticket, refund.
        if ($order->status === 'cancelled' || $order->event?->status === 'cancelled') {
            AuditLog::record('payment.refund_needed', $payment, ['reason' => 'order_cancelled', 'order' => $order->reference]);

            return;
        }
        try {
            $this->ticketing->markPaid($order);
        } catch (\RuntimeException $e) {
            // Paid after the hold ended and the seats were sold to someone else.
            $payment->update(['failure_reason' => 'paid_after_sold_out']);
            AuditLog::record('payment.refund_needed', $payment, ['reason' => 'sold_out', 'order' => $order->reference, 'error' => $e->getMessage()]);
            Log::error("Payment {$payment->reference} succeeded but order {$order->reference} could not be issued", ['error' => $e->getMessage()]);
        }
    }

    /**
     * POST /webhooks/{provider}. Every callback is logged; the reply tells the provider whether to
     * retry (only on our own errors).
     *
     * @return array{0: int, 1: array}
     */
    public function handleWebhook(string $key, Request $request): array
    {
        $log = PaymentWebhook::create([
            'provider' => Str::limit($key, 20, ''),
            'headers' => collect($request->headers->all())->except(['authorization', 'cookie'])->map(fn ($v) => implode(', ', $v))->all(),
            'body' => Str::limit($request->getContent(), 65000, ''),
            'ip' => $request->ip(),
        ]);
        $done = function (int $code, string $outcome, ?string $note = null, ?Payment $payment = null) use ($log) {
            $log->update(['outcome' => $outcome, 'note' => $note, 'payment_id' => $payment?->id]);

            return [$code, ['ok' => $code < 300, 'outcome' => $outcome]];
        };

        if (! in_array($key, config('eventic.payment_providers'), true)) {
            return $done(404, 'rejected', 'unknown provider');
        }
        $ips = array_filter(array_map('trim', explode(',', (string) config("eventic.providers.{$key}.webhook_ips"))));
        if (! config('eventic.payments_sandbox') && $ips && ! in_array($request->ip(), $ips, true)) {
            return $done(403, 'rejected', 'ip not allowed');
        }

        $provider = $this->provider($key);
        try {
            $webhook = $provider->parseWebhook($request);
        } catch (InvalidSignature $e) {
            return $done(401, 'rejected', Str::limit($e->getMessage(), 180));
        } catch (ProviderException $e) {
            return $done(404, 'rejected', Str::limit($e->getMessage(), 180));
        }
        $log->update(['signature_ok' => true]);
        if (! $webhook) {
            return $done(200, 'ignored', 'no payment result');
        }

        $payment = Payment::where('provider', $key)
            ->where(fn ($q) => $q
                ->when($webhook->reference, fn ($q) => $q->orWhere('reference', $webhook->reference))
                ->when($webhook->providerRef, fn ($q) => $q->orWhere('provider_ref', $webhook->providerRef)))
            ->when(! $webhook->reference && ! $webhook->providerRef, fn ($q) => $q->whereRaw('1 = 0'))
            ->first();
        if (! $payment) {
            return $done(200, 'ignored', 'unknown payment');
        }

        $result = $webhook->result;
        if ($provider->confirmsWebhookByStatus() && $result->status !== ProviderResult::PENDING) {
            try {
                $result = $provider->status($payment);
            } catch (ProviderException $e) {
                return $done(503, 'error', Str::limit('status check failed: '.$e->getMessage(), 180), $payment);
            }
        }
        $payment = $this->apply($payment, $result, 'webhook');

        return $done(200, 'processed', $payment->status, $payment);
    }

    /**
     * Scheduled every minute: poll the pending payments that are due, and always those whose hold has
     * just ended (section 8.1: poll the provider, then release the reservation). Payments still
     * pending after a day are marked expired. Returns how many were checked.
     */
    public function pollPending(): int
    {
        Payment::where('status', 'pending')->where('method', 'mobile_money')->where('created_at', '<', now()->subDay())
            ->update(['status' => 'expired', 'failure_reason' => 'no_answer']);

        $checked = 0;
        Payment::where('status', 'pending')->where('method', 'mobile_money')
            ->with('order.reservation')
            ->orderBy('id')
            ->each(function (Payment $payment) use (&$checked) {
                $holdOver = ($expires = $payment->order?->reservation?->expires_at) && $expires->isPast() && ! $payment->checked_at?->gt($expires);
                if ($holdOver || $this->isDue($payment)) {
                    $this->refresh($payment, force: true);
                    $checked++;
                }
            });

        return $checked;
    }

    /**
     * Daily reconciliation for one provider and one day (Africa/Niamey): each payment of the day is
     * checked at the provider. A success we missed is recovered (tickets issued); a success the
     * provider does not confirm is reported for review.
     */
    public function reconcile(string $key, CarbonImmutable $day): PaymentReconciliation
    {
        $tz = config('app.timezone');
        $from = $day->setTimezone('Africa/Niamey')->startOfDay()->setTimezone($tz);
        $payments = Payment::where('provider', $key)->where('method', 'mobile_money')
            ->whereBetween('created_at', [$from, $from->addDay()->subSecond()])
            ->orderBy('id')->get();

        $provider = $this->provider($key);
        $mismatches = [];
        $checked = 0;
        if ($provider->isConfigured()) {
            foreach ($payments as $payment) {
                if ($payment->failure_reason === 'superseded' && ! $payment->provider_ref) {
                    continue;
                }
                try {
                    $result = $provider->status($payment);
                } catch (ProviderException $e) {
                    $mismatches[] = ['payment' => $payment->reference, 'issue' => 'unreachable', 'detail' => Str::limit($e->getMessage(), 120)];
                    continue;
                }
                $checked++;
                if ($payment->status === 'success' && $result->status !== ProviderResult::SUCCESS) {
                    $mismatches[] = ['payment' => $payment->reference, 'issue' => 'not_confirmed_by_provider', 'provider_status' => $result->status];
                } elseif ($payment->status !== 'success' && $result->status === ProviderResult::SUCCESS) {
                    $payment = $this->apply($payment, $result, 'reconcile');
                    $mismatches[] = ['payment' => $payment->reference, 'issue' => 'success_recovered', 'status_now' => $payment->status];
                } elseif ($result->amount !== null && $result->amount !== $payment->amount) {
                    $mismatches[] = ['payment' => $payment->reference, 'issue' => 'amount', 'ours' => $payment->amount, 'provider' => $result->amount];
                }
            }
        }

        $payments = $payments->fresh();
        $success = $payments->where('status', 'success');

        return PaymentReconciliation::updateOrCreate(
            ['provider' => $key, 'date' => $day->setTimezone('Africa/Niamey')->toDateString()],
            [
                'payments_count' => $payments->count(),
                'success_count' => $success->count(),
                'success_total' => (int) $success->sum('amount'),
                'checked_count' => $checked,
                'status' => ! $provider->isConfigured() ? 'skipped' : ($mismatches ? 'mismatch' : 'ok'),
                'mismatches' => $mismatches ?: null,
            ],
        );
    }

    /** Back-off: every few seconds for the first minute, then every 30 s, then every 5 min after 30 min. */
    private function isDue(Payment $payment): bool
    {
        $step = max(1, (int) config('eventic.payment_poll_seconds'));
        $age = $payment->created_at->diffInSeconds(now(), true);
        $wait = $age < 60 ? $step : ($age < 1800 ? 30 : 300);
        $last = $payment->checked_at ?? $payment->created_at;

        return $last->diffInSeconds(now(), true) >= $wait;
    }

    private function newReference(): string
    {
        do {
            $ref = 'PAY-'.Str::upper(Str::random(12));
        } while (Payment::where('reference', $ref)->exists());

        return $ref;
    }
}
