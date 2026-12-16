# Avonez server contract

The wire details behind `SKILL.md`. Read this when adding an endpoint, matching
a response in a test, or diagnosing a failure seen in a log.

## Contents

- [Scopes](#scopes)
- [Access rules](#access-rules)
- [Endpoints](#endpoints)
- [Exact failure bodies](#exact-failure-bodies)
- [Environment variables](#environment-variables)

## Scopes

| Scope | Flow | Returns |
| --- | --- | --- |
| `user:read` | Authorization code | The signed-in account. The server's default when a request names no scope. |
| `organizations:read` | Authorization code | That account's memberships, each wrapping its organization and branch. |
| `organizations:read-all` | **Client credentials only** | Every organization on the platform. Never available to a sign-in client. |

A client also carries a per-scope allowlist. Asking for a scope it was not
granted is refused outright with `invalid_scope` rather than quietly narrowed,
which is why leaving `AVONEZ_AUTH_SCOPE` empty is the safest configuration: the
server then issues exactly what the client is allowed, and the package omits the
`scope` parameter from both the authorize redirect and the token request.

## Access rules

Every authorization-code client carries one of four rules deciding who may sign
in: **Anyone**, **Chosen accounts** (an explicit allowlist), **Chosen
organizations** (members, branch members included), or **Owning organization**.
A client whose owning organization is suspended admits nobody.

The rule is checked on **every request**, not only at sign-in, so an account
removed from an allowlist is refused through a token it already holds — the
token stays unexpired and cryptographically valid, and Avonez refuses it anyway.

A disallowed person is stopped at Avonez's own 403 HTML page and never
redirected, so the package's `/auth` route is not reached: no error parameter,
no log entry, nothing to catch. **Silent logs plus "sign-in is broken" means
check the client's access rule in the Avonez admin panel first.**

## Endpoints

### `POST /oauth/token`

Form-encoded. Authorization code:

```
grant_type=authorization_code&client_id=&client_secret=&redirect_uri=&code=
```

Refresh (the response's `refresh_token` replaces the one sent — it rotates):

```
grant_type=refresh_token&client_id=&client_secret=&refresh_token=
```

Client credentials (no `refresh_token` in the response):

```
grant_type=client_credentials&client_id=&client_secret=&scope=organizations:read-all
```

Passport does not reliably return `scope`, so `AvonezServer::grantedScopes()`
prefers a `scope` key and otherwise decodes the `scopes` claim of the payload of
the token it was just handed. Never decode a *stored* token.

### `GET /api/user`

The signed-in account, wrapped in `data`. `mobile_number` is the identity the
package matches a local row on.

### `GET /api/organizations`

That account's memberships. Each entry wraps `organization` and `branch`, and
carries `user_id`, `designation`, `is_organization_admin`. `user_id` is the
**Avonez** id; map it to the local `users.id` before writing a membership row.

The response may mention other people's memberships, and does so incidentally
rather than exhaustively — never prune another account's rows from it.

Rejects a machine token.

### `GET /api/organizations/all`

Every organization on the platform, for a machine token only; rejects a user
token with `401`. Optional, validated filters:

| Filter | Values |
| --- | --- |
| `type` | an organization type |
| `status` | an organization status |
| `search` | max 255 characters |
| `per_page` | 1–200, default 50 |

**Paginated**, with `data`, `links` and `meta`. Follow `links.next` to the end;
this is the one endpoint here that outgrows a single page. Each entry's `id` is
the Avonez organization id that matches the local `avonez_id`, and the
organization is **unwrapped** — do not reuse the membership mapper for it.

Send the filters on the first request only; `links.next` already carries them.

## Exact failure bodies

Searchable, so a body found in a log can be matched to a cause:

```http
GET /oauth/authorize            403  text/html   (no callback; "No access to <your app name>")

GET /api/user                   403  {"message": "This account is no longer permitted to access this application."}
GET /api/organizations          403  {"message": "This account is no longer permitted to access this application."}

POST /oauth/token               401  {"error": "access_denied",
                                      "error_description": "The resource owner or authorization server denied the request."}

POST /oauth/token               400  {"error": "invalid_scope",
                                      "error_description": "The requested scope is invalid, unknown, or malformed",
                                      "hint": "Check the `organizations:read` scope"}

POST /oauth/token               400  {"error": "unauthorized_client", ...}
```

`AvonezInvalidScopeException` parses the scope out of `hint` with a backtick
match, so a test that fakes `invalid_scope` must include a realistic `hint` or
the exception carries no scope and the failure page cannot name it.

## Environment variables

| Variable | Default | Purpose |
| --- | --- | --- |
| `AVONEZ_AUTH_HOST` | `https://account.avonez.com` | The server. The only setting the two clients share. |
| `AVONEZ_AUTH_CLIENT_ID` / `_CLIENT_SECRET` | — | The sign-in client. |
| `AVONEZ_AUTH_REDIRECT_URI` | — | The callback, registered with the client. |
| `AVONEZ_AUTH_SCOPE` | `user:read organizations:read` | Sign-in scopes. May be empty; that is safest. |
| `AVONEZ_AUTH_MACHINE_CLIENT_ID` / `_CLIENT_SECRET` | — | The machine client. |
| `AVONEZ_AUTH_MACHINE_SCOPE` | `organizations:read-all` | The machine token's scope. |
| `AVONEZ_AUTH_MACHINE_CACHE_STORE` | the default store | Where the machine token is cached. |
| `AVONEZ_AUTH_ALLOW_REGISTRATION` | `true` | `false` blocks new local accounts; existing ones still sign in. |
| `AVONEZ_AUTH_ALLOW_PERSONAL_ORGANIZATION` | `true` | `false` omits personal organizations from the sync. |

No `AVONEZ_AUTH_MACHINE_*` variable falls back to its sign-in counterpart, and
none of the sign-in variables are read by the machine flow. One application may
configure both.
