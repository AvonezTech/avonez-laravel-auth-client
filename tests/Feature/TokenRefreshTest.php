<?php

declare(strict_types=1);

use AvonezAuthClient\AvonezAuthClient;
use AvonezAuthClient\Exceptions\AvonezAccessDeniedException;
use AvonezAuthClient\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\Concerns\WithLaravelMigrations;

uses(WithLaravelMigrations::class, RefreshDatabase::class);

function avonezUserWithTokens(): User
{
    return User::query()->create([
        'avonez_id' => 6,
        'name' => 'Resort Owner',
        'mobile_number' => '9811111111',
        'email' => 'owner@example.com',
        'access_token' => 'old-access-token',
        'refresh_token' => 'old-refresh-token',
        'token_expires_at' => now()->subMinute(),
    ]);
}

it('stores the rotated refresh token the server returns', function () {
    $user = avonezUserWithTokens();

    Http::fake([
        'account.avonez.com/oauth/token' => Http::response([
            'token_type' => 'Bearer',
            'expires_in' => 31536000,
            'access_token' => 'new-access-token',
            'refresh_token' => 'new-refresh-token',
        ]),
    ]);

    app(AvonezAuthClient::class)->refreshAccessToken($user);

    $user->refresh();

    // The server revokes a refresh token the moment it is used, so keeping the
    // old one would fail the next refresh outright.
    expect($user->access_token)->toBe('new-access-token')
        ->and($user->refresh_token)->toBe('new-refresh-token')
        ->and($user->token_expires_at?->timestamp)
        ->toEqualWithDelta(now()->addSeconds(31536000)->timestamp, 5);

    Http::assertSent(fn ($request) => $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === 'old-refresh-token');
});

it('records the absolute expiry of a freshly issued token', function () {
    $user = avonezUserWithTokens();

    Http::fake([
        'account.avonez.com/oauth/token' => Http::response([
            'expires_in' => 3600,
            'access_token' => 'new-access-token',
            'refresh_token' => 'new-refresh-token',
        ]),
    ]);

    app(AvonezAuthClient::class)->refreshAccessToken($user);

    $user->refresh();

    expect($user->avonezTokenExpiringWithin(60))->toBeFalse()
        ->and($user->avonezTokenExpiringWithin(3600))->toBeTrue();
});

it('clears the tokens and does not retry when a refresh is denied', function () {
    $user = avonezUserWithTokens();

    Http::fake([
        'account.avonez.com/oauth/token' => Http::response([
            'error' => 'access_denied',
            'error_description' => 'The resource owner or authorization server denied the request.',
        ], 401),
    ]);

    expect(fn () => app(AvonezAuthClient::class)->refreshAccessToken($user))
        ->toThrow(AvonezAccessDeniedException::class);

    $user->refresh();

    expect($user->access_token)->toBeNull()
        ->and($user->refresh_token)->toBeNull()
        ->and($user->token_expires_at)->toBeNull();

    // access_denied is terminal: the client's access rule changed, and the
    // same request would be refused again.
    Http::assertSentCount(1);
});

it('refuses to refresh an account that holds no refresh token', function () {
    $user = User::query()->create([
        'avonez_id' => 7,
        'name' => 'No Tokens',
        'mobile_number' => '9811111112',
        'email' => 'none@example.com',
    ]);

    Http::fake();

    expect(fn () => app(AvonezAuthClient::class)->refreshAccessToken($user))
        ->toThrow(AvonezAccessDeniedException::class);

    Http::assertNothingSent();
});

it('stores the absolute expiry at sign-in', function () {
    Http::fake([
        'account.avonez.com/oauth/token' => Http::response([
            'expires_in' => 31536000,
            'access_token' => avonezAccessToken(['user:read']),
            'refresh_token' => 'refresh-token',
        ]),
        'account.avonez.com/api/user' => Http::response(avonezProfilePayload()),
    ]);

    completeAvonezLogin($this)->assertRedirect();

    $user = User::query()->where('avonez_id', 6)->sole();

    expect($user->token_expires_at)->not->toBeNull()
        ->and($user->token_expires_at?->timestamp)
        ->toEqualWithDelta(now()->addSeconds(31536000)->timestamp, 5);
});
