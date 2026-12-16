<?php

declare(strict_types=1);

namespace AvonezAuthClient;

use AvonezAuthClient\Enums\OrganizationType;
use AvonezAuthClient\Exceptions\AvonezException;
use AvonezAuthClient\Http\AvonezServer;
use AvonezAuthClient\Models\Branch;
use AvonezAuthClient\Models\Organization;
use AvonezAuthClient\Models\User;
use AvonezAuthClient\Support\ConfiguredModels;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Mirror an account's Avonez memberships into the local tables.
 *
 * This is the user-token path: `/api/organizations` answers with memberships,
 * each nesting its organization and its branch. The machine-token path reads
 * a different endpoint with a different shape and is handled separately in
 * {@see AvonezAuthClient}; the two are deliberately not shared.
 */
class OrganizationSync
{
    public function __construct(private readonly AvonezServer $server) {}

    /**
     * Read the account's memberships from Avonez and store them.
     *
     * @param  array<int, string>  $scopes  the scopes Avonez granted this token
     *
     * @throws AvonezException
     */
    public function forUser(User $user, array $scopes): void
    {
        if (! in_array('organizations:read', $scopes, true)) {
            return;
        }

        $response = $this->server->get(
            (string) $user->access_token,
            $this->server->url('/api/organizations'),
        );

        $memberships = is_array($response['data'] ?? null) ? $response['data'] : [];

        $this->storeMemberships($user, array_values($memberships));
    }

    /**
     * Upsert the organizations, branches and memberships the response carries,
     * then remove the memberships it no longer carries.
     *
     * @param  array<int, mixed>  $memberships
     */
    public function storeMemberships(User $user, array $memberships): void
    {
        DB::transaction(function () use ($user, $memberships): void {
            $data = $this->allowedMemberships($memberships);

            $organizations = $this->upsertOrganizations($data);
            $branches = $this->upsertBranches($data, $organizations);

            $this->upsertMemberships($user, $data, $organizations, $branches);
        });
    }

    /**
     * Drop the memberships this application does not keep locally.
     *
     * @param  array<int, mixed>  $memberships
     * @return array<int, array<string, mixed>>
     */
    private function allowedMemberships(array $memberships): array
    {
        $allowPersonalOrganization = (bool) config('avonez-auth-client.allow-personal-organization', true);

        return array_values(array_filter(
            $memberships,
            function (mixed $membership) use ($allowPersonalOrganization): bool {
                if (! is_array($membership)) {
                    return false;
                }

                if ($allowPersonalOrganization) {
                    return true;
                }

                $organization = is_array($membership['organization'] ?? null)
                    ? $membership['organization']
                    : [];

                return ($organization['type'] ?? null) !== OrganizationType::PERSONAL->value;
            },
        ));
    }

    /**
     * @param  array<int, array<string, mixed>>  $memberships
     * @return Collection<int, Organization>
     */
    private function upsertOrganizations(array $memberships): Collection
    {
        $organizationModelClass = ConfiguredModels::organization();

        $organizationsData = collect($memberships)
            ->map(function (array $membership): ?array {
                $organization = is_array($membership['organization'] ?? null)
                    ? $membership['organization']
                    : null;

                if ($organization === null) {
                    return null;
                }

                $organization['avonez_id'] = $organization['id'];
                unset($organization['id']);
                $organization['metadata'] = json_encode($organization['metadata'] ?? []);
                $organization['created_at'] = now()->toDateTimeString();
                $organization['updated_at'] = now()->toDateTimeString();

                return $organization;
            })
            ->filter()
            ->unique('avonez_id')
            ->values()
            ->all();

        if ($organizationsData !== []) {
            $organizationModelClass::upsert(
                $organizationsData,
                ['avonez_id'],
                ['name', 'slug', 'type', 'status', 'email', 'phone', 'website', 'metadata', 'created_at', 'updated_at'],
            );
        }

        return $organizationModelClass::query()
            ->whereIn('avonez_id', collect($organizationsData)->pluck('avonez_id')->all())
            ->get();
    }

    /**
     * @param  array<int, array<string, mixed>>  $memberships
     * @param  Collection<int, Organization>  $organizations
     * @return Collection<int, Branch>
     */
    private function upsertBranches(
        array $memberships,
        Collection $organizations,
    ): Collection {
        $branchModelClass = ConfiguredModels::branch();

        $branchesData = collect($memberships)
            ->map(function (array $membership) use ($organizations): ?array {
                $branch = is_array($membership['branch'] ?? null) ? $membership['branch'] : null;

                if ($branch === null) {
                    return null;
                }

                $branch['avonez_id'] = $branch['id'];
                $branch['organization_id'] = $organizations
                    ->where('avonez_id', $branch['organization_id'] ?? null)
                    ->first()
                    ?->getKey();
                $branch['metadata'] = json_encode($branch['metadata'] ?? []);
                $branch['created_at'] = now()->toDateTimeString();
                $branch['updated_at'] = now()->toDateTimeString();
                unset($branch['id']);

                return $branch;
            })
            ->filter()
            ->unique('avonez_id')
            ->values()
            ->all();

        if ($branchesData !== []) {
            $branchModelClass::upsert(
                $branchesData,
                ['avonez_id'],
                ['organization_id', 'name', 'slug', 'address', 'status', 'email', 'phone', 'metadata', 'created_at', 'updated_at'],
            );
        }

        return $branchModelClass::query()
            ->whereIn('avonez_id', collect($branchesData)->pluck('avonez_id')->all())
            ->get();
    }

    /**
     * Write the memberships the response carries, and delete the ones it does
     * not.
     *
     * Avonez is the authority on who belongs to what. A membership that
     * survives locally after it was removed upstream keeps granting whatever
     * the application decides from those rows, so the signed-in account's
     * memberships are reconciled rather than merely added to. Only this
     * account's rows are touched: the response also describes other people in
     * the same organizations, but not exhaustively, so their rows say nothing
     * about whether they are still members.
     *
     * @param  array<int, array<string, mixed>>  $memberships
     * @param  Collection<int, Organization>  $organizations
     * @param  Collection<int, Branch>  $branches
     */
    private function upsertMemberships(
        User $user,
        array $memberships,
        Collection $organizations,
        Collection $branches,
    ): void {
        $userModelClass = ConfiguredModels::user();
        $organizationUserModelClass = ConfiguredModels::organizationUser();

        $users = $userModelClass::query()
            ->whereIn(
                'avonez_id',
                collect($memberships)
                    ->pluck('user_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all(),
            )
            ->get();

        $keptIds = [];

        foreach ($memberships as $membership) {
            $organizationId = $organizations
                ->where('avonez_id', $membership['organization_id'] ?? null)
                ->first()
                ?->getKey();

            $userId = $users
                ->where('avonez_id', $membership['user_id'] ?? null)
                ->first()
                ?->getKey();

            // The auth server sends its own identifiers. A membership whose
            // organization or user has no local counterpart cannot be stored.
            if (is_null($organizationId) || is_null($userId)) {
                continue;
            }

            $branchId = is_null($membership['branch_id'] ?? null)
                ? null
                : $branches->where('avonez_id', $membership['branch_id'])->first()?->getKey();

            // Matched one row at a time rather than upserted: the unique index
            // covering a nullable branch_id never matches an organization wide
            // membership, so upserting inserts a duplicate on every login.
            $row = $organizationUserModelClass::query()->updateOrCreate(
                [
                    'organization_id' => $organizationId,
                    'branch_id' => $branchId,
                    'user_id' => $userId,
                ],
                [
                    'designation' => $membership['designation'] ?? '',
                    'is_organization_admin' => (bool) ($membership['is_organization_admin'] ?? false),
                ],
            );

            if ($userId === $user->getKey()) {
                $keptIds[] = $row->getKey();
            }
        }

        $membershipKey = (new $organizationUserModelClass)->getKeyName();

        $organizationUserModelClass::query()
            ->where('user_id', $user->getKey())
            ->when(
                $keptIds !== [],
                fn (Builder $query): Builder => $query->whereNotIn($membershipKey, $keptIds),
            )
            ->delete();
    }
}
