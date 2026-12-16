<?php

declare(strict_types=1);

namespace AvonezAuthClient\Exceptions;

/**
 * Avonez answered with something this package does not recognise.
 *
 * Any non-2xx response that is not one of the named failures: a 500 from the
 * auth server, a gateway error in front of it, or a response shape that
 * changed. Nothing about it says the person's access is gone, so the stored
 * tokens are left alone.
 */
class AvonezServerException extends AvonezException
{
    public function reason(): string
    {
        return 'server-unreachable';
    }
}
