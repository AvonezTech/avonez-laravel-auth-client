---
name: avonez-auth-integration
description: "Use this skill whenever work touches this package's integration with the Avonez account server: OAuth sign-in and the /auth callback, access or refresh tokens, scopes, the AvonezServer HTTP client, the Avonez exceptions or the sign-in-failed view, organization and membership synchronization, machine-to-machine (client-credentials) access, or the avonez:sync-organizations command. Use it even when the request sounds like ordinary Laravel work -- 'sign-in returns a 500', 'add a field from the profile endpoint', 'memberships are stale', 'fetch all organizations' -- because the Avonez server's failure paths and its two separate OAuth clients are the usual cause and are easy to get wrong."
license: MIT
metadata:
  author: avonez-tech
---

# Avonez Auth Integration

## Primary Goal

Change this package's integration with the Avonez account server without
reintroducing the failure paths it was built to handle. Most of what is written
here was learned from a production incident or a server-side change, so treat a
rule you are tempted to drop as load-bearing until you can show it is not.

## The two OAuth clients are separate and not interchangeable

A client on the Avonez server is created for **one** grant type, fixed at
creation. This package speaks to two of them, and conflating them is the single
most common way to break it:

| | Sign-in client | Machine client |
| --- | --- | --- |
| Grant | `authorization_code` + `refresh_token` | `client_credentials` only |
| Env | `AVONEZ_AUTH_CLIENT_ID`, `_CLIENT_SECRET`, `_REDIRECT_URI`, `_SCOPE` | `AVONEZ_AUTH_MACHINE_CLIENT_ID`, `_CLIENT_SECRET`, `_SCOPE`, `_CACHE_STORE` |
| Token lives | on the user row (`access_token`, `refresh_token`, `token_expires_at`) | in the cache, keyed by a hash of the client id |
| Refresh | yes, rotating | none; buy another with the same credentials |
| Reads | `/api/user`, `/api/organizations` | `/api/organizations/all` |

Neither set of env variables falls back to the other; `AVONEZ_AUTH_HOST` is the
one setting they share, and an application may hold both at once. Asking a
client for a grant it was not created for is refused with `unauthorized_client`.

The endpoints enforce this too: `/api/organizations/all` rejects a user token
with `401`, and `/api/organizations` rejects a machine token. Keep the two code
paths and their response mappers apart — `/api/organizations` returns
memberships that *wrap* an organization, while `/api/organizations/all` returns
the organization unwrapped. Reusing one mapper for the other silently writes
wrong rows.

## Every call to Avonez goes through AvonezServer

`src/Http/AvonezServer.php` is the only place that talks to the server and the
only place that turns a non-2xx response into an exception. Add a new endpoint
there rather than reaching for `Http::` in a controller or a service: the point
is that one reading of the failure rules applies everywhere, so a caller reacts
to a named failure instead of re-deriving the meaning of a status code.

Its surface: `url()`, `token()`, `get()`, `grantedScopes()`.

## The failure paths are the contract

The server enforces a per-client **access rule** on every request, not only at
sign-in, and refuses a scope the client was not granted rather than quietly
narrowing the token. Both are reachable in normal operation. Four exceptions,
all extending `AvonezException`, carry a `reason()` that the publishable
`avonez-auth-client::sign-in-failed` view renders in plain words:

| Exception | Raised by | `reason()` | What it means |
| --- | --- | --- | --- |
| `AvonezAccessDeniedException` | `403` from any API call; `access_denied` from the token endpoint | `access-withdrawn` | The token is still valid; the client's access rule changed. Sign the person out and clear their tokens. |
| `AvonezInvalidScopeException` | `400 invalid_scope` | `scope-not-granted` | Carries the scope parsed from the server's `hint`. It must be granted to the client in the Avonez admin panel. |
| `AvonezUnauthorizedClientException` | `400 unauthorized_client` | `unauthorized-client` | The client was created for a different grant type. |
| `AvonezServerException` | anything else non-2xx, and connection failures | `server-unreachable` | Avonez could not answer. |

Two rules worth stating outright, because the natural instinct is the opposite
of both:

- **A `403` from an API call is not an expired token.** Refreshing it will
  succeed and the next call will still be refused. Clear the tokens instead.
- **`access_denied` on refresh is terminal.** Do not retry: the refresh token is
  dead, and a retry loop against the account server is the worst version of
  this bug. Clear the tokens and send the person back to `/login`.

One failure deliberately has no code: when a person is not permitted by the
client's access rule, `GET /oauth/authorize` returns a **403 HTML page** and
never redirects, so the package's `/auth` route is never reached. It is a
documented failure mode in the README, not a branch to write.

## Tokens

**Refresh tokens rotate.** The server runs with `revokeRefreshTokenAfterUse`, so
the old refresh token dies the moment it is used. Store the new `refresh_token`
from the response or the next refresh fails, and record `expires_in` as the
absolute `token_expires_at`. `AvonezAuthClient::refreshAccessToken()` does this;
anything new that exchanges a token must do the same.

The machine token is cached until shortly before `expires_in` elapses, under a
key derived from the client id so rotating credentials cannot serve the old
token. It belongs in the cache and never on a user row — there is no person in
that flow.

## Sign-in writes once, and logs in after the commit

`AuthenticationController::signIn()` wraps the user row, its tokens, and the
membership sync in a single `DB::transaction()`, then calls `Auth::login()`
**after** it commits. The ordering is the fix for a real defect: a failing
organization sync used to leave a local account with stored tokens that had
never been logged in, and logging in inside the transaction would leave a
session pointing at a row a rollback removed.

## The membership sync reconciles, it does not only add

`OrganizationSync` deletes the signed-in account's memberships that the response
no longer carries, inside the same transaction as the upserts — a removed
membership that survives locally keeps granting access the server has revoked.

Only that account's rows are touched. The response mentions other people
incidentally and not exhaustively, so their absence from it means nothing.

Membership rows store the **local** user `id`, not the Avonez `user_id`. The two
differ, and writing the wrong one attaches a membership to the wrong record.

## Model classes come from ConfiguredModels

Read a configured model through `AvonezAuthClient\Support\ConfiguredModels`
(`user()`, `organization()`, `branch()`, `organizationUser()`), never
`config('avonez-auth-client.*-model')` directly. It returns a typed
`class-string` and requires the configured class to extend the package model it
replaces, which is what keeps the relationship generics honest and stops a
mismatched class from writing to another table.

## Testing against a faked Avonez

Helpers live in `tests/Pest.php`: `avonezAccessToken()`, `avonezProfilePayload()`,
`avonezOrganizationPayload()`, `avonezBranchPayload()`, `fakeAvonezAuthServer()`,
`fakeAvonezAuthServerSequence()`, `completeAvonezLogin()`. Prefer extending one
of these over hand-rolling a new `Http::fake()` in a test file.

`Http::fake()` **merges** stubs rather than replacing them, and the first
matching stub answers. Calling `fakeAvonezAuthServer()` twice to describe two
successive responses therefore does nothing the second time — a trap that has
already cost an afternoon of debugging correct code. Use
`fakeAvonezAuthServerSequence()`, which wraps `Http::sequence()`.

Cover the unhappy paths, not just the happy one: a `403` mid-flow, an
`invalid_scope` refusal, a rotated refresh token, a membership removed upstream,
and a token presented to the wrong endpoint. Those are where this integration
actually breaks.

## Pitfalls that have already cost time

- **Never pass an empty query array to the HTTP client when following a paginated
  link.** `Http::get($url, [])` hands the array to Guzzle as the whole query
  string, which strips `?page=N` off a `links.next` URL and refetches page one
  for ever. `AvonezServer::get()` omits the argument when the query is empty;
  keep it that way, and keep the loop guard in `AvonezAuthClient::organizations()`.
- **`/api/organizations/all` is paginated** and is the one endpoint here that
  outgrows a single page. Follow `links.next` to the end.
- **There is no `before()` on a column definition.** Laravel offers `after()` and
  `first()`. `ColumnDefinition` is a `Fluent`, so `->before('email')` sets an
  attribute nobody reads and moves nothing — it fails silently.
- **Do not decode a stored access token.** Read granted scopes from the token
  response via `AvonezServer::grantedScopes()`, which falls back to the payload
  of a token just received from the token endpoint, over TLS, in memory.

## Validation

`composer test` runs static analysis, the formatting check, type coverage at
`--min=100`, and the Pest suite; all four pass, so a failure is something you
introduced. `phpstan.neon.dist` declares `configDirectories: [config]`, which is
why `env()` in the package's own config file is allowed — do not "fix" that by
moving the calls.

## References

Read `references/server-contract.md` for the wire details: the scope table, the
endpoints and their shapes, and the exact failure response bodies to match in
tests.
