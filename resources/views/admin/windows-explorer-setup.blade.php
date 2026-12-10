<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Windows-Explorer verbinden · Schooltool</title>
    <link rel="icon" href="{{ asset('documentation/img/schooltool.ico') }}">
    <style>
        :root {
            color-scheme: light;
            --ink: #152934;
            --subtle: #415661;
            --line: #cbd9dc;
            --paper: #fff;
            --backdrop: #f0f5f6;
            --petrol: #005e67;
            --connected: #eaf5ee;
            --pending: #eef5f7;
            --revoked: #fbf0ee;
            --warning-ink: #87392f;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            color: var(--ink);
            background: var(--backdrop);
            font: 1rem/1.5 "Segoe UI", system-ui, sans-serif;
        }
        main {
            width: min(100% - 2rem, 35rem);
            margin: clamp(2rem, 8vh, 5rem) auto;
            padding: clamp(1.25rem, 5vw, 2.5rem);
            background: var(--paper);
            border: 1px solid var(--line);
            border-radius: 12px;
        }
        header { display: flex; align-items: flex-start; gap: 1rem; margin-bottom: 1.65rem; }
        header img { flex: 0 0 auto; width: clamp(2rem, 8vw, 2.75rem); height: auto; margin-top: .13rem; }
        h1 { margin: 0; font-size: clamp(1.4rem, 3.8vw, 2rem); line-height: 1.18; letter-spacing: -.025em; }
        h2 { margin: 0; font-size: 1.125rem; line-height: 1.35; }
        p { margin: .45rem 0 0; color: var(--subtle); }
        .account { font-size: .9rem; overflow-wrap: anywhere; }
        .status {
            padding: 1rem 1.15rem;
            border-inline-start: 4px solid var(--petrol);
            border-radius: 0 6px 6px 0;
            background: var(--pending);
        }
        .status[data-access-state="active"] { background: var(--connected); border-color: #397750; }
        .status[data-access-state="revoked"] { background: var(--revoked); border-color: var(--warning-ink); }
        .status[data-access-state="revoked"] h2 { color: var(--warning-ink); }
        .status .button { margin-top: .9rem; }
        .confirm { margin-top: 1.4rem; }
        label { display: block; width: fit-content; margin-bottom: .35rem; font-weight: 600; }
        .code-row { display: flex; flex-wrap: wrap; align-items: flex-start; gap: .55rem; }
        input {
            flex: 1 1 12rem;
            min-width: 0;
            width: 100%;
            min-height: 48px;
            padding: .5rem .75rem;
            border: 1px solid #8199a2;
            border-radius: 5px;
            color: var(--ink);
            background: var(--paper);
            font: 600 1.125rem/1.4 Consolas, monospace;
            letter-spacing: .075em;
            text-transform: uppercase;
        }
        input[aria-invalid="true"] { border-color: var(--warning-ink); }
        .button {
            min-height: 48px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: .5rem .95rem;
            border: 1px solid var(--petrol);
            border-radius: 5px;
            background: var(--petrol);
            color: white;
            font: inherit;
            font-weight: 600;
            text-align: center;
            text-decoration: none;
            cursor: pointer;
        }
        .button:hover { background: #14434d; border-color: #14434d; }
        :focus-visible { outline: 3px solid #217d8b; outline-offset: 3px; }
        details { margin-top: 1rem; padding-top: .45rem; border-top: 1px solid var(--line); }
        summary { width: fit-content; padding: .5rem 0; font-weight: 600; cursor: pointer; }
        details p { font-size: .925rem; }
        .next-step { margin-top: .8rem; }
        a:not(.button) { color: var(--petrol); text-underline-offset: .15em; }
        .error { color: var(--warning-ink); font-size: .925rem; }
        .revoke {
            min-height: 44px;
            padding: .25rem 0;
            border: 0;
            background: none;
            color: var(--warning-ink);
            font: inherit;
            font-size: .925rem;
            text-align: left;
            text-decoration: underline;
            text-underline-offset: .16em;
            cursor: pointer;
        }
        @media (max-width: 34rem) {
            main { margin: 1rem auto; }
            .code-row input, .code-row .button { flex: 1 1 100%; }
        }
        @media (forced-colors: active) {
            .button { border: 1px solid ButtonText; }
            .status { border-inline-start-color: CanvasText; }
        }
    </style>
</head>
<body>
<main>
    <header>
        <img src="{{ asset('documentation/img/schooltool.ico') }}" alt="" width="44" height="44">
        <div>
            <h1>Schooltool im Windows-Explorer</h1>
            @if ($user)
                <p class="account">{{ $user->email }}</p>
            @endif
        </div>
    </header>

    @if (! $user)
        <section class="status">
            <h2>Melde dich bei Schooltool an</h2>
            <p>Öffne danach diese Seite erneut und gib den Code aus dem Windows-Client ein.</p>
            <a class="button" href="{{ url('/admin/login') }}" target="_blank" rel="noopener">Bei Schooltool anmelden</a>
            <p><a href="{{ route('admin.windows-explorer.setup', $showCode ? ['verbinden' => 1] : []) }}">Anmeldung prüfen</a></p>
        </section>
    @else
        <section class="status" data-access-state="{{ $accessState }}" role="status">
            @switch($accessState)
                @case('active')
                    <h2>Windows-Zugriff aktiv</h2>
                    @if ($justApproved)
                        <p>Dein Code wurde bestätigt. Wechsle zurück zum Windows-Client.</p>
                    @endif
                    @unless ($showCode)
                        <a class="button" href="schooltool-explorer:open">Im Windows-Explorer öffnen</a>
                    @endunless
                    @break
                @case('pending')
                    <h2>Freigabe erteilt</h2>
                    <p>Wechsle zurück zum Windows-Client. Er öffnet „Schooltool“ im Explorer.</p>
                    @break
                @case('revoked')
                    <h2>Windows-Zugriff widerrufen</h2>
                    <p>Alle Windows-Geräte sind getrennt. Lokal gespeicherte Kopien bleiben verfügbar.</p>
                    @unless ($showCode)
                        <a class="button" href="schooltool-explorer:reconnect">Erneut verbinden</a>
                    @endunless
                    @break
                @default
                    <h2>Windows-PC verbinden</h2>
                    <p>Starte die Schooltool-App auf dem PC. Sie zeigt dir den Code.</p>
                    @unless ($showCode)
                        <a class="button" href="{{ route('admin.windows-explorer.setup', ['verbinden' => 1]) }}">Code eingeben</a>
                    @endunless
            @endswitch
        </section>

        @php($hasGrant = in_array($accessState, ['active', 'pending'], true))
        @if ($showCode)
            <form class="confirm" method="post" action="{{ route('admin.windows-explorer.approve') }}">
                @csrf
                <label for="code">Code aus dem Windows-Client</label>
                <div class="code-row">
                    <input id="code" name="code" autocomplete="off" spellcheck="false" maxlength="12"
                        pattern="[a-fA-F0-9]{12}" required
                        @error('code') aria-invalid="true" aria-describedby="code-error" @enderror>
                    <button class="button" type="submit">Meine Daten freigeben</button>
                </div>
                @error('code')
                    <p class="error" id="code-error" role="alert">{{ $message }}</p>
                @enderror
            </form>
        @endif

        @if ($accessState !== 'pending' && ! $showCode)
            @if ($hasGrant || $accessState === 'revoked')
                <p class="next-step"><a href="{{ route('admin.windows-explorer.setup', ['verbinden' => 1]) }}">{{ $hasGrant ? 'Weiteren PC verbinden' : 'Code eingeben' }}</a></p>
            @endif
            @unless ($hasGrant)
                <p><a href="{{ route('admin.storage') }}">Zum App-Download unter Speicher</a></p>
            @endunless
        @endif

        @if ($hasGrant && ! $showCode)
            <details>
                <summary>Windows-Zugriff verwalten</summary>
                @foreach ($devices as $device)
                    <form method="post" action="{{ route('admin.windows-explorer.revoke-device', $device->id) }}">
                        @csrf
                        <p>{{ $device->device_name ?: 'Windows-Gerät' }} · {{ substr($device->id, -8) }} · Bis {{ \Illuminate\Support\Carbon::parse($device->expires_at)->format('d.m.Y') }}</p>
                        <button class="revoke" type="submit">Dieses Gerät trennen</button>
                    </form>
                @endforeach
                <form method="post" action="{{ route('admin.windows-explorer.revoke') }}">
                    @csrf
                    <button class="revoke" type="submit">Alle Windows-Geräte trennen</button>
                </form>
            </details>
        @endif
    @endif
</main>
</body>
</html>
