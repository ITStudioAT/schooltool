<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Schooltool | Konto wiederherstellen</title>
    <style>
        :root { color-scheme: light; font-family: system-ui, sans-serif; color: #17263b; background: #edf2f8; }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 48px 16px; }
        main { max-width: 480px; margin: auto; padding: clamp(20px, 6vw, 36px); border: 1px solid #d5dfec; border-radius: 16px; background: white; }
        h1 { font-size: clamp(1.35rem, 5vw, 1.8rem); margin: 0 0 20px; }
        label { display: block; font-weight: 600; margin-top: 16px; }
        input { display: block; width: 100%; min-height: 44px; margin-top: 5px; padding: 8px; border: 1px solid #677b94; border-radius: 6px; font: inherit; }
        small { display: block; margin-top: 4px; }
        button, .action { display: inline-flex; align-items: center; padding: 0 16px; min-height: 44px; margin-top: 20px; color: white; background: #2154a0; border: 0; border-radius: 6px; font: inherit; font-weight: 600; cursor: pointer; }
        :focus-visible { outline: 3px solid #2154a0; outline-offset: 3px; }
        .error { color: #9c2424; }
    </style>
</head>
<body>
<main>
    <h1>Konto wiederherstellen</h1>
    @if ($loginUrl)
        <p>Ihr neues Kennwort wurde gespeichert. Melden Sie sich mit dem neuen Kennwort an.</p>
        <a class="action" href="{{ $loginUrl }}">Zur Anmeldung</a>
    @else
        @if ($error)
            <p class="error" role="alert">{{ $error }}</p>
        @endif
        <form method="post" action="{{ route('admin.account-recovery.finish', ['account' => $account], absolute: false) }}">
            @csrf
            <label for="token">Code aus der E-Mail</label>
            <input id="token" name="token" value="{{ $token }}" maxlength="48" autocomplete="off" spellcheck="false" required>
            <label for="authenticator_code">Authenticator-Code</label>
            <input id="authenticator_code" name="authenticator_code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" aria-describedby="factor-hint">
            <small id="factor-hint">Nur erforderlich, wenn für dieses Konto bereits ein Authenticator eingerichtet ist.</small>
            <label for="password">Neues Kennwort</label>
            <input id="password" name="password" type="password" autocomplete="new-password" maxlength="255" required>
            <label for="password_confirmation">Neues Kennwort wiederholen</label>
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" maxlength="255" required>
            <button type="submit">Kennwort speichern</button>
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
