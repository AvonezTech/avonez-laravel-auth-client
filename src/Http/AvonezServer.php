<?php

declare(strict_types=1);

namespace AvonezAuthClient\Http;

use AvonezAuthClient\Exceptions\AvonezAccessDeniedException;
use AvonezAuthClient\Exceptions\AvonezException;
use AvonezAuthClient\Exceptions\AvonezInvalidScopeException;
use AvonezAuthClient\Exceptions\AvonezServerException;
use AvonezAuthClient\Exceptions\AvonezUnauthorizedClientException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Every call to the Avonez auth server passes through here.
 *
 * The server reports failure in a small number of shapes, and each one asks
 * the caller for something different. Translating them once, in one place,
 * keeps that knowledge out of the controller, the sync and the console
 * command, and means a caller catches a named exception rather than reading a
 * status code out of a generic `RequestException`.
 */
class AvonezServer
{
    public function url(string $path): string
    {
        return rtrim((string) config('avonez-auth-client.host'), '/').'/'.ltrim($path, '/');
    }

    /**
     * Ask the token endpoint for a token.
     *
     * @param  array<string, string|null>  $payload
     * @return array<string, mixed>
     *
     * @throws AvonezException
     */
    public function token(array $payload): array
    {
        $response = $this->send(
            fn (): Response => Http::asForm()
                ->acceptJson()
                ->post($this->url('/oauth/token'), array_filter(
                    $payload,
                    fn (?string $value): bool => $value !== null && $value !== '',
                )),
        );

        if ($response->successful()) {
            return $this->decode($response);
        }

        throw $this->tokenFailure($response);
    }

    /**
     * Read a JSON resource with a bearer token.
     *
     * An empty $query means the URL already carries everything it needs: a
     * query array is handed to the underlying client as the whole query
     * string, so passing an empty one would strip the parameters a paginated
     * `links.next` URL arrives with and fetch the first page again.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws AvonezException
     */
    public function get(string $accessToken, string $url, array $query = []): array
    {
        $response = $this->send(
            fn (): Response => $query === []
                ? Http::withToken($accessToken)->acceptJson()->get($url)
                : Http::withToken($accessToken)->acceptJson()->get($url, $query),
        );

        if ($response->successful()) {
            return $this->decode($response);
        }

        throw $this->apiFailure($response);
    }

    /**
     * The scopes the server granted for a token it has just issued.
     *
     * The token response is preferred, because it is the server stating what
     * it granted. Passport does not always include it, and the only other
     * record of the grant is the token's own payload, so that is read as a
     * fallback -- but only here, for a token this package received from the
     * token endpoint over TLS moments ago. Nothing in the package decodes a
     * stored or incoming token: an unverified payload is trustworthy only
     * because of where this one came from.
     *
     * @param  array<string, mixed>  $tokenResponse
     * @return array<int, string>
     */
    public function grantedScopes(array $tokenResponse): array
    {
        if (is_string($tokenResponse['scope'] ?? null)) {
            return array_values(array_filter(explode(' ', $tokenResponse['scope'])));
        }

        $accessToken = is_string($tokenResponse['access_token'] ?? null)
            ? $tokenResponse['access_token']
            : '';

        $parts = explode('.', $accessToken);

        if (count($parts) < 2) {
            return [];
        }

        $payload = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);

        if (! is_array($payload) || ! is_array($payload['scopes'] ?? null)) {
            return [];
        }

        return array_values(array_filter($payload['scopes'], 'is_string'));
    }

    /**
     * @param  callable(): Response  $request
     *
     * @throws AvonezServerException
     */
    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $exception) {
            throw new AvonezServerException(
                'Avonez could not be reached: '.$exception->getMessage(),
            );
        }
    }

    /**
     * Translate a failed token exchange.
     */
    private function tokenFailure(Response $response): AvonezException
    {
        $body = $this->decode($response);
        $status = $response->status();
        $error = is_string($body['error'] ?? null) ? $body['error'] : '';
        $description = is_string($body['error_description'] ?? null)
            ? $body['error_description']
            : 'Avonez refused the token request.';

        return match ($error) {
            'invalid_scope' => AvonezInvalidScopeException::fromResponse($body, $status),
            'unauthorized_client' => new AvonezUnauthorizedClientException(
                'Avonez refused this grant type for this client. A client is created for one '
                    .'flow only, so check that the sign-in and machine credentials are not swapped. '
                    .$description,
                $status,
            ),
            'access_denied' => new AvonezAccessDeniedException($description, $status),
            default => new AvonezServerException(
                sprintf('Avonez answered %d: %s', $status, $description),
                $status,
            ),
        };
    }

    /**
     * Translate a failed API read.
     */
    private function apiFailure(Response $response): AvonezException
    {
        $body = $this->decode($response);
        $status = $response->status();
        $message = is_string($body['message'] ?? null) && $body['message'] !== ''
            ? $body['message']
            : 'Avonez refused the request.';

        if ($status === 403) {
            return new AvonezAccessDeniedException($message, $status);
        }

        return new AvonezServerException(
            sprintf('Avonez answered %d: %s', $status, $message),
            $status,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $body = $response->json();

        if (! is_array($body)) {
            return [];
        }

        /** @var array<string, mixed> $body */
        return $body;
    }
}
