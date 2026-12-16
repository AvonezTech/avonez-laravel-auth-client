<?php

declare(strict_types=1);

use AvonezAuthClient\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

uses(TestCase::class)->in(__DIR__);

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
 * The profile `/api/user` answers with.
 *
 * @return array<string, mixed>
 */
function avonezProfilePayload(): array
{
    return [
        'data' => [
            'id' => 6,
            'name' => 'Resort Owner',
            'email' => 'chandeshworiresort1@example.com',
            'mobile_number' => '9811111111',
            'mobile_number_verified' => true,
            'email_verified' => true,
            'meta' => [],
        ],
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
        'account.avonez.com/api/user' => Http::response(avonezProfilePayload()),
        'account.avonez.com/api/organizations' => Http::response([
            'data' => $memberships,
        ]),
    ]);
}

/**
 * Fake the auth server across several sign-ins, each answering
 * `/api/organizations` with its own set of memberships.
 *
 * Http::fake() merges stubs rather than replacing them, and the first stub
 * registered for a URL answers, so a second fake cannot stand in for the
 * first. A sequence is the only way to change the answer between sign-ins.
 *
 * @param  array<int, array<int, array<string, mixed>>>  $membershipSets
 * @param  array<int, string>  $scopes
 */
function fakeAvonezAuthServerSequence(
    array $membershipSets,
    array $scopes = ['user:read', 'organizations:read'],
): void {
    $sequence = Http::sequence();

    foreach ($membershipSets as $memberships) {
        $sequence->push(['data' => $memberships]);
    }

    Http::fake([
        'account.avonez.com/oauth/token' => Http::response([
            'access_token' => avonezAccessToken($scopes),
            'refresh_token' => 'refresh-token',
        ]),
        'account.avonez.com/api/user' => Http::response(avonezProfilePayload()),
        'account.avonez.com/api/organizations' => $sequence,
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
