<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title>Interaktive Erklärungen · Schooltool</title>
    @unless(app()->runningUnitTests())
        @vite('resources/js/apps/teachingExplanationGuest.js')
    @endunless
</head>
<body>
    <div id="explanation-guest"></div>
    <noscript>Aktiviere JavaScript, um die Erklärungen auszuführen.</noscript>
</body>
</html>
