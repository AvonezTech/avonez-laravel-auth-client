# Release Notes

## Unreleased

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
