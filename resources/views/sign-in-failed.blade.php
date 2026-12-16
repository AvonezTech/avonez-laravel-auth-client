{{--
    Shown when sign-in cannot complete.

    Each of these used to surface as an unstyled 500 or a bare abort() string.
    The wording names the cause and says who can fix it, because most of these
    are configuration rather than anything the person at the keyboard can act
    on.

    Publish with:
        php artisan vendor:publish --tag=avonez-auth-client-views
--}}
@php
    $headings = [
        'access-withdrawn' => 'No access to ' . $application,
        'scope-not-granted' => 'Sign-in is not configured correctly',
        'unauthorized-client' => 'Sign-in is not configured correctly',
        'registration-closed' => 'Registration is closed',
        'authorization-denied' => 'Sign-in was not completed',
        'server-unreachable' => 'Avonez is unavailable',
    ];

    $explanations = [
        'access-withdrawn' => 'Your Avonez account is not permitted to use ' . $application . '. '
            . 'Ask an administrator of ' . $application . ' to grant your account access.',
        'scope-not-granted' => $scope
            ? 'This application asked Avonez for the "' . $scope . '" scope, which its OAuth client '
                . 'was not granted. An Avonez administrator must grant that scope to the client, or '
                . 'it must be removed from AVONEZ_AUTH_SCOPE.'
            : 'This application asked Avonez for a scope its OAuth client was not granted. An Avonez '
                . 'administrator must grant the scope to the client, or it must be removed from '
                . 'AVONEZ_AUTH_SCOPE.',
        'unauthorized-client' => 'This application asked Avonez for a grant type its OAuth client was '
            . 'not created for. A client is created for one flow only, so check that the sign-in and '
            . 'machine-to-machine credentials have not been swapped.',
        'registration-closed' => $application . ' is not accepting new accounts. If you had an account '
            . 'here before, ask an administrator to restore it.',
        'authorization-denied' => 'Avonez did not complete the authorization, so you have not been '
            . 'signed in. This usually means the request was declined at the Avonez consent screen.',
        'server-unreachable' => 'Avonez did not answer, so sign-in could not be completed. This is '
            . 'usually temporary; please try again shortly.',
    ];

    $heading = $headings[$reason] ?? 'Sign-in failed';
    $explanation = $explanations[$reason] ?? $message;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }}</title>
    <style>
        :root { color-scheme: light dark; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
            background: #f5f5f4;
            color: #1c1917;
            font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
            line-height: 1.6;
        }
        main {
            max-width: 34rem;
            background: #ffffff;
            border: 1px solid #e7e5e4;
            border-radius: 0.75rem;
            padding: 2rem;
        }
        h1 { font-size: 1.375rem; margin: 0 0 0.75rem; }
        p { margin: 0 0 1rem; }
        .detail {
            margin: 0;
            padding-top: 1rem;
            border-top: 1px solid #e7e5e4;
            font-size: 0.8125rem;
            color: #78716c;
            word-break: break-word;
        }
        a { color: inherit; }
        @media (prefers-color-scheme: dark) {
            body { background: #1c1917; color: #f5f5f4; }
            main { background: #292524; border-color: #44403c; }
            .detail { border-color: #44403c; color: #a8a29e; }
        }
    </style>
</head>
<body>
    <main>
        <h1>{{ $heading }}</h1>

        <p>{{ $explanation }}</p>

        @if ($reason !== 'access-withdrawn')
            <p><a href="{{ url('/login') }}">Try signing in again</a></p>
        @endif

        <p class="detail">Reported by Avonez: {{ $message }}</p>
    </main>
</body>
</html>
