<?php

use App\Models\Automation;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Http::fake(['*' => Http::response('ok')]);
    $this->client = $this->createTenantUser();
    $this->api = $this->withToken($this->client['token'])
        ->withHeader('X-Tenant-ID', (string) $this->client['tenant']->id);
    $this->endpoint = fn (array $attributes = []): WebhookEndpoint => WebhookEndpoint::create([
        'tenant_id' => $this->client['tenant']->id,
        'name' => 'Receiver',
        'url' => 'https://8.8.8.8/hook',
        'secret' => 'a-signing-secret-for-tests',
        'events' => null,
        'active' => true,
        ...$attributes,
    ]);
});

it('signs the exact body sent by a webhook automation', function (): void {
    $endpoint = ($this->endpoint)();
    Automation::create([
        'tenant_id' => $this->client['tenant']->id,
        'name' => 'Notify',
        'event_type' => 'contact.created',
        'active' => true,
        'config' => [
            'trigger' => ['type' => 'contact.created'],
            'conditions' => [],
            'actions' => [['type' => 'webhook', 'endpoint_id' => $endpoint->id]],
        ],
    ]);

    $this->api->postJson('/api/v1/contacts', ['first_name' => 'Ada'])->assertCreated();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->header('X-CRM-Signature')[0]
        === hash_hmac('sha256', $request->body(), 'a-signing-secret-for-tests'));
});

it('delivers subscribed events to the endpoint', function (): void {
    ($this->endpoint)(['events' => ['contact.created']]);

    $id = $this->api->postJson('/api/v1/contacts', ['first_name' => 'Ada'])->assertCreated()->json('data.id');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->header('X-CRM-Event')[0] === 'contact.created'
        && $request['event'] === 'contact.created'
        && $request['data'] == ['type' => 'contact', 'id' => $id]
        && $request->header('X-CRM-Signature')[0] === hash_hmac('sha256', $request->body(), 'a-signing-secret-for-tests'));
    expect(WebhookDelivery::withoutGlobalScopes()->sole()->status)->toBe('delivered');
});

it('does not deliver to endpoints that are unsubscribed, inactive or from another tenant', function (): void {
    ($this->endpoint)(['name' => 'No events']);
    ($this->endpoint)(['name' => 'Other event', 'events' => ['lead.created']]);
    ($this->endpoint)(['name' => 'Inactive', 'events' => ['contact.created'], 'active' => false]);
    ($this->endpoint)(['tenant_id' => $this->createTenantUser()['tenant']->id, 'events' => ['contact.created']]);

    $this->api->postJson('/api/v1/contacts', ['first_name' => 'Ada'])->assertCreated();

    Http::assertNothingSent();
});
