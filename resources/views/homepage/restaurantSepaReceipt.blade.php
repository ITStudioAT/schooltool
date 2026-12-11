<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SEPA-Beleg | Schooltool Restaurant</title>
    <style>
        main { max-width: 56rem; margin: 1rem auto; padding: 0 1rem; }
        iframe { width: 100%; height: 65vh; border: 1px solid #707070; }
        #archive-key { width: min(100%, 34rem); box-sizing: border-box; font-family: monospace; }
        @media print { [data-sepa-protected] { display: none; } }
    </style>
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
    @elseif ($stage === 'preview' || $stage === 'archive')
        <p role="status" data-sepa-status>Diese Ansicht wird nach {{ $expiresIn }} Sekunden oder beim Verlassen der Seite geschlossen.</p>
        <section data-sepa-protected data-expires-in="{{ $expiresIn }}" hidden>
            @if ($stage === 'preview')
                <iframe title="SEPA-Beleg" sandbox referrerpolicy="no-referrer" srcdoc="{{ $document }}"></iframe>
            @else
                <p>Bewahren Sie den Archivschlüssel getrennt vom ZIP auf. Er wird nur hier angezeigt.</p>
                <p>
                    <label for="archive-key">Archivschlüssel</label><br>
                    <input id="archive-key" type="text" value="{{ $archive['key'] }}" readonly autocomplete="off" spellcheck="false">
                </p>
                <p>Zum Öffnen benötigen Sie ein Programm für AES-verschlüsselte ZIP-Dateien.</p>
                <p><a download="{{ $archive['filename'] }}" data-sepa-archive="data:application/zip;base64,{{ $archive['archive'] }}">Verschlüsseltes ZIP speichern</a></p>
            @endif
            <button type="button" data-sepa-close>Schließen</button>
        </section>
        <noscript><p>Aktivieren Sie JavaScript für die zeitlich begrenzte Ansicht.</p></noscript>
        <p><a href="{{ $action }}" data-sepa-reopen>Beleg erneut öffnen</a></p>
        <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
            const protectedReceipt = document.querySelector('[data-sepa-protected]')
            const reopenReceipt = document.querySelector('[data-sepa-reopen]')
            const archiveLink = protectedReceipt.querySelector('[data-sepa-archive]')
            let archiveUrl = null
            const closeReceipt = () => {
                const restoreFocus = protectedReceipt.contains(document.activeElement)
                if (archiveUrl) URL.revokeObjectURL(archiveUrl)
                archiveUrl = null
                protectedReceipt.hidden = true
                protectedReceipt.replaceChildren()
                document.querySelector('[data-sepa-status]').textContent = 'Die geschützte Ansicht ist geschlossen.'
                if (restoreFocus && !document.hidden) reopenReceipt.focus()
            }
            if (document.hidden) {
                closeReceipt()
            } else {
                if (archiveLink) {
                    const bytes = Uint8Array.from(atob(archiveLink.dataset.sepaArchive.split(',')[1]), (value) => value.charCodeAt(0))
                    archiveUrl = URL.createObjectURL(new Blob([bytes], { type: 'application/zip' }))
                    archiveLink.href = archiveUrl
                    archiveLink.removeAttribute('data-sepa-archive')
                }
                protectedReceipt.hidden = false
                setTimeout(closeReceipt, Number(protectedReceipt.dataset.expiresIn) * 1000)
                window.addEventListener('pagehide', closeReceipt, { once: true })
                document.addEventListener('visibilitychange', () => {
                    if (document.hidden) closeReceipt()
                })
                protectedReceipt.querySelector('[data-sepa-close]').addEventListener('click', closeReceipt)
            }
        </script>
    @else
        @if ($message)
            <p role="status">{{ $message }}</p>
        @endif
        <form method="post" action="{{ $action }}">
            @csrf
            <p>
                <label for="operation">Aktion für den Beleg</label>
                <select id="operation" name="operation">
                    <option value="preview" @selected($operation === 'preview')>Beleg ansehen</option>
                    <option value="archive" @selected($operation === 'archive')>Verschlüsseltes ZIP erstellen</option>
                </select>
            </p>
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
            <button type="submit" name="action" value="confirm">Bestätigen</button>
        </form>
    @endif
    <p><a href="/homepage/restaurant">Zum Restaurantportal</a></p>
</main>
</body>
</html>
