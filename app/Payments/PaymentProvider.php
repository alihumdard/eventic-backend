<?php

namespace App\Payments;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\Request;

/**
 * One mobile money provider behind the payment gateway (section 9, figure 4). Checkout, orders and
 * reports only talk to PaymentGateway, so adding or replacing a provider changes nothing else.
 */
interface PaymentProvider
{
    /** wave | airtel | nita | amana */
    public function key(): string;

    /** True when the merchant credentials are set, so checkout may offer the provider. */
    public function isConfigured(): bool;

    /**
     * Ask the provider to collect $payment->amount from $payment->payer_phone. Usually returns
     * "pending": the buyer approves on the phone (USSD prompt or app), or opens redirectUrl.
     *
     * @throws ProviderException
     */
    public function initiate(Payment $payment, Order $order): ProviderResult;

    /** Current status at the provider (polling fallback and reconciliation). @throws ProviderException */
    public function status(Payment $payment): ProviderResult;

    /**
     * Check the callback's signature and read it. Returns null for callbacks that carry no
     * payment result (other event types).
     *
     * @throws InvalidSignature
     */
    public function parseWebhook(Request $request): ?WebhookResult;

    /** True when a callback must be confirmed with status() before it is trusted. */
    public function confirmsWebhookByStatus(): bool;

    /** Refunds are scheduled for a later release (section 13, screen 25). @throws ProviderException */
    public function refund(Payment $payment): ProviderResult;
}
