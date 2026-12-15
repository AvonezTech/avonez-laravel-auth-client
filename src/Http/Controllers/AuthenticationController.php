<?php

namespace AvonezAuthClient\Http\Controllers;

use AvonezAuthClient\Enums\OrganizationType;
use AvonezAuthClient\Models\Branch;
use AvonezAuthClient\Models\Organization;
use AvonezAuthClient\Models\OrganizationUser;
use AvonezAuthClient\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AuthenticationController extends Controller
{
    public function login(Request $request): RedirectResponse
    {
        $state = Str::random(40);

        $request->session()->put('oauth_state', $state);

        $query = http_build_query([
            'client_id' => config('avonez-auth-client.client_id'),
            'redirect_uri' => config('avonez-auth-client.redirect'),
            'response_type' => 'code',
            'scope' => config('avonez-auth-client.scope'),
            'state' => $state,
        ]);

        return redirect($this->passportUrl('/oauth/authorize') . '?' . $query);
    }

    public function redirect(Request $request): RedirectResponse
    {
        $userModelClass = config('avonez-auth-client.user-model', User::class);

        abort_if(
            $request->has('error'),
            403,
            $request->input('error_description', 'Authorization denied.')
        );

        $expectedState = $request->session()->pull('oauth_state');

        abort_unless(
            $expectedState !== null && hash_equals($expectedState, (string) $request->input('state')),
            419,
            'Invalid OAuth state.'
        );

        $token = Http::asForm()
            ->post($this->passportUrl('/oauth/token'), [
                'grant_type' => 'authorization_code',
                'client_id' => config('avonez-auth-client.client_id'),
                'client_secret' => config('avonez-auth-client.client_secret'),
                'redirect_uri' => config('avonez-auth-client.redirect'),
                'code' => $request->input('code'),
            ])
            ->throw()
            ->json();


        $user = Http::withToken($token['access_token'])
            ->acceptJson()
            ->get($this->passportUrl('/api/user'))
            ->throw()
            ->json();

        $oauthUser = $user['data'];

        $allowRegistration = config('avonez-auth-client.allow-registration', true);

        $registeredUser = $userModelClass::where('mobile_number', $oauthUser['mobile_number'])->first();

        if (!$registeredUser && !$allowRegistration) {
            abort(403, 'Registration is not allowed.');
        }

        $user = $userModelClass::updateOrCreate(
            ['mobile_number' => $oauthUser['mobile_number']],
            [
                'avonez_id' => $oauthUser['id'],
                'name' => $oauthUser['name'],
                'email' => $oauthUser['email'],
                'mobile_number_verified' => $oauthUser['mobile_number_verified'],
                'email_verified' => $oauthUser['email_verified'],
                'access_token' => $token['access_token'],
                'refresh_token' => $token['refresh_token'],
                'meta' => $oauthUser['meta'] ?? [],
            ]
        );

        $this->handleOrganization($user);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->intended('/');
    }

    private function handleOrganization(User $user): void
    {
        $allowPersonalOrganization = config('avonez-auth-client.allow-personal-organization', true);

        $userModelClass = config('avonez-auth-client.user-model', User::class);
        $organizationModelClass = config('avonez-auth-client.organization-model', Organization::class);
        $branchModelClass = config('avonez-auth-client.branch-model', Branch::class);
        $organizationUserModelClass = config('avonez-auth-client.organization-user-model', OrganizationUser::class);

        $accessToken = $user->access_token;

        $scopes = $this->scopesFromJwt($accessToken);

        $canReadOrganization = in_array('organizations:read', $scopes, true);

        if (!$canReadOrganization) {
            return;
        }

        $organizations = Http::withToken($accessToken)
            ->acceptJson()
            ->get($this->passportUrl('/api/organizations'))
            ->throw()
            ->json();

        $rawOauthOrganizationUserData = $organizations['data'];

        $oauthOrganizationUserData = collect($rawOauthOrganizationUserData)
            ->filter(function ($organizationUser) use ($allowPersonalOrganization) {
                if ($allowPersonalOrganization) {
                    return true;
                }

                $organizationType = $organizationUser['organization']['type'];
                $isPersonalOrganization = $organizationType === OrganizationType::PERSONAL->value;

                return !$isPersonalOrganization;
            });

        $organizationsData = collect($oauthOrganizationUserData)
            ->map(function ($organizationUser) {
                $organization =  $organizationUser['organization'];
                $organization['avonez_id'] = $organization['id'];
                unset($organization['id']);
                $organization['metadata'] = json_encode($organization['metadata'] ?? []);
                $organization['created_at'] = now()->toDateTimeString();
                $organization['updated_at'] = now()->toDateTimeString();
                return $organization;
            })
            ->unique('avonez_id')
            ->toArray();

        $organizationModelClass::upsert(
            $organizationsData,
            ['avonez_id'],
            ['name', 'slug', 'type', 'status', 'email', 'phone', 'website', 'metadata', 'created_at', 'updated_at']
        );

        $organizations = $organizationModelClass::whereIn(
            'avonez_id',
            collect($organizationsData)
                ->pluck('avonez_id')
                ->toArray()
        )
            ->get();

        $branchesData = collect($oauthOrganizationUserData)
            ->map(function ($organizationUser) use ($organizations) {
                $branch = $organizationUser['branch'];
                if (is_null($branch)) {
                    return null;
                }
                $branch['avonez_id'] = $branch['id'];
                $branch['organization_id'] = $organizations->where('avonez_id', $branch['organization_id'])
                    ->first()
                    ?->id;
                $branch['metadata'] = json_encode($branch['metadata'] ?? []);
                $branch['created_at'] = now()->toDateTimeString();
                $branch['updated_at'] = now()->toDateTimeString();
                unset($branch['id']);
                return $branch;
            })
            ->filter()
            ->unique('avonez_id')
            ->toArray();

        $branchModelClass::upsert(
            $branchesData,
            ['avonez_id'],
            ['organization_id', 'name', 'slug', 'address', 'status', 'email', 'phone', 'metadata', 'created_at', 'updated_at']
        );

        $branches = $branchModelClass::whereIn(
            'avonez_id',
            collect($branchesData)
                ->pluck('avonez_id')
                ->toArray()
        )
            ->get();

        $users = $userModelClass::whereIn(
            'avonez_id',
            collect($oauthOrganizationUserData)
                ->pluck('user_id')
                ->filter()
                ->unique()
                ->values()
                ->toArray(),
        )
            ->get();

        foreach ($oauthOrganizationUserData as $organizationUserData) {
            $organizationId = $organizations->where('avonez_id', $organizationUserData['organization_id'] ?? null)
                ->first()
                ?->id;

            $userId = $users->where('avonez_id', $organizationUserData['user_id'] ?? null)
                ->first()
                ?->id;

            // The auth server sends its own identifiers. A membership whose
            // organization or user has no local counterpart cannot be stored.
            if (is_null($organizationId) || is_null($userId)) {
                continue;
            }

            $branchId = is_null($organizationUserData['branch_id'] ?? null)
                ? null
                : $branches->where('avonez_id', $organizationUserData['branch_id'])
                    ->first()
                    ?->id;

            // Matched one row at a time rather than upserted: the unique index
            // covering a nullable branch_id never matches an organization wide
            // membership, so upserting inserts a duplicate on every login.
            $organizationUserModelClass::updateOrCreate(
                [
                    'organization_id' => $organizationId,
                    'branch_id' => $branchId,
                    'user_id' => $userId,
                ],
                [
                    'designation' => $organizationUserData['designation'] ?? '',
                    'is_organization_admin' => (bool) ($organizationUserData['is_organization_admin'] ?? false),
                ],
            );
        }
    }

    private function passportUrl(string $path): string
    {
        return rtrim((string) config('avonez-auth-client.host'), '/') . '/' . ltrim($path, '/');
    }

    /**
     * @return array<int, string>
     */
    private function scopesFromJwt(string $jwt): array
    {
        $parts = explode('.', $jwt);

        if (count($parts) < 2) {
            return [];
        }

        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);

        return is_array($payload['scopes'] ?? null) ? $payload['scopes'] : [];
    }
}
