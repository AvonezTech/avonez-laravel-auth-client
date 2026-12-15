<?php

declare(strict_types=1);

use AvonezAuthClient\Models\Organization;
use AvonezAuthClient\Models\OrganizationUser;
use AvonezAuthClient\Models\User;
use AvonezAuthClient\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\Concerns\WithLaravelMigrations;

uses(WithLaravelMigrations::class, RefreshDatabase::class);

/**
 * Build an access token whose JWT payload carries the given scopes.
 *
 * @param  array<int, string>  $scopes
 */
function avonezAccessToken(array $scopes): string
{
    $payload = rtrim(strtr(base64_encode((string) json_encode(['scopes' => $scopes])), '+/', '-_'), '=');

    return 'header.'.$payload.'.signature';
}

/**
 * @return array<string, mixed>
 */
function avonezOrganizationPayload(int $avonezId = 6): array
{
    return [
        'id' => $avonezId,
        'name' => 'Chandeshwori Resort',
        'slug' => 'chandeshwori-resort',
        'type' => 'third_party',
        'status' => 'active',
        'email' => 'resort@example.com',
        'phone' => '9800000000',
        'website' => 'https://example.com',
        'metadata' => [],
    ];
}

/**
 * @return array<string, mixed>
 */
function avonezBranchPayload(int $avonezId = 6, int $organizationAvonezId = 6): array
{
    return [
        'id' => $avonezId,
        'organization_id' => $organizationAvonezId,
        'name' => 'Main Branch',
        'slug' => 'main-branch',
        'address' => 'Kathmandu',
        'status' => 'active',
        'email' => 'branch@example.com',
        'phone' => '9800000001',
        'metadata' => [],
    ];
}

/**
 * Fake the auth server for one OAuth round trip.
 *
 * @param  array<int, array<string, mixed>>  $memberships
 * @param  array<int, string>  $scopes
 */
function fakeAvonezAuthServer(array $memberships, array $scopes = ['user:read', 'organizations:read']): void
{
    Http::fake([
        'account.avonez.com/oauth/token' => Http::response([
            'access_token' => avonezAccessToken($scopes),
            'refresh_token' => 'refresh-token',
        ]),
        'account.avonez.com/api/user' => Http::response([
            'data' => [
                'id' => 6,
                'name' => 'Resort Owner',
                'email' => 'chandeshworiresort1@example.com',
                'mobile_number' => '9811111111',
                'mobile_number_verified' => true,
                'email_verified' => true,
                'meta' => [],
            ],
        ]),
        'account.avonez.com/api/organizations' => Http::response([
            'data' => $memberships,
        ]),
    ]);
}

/**
 * Drive the OAuth callback the way the auth server would.
 */
function completeAvonezLogin(TestCase $test): TestResponse
{
    return $test
        ->withSession(['oauth_state' => 'state-token'])
        ->get('/auth?code=auth-code&state=state-token');
}

beforeEach(function () {
    // Offset the local auto-increment so a local id can never coincide with an
    // avonez id. The reported account failed precisely because they differed.
    User::query()->create([
        'avonez_id' => 1,
        'name' => 'Existing User',
        'mobile_number' => '9800000009',
        'email' => 'existing@example.com',
        'access_token' => 'token',
        'refresh_token' => 'refresh',
    ]);
});

it('maps the membership user id from the avonez id to the local user id', function () {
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

    completeAvonezLogin($this)->assertRedirect();

    $user = User::query()->where('avonez_id', 6)->sole();

    expect($user->id)->not->toBe(6)
        ->and(OrganizationUser::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(OrganizationUser::query()->where('user_id', 6)->exists())->toBeFalse();
});

it('persists the organization admin flag sent by the auth server', function () {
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

    completeAvonezLogin($this);

    $membership = OrganizationUser::query()->sole();

    expect($membership->is_organization_admin)->toBeTrue()
        ->and($membership->designation)->toBe('Owner');
});

it('resolves the tenant for the synced user', function () {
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

    completeAvonezLogin($this);

    $user = User::query()->where('avonez_id', 6)->sole();

    expect($user->organizations()->pluck('organizations.avonez_id')->all())->toBe([6])
        ->and($user->branches()->pluck('branches.avonez_id')->all())->toBe([6]);
});

it('syncs organizations when organizations:read is the first scope', function () {
    fakeAvonezAuthServer(
        [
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
        ],
        ['organizations:read', 'user:read'],
    );

    completeAvonezLogin($this);

    expect(Organization::query()->where('avonez_id', 6)->exists())->toBeTrue()
        ->and(OrganizationUser::query()->count())->toBe(1);
});

it('does not duplicate an organization wide membership across logins', function () {
    $memberships = [
        [
            'id' => 29,
            'user_id' => 6,
            'organization_id' => 6,
            'branch_id' => null,
            'designation' => 'Owner',
            'is_organization_admin' => true,
            'organization' => avonezOrganizationPayload(),
            'branch' => null,
        ],
    ];

    fakeAvonezAuthServer($memberships);
    completeAvonezLogin($this);

    fakeAvonezAuthServer($memberships);
    completeAvonezLogin($this);

    fakeAvonezAuthServer($memberships);
    completeAvonezLogin($this);

    expect(OrganizationUser::query()->whereNull('branch_id')->count())->toBe(1);
});

it('skips memberships whose user is not provisioned locally', function () {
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
        [
            'id' => 30,
            'user_id' => 99,
            'organization_id' => 6,
            'branch_id' => 6,
            'designation' => 'Staff',
            'is_organization_admin' => false,
            'organization' => avonezOrganizationPayload(),
            'branch' => avonezBranchPayload(),
        ],
    ]);

    completeAvonezLogin($this)->assertRedirect();

    expect(DB::table('organization_user')->count())->toBe(1)
        ->and(DB::table('organization_user')->whereNull('user_id')->exists())->toBeFalse();
});

it('skips the organization sync without the organizations read scope', function () {
    fakeAvonezAuthServer([], ['user:read']);

    completeAvonezLogin($this)->assertRedirect();

    expect(User::query()->where('avonez_id', 6)->exists())->toBeTrue()
        ->and(OrganizationUser::query()->count())->toBe(0);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/organizations'));
});
