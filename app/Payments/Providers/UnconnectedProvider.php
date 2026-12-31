<?php

namespace App\Payments\Providers;

use App\Models\Order;
use App\Models\Payment;
use App\Payments\ProviderException;
use App\Payments\ProviderResult;
use App\Payments\WebhookResult;
use Illuminate\Http\Request;

/**
 * NITA and AMANA: no public payment API is known yet. Section 9: such a provider is connected
 * through a regional aggregator, or added in a later release without changing the platform.
 * Until then it is never offered at checkout (outside the sandbox).
 *
 * TODO(client): get the API documentation (or the aggregator) for NITA and AMANA, then replace
 * this class with a real adapter, as for Wave and Airtel Money.
 */
class UnconnectedProvider extends BaseProvider
{
    public function isConfigured(): bool
    {
        return false;
    }

    public function initiate(Payment $payment, Order $order): ProviderResult
    {
        throw ProviderException::notConnected($this->key);
    }

    public function status(Payment $payment): ProviderResult
    {
        throw ProviderException::notConnected($this->key);
    }

    public function parseWebhook(Request $request): ?WebhookResult
    {
        throw ProviderException::notConnected($this->key);
    }
}
