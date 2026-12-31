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
use Illuminate\Support\Facades\Cache;

/**
 * Airtel Money, through the Airtel Africa Open API (collection, "USSD push"): we ask Airtel to
 * collect the amount, and the buyer types the PIN in the prompt that appears on the phone.
 * Airtel then calls our callback; the callback is always confirmed with a status enquiry before
 * it counts, and is checked against its HMAC when "callback authentication" is on (webhook_secret).
 *
 * Written from Airtel's public developer documentation. TODO(keys): test on the UAT (sandbox)
 * server once the EvenTIC client id and secret arrive (section 9).
 */
class AirtelMoneyProvider extends BaseProvider
{
    public function __construct()
    {
        parent::__construct('airtel');
    }

    public function isConfigured(): bool
    {
        return $this->credential('client_id') !== null && $this->credential('client_secret') !== null;
    }

    public function initiate(Payment $payment, Order $order): ProviderResult
    {
        $country = $this->credential('country') ?? 'NE';
        $body = $this->send(fn () => $this->client()->post('/merchant/v1/payments/', [
            'reference' => 'EvenTIC '.$order->reference,
            'subscriber' => ['country' => $country, 'currency' => $payment->currency, 'msisdn' => $this->localMsisdn($payment->payer_phone)],
            'transaction' => ['amount' => $payment->amount, 'country' => $country, 'currency' => $payment->currency, 'id' => $payment->reference],
        ]));

        if (! ($body['status']['success'] ?? false)) {
            return ProviderResult::failed($body['status']['message'] ?? 'refused', null, $body);
        }

        return ProviderResult::pending($body['data']['transaction']['id'] ?? $payment->reference, null, $body);
    }

    /** Transaction enquiry: TS = success, TF = failed, TA / TIP = still in progress. */
    public function status(Payment $payment): ProviderResult
    {
        $body = $this->send(fn () => $this->client()->get('/standard/v1/payments/'.urlencode($payment->reference)));
        $tx = $body['data']['transaction'] ?? [];
        $ref = $tx['airtel_money_id'] ?? $tx['id'] ?? $payment->provider_ref;

        return match ($tx['status'] ?? null) {
            'TS' => ProviderResult::success($ref, null, $body),
            'TF', 'TE' => ProviderResult::failed($tx['message'] ?? 'failed', $ref, $body),
            default => ProviderResult::pending($ref, null, $body),
        };
    }

    public function parseWebhook(Request $request): ?WebhookResult
    {
        $tx = (array) $request->input('transaction', []);
        if ($secret = $this->credential('webhook_secret')) {
            $payload = $request->json()->all();
            unset($payload['hash']);
            $expected = base64_encode(hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $secret, true));
            if (! hash_equals($expected, (string) $request->input('hash'))) {
                throw new InvalidSignature('Airtel callback hash mismatch.');
            }
        }
        if (! isset($tx['id'])) {
            return null;
        }
        $result = match ($tx['status_code'] ?? null) {
            'TS' => ProviderResult::success($tx['airtel_money_id'] ?? null, null, $tx),
            'TF' => ProviderResult::failed($tx['message'] ?? 'failed', $tx['airtel_money_id'] ?? null, $tx),
            default => ProviderResult::pending(null, null, $tx),
        };

        return new WebhookResult($tx['id'], null, $result);
    }

    public function confirmsWebhookByStatus(): bool
    {
        return true;
    }

    private function client()
    {
        if (! $this->isConfigured()) {
            throw ProviderException::notConnected('airtel');
        }

        return $this->http()
            ->withToken($this->token())
            ->withHeaders(['X-Country' => $this->credential('country') ?? 'NE', 'X-Currency' => config('eventic.currency')]);
    }

    /** OAuth2 client-credentials token, cached until shortly before it expires. */
    private function token(): string
    {
        $cacheKey = 'payments.airtel.token.'.md5((string) $this->credential('client_id'));

        return Cache::remember($cacheKey, now()->addMinutes(50), function () {
            $body = $this->send(fn () => $this->http()->post('/auth/oauth2/token', [
                'client_id' => $this->credential('client_id'),
                'client_secret' => $this->credential('client_secret'),
                'grant_type' => 'client_credentials',
            ]));

            return $body['access_token'] ?? throw new ProviderException('Airtel returned no access token.');
        });
    }

    private function send(callable $call): array
    {
        try {
            $response = $call();
        } catch (ConnectionException $e) {
            throw new ProviderException('Airtel Money unreachable: '.$e->getMessage(), 0, $e);
        }
        if ($response->failed()) {
            throw new ProviderException('Airtel Money error '.$response->status().': '.$response->body());
        }

        return (array) $response->json();
    }
}
