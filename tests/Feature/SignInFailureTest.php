<?php

declare(strict_types=1);

use AvonezAuthClient\Exceptions\AvonezInvalidScopeException;
use AvonezAuthClient\Http\AvonezServer;
use AvonezAuthClient\Models\OrganizationUser;
use AvonezAuthClient\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\Concerns\WithLaravelMigrations;

uses(WithLaravelMigrations::class, RefreshDatabase::class);

it('signs in, reads the profile and the memberships, and writes each row once', function () {
    fakeAvonezAuthServer([
        [
            'id' => 29,
            'user_id' => 6,
            'organization_id' => 6,
            'branch_id' => 6,
            'designation' => 'Owner',
            'is_organization_admin' => true,
            'organization' => avonezOrganizationPayload(),
            'branch' => avonezBranchPayload(),
        ],
    ]);

    completeAvonezLogin($this)->assertRedirect('/');

    expect(User::query()->where('avonez_id', 6)->count())->toBe(1)
        ->and(OrganizationUser::query()->count())->toBe(1)
        ->and(Auth::check())->toBeTrue();

    Http::assertSentCount(3);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/oauth/token'));
    Http::assertSent(fn ($request) => str_contains($request->url(), '/api/user'));
    Http::assertSent(fn ($request) => str_contains($request->url(), '/api/organizations'));
});

it('signs the person out and clears their tokens when avonez withdraws access', function () {
    $user = User::query()->create([
        'avonez_id' => 6,
        'name' => 'Resort Owner',
        'mobile_number' => '9811111111',
        'email' => 'owner@example.com',
        'access_token' => 'stored-access-token',
        'refresh_token' => 'stored-refresh-token',
        'token_expires_at' => now()->addYear(),
    ]);

    Http::fake([
        'account.avonez.com/oauth/token' => Http::response([
            'access_token' => avonezAccessToken(['user:read', 'organizations:read']),
            'refresh_token' => 'refresh-token',
        ]),
        'account.avonez.com/api/user' => Http::response([
            'message' => 'This account is no longer permitted to access this application.',
        ], 403),
    ]);

    $response = $this->actingAs($user)
        ->withSession(['oauth_state' => 'state-token'])
        ->get('/auth?code=auth-code&state=state-token');

    $response->assertStatus(403)
        ->assertSee('No access to', false)
        ->assertDontSee('RequestException');

    expect(Auth::check())->toBeFalse();

    $user->refresh();

    expect($user->access_token)->toBeNull()
        ->and($user->refresh_token)->toBeNull()
        ->and($user->token_expires_at)->toBeNull();
});

it('does not commit the account when the membership sync is refused', function () {
    Http::fake([
        'account.avonez.com/oauth/token' => Http::response([
            'access_token' => avonezAccessToken(['user:read', 'organizations:read']),
            'refresh_token' => 'refresh-token',
        ]),
        'account.avonez.com/api/user' => Http::response(avonezProfilePayload()),
        'account.avonez.com/api/organizations' => Http::response([
            'message' => 'This account is no longer permitted to access this application.',
        ], 403),
    ]);

    completeAvonezLogin($this)->assertStatus(403);

    // Before the transaction, the user row and its tokens were already
    // committed when the sync died, leaving an account that had never logged
    // in.
    expect(User::query()->where('avonez_id', 6)->exists())->toBeFalse()
        ->and(Auth::check())->toBeFalse();
});

it('names the refused scope when the client was not granted it', function () {
    Http::fake([
        'account.avonez.com/oauth/token' => Http::response([
            'error' => 'invalid_scope',
            'error_description' => 'The requested scope is invalid, unknown, or malformed',
            'hint' => 'Check the `organizations:read` scope',
        ], 400),
    ]);

    $exception = null;

    try {
        app(AvonezServer::class)->token([
            'grant_type' => 'authorization_code',
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'code' => 'auth-code',
        ]);
    } catch (AvonezInvalidScopeException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(AvonezInvalidScopeException::class)
        ->and($exception?->scope)->toBe('organizations:read')
        ->and($exception?->getMessage())->toContain('organizations:read')
        ->and($exception?->getMessage())->toContain('Avonez admin panel');
});

it('reports the refused scope on the sign-in page instead of a 500', function () {
    Http::fake([
        'account.avonez.com/oauth/token' => Http::response([
            'error' => 'invalid_scope',
            'error_description' => 'The requested scope is invalid, unknown, or malformed',
            'hint' => 'Check the `organizations:read` scope',
        ], 400),
    ]);

    completeAvonezLogin($this)
        ->assertStatus(500)
        ->assertSee('organizations:read')
        ->assertSee('AVONEZ_AUTH_SCOPE');

    expect(User::query()->where('avonez_id', 6)->exists())->toBeFalse();
});

it('reports a grant the client was not created for', function () {
    Http::fake([
        'account.avonez.com/oauth/token' => Http::response([
            'error' => 'unauthorized_client',
            'error_description' => 'The client is not authorized to use this grant type.',
        ], 400),
    ]);

    completeAvonezLogin($this)
        ->assertStatus(500)
        ->assertSee('grant type');
});

it('reports an unreachable avonez rather than a stack trace', function () {
    Http::fake([
        'account.avonez.com/oauth/token' => Http::response('gateway down', 502),
    ]);

    completeAvonezLogin($this)
        ->assertStatus(502)
        ->assertSee('Avonez is unavailable');
});

it('reports closed registration without creating an account', function () {
    config()->set('avonez-auth-client.allow-registration', false);

    fakeAvonezAuthServer([]);

    completeAvonezLogin($this)
        ->assertStatus(403)
        ->assertSee('not accepting new accounts');

    expect(User::query()->where('avonez_id', 6)->exists())->toBeFalse();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/organizations'));
});

it('still rejects a callback whose state does not match', function () {
    fakeAvonezAuthServer([]);

    $this->withSession(['oauth_state' => 'state-token'])
        ->get('/auth?code=auth-code&state=another-token')
        ->assertStatus(419);

    Http::assertNothingSent();
});

it('leaves the scope parameter off the authorize url when none is configured', function () {
    config()->set('avonez-auth-client.scope', '');

    $response = $this->get('/login');

    $response->assertRedirectContains('/oauth/authorize');

    expect($response->headers->get('Location'))->not->toContain('scope=');
});

it('reports an authorization the person declined at avonez', function () {
    Http::fake();

    $this->withSession(['oauth_state' => 'state-token'])
        ->get('/auth?error=access_denied&error_description=The+user+denied+the+request&state=state-token')
        ->assertStatus(403)
        ->assertSee('Sign-in was not completed');

    // The access rule never reaches this route: Avonez shows its own page.
    Http::assertNothingSent();
});
