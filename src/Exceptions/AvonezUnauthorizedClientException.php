<?php

declare(strict_types=1);

namespace AvonezAuthClient\Exceptions;

/**
 * The client was asked for a grant it was not created for.
 *
 * A client is created for exactly one flow, fixed at creation: either
 * authorization code (a person signs in) or client credentials (the
 * application acts as itself). Asking for the other returns
 * `unauthorized_client`, which normally means the sign-in credentials and the
 * machine credentials are configured the wrong way round.
 */
class AvonezUnauthorizedClientException extends AvonezException
{
    public function reason(): string
    {
        return 'unauthorized-client';
    }
}
