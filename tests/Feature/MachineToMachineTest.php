<?php

declare(strict_types=1);

use AvonezAuthClient\AvonezAuthClient;
use AvonezAuthClient\Exceptions\AvonezServerException;
use AvonezAuthClient\Http\AvonezServer;
use AvonezAuthClient\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\LazyCollection;
use Orchestra\Testbench\Concerns\WithLaravelMigrations;

uses(WithLaravelMigrations::class, RefreshDatabase::class);

beforeEach(function () {
    config()->set('avonez-auth-client.machine.client_id', 'machine-client-id');
    config()->set('avonez-auth-client.machine.client_secret', 'machine-client-secret');

    Cache::clear();
});

/**
 * One entry of `/api/organizations/all`: the organization itself, unwrapped,
 * with `id` holding the Avonez id.
 *
 * @return array<string, mixed>
 */
function avonezPlatformOrganization(int $avonezId, string $name = 'Avonez Technology'): array
{
    return [
        'id' => $avonezId,
        'name' => $name,
        'slug' => 'avonez-technology-'.$avonezId,
        'type' => 'first_party',
        'status' => 'active',
        'email' => 'contact@avonez.com',
        'phone' => '9860435510',
        'website' => 'https://avonez.com',
        'metadata' => [],
    ];
}

/**
 * Fake the machine token endpoint and a paginated `/api/organizations/all`.
 *
 * @param  array<int, array<int, array<string, mixed>>>  $pages
 */
function fakeAvonezPlatform(array $pages, int $expiresIn = 31536000): void
{
    $base = 'https://account.avonez.com/api/organizations/all';
    $lastPage = count($pages);

    $responses = [
        'account.avonez.com/oauth/token' => Http::response([
            'token_type' => 'Bearer',
            'expires_in' => $expiresIn,
            'access_token' => 'machine-access-token',
        ]),
    ];

    foreach ($pages as $index => $rows) {
        $page = $index + 1;
        $url = $page === 1 ? $base.'*' : $base.'?page='.$page.'*';

        $responses[$url] = Http::response([
            'data' => $rows,
            'links' => [
                'first' => $base.'?page=1',
                'last' => $base.'?page='.$lastPage,
                'prev' => $page > 1 ? $base.'?page='.($page - 1) : null,
                'next' => $page < $lastPage ? $base.'?page='.($page + 1) : null,
            ],
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => 50,
                'total' => array_sum(array_map('count', $pages)),
            ],
        ]);
    }

    // Later keys win for the same URL prefix in Http::fake, so the paged URLs
    // are registered before the catch-all first page.
    Http::fake(array_reverse($responses, true));
}

it('asks for a machine token once and reuses it from the cache', function () {
    fakeAvonezPlatform([[avonezPlatformOrganization(3)]]);

    $client = app(AvonezAuthClient::class);

    expect($client->machineToken())->toBe('machine-access-token')
        ->and($client->machineToken())->toBe('machine-access-token')
        ->and($client->machineToken())->toBe('machine-access-token');

    Http::assertSentCount(1);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/oauth/token')
        && $request['grant_type'] === 'client_credentials'
        && $request['client_id'] === 'machine-client-id'
        && $request['scope'] === 'organizations:read-all');
});

it('asks for a new machine token once the cached one nears expiry', function () {
    fakeAvonezPlatform([[avonezPlatformOrganization(3)]], expiresIn: 600);

    $client = app(AvonezAuthClient::class);

    $client->machineToken();

    // 600 seconds, less a tenth of its life as grace, leaves 540 cached.
    $this->travel(539)->seconds();
    $client->machineToken();
    Http::assertSentCount(1);

    $this->travel(2)->seconds();
    $client->machineToken();
    Http::assertSentCount(2);
});

it('refuses to act as a machine without credentials', function () {
    config()->set('avonez-auth-client.machine.client_id', null);

    Http::fake();

    expect(fn () => app(AvonezAuthClient::class)->machineToken())
        ->toThrow(AvonezServerException::class, 'AVONEZ_AUTH_MACHINE_CLIENT_ID');

    Http::assertNothingSent();
});

it('reads every page of the platform organization list', function () {
    fakeAvonezPlatform([
        [avonezPlatformOrganization(1), avonezPlatformOrganization(2)],
        [avonezPlatformOrganization(3), avonezPlatformOrganization(4)],
        [avonezPlatformOrganization(5)],
    ]);

    $organizations = app(AvonezAuthClient::class)->organizations();

    expect($organizations)->toBeInstanceOf(LazyCollection::class);

    expect($organizations->pluck('id')->all())->toBe([1, 2, 3, 4, 5]);

    // One token request and one request per page.
    Http::assertSentCount(4);
});

it('sends the endpoint filters on the first page only', function () {
    fakeAvonezPlatform([
        [avonezPlatformOrganization(1)],
        [avonezPlatformOrganization(2)],
    ]);

    app(AvonezAuthClient::class)
        ->organizations(['type' => 'first_party', 'per_page' => 200])
        ->all();

    Http::assertSent(fn ($request) => str_contains($request->url(), 'type=first_party')
        && str_contains($request->url(), 'per_page=200'));

    // The next link carries the filters itself; resending them would fight it.
    Http::assertSent(fn ($request) => str_contains($request->url(), 'page=2')
        && ! str_contains($request->url(), 'type='));
});

it('upserts every page into the local organizations table', function () {
    fakeAvonezPlatform([
        [avonezPlatformOrganization(1, 'One'), avonezPlatformOrganization(2, 'Two')],
        [avonezPlatformOrganization(3, 'Three')],
    ]);

    $synced = app(AvonezAuthClient::class)->syncOrganizations();

    expect($synced)->toBe(3)
        ->and(Organization::query()->pluck('avonez_id')->sort()->values()->all())->toBe([1, 2, 3])
        ->and(Organization::query()->where('avonez_id', 2)->sole()->name)->toBe('Two');
});

it('synchronizes the platform organizations from the console', function () {
    fakeAvonezPlatform([
        [avonezPlatformOrganization(1), avonezPlatformOrganization(2)],
        [avonezPlatformOrganization(3)],
    ]);

    $this->artisan('avonez:sync-organizations')
        ->expectsOutputToContain('Synchronized 3 organizations.')
        ->assertSuccessful();

    expect(Organization::query()->count())->toBe(3);
});

it('reports an avonez failure from the console without a stack trace', function () {
    Http::fake([
        'account.avonez.com/oauth/token' => Http::response([
            'error' => 'unauthorized_client',
            'error_description' => 'The client is not authorized to use this grant type.',
        ], 400),
    ]);

    $this->artisan('avonez:sync-organizations')
        ->expectsOutputToContain('grant type')
        ->assertFailed();
});

it('keeps the user and machine token paths apart', function () {
    // The platform endpoint rejects a user token, and the membership endpoint
    // rejects a machine token. The two are not interchangeable, so neither
    // call may be retried against the other.
    Http::fake([
        'account.avonez.com/oauth/token' => Http::response([
            'expires_in' => 31536000,
            'access_token' => 'machine-access-token',
        ]),
        'account.avonez.com/api/organizations/all' => Http::response(['message' => 'Unauthenticated.'], 401),
        'account.avonez.com/api/organizations' => Http::response(['message' => 'Unauthenticated.'], 401),
    ]);

    $server = app(AvonezServer::class);

    expect(fn () => $server->get('user-access-token', $server->url('/api/organizations/all')))
        ->toThrow(AvonezServerException::class, 'Avonez answered 401');

    expect(fn () => $server->get('machine-access-token', $server->url('/api/organizations')))
        ->toThrow(AvonezServerException::class, 'Avonez answered 401');

    // A 401 is not an access withdrawal: nothing is cleared and nothing is
    // retried against the other endpoint.
    Http::assertSentCount(2);
});
