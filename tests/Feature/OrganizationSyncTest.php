<?php

declare(strict_types=1);

use AvonezAuthClient\Models\Organization;
use AvonezAuthClient\Models\OrganizationUser;
use AvonezAuthClient\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\Concerns\WithLaravelMigrations;

uses(WithLaravelMigrations::class, RefreshDatabase::class);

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

it('deletes a membership that avonez no longer reports', function () {
    $membership = fn (int $branchAvonezId): array => [
        'id' => 29,
        'user_id' => 6,
        'organization_id' => 6,
        'branch_id' => $branchAvonezId,
        'designation' => 'Owner',
        'is_organization_admin' => true,
        'organization' => avonezOrganizationPayload(),
        'branch' => avonezBranchPayload($branchAvonezId),
    ];

    // Avonez removes the person from the second branch between the two
    // sign-ins. The local pivot row used to survive for ever, and any local
    // authorization reading it kept granting access the server had revoked.
    fakeAvonezAuthServerSequence([
        [$membership(6), $membership(7)],
        [$membership(6)],
    ]);

    completeAvonezLogin($this);

    $user = User::query()->where('avonez_id', 6)->sole();

    expect(OrganizationUser::query()->where('user_id', $user->id)->count())->toBe(2);

    completeAvonezLogin($this);

    $remaining = OrganizationUser::query()->where('user_id', $user->id)->get();

    expect($remaining)->toHaveCount(1)
        ->and($remaining->first()?->branch?->avonez_id)->toBe(6);
});

it('deletes every membership when avonez reports none', function () {
    fakeAvonezAuthServerSequence([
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
        [],
    ]);

    completeAvonezLogin($this);

    $user = User::query()->where('avonez_id', 6)->sole();

    expect(OrganizationUser::query()->where('user_id', $user->id)->count())->toBe(1);

    completeAvonezLogin($this);

    expect(OrganizationUser::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('leaves other accounts memberships alone', function () {
    $other = User::query()->create([
        'avonez_id' => 42,
        'name' => 'Colleague',
        'mobile_number' => '9800000042',
        'email' => 'colleague@example.com',
    ]);

    // The signed-in account's second sync must not read the absence of a
    // colleague's membership as its removal: the response describes other
    // people only incidentally.
    fakeAvonezAuthServerSequence([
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
            [
                'id' => 30,
                'user_id' => 42,
                'organization_id' => 6,
                'branch_id' => 6,
                'designation' => 'Staff',
                'is_organization_admin' => false,
                'organization' => avonezOrganizationPayload(),
                'branch' => avonezBranchPayload(),
            ],
        ],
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
    ]);

    completeAvonezLogin($this);

    expect(OrganizationUser::query()->where('user_id', $other->id)->count())->toBe(1);

    completeAvonezLogin($this);

    expect(OrganizationUser::query()->where('user_id', $other->id)->count())->toBe(1);
});
