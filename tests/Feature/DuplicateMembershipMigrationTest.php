<?php

declare(strict_types=1);

use AvonezAuthClient\Models\Organization;
use AvonezAuthClient\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Concerns\WithLaravelMigrations;

uses(WithLaravelMigrations::class, RefreshDatabase::class);

function duplicateMembershipMigration(): Migration
{
    return require __DIR__.'/../../database/migrations/2026_12_15_000000_remove_duplicate_organization_users.php';
}

beforeEach(function () {
    $this->user = User::query()->create([
        'avonez_id' => 6,
        'name' => 'Resort Owner',
        'mobile_number' => '9811111111',
        'access_token' => 'token',
        'refresh_token' => 'refresh',
    ]);

    $this->organization = Organization::query()->create([
        'avonez_id' => 6,
        'name' => 'Chandeshwori Resort',
        'slug' => 'chandeshwori-resort',
        'type' => 'third_party',
        'status' => 'active',
        'metadata' => [],
    ]);
});

it('keeps the oldest of the duplicated organization wide memberships', function () {
    foreach (range(1, 4) as $ignored) {
        DB::table('organization_user')->insert([
            'organization_id' => $this->organization->id,
            'branch_id' => null,
            'user_id' => $this->user->id,
            'designation' => 'Owner',
            'is_organization_admin' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $oldestId = (int) DB::table('organization_user')->min('id');

    duplicateMembershipMigration()->up();

    expect(DB::table('organization_user')->pluck('id')->all())->toBe([$oldestId]);
});

it('leaves distinct memberships untouched', function () {
    $otherUser = User::query()->create([
        'avonez_id' => 7,
        'name' => 'Staff',
        'mobile_number' => '9822222222',
        'access_token' => 'token',
        'refresh_token' => 'refresh',
    ]);

    foreach ([$this->user->id, $otherUser->id] as $userId) {
        DB::table('organization_user')->insert([
            'organization_id' => $this->organization->id,
            'branch_id' => null,
            'user_id' => $userId,
            'designation' => 'Owner',
            'is_organization_admin' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    duplicateMembershipMigration()->up();

    expect(DB::table('organization_user')->count())->toBe(2);
});
