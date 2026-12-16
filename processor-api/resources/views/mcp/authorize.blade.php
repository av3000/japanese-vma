<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="robots" content="noindex">
    <title>Allow {{ $client->name }}? · {{ config('app.name') }}</title>
    {{--
        The "Allow" page of an AI assistant (MCP-LISTS-03). A small page of its own, in the website's colours
        and type, loading nothing from another site: no font, no script, no stylesheet. The forms post to
        relative addresses, so the browser stays on the host it signed in on (the website's, ADR 0004).
    --}}
    <style>
        :root {
            color-scheme: light dark;
            --surface: light-dark(#fbfaf5, #1c1b19);
            --raised: light-dark(#ffffff, #26241f);
            --sunken: light-dark(#f8f9fa, #151412);
            --text: light-dark(#1e1f21, #e9ecef);
            --strong: light-dark(#212121, #ffffff);
            --muted: light-dark(#5f676e, #9aa1a8);
            --border: light-dark(#dee2e6, #3d3a34);
            --edge: light-dark(#7d848a, #7a756b);
            --primary: light-dark(#165e83, #6db3d6);
            --primary-ink: light-dark(#ffffff, #10222c);
            --primary-hover: light-dark(#0f4460, #8cc4e0);
            --tint: light-dark(#dfe9ef, #17303d);
            --font: 'IBM Plex Sans', system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif;
            --mono: 'IBM Plex Mono', ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 1rem;
            background: var(--surface);
            color: var(--text);
            font: 1rem/1.5 var(--font);
        }

        main {
            width: 100%;
            max-width: 28rem;
            background: var(--raised);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 1.5rem;
        }

        h1 { margin: 0 0 .25rem; font-size: 1.375rem; line-height: 1.3; color: var(--strong); }
        h2 { margin: 1.25rem 0 .5rem; font-size: .8125rem; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); }
        p { margin: 0; }
        .lede { color: var(--muted); }

        ul { margin: 0; padding-left: 1.25rem; }
        li + li { margin-top: .25rem; }

        dl { margin: 0; display: grid; gap: .75rem; }
        dt { font-size: .8125rem; color: var(--muted); }
        dd { margin: 0; overflow-wrap: anywhere; }
        .where { font-family: var(--mono); font-size: .9375rem; background: var(--sunken); border: 1px solid var(--border); border-radius: 8px; padding: .5rem .75rem; }

        .actions { display: flex; gap: .75rem; margin-top: 1.5rem; }
        .actions form { flex: 1; }

        button {
            width: 100%;
            min-height: 2.75rem;
            padding: .5rem 1rem;
            border-radius: 8px;
            font: inherit;
            font-weight: 600;
            cursor: pointer;
            border: 1px solid var(--edge);
            background: var(--raised);
            color: var(--text);
        }
        button:hover { background: var(--sunken); }
        button.allow { border-color: var(--primary); background: var(--primary); color: var(--primary-ink); }
        button.allow:hover { background: var(--primary-hover); }
        button:focus-visible { outline: 3px solid var(--primary); outline-offset: 2px; }

        .note { margin-top: 1rem; font-size: .875rem; color: var(--muted); }
    </style>
</head>
<body>
<main>
    <h1>Allow {{ $client->name }}?</h1>
    <p class="lede">It asks to use your account on {{ config('app.name') }}. You are signed in as {{ $user->name }}.</p>

    <h2>What it may do</h2>
    <ul>
        @forelse ($scopes as $scope)
            <li>{{ $scope->description }}</li>
        @empty
            <li>Nothing yet: it asked for no permission, so it would be able to do nothing.</li>
        @endforelse
    </ul>

    <h2>Where it is sent back to</h2>
    {{-- The address the code is sent to: the one in the request, or the client's registered one when the request names none. Passport has already checked it by the time this page shows. --}}
    @php
        $address = (string) ($request->query('redirect_uri') ?? ($client->redirect_uris[0] ?? ''));
        $host = (string) parse_url($address, PHP_URL_HOST);
    @endphp
    <dl>
        <div>
            <dt>Site</dt>
            <dd class="where">{{ $host }}</dd>
        </div>
        <div>
            <dt>Full address</dt>
            <dd class="where">{{ $address }}</dd>
        </div>
    </dl>
    <p class="note">Allow it only if you started this connection and recognise that address.</p>

    <div class="actions">
        <form method="POST" action="/oauth/authorize">
            @csrf
            @method('DELETE')
            <input type="hidden" name="state" value="">
            <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit">Cancel</button>
        </form>
        <form method="POST" action="/oauth/authorize">
            @csrf
            <input type="hidden" name="state" value="">
            <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit" class="allow">Allow</button>
        </form>
    </div>
</main>
</body>
</html>
