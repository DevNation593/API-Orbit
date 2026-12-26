<?php

namespace App\Listeners;

use App\Events\ContactCreated;
use App\Events\DealStageChanged;
use App\Events\LeadCreated;
use App\Events\QuoteAccepted;
use App\Events\TaskCompleted;
use App\Models\WebhookEndpoint;
use App\Services\WebhookDispatcher;
use App\Support\DomainEventSubject;
use App\Support\TenantContext;

class DispatchWebhooks
{
    public function __construct(private readonly WebhookDispatcher $webhooks) {}

    public function handle(ContactCreated|LeadCreated|DealStageChanged|TaskCompleted|QuoteAccepted $event): void
    {
        $subject = DomainEventSubject::of($event);
        $context = app(TenantContext::class);
        $previous = $context->id();
        $context->set((int) $subject->tenant_id);

        try {
            WebhookEndpoint::query()
                ->where('active', true)
                ->whereNotNull('events')
                ->get()
                ->filter(fn (WebhookEndpoint $endpoint): bool => in_array($event->type(), $endpoint->events ?? [], true))
                ->each(fn (WebhookEndpoint $endpoint) => $this->webhooks->dispatch($endpoint, $event->type(), $event->eventId, $subject));
        } finally {
            $previous === null ? $context->clear() : $context->set($previous);
        }
    }
}
