<?php

namespace App\Services\Integrations;

use App\Models\Integration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class OAuthTokenManager
{
    /** Integration setting that holds when the stored access token expires. */
    public const EXPIRY_SETTING = 'token_expires_at';

    private const EXPIRY_MARGIN_SECONDS = 300;

    public function accessToken(Integration $integration): string
    {
        if ($this->needsRefresh($integration)) {
            // Providers may rotate the refresh token, so only one process may use it at a time.
            Cache::lock('integration-token:'.$integration->id, 30)->block(15, function () use ($integration): void {
                $integration->refresh();
                if ($this->needsRefresh($integration)) {
                    $this->refresh($integration);
                }
            });
        }

        return (string) data_get($integration->credentials, 'access_token');
    }

    private function needsRefresh(Integration $integration): bool
    {
        foreach (['refresh_token', 'client_id', 'client_secret'] as $key) {
            if (blank(data_get($integration->credentials, $key))) {
                return false;
            }
        }
        $expiresAt = data_get($integration->settings, self::EXPIRY_SETTING);

        return ! is_string($expiresAt)
            || Carbon::parse($expiresAt)->subSeconds(self::EXPIRY_MARGIN_SECONDS)->isPast();
    }

    private function refresh(Integration $integration): void
    {
        $credentials = $integration->credentials;
        $response = Http::asForm()->acceptJson()->timeout(15)->connectTimeout(5)
            ->withOptions(['allow_redirects' => false])
            ->post($this->tokenUrl($integration), [
                'grant_type' => 'refresh_token',
                'client_id' => $credentials['client_id'],
                'client_secret' => $credentials['client_secret'],
                'refresh_token' => $credentials['refresh_token'],
            ]);
        $accessToken = $response->json('access_token');
        if (! $response->successful() || ! is_string($accessToken) || $accessToken === '') {
            throw new RuntimeException("The {$integration->provider} integration token could not be refreshed (HTTP {$response->status()}). Reconnect the integration.");
        }

        $integration->update([
            'credentials' => [
                ...$credentials,
                'access_token' => $accessToken,
                'refresh_token' => $response->json('refresh_token') ?: $credentials['refresh_token'],
            ],
            'settings' => [
                ...($integration->settings ?? []),
                self::EXPIRY_SETTING => now()->addSeconds((int) ($response->json('expires_in') ?? 3600))->toIso8601String(),
            ],
        ]);
    }

    private function tokenUrl(Integration $integration): string
    {
        return match ($integration->provider) {
            'google' => 'https://oauth2.googleapis.com/token',
            'microsoft' => 'https://login.microsoftonline.com/'
                .rawurlencode((string) (data_get($integration->settings, 'directory_id') ?: 'common')).'/oauth2/v2.0/token',
            default => throw new RuntimeException("Token refresh is not supported for [{$integration->provider}]."),
        };
    }
}
