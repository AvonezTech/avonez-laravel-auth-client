<?php

declare(strict_types=1);

namespace AvonezAuthClient;

use AvonezAuthClient\Exceptions\AvonezAccessDeniedException;
use AvonezAuthClient\Exceptions\AvonezException;
use AvonezAuthClient\Exceptions\AvonezServerException;
use AvonezAuthClient\Http\AvonezServer;
use AvonezAuthClient\Models\Organization;
use AvonezAuthClient\Models\User;
use AvonezAuthClient\Support\ConfiguredModels;
use Generator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * The package's public API, reached through the `AvonezAuthClient` facade.
 *
 * Everything here is the machine-to-machine side of Avonez plus the token
 * maintenance the sign-in side needs. The sign-in flow itself is driven by the
 * package's routes, not from here.
 */
class AvonezAuthClient
{
    public function __construct(private readonly AvonezServer $server) {}

    /**
     * A client-credentials access token, cached until shortly before it
     * expires.
     *
     * There is no person and no refresh token in this flow: when the token
     * runs out, the same credentials buy another. The token is cached rather
     * than stored on a row, under a key derived from the client id so that
     * rotating the credentials does not serve the old token.
     *
     * @throws AvonezException
     */
    public function machineToken(): string
    {
        $clientId = (string) config('avonez-auth-client.machine.client_id');
        $clientSecret = (string) config('avonez-auth-client.machine.client_secret');

        if ($clientId === '' || $clientSecret === '') {
            throw new AvonezServerException(
                'No Avonez machine-to-machine credentials are configured. Set '
                    .'AVONEZ_AUTH_MACHINE_CLIENT_ID and AVONEZ_AUTH_MACHINE_CLIENT_SECRET.',
            );
        }

        $store = Cache::store($this->cacheStore());
        $key = 'avonez-auth-client:machine-token:'.hash('sha256', $clientId);

        $cached = $store->get($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $token = $this->server->token([
            'grant_type' => 'client_credentials',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'scope' => (string) config('avonez-auth-client.machine.scope'),
        ]);

        $accessToken = is_string($token['access_token'] ?? null) ? $token['access_token'] : '';

        if ($accessToken === '') {
            throw new AvonezServerException('Avonez returned no access token for the machine client.');
        }

        $expiresIn = (int) ($token['expires_in'] ?? 0);
        $ttl = $expiresIn - min(300, intdiv($expiresIn, 10));

        if ($ttl > 0) {
            $store->put($key, $accessToken, $ttl);
        }

        return $accessToken;
    }

    /**
     * Every organization on the platform, one page at a time.
     *
     * `/api/organizations/all` is paginated, and it is the one endpoint in
     * this API that outgrows a single page, so every page is followed to the
     * end. A lazy collection keeps a caller from loading the platform into
     * memory while still letting them walk the lot.
     *
     * Accepts the endpoint's filters: `type`, `status`, `search`, `per_page`.
     *
     * @param  array<string, mixed>  $filters
     * @return LazyCollection<int, array<string, mixed>>
     *
     * @throws AvonezException
     */
    public function organizations(array $filters = []): LazyCollection
    {
        return LazyCollection::make(function () use ($filters): Generator {
            $token = $this->machineToken();
            $url = $this->server->url('/api/organizations/all');
            $query = $filters;

            // A server that answers with a `next` link it has already served
            // would otherwise walk for ever, and a lazy collection gives no
            // natural place to notice it.
            $seen = [];

            while ($url !== null && ! isset($seen[$url])) {
                $seen[$url] = true;

                $response = $this->server->get($token, $url, $query);

                // A `links.next` URL already carries the filters, so they are
                // only sent for the first page.
                $query = [];

                $rows = is_array($response['data'] ?? null) ? $response['data'] : [];

                foreach ($rows as $row) {
                    if (is_array($row)) {
                        /** @var array<string, mixed> $row */
                        yield $row;
                    }
                }

                $links = is_array($response['links'] ?? null) ? $response['links'] : [];
                $next = $links['next'] ?? null;

                $url = is_string($next) && $next !== '' ? $next : null;
            }
        });
    }

    /**
     * Mirror the platform's organizations into the local organizations table.
     *
     * Returns the number of organizations written.
     *
     * Nothing is deleted here: this is a read of every organization Avonez
     * holds, not of one account's memberships, and an application may have
     * local organizations from a membership sync that this filter did not
     * ask for.
     *
     * @param  array<string, mixed>  $filters
     *
     * @throws AvonezException
     */
    public function syncOrganizations(array $filters = []): int
    {
        $organizationModelClass = ConfiguredModels::organization();

        $synced = 0;

        foreach ($this->organizations($filters)->chunk(200) as $chunk) {
            $rows = $chunk
                ->map(fn (array $organization): array => $this->organizationRow($organization))
                ->values()
                ->all();

            if ($rows === []) {
                continue;
            }

            DB::transaction(function () use ($organizationModelClass, $rows): void {
                $organizationModelClass::upsert(
                    $rows,
                    ['avonez_id'],
                    ['name', 'slug', 'type', 'status', 'email', 'phone', 'website', 'metadata', 'updated_at'],
                );
            });

            $synced += count($rows);
        }

        return $synced;
    }

    /**
     * Exchange the stored refresh token for a new pair.
     *
     * The auth server revokes a refresh token as soon as it is used, so the
     * rotated token from the response replaces the stored one; keeping the old
     * one would fail the next refresh. A refusal is terminal -- the client's
     * access rule changed, and no amount of retrying will change it back --
     * so the stored tokens are discarded rather than tried again.
     *
     * @throws AvonezException
     */
    public function refreshAccessToken(User $user): void
    {
        $refreshToken = is_string($user->refresh_token) ? $user->refresh_token : '';

        if ($refreshToken === '') {
            throw new AvonezAccessDeniedException('No Avonez refresh token is stored for this account.');
        }

        try {
            $token = $this->server->token([
                'grant_type' => 'refresh_token',
                'client_id' => (string) config('avonez-auth-client.client_id'),
                'client_secret' => (string) config('avonez-auth-client.client_secret'),
                'refresh_token' => $refreshToken,
            ]);
        } catch (AvonezAccessDeniedException $exception) {
            $user->clearAvonezTokens();

            throw $exception;
        }

        $user->forceFill($this->tokenAttributes($token))->save();
    }

    /**
     * The user columns a token response fills.
     *
     * `expires_in` is relative to the moment the server answered, and is
     * recorded as an absolute instant so a later request can tell whether the
     * token is still alive.
     *
     * @param  array<string, mixed>  $token
     * @return array<string, mixed>
     */
    public function tokenAttributes(array $token): array
    {
        $expiresIn = (int) ($token['expires_in'] ?? 0);

        return [
            'access_token' => is_string($token['access_token'] ?? null) ? $token['access_token'] : null,
            'refresh_token' => is_string($token['refresh_token'] ?? null) ? $token['refresh_token'] : null,
            'token_expires_at' => $expiresIn > 0 ? now()->addSeconds($expiresIn) : null,
        ];
    }

    /**
     * Map one entry of `/api/organizations/all`.
     *
     * The entry is the organization itself, unwrapped, with `id` holding the
     * Avonez id. `/api/organizations` nests the organization inside a
     * membership instead, so that mapper is deliberately not reused here.
     *
     * @param  array<string, mixed>  $organization
     * @return array<string, mixed>
     */
    private function organizationRow(array $organization): array
    {
        $now = now()->toDateTimeString();

        return [
            'avonez_id' => $organization['id'] ?? null,
            'name' => $organization['name'] ?? null,
            'slug' => $organization['slug'] ?? null,
            'type' => $organization['type'] ?? null,
            'status' => $organization['status'] ?? null,
            'email' => $organization['email'] ?? null,
            'phone' => $organization['phone'] ?? null,
            'website' => $organization['website'] ?? null,
            'metadata' => json_encode($organization['metadata'] ?? []),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function cacheStore(): ?string
    {
        $store = config('avonez-auth-client.machine.cache-store');

        return is_string($store) && $store !== '' ? $store : null;
    }
}
