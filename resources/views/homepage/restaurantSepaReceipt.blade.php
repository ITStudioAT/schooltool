<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SEPA-Beleg | Schooltool Restaurant</title>
</head>
<body>
<main>
    <h1>SEPA-Beleg im Restaurantportal</h1>
    @if ($stage === 'guest')
        <p>Melden Sie sich zuerst mit Ihrem eigenen Restaurant-Konto an und öffnen Sie anschließend den Beleg erneut.</p>
    @elseif ($stage === 'password')
        <p>Legen Sie zuerst im Restaurantportal ein Kennwort für Ihr Konto fest.</p>
    @elseif ($stage === 'unavailable')
        <p>Für den Beleg benötigen Sie die Authenticator-App oder eine bereits bestätigte zweite E-Mail-Adresse. Wenn Ihnen beides fehlt, wenden Sie sich bitte an Ihre Schule.</p>
    @elseif ($stage === 'missing')
        <p>Für Ihr Konto liegt kein bestätigter SEPA-Beleg vor.</p>
    @else
        @if ($message)
            <p role="status">{{ $message }}</p>
        @endif
        <form method="post" action="{{ $action }}">
            @csrf
            <p>
                <label for="password">Aktuelles Kennwort</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
            </p>
            <p>
                <label for="code">{{ $stage === 'authenticator' ? 'Code der Authenticator-App' : 'Code aus der E-Mail' }}</label>
                <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6">
            </p>
            @if ($stage === 'email')
                <button type="submit" name="action" value="send-code">Code anfordern</button>
            @endif
            <button type="submit" name="action" value="download">SEPA-Beleg laden</button>
        </form>
    @endif
    <p><a href="/homepage/restaurant">Zum Restaurantportal</a></p>
</main>
</body>
</html>
