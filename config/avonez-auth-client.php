<?php

declare(strict_types=1);
use AvonezAuthClient\Models\Branch;
use AvonezAuthClient\Models\Organization;
use AvonezAuthClient\Models\OrganizationUser;
use AvonezAuthClient\Models\User;

return [

    'client_id' => env('AVONEZ_AUTH_CLIENT_ID'),
    'client_secret' => env('AVONEZ_AUTH_CLIENT_SECRET'),
    'redirect' => env('AVONEZ_AUTH_REDIRECT_URI'),
    'host' => env('AVONEZ_AUTH_HOST', 'https://account.avonez.com'),

    /*
     * The scopes requested when a person signs in. The auth server refuses a
     * scope the client was not granted, so leaving this empty is the safest
     * setting: the server then issues exactly what the client is allowed.
     */
    'scope' => env('AVONEZ_AUTH_SCOPE', 'user:read organizations:read'),

    /*
     * Credentials for the client-credentials (machine to machine) client. This
     * is a separate client from the sign-in one, created in the Avonez admin
     * panel, and it reads every organization on the platform.
     */
    'machine' => [
        'client_id' => env('AVONEZ_AUTH_MACHINE_CLIENT_ID'),
        'client_secret' => env('AVONEZ_AUTH_MACHINE_CLIENT_SECRET'),
        'scope' => env('AVONEZ_AUTH_MACHINE_SCOPE', 'organizations:read-all'),
        'cache-store' => env('AVONEZ_AUTH_MACHINE_CACHE_STORE'),
    ],

    'user-model' => User::class,
    'organization-model' => Organization::class,
    'branch-model' => Branch::class,
    'organization-user-model' => OrganizationUser::class,

    'allow-registration' => env('AVONEZ_AUTH_ALLOW_REGISTRATION', true),
    'allow-personal-organization' => env('AVONEZ_AUTH_ALLOW_PERSONAL_ORGANIZATION', true),
];
