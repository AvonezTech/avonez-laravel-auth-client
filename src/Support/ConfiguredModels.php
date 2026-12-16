<?php

declare(strict_types=1);

namespace AvonezAuthClient\Support;

use AvonezAuthClient\Models\Branch;
use AvonezAuthClient\Models\Organization;
use AvonezAuthClient\Models\OrganizationUser;
use AvonezAuthClient\Models\User;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

use function is_a;
use function is_string;
use function sprintf;

/**
 * Resolves the model classes the host application has configured.
 *
 * Every configured model must extend the package model it replaces. The
 * package writes its own columns through these classes and reads its own
 * relationships off them, so a class that merely looks similar would write to
 * the wrong table rather than fail. Checking the parentage here keeps a
 * misconfiguration loud, and keeps the relationship types below honest: a
 * caller of `Organization::branches()` really does get branches.
 */
final class ConfiguredModels
{
    /**
     * @return class-string<User>
     */
    public static function user(): string
    {
        return self::resolve('user-model', User::class);
    }

    /**
     * @return class-string<Organization>
     */
    public static function organization(): string
    {
        return self::resolve('organization-model', Organization::class);
    }

    /**
     * @return class-string<Branch>
     */
    public static function branch(): string
    {
        return self::resolve('branch-model', Branch::class);
    }

    /**
     * @return class-string<OrganizationUser>
     */
    public static function organizationUser(): string
    {
        return self::resolve('organization-user-model', OrganizationUser::class);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $default
     * @return class-string<TModel>
     */
    private static function resolve(string $key, string $default): string
    {
        $configured = config('avonez-auth-client.'.$key, $default);

        if ($configured === $default) {
            return $default;
        }

        if (! is_string($configured) || ! is_a($configured, $default, true)) {
            throw new InvalidArgumentException(sprintf(
                'The configured [avonez-auth-client.%s] must be a class extending [%s].',
                $key,
                $default,
            ));
        }

        return $configured;
    }
}
