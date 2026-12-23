<?php

namespace App\Payments\Concerns;

use App\Payments\ProviderUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * One way to call a provider's API for every gateway, so that timeouts and "try again later"
 * mean the same thing everywhere.
 */
trait SendsProviderRequests
{
    abstract protected function http(): PendingRequest;

    abstract protected function label(): string;

    /**
     * Sends one request. A network failure, a timeout, a 5xx or a 429 means "try again later" and
     * throws; any other answer, a 4xx included, is returned for the caller to read.
     *
     * @param  callable(PendingRequest): Response  $request
     *
     * @throws ProviderUnavailable
     */
    protected function send(callable $request): Response
    {
        try {
            $response = $request($this->http());
        } catch (ConnectionException $e) {
            throw ProviderUnavailable::from($this->label(), $e->getMessage());
        }

        if ($response->serverError() || $response->status() === 429) {
            throw ProviderUnavailable::from($this->label(), 'HTTP '.$response->status());
        }

        return $response;
    }
}
