<?php

namespace App\Payments;

/**
 * The provider answered and refused the request, for example a wrong key or a bad field. Trying
 * again will not help until something is changed.
 */
final class ProviderRejected extends ProviderException
{
    public static function from(string $provider, string $reason): self
    {
        return new self("{$provider} refused the request: {$reason}");
    }
}
