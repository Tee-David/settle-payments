<?php

namespace App\Payments;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Finds the gateway for a provider name taken from a URL.
 */
final class GatewayManager
{
    /** @var array<string, PaymentGateway> */
    private array $gateways = [];

    public function __construct(PaymentGateway ...$gateways)
    {
        foreach ($gateways as $gateway) {
            $this->gateways[$gateway->name()] = $gateway;
        }
    }

    public function get(string $name): PaymentGateway
    {
        $gateway = $this->gateways[$name] ?? throw new NotFoundHttpException("Unknown payment provider [{$name}].");

        if (! $gateway->isConfigured()) {
            throw new HttpException(503, "Payments through {$name} are turned off.");
        }

        return $gateway;
    }
}
