<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>WebUntis-Anmeldung · Schooltool</title>
    @unless(app()->runningUnitTests())
        @vite('resources/js/apps/webuntisStoffLogin.js')
    @endunless
</head>
<body>
    @if($openLessons ?? false)
        <div id="webuntis-stoff-login" data-purpose="open-lessons" data-course-id="{{ $courseId ?? '' }}"></div>
    @else
        <div id="webuntis-stoff-login" data-course-date-id="{{ $courseDateId }}" data-operation="{{ $operation }}"></div>
    @endif
</body>
</html>
