<?php

namespace App\Payments;

/**
 * The provider could not be reached, timed out, or answered with a server error. Safe to try
 * again later.
 */
final class ProviderUnavailable extends ProviderException
{
    public static function from(string $provider, string $reason): self
    {
        return new self("{$provider} is not available right now: {$reason}");
    }
}
