# Release Notes

## Unreleased

Handled the auth server's access rules, scope allowlists, and machine-to-machine flow.

The auth server now enforces a per-client access rule on every request and refuses a scope the client was not granted, instead of quietly narrowing the token. Both failures were reachable in normal operation and surfaced as uncaught request exceptions, which is to say a generic 500 with no indication of the cause.

- Added `AvonezAccessDeniedException`, `AvonezInvalidScopeException`, `AvonezUnauthorizedClientException`, and `AvonezServerException`, all extending `AvonezException`. Every call to the auth server now goes through one client that raises them, so a caller reacts to a named failure rather than reading a status code out of a generic exception.
- Sign-in failures render the publishable `avonez-auth-client::sign-in-failed` view, naming the cause in plain words: access withdrawn, scope not granted, registration closed, or Avonez unreachable. Each was previously an unstyled 500 or a bare `abort()` string.
- A `403` from any Avonez API call is treated as a withdrawn account: the person is signed out and their stored tokens are cleared. The token is still unexpired and still valid; it is the client's rule that changed.
- An `access_denied` refusal on refresh is terminal. The tokens are cleared and the request is not retried.
- An `invalid_scope` refusal names the offending scope from the server's `hint` and says it must be granted to the client in the Avonez admin panel.
- `AVONEZ_AUTH_HOST` now sets the auth server. The host was hardcoded, so the package could not be developed or tested against a local or staging Avonez without editing published config.
- `AVONEZ_AUTH_SCOPE` now sets the requested scopes and may be left empty, which is the safest setting: the server then grants exactly what the client is allowed. The `scope` parameter is omitted from both the authorize redirect and the token request when it is empty.
- The account row, its tokens, and its memberships are written in a single transaction, and the user is logged in only after it commits. A failing organization sync previously left a local account with stored tokens that had never been logged in.
- Token refresh is implemented, with rotation. The server revokes a refresh token as soon as it is used, so the new one from the response is stored; `users.token_expires_at` records the absolute expiry, which was not stored at all, and the token columns became nullable so that tokens can be discarded.
- The membership sync now deletes the signed-in account's memberships that the response no longer carries. A removed membership survived locally for ever, and any local authorization reading those rows kept granting access the auth server had revoked. Other accounts' rows are left alone.
- Granted scopes are read from the token response, falling back to the payload of a token just received from the token endpoint. Nothing decodes a stored or incoming token any more.
- Added machine-to-machine support: `AvonezAuthClient::organizations()` walks every page of `/api/organizations/all` as a `LazyCollection`, `syncOrganizations()` upserts them locally, and `machineToken()` caches the client-credentials token until shortly before it expires, under a key derived from the client ID. The new `avonez:sync-organizations` command lets the sync be scheduled. The user and machine token paths are kept apart, each with its own mapper.
- The `AvonezAuthClient` facade now has an implementation behind it; it was an empty class.
- The `organizations` table is always created. Creating it only when the configured scope contained `organization` never produced a working install, because the `branches` migration constrains `organization_id` against it.

Cleared the static analysis and formatting backlog.

`composer analyse` and `composer lint:check` both failed before this release, so neither gate said anything about new work. Both now pass.

- Model classes are resolved through `AvonezAuthClient\Support\ConfiguredModels`, which returns the configured class and requires it to extend the package model it replaces. A class that did not was previously accepted and wrote to whatever table it named. Relationships are typed against the package models, so `Organization::branches()` and the rest now say what they return.
- `OrganizationUser` takes its `organization()`, `user()`, and `branch()` relationships from the `BelongsToOrganization`, `BelongsToUser`, and `BelongsToBranch` traits it duplicated.
- Removed three `->before()` calls from the user migrations. `before()` does not exist on a column definition; the calls set an unread attribute and never moved a column, so the schema is unchanged.
- The enum label, color, and icon methods return `string` rather than the wider Filament signatures they never used.

Fixed organization membership synchronization.

- Membership rows now store the local user `id`. The sync previously wrote the auth server's `user_id` straight into `organization_user`, so a user whose local `id` differed from its `avonez_id` was attached to the wrong record, or to none. Tenant resolution then failed for that account.
- A membership is skipped when its organization or its user has no local record, instead of being written with an unusable identifier.
- `is_organization_admin` is stored as sent by the auth server, and defaults to `false` when absent.
- An organization wide membership (one with no branch) is no longer duplicated on every login. The unique index over `organization_id`, `branch_id`, and `user_id` never matched those rows, because the database treats a null `branch_id` as distinct, so the upsert inserted a new row each time. Memberships are now matched one at a time, and a migration removes the duplicates already written.
- The `organizations:read` scope check no longer skips the whole sync when that scope is the first entry in the token's scope list.

Memberships that earlier versions wrote against an Avonez user ID are not repaired automatically; see the database notes in the README.

## Branch Update - 2026-11-04

Branch update

## Traits update - 2026-11-01

traits update

## Initial release - 2026-10-29

Fixed middleware

## [Unreleased](https://github.com/avonez-tech/avonez-auth-client/compare/Initial release...HEAD)

## [Initial release](https://github.com/avonez-tech/avonez-auth-client/compare/v0.1.0...Initial release) - 2026-10-29

## [v0.1.0](https://github.com/avonez-tech/avonez-auth-client/compare/...v0.1.0) - 202x-xx-xx

Initial pre-release.
