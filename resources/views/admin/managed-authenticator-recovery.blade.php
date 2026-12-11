<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Schooltool | Authenticator neu einrichten</title>
    <style>
        :root { color-scheme: light; font-family: system-ui, sans-serif; color: #17263b; background: #edf2f8; }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 48px 16px; }
        main { max-width: 480px; margin: auto; padding: clamp(20px, 6vw, 36px); border: 1px solid #d5dfec; border-radius: 16px; background: white; }
        h1 { font-size: clamp(1.35rem, 5vw, 1.8rem); margin: 0 0 20px; }
        label { display: block; font-weight: 600; margin-top: 16px; }
        input { display: block; width: 100%; min-height: 44px; margin-top: 5px; padding: 8px; border: 1px solid #677b94; border-radius: 6px; font: inherit; }
        button, .action { display: inline-flex; align-items: center; padding: 0 16px; min-height: 44px; margin-top: 20px; color: white; background: #2154a0; border: 0; border-radius: 6px; font: inherit; font-weight: 600; cursor: pointer; }
        :focus-visible { outline: 3px solid #2154a0; outline-offset: 3px; }
        .error { color: #9c2424; }
        .qr { margin: 16px 0; }
        .qr svg { display: block; max-width: 100%; height: auto; }
        details code { display: block; margin-top: 8px; overflow-wrap: anywhere; user-select: all; }
    </style>
</head>
<body>
<main>
    <h1>Authenticator neu einrichten</h1>
    @if ($error)
        <p class="error" role="alert">{{ $error }}</p>
    @endif
    @if ($completed)
        <p>Der neue Authenticator ist aktiviert. Melden Sie sich mit Ihrem bisherigen Kennwort und einem Code aus der neuen App an.</p>
        <a class="action" href="/admin/login">Zur Anmeldung</a>
    @elseif ($signedIn)
        <p>Öffnen Sie den Link aus der E-Mail in einem privaten Browserfenster, um die Einrichtung zu starten.</p>
    @elseif ($setup)
        <p>Scannen Sie den QR-Code mit Ihrer Authenticator-App. Geben Sie anschließend den Code für den neuen Eintrag ein.</p>
        <div class="qr" role="img" aria-label="QR-Code für den neuen Authenticator">{!! $setup['qr'] !!}</div>
        <details>
            <summary>Schlüssel manuell eingeben</summary>
            <code>{{ $setup['manual_key'] }}</code>
        </details>
        <form method="post" action="{{ route('admin.authenticator-recovery.finish', ['account' => $account], absolute: false) }}">
            @csrf
            <label for="code">Code aus dem neuen Authenticator</label>
            <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required>
            <button type="submit">Neuen Authenticator aktivieren</button>
        </form>
    @else
        <p>Öffnen Sie den Link aus der E-Mail und bestätigen Sie Ihr bisheriges Schooltool-Kennwort.</p>
        <form method="post" action="{{ route('admin.authenticator-recovery.start', ['account' => $account], absolute: false) }}">
            @csrf
            <label for="token">Code aus der E-Mail</label>
            <input id="token" name="token" value="{{ $token }}" maxlength="48" autocomplete="off" spellcheck="false" required>
            <label for="password">Bisheriges Kennwort</label>
            <input id="password" name="password" type="password" autocomplete="current-password" maxlength="255" required>
            <button type="submit">QR-Code anzeigen</button>
        </form>
        <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
            const token = window.location.hash.slice(1);
            if (/^[A-Za-z0-9]{48}$/.test(token)) {
                document.getElementById('token').value = token;
                window.history.replaceState(null, '', window.location.pathname);
            }
        </script>
    @endif
</main>
</body>
</html>
