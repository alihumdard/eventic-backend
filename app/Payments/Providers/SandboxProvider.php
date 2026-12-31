<?php

namespace App\Payments\Providers;

use App\Models\Order;
use App\Models\Payment;
use App\Payments\InvalidSignature;
use App\Payments\ProviderResult;
use App\Payments\WebhookResult;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Simulated provider for local work and demos (EVENTIC_PAYMENTS_SANDBOX=true). It behaves like a real
 * one: the payment starts "pending", the buyer's approval arrives after a few seconds (seen by status
 * polling, or by a signed callback to /webhooks/{provider}), and a paying number ending in 0000 is
 * refused. No money moves. Callback signature: header X-Sandbox-Signature = hex HMAC-SHA256 of the
 * raw body with the app key.
 */
class SandboxProvider extends BaseProvider
{
    public const APPROVAL_SECONDS = 6;

    public function isConfigured(): bool
    {
        return true;
    }

    public function initiate(Payment $payment, Order $order): ProviderResult
    {
        return ProviderResult::pending('SBX-'.Str::upper(Str::random(10)), null, [
            'sandbox' => true,
            'decide_at' => now()->addSeconds(self::APPROVAL_SECONDS)->toIso8601String(),
            'outcome' => str_ends_with(preg_replace('/\D+/', '', (string) $payment->payer_phone), '0000') ? 'failed' : 'success',
        ]);
    }

    public function status(Payment $payment): ProviderResult
    {
        $raw = (array) $payment->raw_payload;
        if (now()->lt($raw['decide_at'] ?? now())) {
            return ProviderResult::pending($payment->provider_ref);
        }

        return ($raw['outcome'] ?? 'success') === 'failed'
            ? ProviderResult::failed('sandbox_refused', $payment->provider_ref)
            : ProviderResult::success($payment->provider_ref, $payment->amount);
    }

    /** Body: {"reference": "PAY-…", "status": "success" | "failed"}. */
    public function parseWebhook(Request $request): ?WebhookResult
    {
        if (! hash_equals(self::sign($request->getContent()), (string) $request->header('X-Sandbox-Signature'))) {
            throw new InvalidSignature('Sandbox signature mismatch.');
        }
        $status = $request->input('status');
        $result = match ($status) {
            'success' => ProviderResult::success(null, $request->integer('amount') ?: null),
            'failed' => ProviderResult::failed('sandbox_refused'),
            default => ProviderResult::pending(),
        };

        return new WebhookResult($request->input('reference'), null, $result);
    }

    public static function sign(string $body): string
    {
        return hash_hmac('sha256', $body, (string) config('app.key'));
    }
}
