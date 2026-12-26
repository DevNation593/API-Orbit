<?php

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('sends a reset link that points to the frontend and completes the reset', function (): void {
    Notification::fake();
    config(['app.frontend_url' => 'https://crm.example.com/']);
    $user = $this->createTenantUser()['user'];

    $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();

    $query = [];
    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user, &$query): bool {
        $url = $notification->toMail($user)->actionUrl;
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return str_starts_with($url, 'https://crm.example.com/reset-password?');
    });
    expect($query['email'])->toBe($user->email);

    $this->postJson('/api/v1/auth/reset-password', [
        'email' => $query['email'],
        'token' => $query['token'],
        'password' => 'A-new-secure-password-1',
        'password_confirmation' => 'A-new-secure-password-1',
    ])->assertOk();
    expect(Hash::check('A-new-secure-password-1', $user->fresh()->password))->toBeTrue();
});

it('does not reveal whether the email exists', function (): void {
    Notification::fake();
    $user = $this->createTenantUser()['user'];

    $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk()->json();
    $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk()->json();

    expect($known)->toBe($unknown);
});
