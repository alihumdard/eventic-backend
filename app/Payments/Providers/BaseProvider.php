<?php

namespace App\Payments\Providers;

use App\Models\Payment;
use App\Models\Setting;
use App\Payments\PaymentProvider;
use App\Payments\ProviderException;
use App\Payments\ProviderResult;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

abstract class BaseProvider implements PaymentProvider
{
    public function __construct(protected string $key) {}

    public function key(): string
    {
        return $this->key;
    }

    /** A credential: super admin setting first (encrypted in the database), then config/env. */
    protected function credential(string $name): ?string
    {
        $value = Setting::get("payments.{$this->key}.{$name}") ?? config("eventic.providers.{$this->key}.{$name}");

        return $value === null || $value === '' ? null : (string) $value;
    }

    protected function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) $this->credential('base_url'), '/'))
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            ->connectTimeout(8);
    }

    public function confirmsWebhookByStatus(): bool
    {
        return false;
    }

    public function refund(Payment $payment): ProviderResult
    {
        throw new ProviderException("Refunds through {$this->key} are planned for a later release.");
    }

    /** Local Niger number without the country code (227) and the plus sign, e.g. 90123456. */
    protected function localMsisdn(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return str_starts_with($digits, '227') && strlen($digits) > 8 ? substr($digits, 3) : $digits;
    }

    /** International form: +22790123456. */
    protected function e164(?string $phone): string
    {
        return '+227'.$this->localMsisdn($phone);
    }
}
