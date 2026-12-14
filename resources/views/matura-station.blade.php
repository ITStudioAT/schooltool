<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>00-Manager · Schooltool</title>
    @vite('resources/js/apps/matura.js')
</head>
<body>
    @include('partials.frontend-startup')
</body>
</html>
