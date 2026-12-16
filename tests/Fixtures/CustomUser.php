<?php

declare(strict_types=1);

namespace AvonezAuthClient\Tests\Fixtures;

use AvonezAuthClient\Models\User;

/**
 * Stands in for an application's own user model, which the package requires to
 * extend its own.
 */
class CustomUser extends User {}
