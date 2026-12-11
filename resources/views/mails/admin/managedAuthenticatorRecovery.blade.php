<x-mail::message>
# Schooltool-Authenticator neu einrichten

Für Ihr Konto bei {{ $data['from_name'] }} wurde eine Authenticator-Neueinrichtung freigegeben. Öffnen Sie den Link und bestätigen Sie Ihr bisheriges Schooltool-Kennwort. Die Freigabe ist {{ $data['minutes'] }} Minuten gültig.

<x-mail::button :url="$data['url']">
Authenticator neu einrichten
</x-mail::button>

Falls der Code nicht automatisch eingetragen wird, kopieren Sie ihn in das Formular:

`{{ $data['token'] }}`

Bestätigen Sie zum Abschluss einen Code aus der neuen App. Erst dann wird der bisherige Authenticator für dieses Konto abgelöst.

Falls Sie die Freigabe nicht erwartet haben, ignorieren Sie diese Nachricht.
</x-mail::message>
