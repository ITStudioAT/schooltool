<x-mail::message :logo="$logo">
# {{ $data['subject'] }}

@if ($data['owner'])
Ihr bestätigter SEPA-Beleg liegt im Restaurantportal bereit. Der Link ist sieben Tage gültig. Zum Ansehen oder verschlüsselten Speichern benötigen Sie Ihr eigenes Restaurant-Konto, Ihr aktuelles Kennwort und einen Bestätigungscode.
@else
Ein SEPA-Lastschriftmandat wurde bestätigt. Berechtigte Mitarbeitende können es nach Sicherheitsbestätigung in der Restaurantverwaltung einsehen.
@endif

<x-mail::button :url="$data['receipt_url']">
Restaurantportal öffnen
</x-mail::button>

Beste Grüße<br>
{{ $data['from_name'] }}
</x-mail::message>
