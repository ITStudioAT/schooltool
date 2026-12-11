<x-mail::message>
# Schooltool-Konto wiederherstellen

Für Ihr Konto bei {{ $data['from_name'] }} wurde eine Wiederherstellung angefordert. Über diesen Link können Sie innerhalb von {{ $data['minutes'] }} Minuten ein neues Kennwort setzen.

<x-mail::button :url="$data['url']">
Neues Kennwort setzen
</x-mail::button>

Falls der Code nicht automatisch eingetragen wird, kopieren Sie diesen Code in das Formular:

`{{ $data['token'] }}`

Falls Sie die Wiederherstellung nicht erwartet haben, ignorieren Sie diese Nachricht. Ihr bisheriges Kennwort bleibt bis zu einer erfolgreichen Änderung gültig.
</x-mail::message>
