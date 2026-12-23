<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessWebhookEvent;
use App\Models\WebhookEvent;
use App\Payments\GatewayManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /webhooks/{provider}. Checks the signature, stores the event, queues it and answers at once.
 *
 * The work is not done here because providers treat a slow answer as a failure and send the same
 * event again. Storing first and answering 200 means the event is safe with us before the
 * provider stops retrying; the queue then settles it, with its own retries if the provider's API
 * is down.
 */
class WebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, GatewayManager $gateways): JsonResponse
    {
        $gateway = $gateways->get($provider);
        $body = $request->getContent();

        if (strlen($body) > config('payments.webhooks.max_bytes')) {
            return response()->json(['message' => 'Payload too large.'], 413);
        }

        if (! $gateway->hasValidSignature($request)) {
            // Logged without the body: a request that failed its signature is exactly the one whose
            // contents should not be copied into our storage.
            Log::warning('Refused a webhook with a missing or wrong signature.', ['provider' => $provider, 'ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $payload = json_decode($body, true);

        if (! is_array($payload)) {
            return response()->json(['message' => 'The body is not JSON.'], 400);
        }

        $event = $gateway->parseEvent($payload);

        $stored = WebhookEvent::createOrFirst(
            ['provider' => $provider, 'payload_hash' => hash('sha256', $body)],
            ['event_type' => mb_substr($event->type, 0, 64), 'reference' => $event->reference, 'payload' => $payload],
        );

        // The same delivery sent again is already stored and queued, so it is not queued twice.
        if ($stored->wasRecentlyCreated) {
            ProcessWebhookEvent::dispatch($stored);
        }

        return response()->json(['received' => true]);
    }
}
