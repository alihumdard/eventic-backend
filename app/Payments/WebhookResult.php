<?php

namespace App\Payments;

/** A verified callback: which payment it is about (our reference or the provider's) and its result. */
final class WebhookResult
{
    public function __construct(
        public readonly ?string $reference,
        public readonly ?string $providerRef,
        public readonly ProviderResult $result,
    ) {}
}
