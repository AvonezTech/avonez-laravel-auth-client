<?php

declare(strict_types=1);

use AvonezAuthClient\Models\Branch;
use AvonezAuthClient\Models\Organization;
use AvonezAuthClient\Models\OrganizationUser;
use AvonezAuthClient\Models\User;
use AvonezAuthClient\Support\ConfiguredModels;
use AvonezAuthClient\Tests\Fixtures\CustomUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Orchestra\Testbench\Concerns\WithLaravelMigrations;

uses(WithLaravelMigrations::class, RefreshDatabase::class);

it('resolves the package models by default', function () {
    expect(ConfiguredModels::user())->toBe(User::class)
        ->and(ConfiguredModels::organization())->toBe(Organization::class)
        ->and(ConfiguredModels::branch())->toBe(Branch::class)
        ->and(ConfiguredModels::organizationUser())->toBe(OrganizationUser::class);
});

it('resolves a model the application has substituted', function () {
    config()->set('avonez-auth-client.user-model', CustomUser::class);

    expect(ConfiguredModels::user())->toBe(CustomUser::class);
});

it('refuses a configured model that does not extend the package model', function () {
    config()->set('avonez-auth-client.organization-model', User::class);

    ConfiguredModels::organization();
})->throws(
    InvalidArgumentException::class,
    'The configured [avonez-auth-client.organization-model] must be a class extending [AvonezAuthClient\Models\Organization].',
);

it('refuses a configured model that is not a class at all', function () {
    config()->set('avonez-auth-client.branch-model', 'App\Models\Nonexistent');

    ConfiguredModels::branch();
})->throws(InvalidArgumentException::class);

it('relates a membership to its organization, user and branch', function () {
    $user = User::query()->create([
        'avonez_id' => 1,
        'name' => 'Existing User',
        'mobile_number' => '9800000009',
    ]);

    $organization = Organization::query()->create(avonezOrganizationPayload() + ['avonez_id' => 6]);
    $branch = Branch::query()->create([
        'avonez_id' => 6,
        'organization_id' => $organization->getKey(),
        'name' => 'Head Office',
        'address' => 'Bhaktapur',
        'status' => 'active',
    ]);

    $membership = OrganizationUser::query()->create([
        'organization_id' => $organization->getKey(),
        'branch_id' => $branch->getKey(),
        'user_id' => $user->getKey(),
        'designation' => 'Owner',
    ]);

    expect($membership->organization->getKey())->toBe($organization->getKey())
        ->and($membership->user->getKey())->toBe($user->getKey())
        ->and($membership->branch?->getKey())->toBe($branch->getKey());
});

it('keeps the foreign keys of a membership fillable', function () {
    $membership = new OrganizationUser;

    expect($membership->isFillable('organization_id'))->toBeTrue()
        ->and($membership->isFillable('branch_id'))->toBeTrue()
        ->and($membership->isFillable('user_id'))->toBeTrue();
});
