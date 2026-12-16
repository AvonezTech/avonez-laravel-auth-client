<?php

declare(strict_types=1);

namespace AvonezAuthClient\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static string machineToken()
 * @method static \Illuminate\Support\LazyCollection<int, array<string, mixed>> organizations(array<string, mixed> $filters = [])
 * @method static int syncOrganizations(array<string, mixed> $filters = [])
 * @method static void refreshAccessToken(\AvonezAuthClient\Models\User $user)
 * @method static array<string, mixed> tokenAttributes(array<string, mixed> $token)
 *
 * @see \AvonezAuthClient\AvonezAuthClient
 */
class AvonezAuthClient extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \AvonezAuthClient\AvonezAuthClient::class;
    }
}
