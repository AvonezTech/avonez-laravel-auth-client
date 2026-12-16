<?php

declare(strict_types=1);

namespace AvonezAuthClient\Exceptions;

/**
 * The requested scope exceeds what the client was granted.
 *
 * A client may be restricted to a subset of its flow's scopes, and the server
 * now refuses a scope outside that subset outright instead of quietly issuing
 * a narrowed token. Only an Avonez administrator can widen the allowlist, so
 * the offending scope has to reach whoever reads the error.
 */
class AvonezInvalidScopeException extends AvonezException
{
    public function __construct(
        string $message,
        int $status = 400,
        public readonly ?string $scope = null,
    ) {
        parent::__construct($message, $status);
    }

    /**
     * Build the exception from the server's error body.
     *
     * The server names the offending scope in `hint`, as
     * "Check the `organizations:read` scope".
     *
     * @param  array<string, mixed>  $body
     */
    public static function fromResponse(array $body, int $status = 400): self
    {
        $hint = is_string($body['hint'] ?? null) ? $body['hint'] : null;

        $scope = self::scopeFromHint($hint);

        $message = $scope === null
            ? 'Avonez refused the requested scope. Grant it to this client in the Avonez admin panel.'
            : sprintf(
                'Avonez refused the requested scope. Grant the "%s" scope to this client in the Avonez admin panel, or remove it from AVONEZ_AUTH_SCOPE.',
                $scope,
            );

        return new self($message, $status, $scope);
    }

    private static function scopeFromHint(?string $hint): ?string
    {
        if ($hint === null) {
            return null;
        }

        if (preg_match('/`([^`]+)`/', $hint, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    public function reason(): string
    {
        return 'scope-not-granted';
    }
}
