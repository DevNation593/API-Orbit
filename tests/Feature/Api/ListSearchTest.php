<?php

use App\Models\Contact;
use App\Models\EntityDefinition;
use App\Models\EntityRecord;
use App\Models\FieldDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->client = $this->createTenantUser();
    $this->total = fn (string $path, array $query): int => $this->withToken($this->client['token'])
        ->withHeader('X-Tenant-ID', (string) $this->client['tenant']->id)
        ->getJson($path.'?'.http_build_query($query))
        ->assertOk()->json('meta.total');
});

it('searches lists without distinguishing case and treats wildcards literally', function (array $query, int $expected): void {
    foreach (['Maria', 'Mar_a', 'Pedro'] as $name) {
        Contact::create(['tenant_id' => $this->client['tenant']->id, 'first_name' => $name]);
    }

    expect(($this->total)('/api/v1/contacts', $query))->toBe($expected);
})->with([
    'search' => [['search' => 'mARIA'], 1],
    'literal underscore' => [['search' => 'mar_a'], 1],
    'contains' => [['filter' => ['first_name' => ['operator' => 'contains', 'value' => 'ARI']]], 1],
    'starts with' => [['filter' => ['first_name' => ['operator' => 'starts_with', 'value' => 'mar']]], 2],
]);

it('searches custom entity records without distinguishing case', function (array $query): void {
    $tenantId = $this->client['tenant']->id;
    $definition = EntityDefinition::create(['tenant_id' => $tenantId, 'name' => 'property', 'label' => 'Property']);
    FieldDefinition::create([
        'tenant_id' => $tenantId, 'entity_definition_id' => $definition->id,
        'name' => 'city', 'label' => 'City', 'type' => 'text',
    ]);
    foreach (['Quito', 'Q%ito', 'Lima'] as $city) {
        EntityRecord::create(['tenant_id' => $tenantId, 'entity_definition_id' => $definition->id, 'data' => ['city' => $city]]);
    }

    expect(($this->total)('/api/v1/entities/'.$definition->id.'/records', $query))->toBe(1);
})->with([
    'search' => [['search' => 'QUITO']],
    'literal percent' => [['search' => 'q%ito']],
    'contains' => [['filter' => ['city' => ['operator' => 'contains', 'value' => 'UIT']]]],
    'starts with' => [['filter' => ['city' => ['operator' => 'starts_with', 'value' => 'qui']]]],
]);
