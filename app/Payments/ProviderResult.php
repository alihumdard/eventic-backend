<?php

namespace App\Payments;

/** What a provider says about one payment. */
final class ProviderResult
{
    public const PENDING = 'pending';
    public const SUCCESS = 'success';
    public const FAILED = 'failed';

    public function __construct(
        public readonly string $status,
        public readonly ?string $providerRef = null,
        /** Page the buyer must open to approve (Wave checkout); null for a phone prompt. */
        public readonly ?string $redirectUrl = null,
        /** Amount the provider reports, when it does: checked against the payment. */
        public readonly ?int $amount = null,
        public readonly ?string $reason = null,
        public readonly array $raw = [],
    ) {}

    public static function pending(?string $ref = null, ?string $redirectUrl = null, array $raw = []): self
    {
        return new self(self::PENDING, $ref, $redirectUrl, null, null, $raw);
    }

    public static function success(?string $ref = null, ?int $amount = null, array $raw = []): self
    {
        return new self(self::SUCCESS, $ref, null, $amount, null, $raw);
    }

    public static function failed(?string $reason = null, ?string $ref = null, array $raw = []): self
    {
        return new self(self::FAILED, $ref, null, null, $reason, $raw);
    }
}
