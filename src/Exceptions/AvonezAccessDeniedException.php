<?php

declare(strict_types=1);

namespace AvonezAuthClient\Exceptions;

/**
 * The account may no longer use this client.
 *
 * Raised for a 403 from any Avonez API call and for `access_denied` from the
 * token endpoint. Every authorization-code client carries an access rule, and
 * the rule is enforced on every request rather than only at sign-in, so an
 * account taken off an allowlist loses access through tokens it already holds.
 * The stored access token is still unexpired and still valid; it is the
 * client's rule that changed, so there is nothing to retry. Clear the stored
 * tokens and sign the person out.
 */
class AvonezAccessDeniedException extends AvonezException
{
    public function reason(): string
    {
        return 'access-withdrawn';
    }
}
