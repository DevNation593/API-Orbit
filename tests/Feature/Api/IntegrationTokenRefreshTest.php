<?php

use App\Models\Integration;
use App\Services\Integrations\OAuthTokenManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->client = $this->createTenantUser();
    $this->integration = fn (string $provider = 'google', array $credentials = [], array $settings = []): Integration => Integration::create([
        'tenant_id' => $this->client['tenant']->id,
        'provider' => $provider,
        'name' => 'Account',
        'status' => 'active',
        'credentials' => [
            'client_id' => 'client', 'client_secret' => 'client-secret',
            'access_token' => 'old-token', 'refresh_token' => 'refresh-1', ...$credentials,
        ],
        'settings' => $settings,
    ]);
});

it('refreshes an expired token once and reuses it until it expires', function (string $provider, string $url): void {
    Http::fake([$url => Http::response(['access_token' => 'new-token', 'expires_in' => 3600])]);
    $integration = ($this->integration)($provider);
    $tokens = app(OAuthTokenManager::class);

    expect($tokens->accessToken($integration))->toBe('new-token')
        ->and($tokens->accessToken($integration->fresh()))->toBe('new-token');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === $url
        && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'refresh-1'
        && $request['client_id'] === 'client' && $request['client_secret'] === 'client-secret');
    expect($integration->fresh()->credentials['refresh_token'])->toBe('refresh-1');

    $this->travel(61)->minutes();
    $tokens->accessToken($integration->fresh());
    Http::assertSentCount(2);
})->with([
    ['google', 'https://oauth2.googleapis.com/token'],
    ['microsoft', 'https://login.microsoftonline.com/common/oauth2/v2.0/token'],
]);

it('stores a rotated refresh token', function (): void {
    Http::fake(['*' => Http::response(['access_token' => 'new-token', 'refresh_token' => 'refresh-2', 'expires_in' => 3600])]);
    $integration = ($this->integration)('microsoft');

    app(OAuthTokenManager::class)->accessToken($integration);

    expect($integration->fresh()->credentials['refresh_token'])->toBe('refresh-2');
});

it('uses the configured Microsoft directory', function (): void {
    Http::fake(['*' => Http::response(['access_token' => 'new-token', 'expires_in' => 3600])]);

    app(OAuthTokenManager::class)->accessToken(($this->integration)('microsoft', [], ['directory_id' => 'contoso.onmicrosoft.com']));

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/token');
});

it('keeps using the stored token when there is no refresh token', function (): void {
    Http::fake();

    expect(app(OAuthTokenManager::class)->accessToken(($this->integration)('google', ['refresh_token' => null])))->toBe('old-token');
    Http::assertNothingSent();
});

it('fails without exposing credentials when the provider rejects the refresh', function (): void {
    Http::fake(['*' => Http::response(['error' => 'invalid_grant'], 400)]);
    $integration = ($this->integration)();

    expect(fn () => app(OAuthTokenManager::class)->accessToken($integration))
        ->toThrow(RuntimeException::class, 'The google integration token could not be refreshed (HTTP 400). Reconnect the integration.');
    expect($integration->fresh()->credentials['access_token'])->toBe('old-token');
});

it('connects an account through the API with a refreshed token and discards the expiry of replaced tokens', function (): void {
    Http::fake([
        'oauth2.googleapis.com/*' => Http::sequence()
            ->push(['access_token' => 'token-1', 'expires_in' => 3600])
            ->push(['access_token' => 'token-2', 'expires_in' => 3600]),
        'openidconnect.googleapis.com/*' => Http::response(['sub' => '1']),
    ]);
    $api = $this->withToken($this->client['token'])->withHeader('X-Tenant-ID', (string) $this->client['tenant']->id);
    $id = $api->postJson('/api/v1/integrations', [
        'provider' => 'google', 'name' => 'Google',
        'credentials' => ['client_id' => 'client', 'client_secret' => 'secret', 'access_token' => 'old', 'refresh_token' => 'refresh-1'],
    ])->assertCreated()->json('data.id');

    $api->postJson("/api/v1/integrations/$id/connect")->assertOk()->assertJsonPath('data.status', 'active');
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer token-1'));

    $api->patchJson("/api/v1/integrations/$id", ['credentials' => ['refresh_token' => 'refresh-2']])->assertOk();
    $api->postJson("/api/v1/integrations/$id/connect")->assertOk();
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer token-2'));
});
