<?php

declare(strict_types=1);

namespace AvonezAuthClient\Http\Controllers;

use AvonezAuthClient\AvonezAuthClient;
use AvonezAuthClient\Exceptions\AvonezAccessDeniedException;
use AvonezAuthClient\Exceptions\AvonezException;
use AvonezAuthClient\Exceptions\AvonezInvalidScopeException;
use AvonezAuthClient\Http\AvonezServer;
use AvonezAuthClient\Models\User;
use AvonezAuthClient\OrganizationSync;
use AvonezAuthClient\Support\ConfiguredModels;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AuthenticationController extends Controller
{
    public function __construct(
        private readonly AvonezServer $server,
        private readonly AvonezAuthClient $client,
        private readonly OrganizationSync $organizationSync,
    ) {}

    public function login(Request $request): RedirectResponse
    {
        $state = Str::random(40);

        $request->session()->put('oauth_state', $state);

        $scope = (string) config('avonez-auth-client.scope');

        $query = http_build_query(array_filter([
            'client_id' => config('avonez-auth-client.client_id'),
            'redirect_uri' => config('avonez-auth-client.redirect'),
            'response_type' => 'code',
            // Naming no scope asks the server for exactly what this client was
            // granted, which is why an empty AVONEZ_AUTH_SCOPE is allowed: the
            // parameter is then left off rather than sent empty.
            'scope' => $scope === '' ? null : $scope,
            'state' => $state,
        ], fn (mixed $value): bool => $value !== null));

        return redirect($this->server->url('/oauth/authorize').'?'.$query);
    }

    /**
     * Handle the callback from Avonez.
     *
     * Note what does *not* arrive here. When the client's access rule forbids
     * the person, Avonez stops at its own 403 page and never redirects, so
     * there is no `error` parameter to read and this method is not reached at
     * all. Everything below concerns failures that happen after a code was
     * issued.
     */
    public function redirect(Request $request): RedirectResponse|Response
    {
        // Not the access rule: Avonez stops at its own page for that and never
        // redirects. What arrives here is an ordinary OAuth error, such as the
        // person declining at the consent screen.
        if ($request->has('error')) {
            return $this->failed(
                'authorization-denied',
                (string) $request->input('error_description', 'Authorization denied.'),
            );
        }

        $expectedState = $request->session()->pull('oauth_state');

        abort_unless(
            $expectedState !== null && hash_equals((string) $expectedState, (string) $request->input('state')),
            419,
            'Invalid OAuth state.',
        );

        try {
            return $this->signIn($request);
        } catch (AvonezException $exception) {
            report($exception);

            return $this->failed($exception->reason(), $exception->getMessage(), $exception);
        }
    }

    /**
     * @throws AvonezException
     */
    private function signIn(Request $request): RedirectResponse|Response
    {
        // A configured user model must extend the package's own, which is
        // what makes it an Authenticatable the package can log in.
        $userModelClass = ConfiguredModels::user();

        $token = $this->server->token([
            'grant_type' => 'authorization_code',
            'client_id' => (string) config('avonez-auth-client.client_id'),
            'client_secret' => (string) config('avonez-auth-client.client_secret'),
            'redirect_uri' => (string) config('avonez-auth-client.redirect'),
            'code' => (string) $request->input('code'),
        ]);

        $accessToken = is_string($token['access_token'] ?? null) ? $token['access_token'] : '';
        $scopes = $this->server->grantedScopes($token);

        $profile = $this->server->get($accessToken, $this->server->url('/api/user'));

        $oauthUser = is_array($profile['data'] ?? null) ? $profile['data'] : [];

        $registeredUser = $userModelClass::query()
            ->where('mobile_number', $oauthUser['mobile_number'] ?? null)
            ->first();

        if ($registeredUser === null && ! config('avonez-auth-client.allow-registration', true)) {
            return $this->failed(
                'registration-closed',
                'This application is not accepting new accounts.',
            );
        }

        // The account and its memberships are written together. The
        // organization sync is a second call to Avonez and can fail on its
        // own -- a withdrawn account, a scope the client was not granted, a
        // server hiccup -- and before this it failed *after* the user row and
        // its tokens were committed, leaving a local account with stored
        // tokens that had never been logged in. Either both land or neither
        // does. Signing in happens after the commit, so a rolled back
        // provisioning can never leave a session pointing at a row that no
        // longer exists.
        $user = DB::transaction(function () use ($userModelClass, $oauthUser, $token, $scopes): User {
            $user = $userModelClass::query()->updateOrCreate(
                ['mobile_number' => $oauthUser['mobile_number'] ?? null],
                array_merge([
                    'avonez_id' => $oauthUser['id'] ?? null,
                    'name' => $oauthUser['name'] ?? null,
                    'email' => $oauthUser['email'] ?? null,
                    'mobile_number_verified' => $oauthUser['mobile_number_verified'] ?? false,
                    'email_verified' => $oauthUser['email_verified'] ?? false,
                    'meta' => $oauthUser['meta'] ?? [],
                ], $this->client->tokenAttributes($token)),
            );

            $this->organizationSync->forUser($user, $scopes);

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->intended('/');
    }

    /**
     * Render the sign-in failure page.
     *
     * Every one of these used to surface as an unstyled 500 or a bare
     * `abort()` string, which told the person nothing and told whoever
     * configured the client even less.
     */
    private function failed(string $reason, string $message, ?AvonezException $exception = null): Response
    {
        if ($exception instanceof AvonezAccessDeniedException) {
            $this->signOut();
        }

        $status = match ($reason) {
            'access-withdrawn', 'registration-closed', 'authorization-denied' => 403,
            'scope-not-granted', 'unauthorized-client' => 500,
            default => 502,
        };

        return response()->view('avonez-auth-client::sign-in-failed', [
            'reason' => $reason,
            'message' => $message,
            'application' => (string) config('app.name', 'this application'),
            'scope' => $exception instanceof AvonezInvalidScopeException ? $exception->scope : null,
        ], $status);
    }

    /**
     * Sign the person out locally and discard their Avonez tokens.
     *
     * The stored access token is still unexpired and still cryptographically
     * valid; it is the client's access rule that changed, and the rule is
     * checked on every request. Keeping the tokens would only produce another
     * refusal on the next call, so they go.
     */
    private function signOut(): void
    {
        $userModelClass = ConfiguredModels::user();

        $id = Auth::id();

        if ($id !== null) {
            $userModelClass::query()->whereKey($id)->first()?->clearAvonezTokens();

            Auth::logout();
        }

        $request = request();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
