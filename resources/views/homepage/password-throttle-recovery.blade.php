<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kennwortanmeldung freigeben</title>
    <style>
        body { margin: 0; padding: 2rem 1rem; background: #eef4f3; color: #172a2c; font: 1rem/1.5 system-ui, sans-serif; }
        main { box-sizing: border-box; max-width: 34rem; margin: auto; padding: clamp(1.25rem, 5vw, 2rem); background: white; border-radius: 1rem; }
        h1 { margin-top: 0; line-height: 1.2; }
        label { display: block; font-weight: 600; }
        input, button { box-sizing: border-box; min-height: 44px; padding: .5rem .75rem; border: 1px solid #546b6e; border-radius: .375rem; font: inherit; }
        input { width: 100%; }
        button { background: #00616b; color: white; cursor: pointer; }
        a { color: #005865; }
        [role=alert] { color: #9c2525; }
    </style>
</head>
<body>
    <main>
        <h1>Kennwortanmeldung freigeben</h1>
        @if ($error || $errors->any())
            <p role="alert">{{ $error ?? $errors->first() }}</p>
        @endif
        @if ($step === 'verified')
            <p>Die Kennwortanmeldung ist für zehn Minuten in diesem Browser freigegeben. Wenn Sie den Authenticator verwendet haben, warten Sie für die Anmeldung auf den nächsten Code.</p>
            <p><a href="/">Zur Startseite</a> · <a href="/admin/login">Zur Admin-Anmeldung</a></p>
        @elseif ($step === 'authenticator')
            <form method="POST" action="{{ route('password-throttle.authenticator') }}">
                @csrf
                <input type="hidden" name="school_id" value="{{ $input['school_id'] }}">
                <input type="hidden" name="email" value="{{ $input['email'] }}">
                <p><label for="password">Kennwort</label> <input id="password" name="password" type="password" autocomplete="current-password" maxlength="255" required></p>
                <p><label for="authenticator_code">Authenticator-Code</label> <input id="authenticator_code" name="authenticator_code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></p>
                <button type="submit">Kennwortanmeldung freigeben</button>
            </form>
            <p><a href="{{ route('password-throttle.show') }}">Andere Bestätigung wählen</a></p>
        @elseif ($step === 'support')
            <form method="POST" action="{{ route('password-throttle.verify') }}">
                @csrf
                <input type="hidden" name="method" value="support">
                <input type="hidden" name="school_id" value="{{ $input['school_id'] }}">
                <input type="hidden" name="email" value="{{ $input['email'] }}">
                <p><label for="token">Freigabecode der Schuladministration</label>
                    <input id="token" name="token" type="password" autocomplete="one-time-code" pattern="[A-Za-z0-9]{32}" maxlength="32" required>
                </p>
                <button type="submit">Kennwortanmeldung freigeben</button>
            </form>
            <p><a href="{{ route('password-throttle.show') }}">Andere Bestätigung wählen</a></p>
        @elseif ($step === 'verify')
            <p>Wenn die Adresse einem aktiven Konto zugeordnet ist, erhalten Sie einen Code.</p>
            <form method="POST" action="{{ route('password-throttle.verify') }}">
                @csrf
                <input type="hidden" name="school_id" value="{{ $input['school_id'] }}">
                <input type="hidden" name="email" value="{{ $input['email'] }}">
                <p><label for="code">Bestätigungscode</label> <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></p>
                <button type="submit">Bestätigen</button>
            </form>
            <p><a href="{{ route('password-throttle.show') }}">Neuen Code anfordern</a></p>
        @else
            <p>Wählen Sie, wie Sie die Kennwortanmeldung freigeben möchten.</p>
            <form method="POST" action="{{ route('password-throttle.send') }}">
                @csrf
                <p><label for="school">Schule</label>
                    <input id="school" name="school_id" type="number" min="1" list="schools" required>
                    <datalist id="schools">
                    @foreach ($schools as $school)
                        <option value="{{ $school['id'] }}" label="{{ $school['long_name'] }}"></option>
                    @endforeach
                    </datalist>
                </p>
                <p><label for="email">Konto-E-Mail</label> <input id="email" name="email" type="email" autocomplete="email" maxlength="255" required></p>
                <button type="submit" name="method" value="email">E-Mail-Code anfordern</button>
                <button type="submit" name="method" value="authenticator">Authenticator verwenden</button>
                <button type="submit" name="method" value="support">Freigabecode der Schuladministration</button>
            </form>
        @endif
    </main>
</body>
</html>
