<?php

namespace App\Payments\Providers;

use App\Models\Order;
use App\Models\Payment;
use App\Payments\InvalidSignature;
use App\Payments\ProviderException;
use App\Payments\ProviderResult;
use App\Payments\WebhookResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;

/**
 * Wave, through its Checkout API: we open a checkout session and the buyer approves it in the
 * Wave app (wave_launch_url). Wave then calls our webhook, signed with the webhook secret.
 *
 * Written from Wave's public developer documentation. TODO(keys): test against the EvenTIC
 * merchant account once its API key and webhook secret arrive (section 9).
 */
class WaveProvider extends BaseProvider
{
    public function __construct()
    {
        parent::__construct('wave');
    }

    public function isConfigured(): bool
    {
        return $this->credential('api_key') !== null && $this->credential('webhook_secret') !== null;
    }

    public function initiate(Payment $payment, Order $order): ProviderResult
    {
        $back = rtrim((string) config('eventic.frontend_url'), '/').'/orders/'.$order->reference.'/success?key='.$order->accessKey();
        $response = $this->send(fn () => $this->client()
            ->withHeaders(['Idempotency-Key' => $payment->reference])
            ->post('/v1/checkout/sessions', [
                'amount' => (string) $payment->amount,
                'currency' => $payment->currency,
                'client_reference' => $payment->reference,
                'success_url' => $back,
                'error_url' => $back,
            ]));

        return ProviderResult::pending($response['id'] ?? null, $response['wave_launch_url'] ?? null, $response);
    }

    public function status(Payment $payment): ProviderResult
    {
        if (! $payment->provider_ref) {
            return ProviderResult::pending();
        }
        $session = $this->send(fn () => $this->client()->get('/v1/checkout/sessions/'.urlencode($payment->provider_ref)));

        return $this->fromSession($session);
    }

    /** Header "Wave-Signature: t=<timestamp>,v1=<hex HMAC-SHA256 of timestamp + raw body>". */
    public function parseWebhook(Request $request): ?WebhookResult
    {
        $secret = (string) $this->credential('webhook_secret');
        $parts = [];
        foreach (explode(',', (string) $request->header('Wave-Signature')) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$k][] = $v;
        }
        $timestamp = $parts['t'][0] ?? '';
        $expected = hash_hmac('sha256', $timestamp.$request->getContent(), $secret);
        $valid = $secret !== '' && $timestamp !== '' && collect($parts['v1'] ?? [])->contains(fn ($sig) => hash_equals($expected, $sig));
        if (! $valid || abs(time() - (int) $timestamp) > 600) {
            throw new InvalidSignature('Wave signature mismatch or too old.');
        }

        $type = (string) $request->input('type');
        $data = (array) $request->input('data', []);
        if (! str_starts_with($type, 'checkout.session.')) {
            return null;
        }

        return new WebhookResult($data['client_reference'] ?? null, $data['id'] ?? null, $this->fromSession($data));
    }

    private function fromSession(array $s): ProviderResult
    {
        $ref = $s['id'] ?? null;
        $amount = isset($s['amount']) ? (int) round((float) $s['amount']) : null;

        return match (true) {
            ($s['payment_status'] ?? null) === 'succeeded' => ProviderResult::success($s['transaction_id'] ?? $ref, $amount, $s),
            ($s['payment_status'] ?? null) === 'cancelled', ($s['checkout_status'] ?? null) === 'expired' => ProviderResult::failed($s['last_payment_error']['message'] ?? 'cancelled', $ref, $s),
            default => ProviderResult::pending($ref, $s['wave_launch_url'] ?? null, $s),
        };
    }

    private function client()
    {
        if (! $this->isConfigured()) {
            throw ProviderException::notConnected('wave');
        }

        return $this->http()->withToken((string) $this->credential('api_key'));
    }

    private function send(callable $call): array
    {
        try {
            $response = $call();
        } catch (ConnectionException $e) {
            throw new ProviderException('Wave unreachable: '.$e->getMessage(), 0, $e);
        }
        if ($response->failed()) {
            throw new ProviderException('Wave error '.$response->status().': '.($response->json('message') ?? $response->body()));
        }

        return (array) $response->json();
    }
}
