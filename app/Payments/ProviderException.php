<?php

namespace App\Payments;

/** The provider could not be reached, refused the request, or is not connected yet. */
class ProviderException extends \RuntimeException
{
    public static function notConnected(string $provider): self
    {
        return new self("Payment provider {$provider} is not connected.");
    }
}
