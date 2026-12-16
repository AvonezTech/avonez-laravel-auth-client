# Avonez Auth Client

[![Latest Version on Packagist](https://img.shields.io/packagist/v/avonez-tech/avonez-auth-client.svg?style=flat-square)](https://packagist.org/packages/avonez-tech/avonez-auth-client)
[![PHP Version](https://img.shields.io/packagist/php-v/avonez-tech/avonez-auth-client.svg?style=flat-square)](https://packagist.org/packages/avonez-tech/avonez-auth-client)
[![Tests](https://img.shields.io/github/actions/workflow/status/avonez-tech/avonez-auth-client/tests.yml?branch=main&label=Tests&style=flat-square)](https://github.com/avonez-tech/avonez-auth-client/actions)

Avonez Auth Client adds an OAuth sign-in flow for Avonez accounts to a Laravel application. It redirects users to Avonez, handles the callback, synchronizes the account and its organizations, and signs the user into Laravel. It also exposes Avonez's machine-to-machine client, which reads every organization on the platform with no person signed in.

Start with [Scopes](#scopes) and [Access rules](#access-rules) to understand what Avonez will let a client do, and [Failure modes](#failure-modes) when sign-in stops working.

## Requirements

- PHP 8.3 or later
- Laravel 12 or 13
- A configured Avonez OAuth client

## Installation

Install the package with Composer:

```bash
composer require avonez-tech/avonez-auth-client
```

Laravel discovers the service provider automatically. The package registers its routes and migrations and merges its default configuration.

## Configuration

Add your OAuth client credentials and callback URL to the application's `.env` file:

```dotenv
AVONEZ_AUTH_CLIENT_ID=your-client-id
AVONEZ_AUTH_CLIENT_SECRET=your-client-secret
AVONEZ_AUTH_REDIRECT_URI="${APP_URL}/auth"
```

Register the same callback URL with your Avonez OAuth client. The package's callback route is `/auth`.

### Environment variables

| Variable | Default | Purpose |
|---|---|---|
| `AVONEZ_AUTH_CLIENT_ID` | — | The authorization-code client's ID. |
| `AVONEZ_AUTH_CLIENT_SECRET` | — | The authorization-code client's secret. |
| `AVONEZ_AUTH_REDIRECT_URI` | — | The callback URL, registered with the client. |
| `AVONEZ_AUTH_HOST` | `https://account.avonez.com` | The Avonez server. Point it at a local or staging Avonez during development. |
| `AVONEZ_AUTH_SCOPE` | `user:read organizations:read` | The scopes requested at sign-in. May be left empty; see below. |
| `AVONEZ_AUTH_ALLOW_REGISTRATION` | `true` | `false` prevents creation of new local users while still allowing existing ones to sign in. |
| `AVONEZ_AUTH_ALLOW_PERSONAL_ORGANIZATION` | `true` | `false` omits personal organizations during synchronization. |
| `AVONEZ_AUTH_MACHINE_CLIENT_ID` | — | The client-credentials client's ID. See [Machine-to-machine access](#machine-to-machine-access). |
| `AVONEZ_AUTH_MACHINE_CLIENT_SECRET` | — | The client-credentials client's secret. |
| `AVONEZ_AUTH_MACHINE_SCOPE` | `organizations:read-all` | The scope requested for the machine token. |
| `AVONEZ_AUTH_MACHINE_CACHE_STORE` | the default store | The cache store holding the machine token. |

The package reads these settings from `config/avonez-auth-client.php`:

```php
'client_id' => env('AVONEZ_AUTH_CLIENT_ID'),
'client_secret' => env('AVONEZ_AUTH_CLIENT_SECRET'),
'redirect' => env('AVONEZ_AUTH_REDIRECT_URI'),
'host' => env('AVONEZ_AUTH_HOST', 'https://account.avonez.com'),
'scope' => env('AVONEZ_AUTH_SCOPE', 'user:read organizations:read'),
'machine' => [
    'client_id' => env('AVONEZ_AUTH_MACHINE_CLIENT_ID'),
    'client_secret' => env('AVONEZ_AUTH_MACHINE_CLIENT_SECRET'),
    'scope' => env('AVONEZ_AUTH_MACHINE_SCOPE', 'organizations:read-all'),
    'cache-store' => env('AVONEZ_AUTH_MACHINE_CACHE_STORE'),
],
'user-model' => \AvonezAuthClient\Models\User::class,
'organization-model' => \AvonezAuthClient\Models\Organization::class,
'branch-model' => \AvonezAuthClient\Models\Branch::class,
'organization-user-model' => \AvonezAuthClient\Models\OrganizationUser::class,
'allow-registration' => env('AVONEZ_AUTH_ALLOW_REGISTRATION', true),
'allow-personal-organization' => env('AVONEZ_AUTH_ALLOW_PERSONAL_ORGANIZATION', true),
```

Publish the config file to customize the OAuth server host, requested scopes, or model classes:

```bash
php artisan vendor:publish --tag=avonez-auth-client-config
```

The package uses the configured `user-model` to create or update users, and the configured organization, branch, and pivot models when synchronizing memberships. A custom user model must extend `AvonezAuthClient\Models\User`.

The OAuth server must provide `/oauth/authorize`, `/oauth/token`, and `/api/user`. When the access token includes the `organizations:read` scope, the package also requests `/api/organizations` and synchronizes organizations, branches, and user memberships.

### Leaving `AVONEZ_AUTH_SCOPE` empty is the safest setting

A client may be restricted to a subset of its flow's scopes, and Avonez refuses a scope the client was not granted rather than quietly issuing a narrowed token. Naming no scope asks for exactly what the client is allowed:

```dotenv
AVONEZ_AUTH_SCOPE=""
```

With the value empty, the package leaves the `scope` parameter off both the authorize redirect and the token request, and Avonez grants the client's full allowance. Set an explicit value only when you want less than the client is entitled to; if you ask for more, sign-in fails with `invalid_scope` (see [Failure modes](#failure-modes)).

## Scopes

| Scope | Flow | Returns |
|---|---|---|
| `user:read` | Authorization code | The signed-in account. |
| `organizations:read` | Authorization code | That account's memberships, each with its organization and branch. |
| `organizations:read-all` | **Client credentials only** | Every organization on the platform. Not available to a sign-in client. |

`user:read` is the server's default when a request names no scope.

A client is created for **one** flow, fixed at creation and not changeable afterwards. An authorization-code client signs people in and holds `authorization_code` and `refresh_token`. A client-credentials client acts as the application itself, with no person involved, holds `client_credentials` only, and is issued **no refresh token**; it is created from the Avonez admin panel, and an organization cannot create one. Asking for a grant the client was not created for returns `unauthorized_client`.

## Access rules

Every authorization-code client carries one of four rules deciding who may sign in:

| Rule | Who may sign in |
|---|---|
| Anyone | Any Avonez account. |
| Chosen accounts | Only accounts on an explicit allowlist. |
| Chosen organizations | Only members of the listed organizations, branch members included. |
| Owning organization | Only members of the organization that created the client. |

A client whose owning organization is **suspended** admits nobody.

**The rule is enforced on every request, not only at sign-in.** An account removed from an allowlist loses access immediately, including through tokens it already holds: its stored access token stays unexpired and cryptographically valid, and Avonez refuses it anyway.

The symptom of a client that was restricted without warning is **not** a failed callback. Avonez stops the browser at its own page and never redirects, so nothing reaches this application:

```
HTTP/1.1 403 Forbidden
Content-Type: text/html; charset=utf-8
```

The person sees "No access to &lt;your app name&gt;" at `account.avonez.com`, with buttons to sign in as someone else or return to their Avonez account. This is deliberate: a disallowed person gets a plain answer rather than a bounce into an application that may render nothing. **The package's `/auth` route is never reached**, so there is no error parameter, no log entry, and nothing for the application to catch. If sign-in is reported as "broken" but your logs are silent, check the client's access rule in the Avonez admin panel first.

## Failure modes

Each of these is reachable in normal operation. The package raises a named exception for each, and the sign-in callback renders the publishable `avonez-auth-client::sign-in-failed` view instead of a stack trace.

| What happened | Avonez answers | Exception | What the package does |
|---|---|---|---|
| The person may not use this client | `403` HTML page at `/oauth/authorize`, **no callback** | — | Nothing; the request never arrives. See [Access rules](#access-rules). |
| Access was withdrawn after sign-in | `403` from `/api/user` and `/api/organizations`: `{"message": "This account is no longer permitted to access this application."}` | `AvonezAccessDeniedException` | Signs the person out, clears their stored tokens, and names the application on the failure page. |
| Refreshing a token for a withdrawn account | `401` from `/oauth/token`: `{"error": "access_denied", ...}` | `AvonezAccessDeniedException` | Treats it as terminal: clears the stored tokens and does not retry. Sending the person back to `/login` then produces the 403 page above, which explains it plainly. |
| The requested scope exceeds the client's allowance | `400` from `/oauth/token`: `invalid_scope`, with the offending scope named in `hint` | `AvonezInvalidScopeException` | Names the scope from `hint` and says it must be granted to the client in the Avonez admin panel. |
| The client was created for another grant | `400` from `/oauth/token`: `{"error": "unauthorized_client", ...}` | `AvonezUnauthorizedClientException` | Reports that the sign-in and machine credentials may be swapped. |
| Anything else non-2xx, or Avonez unreachable | any | `AvonezServerException` | Reports that Avonez is unavailable and leaves the stored tokens alone. |

The exact bodies, so they are searchable when one turns up in a log:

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

All four extend `AvonezAuthClient\Exceptions\AvonezException`, so catching that covers every Avonez failure in your own code:

```php
use AvonezAuthClient\Exceptions\AvonezAccessDeniedException;
use AvonezAuthClient\Exceptions\AvonezException;

try {
    $organizations = AvonezAuthClient::organizations()->all();
} catch (AvonezAccessDeniedException $e) {
    // This account's access was withdrawn: sign them out and clear their tokens.
} catch (AvonezException $e) {
    report($e);
}
```

### Token refresh

Avonez access tokens last a year, so refresh rarely comes up — but a token stays usable for a year after the person's access *should* have ended, and only the server-side check above stops them. The package records an absolute `token_expires_at` on the user row and refreshes on request:

```php
use AvonezAuthClient\Facades\AvonezAuthClient;

if ($user->avonezTokenExpiringWithin(seconds: 60)) {
    AvonezAuthClient::refreshAccessToken($user);
}
```

**Avonez rotates refresh tokens.** The old refresh token dies the moment it is used, so the new one from the response must be stored or the next refresh fails; `refreshAccessToken()` stores it. A refusal is terminal: the tokens are cleared and the call is not retried.

## Machine-to-machine access

A client application may hold **client-credentials** credentials to read every organization on the platform, with no person signed in. This is a separate client from the sign-in one, with its own ID and secret, created in the Avonez admin panel:

```dotenv
AVONEZ_AUTH_MACHINE_CLIENT_ID=your-machine-client-id
AVONEZ_AUTH_MACHINE_CLIENT_SECRET=your-machine-client-secret
```

The two clients are configured independently and one application may use both at once: the `AVONEZ_AUTH_MACHINE_*` variables configure only the client-credentials flow, and `AVONEZ_AUTH_CLIENT_ID`, `AVONEZ_AUTH_CLIENT_SECRET`, `AVONEZ_AUTH_REDIRECT_URI` and `AVONEZ_AUTH_SCOPE` configure only sign-in. Neither falls back to the other; `AVONEZ_AUTH_HOST` is the one setting they share. A client is created for a single grant type, so asking the sign-in client for a machine token — or the reverse — is refused with `unauthorized_client`.

```php
use AvonezAuthClient\Facades\AvonezAuthClient;

// Every organization, every page, as a LazyCollection.
AvonezAuthClient::organizations()->each(function (array $organization) {
    // $organization['id'] is the Avonez ID, matching the local avonez_id column.
});

// Filtered.
AvonezAuthClient::organizations(['type' => 'first_party']);

// Upsert them all into the local organizations table; returns the count written.
AvonezAuthClient::syncOrganizations();

// The cached client-credentials token.
AvonezAuthClient::machineToken();
```

`organizations()` accepts the endpoint's filters, all optional and all validated by the server:

| Parameter | Values |
|---|---|
| `type` | `third_party`, `first_party`, `internal`, `personal` |
| `status` | `active`, `suspended`, `pending` |
| `search` | Matches name or slug, 255 characters at most. |
| `per_page` | 1–200, default 50. |

**`/api/organizations/all` is paginated**, unlike `/api/organizations`. A platform-wide list is the one endpoint in this API that outgrows a single page, so `organizations()` follows `links.next` to the end; reading `data` once would silently truncate it. The lazy collection keeps a caller from loading every organization into memory while still letting them walk the lot.

The machine token is cached until shortly before `expires_in` elapses, under a key derived from the client ID, so rotating the credentials does not serve the old token. There is no refresh token in this flow: when the token runs out, the same credentials buy another. Use `AVONEZ_AUTH_MACHINE_CACHE_STORE` to put it in a particular store.

The two token types are **not** interchangeable: `/api/organizations/all` rejects a user token with `401`, and `/api/organizations` rejects a machine token with `401`. The package keeps the code paths apart, and each endpoint has its own mapper — `/api/organizations` nests an organization inside a membership, while `/api/organizations/all` returns the organization itself, unwrapped.

### Scheduling the sync

Reading every organization needs no person signed in, so it belongs on a schedule rather than in a request:

```bash
php artisan avonez:sync-organizations
php artisan avonez:sync-organizations --type=first_party --status=active --per-page=200
```

```php
// routes/console.php
Schedule::command('avonez:sync-organizations')->hourly();
```

The auth server identifies organizations, branches, and users by its own IDs. The package stores those as `avonez_id` and resolves each membership to the matching local `id`, so local IDs never have to agree with Avonez IDs. A membership is skipped when its organization or its user has no local record yet.

## User model and database

By default, the package authenticates users using `AvonezAuthClient\Models\User`, which uses the application's `users` table. Configure the application's `users` auth provider to use the same model configured as `user-model` so Laravel can restore the authenticated user from the session:

```php
// config/auth.php
'providers' => [
    'users' => [
        'driver' => 'eloquent',
        'model' => AvonezAuthClient\Models\User::class,
    ],
],
```

The package migrations are loaded automatically. Review them before running them, especially if your application already has user data: the user migration assumes a `users` table exists, adds Avonez identity and token columns, makes `email` nullable, and drops `password`, `remember_token`, and `email_verified_at`. Its rollback does not restore those dropped columns. Back up your database and adapt or publish the migrations if those changes do not suit your application.

The `organizations`, `branches`, and `organization_user` tables are always created. The `organizations` table used to be created only when the configured scope contained `organization`; that condition is gone. It never produced a working install, because the `branches` migration constrains `organization_id` against it, and `organizations:read-all` now reaches the table through the machine-to-machine client without any sign-in scope being configured at all. Organization records include their Avonez ID, name, slug, type, status, contact details, website, and metadata. Branch records belong to organizations and include their Avonez ID, name, slug, address, status, contact details, and metadata. Memberships can include a branch, a designation, and an `is_organization_admin` flag.

A membership migration removes duplicate `organization_user` rows left by earlier versions, keeping the oldest row of each organization, branch, and user grouping. Review it if your application references pivot rows by their `id`.

Versions before this fix stored the Avonez user ID in `organization_user.user_id`. Each affected user's next sign-in writes the correct membership, but the earlier row remains and points at whichever local user holds that `id`. The package cannot repair those rows automatically, because a stored `user_id` that is valid locally cannot be told apart from an Avonez ID. Audit `organization_user` against each user's `avonez_id` after upgrading and remove the rows that do not belong.

The `User` model exposes `organizations()` and `branches()` relationships, and the `Organization` model exposes `branches()` and `users()` relationships. Access and refresh tokens are stored on the user record and hidden from its serialized attributes; user and organization metadata are cast to arrays.

A later migration adds `users.token_expires_at`, recording when the stored access token stops being valid, and makes `access_token` and `refresh_token` nullable so that tokens can be discarded when Avonez withdraws an account's access. `User::avonezTokenExpiringWithin()` reports whether the token is near the end of its life, and `User::clearAvonezTokens()` discards both tokens and the expiry.

### Migration helpers

The package registers `Blueprint` helpers for adding foreign keys that follow the configured model classes:

```php
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

Schema::table('projects', function (Blueprint $table) {
    $table->belongsToOrganization();
    $table->belongsToUser(nullable: true);
    $table->belongsToBranch();
});
```

`belongsToOrganization()`, `belongsToUser()`, and `belongsToBranch()` each create the corresponding `organization_id`, `user_id`, or `branch_id` foreign key. They use the configured organization, user, and branch models. By default, the column is required and cascades on delete; pass `nullable: true` to make it nullable and set the foreign key to `null` when the related record is deleted.

## Sign-in flow

Send users to `/login` to start Avonez authorization. After consent, Avonez returns them to `/auth`; the package validates the OAuth state, retrieves the profile, updates the local user (and organizations when permitted), logs the user in, and redirects to the intended URL or `/`. Both routes use Laravel's `web` middleware, which provides the session needed for OAuth state validation. Requests to `/register` are permanently redirected to `/login`.

The account row, its tokens, and its memberships are written in a single transaction, and the user is logged in only after it commits. The organization sync is a second call to Avonez and can fail on its own; before this, a failure there left a local account with stored tokens that had never been logged in. Either everything lands or nothing does.

The membership sync reconciles rather than merely adds: memberships the response no longer carries are deleted for the signed-in account, so a local pivot row cannot keep granting access that Avonez has revoked. Other accounts' rows are left alone, because the response describes other people only incidentally.

When sign-in cannot complete, the package renders the `avonez-auth-client::sign-in-failed` view, which names the cause in plain words — access withdrawn, scope not granted, registration closed, or Avonez unreachable. Publish it to restyle it:

```bash
php artisan vendor:publish --tag=avonez-auth-client-views
```

The routes are registered by the package and do not require a facade call:

```blade
<a href="{{ url('/login') }}">Sign in with Avonez</a>
```

## Publishing resources

The package publishes configuration, views, and migrations. Publish all resources with:

```bash
php artisan vendor:publish --tag=avonez-auth-client
```

Or publish an individual resource:

```bash
php artisan vendor:publish --tag=avonez-auth-client-config
php artisan vendor:publish --tag=avonez-auth-client-views
php artisan vendor:publish --tag=avonez-auth-client-migrations
```

## Development

Run the package checks locally:

```bash
composer install
composer test
```

See the [contribution guide](.github/CONTRIBUTING.md) for contribution instructions and the [security policy](.github/SECURITY.md) to report a vulnerability.

## License

Avonez Auth Client is open-source software licensed under the [MIT License](LICENSE.md).
