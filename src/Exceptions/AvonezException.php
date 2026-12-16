<?php

declare(strict_types=1);

namespace AvonezAuthClient\Exceptions;

use RuntimeException;

/**
 * Base for every failure the Avonez auth server reports.
 *
 * The server answers with a handful of well known shapes, and a client
 * application has to react differently to each: clear the stored tokens, tell
 * an administrator to grant a scope, or simply report that Avonez is
 * unreachable. Catching this class covers the lot.
 */
abstract class AvonezException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
    ) {
        parent::__construct($message);
    }

    /**
     * A short key naming the failure, used to pick the sign-in failure view's
     * wording.
     */
    abstract public function reason(): string;
}
