<?php

namespace App\Services;

use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Database\Eloquent\Model;

final class WebhookDispatcher
{
    public function dispatch(WebhookEndpoint $endpoint, string $event, string $eventId, Model $subject): void
    {
        $payload = ['event' => $event, 'data' => ['type' => $subject->getMorphClass(), 'id' => $subject->getKey()]];
        $delivery = WebhookDelivery::query()->firstOrCreate(
            ['webhook_endpoint_id' => $endpoint->id, 'event' => $event, 'event_id' => $eventId],
            [
                'payload' => $payload,
                // DeliverWebhookJob signs the exact body it sends.
                'signature' => '',
                'status' => 'pending',
            ],
        );
        if ($delivery->wasRecentlyCreated) {
            DeliverWebhookJob::dispatch((int) $delivery->tenant_id, (int) $delivery->id)->onQueue('integrations');
        }
    }
}
