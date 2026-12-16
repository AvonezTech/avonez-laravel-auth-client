<?php

declare(strict_types=1);

use AvonezAuthClient\AvonezAuthClient;
use AvonezAuthClient\Http\AvonezServer;
use AvonezAuthClient\OrganizationSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;

it('resolves the singleton', function () {
    expect(app(AvonezAuthClient::class))->toBeInstanceOf(AvonezAuthClient::class);
});

it('returns the same instance from the container', function () {
    expect(app(AvonezAuthClient::class))->toBe(app(AvonezAuthClient::class))
        ->and(app(AvonezServer::class))->toBe(app(AvonezServer::class))
        ->and(app(OrganizationSync::class))->toBe(app(OrganizationSync::class));
});

it('merges the package config', function () {
    expect(config('avonez-auth-client.host'))->toBe('https://account.avonez.com')
        ->and(config('avonez-auth-client.scope'))->toBe('user:read organizations:read')
        ->and(config('avonez-auth-client.machine.scope'))->toBe('organizations:read-all');
});

it('lets the host application point the package at another avonez', function () {
    config()->set('avonez-auth-client.host', 'https://account.avonez.test');

    expect(app(AvonezServer::class)->url('/oauth/token'))
        ->toBe('https://account.avonez.test/oauth/token');
});

it('loads the package views', function () {
    expect(view()->exists('avonez-auth-client::sign-in-failed'))->toBeTrue();
});

it('registers the artisan command', function () {
    expect(array_key_exists('avonez:sync-organizations', Artisan::all()))->toBeTrue();
});

it('publishes its config, views and migrations under named tags', function () {
    expect(ServiceProvider::publishableGroups())->toContain(
        'avonez-auth-client',
        'avonez-auth-client-config',
        'avonez-auth-client-views',
        'avonez-auth-client-migrations',
    );
});
