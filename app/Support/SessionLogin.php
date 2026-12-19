<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SessionLogin
{
    public const REQUIRED_HEADER = 'X-Schooltool-Login-Required';

    public static function redirect(Request $request): Response
    {
        $destination = $request->routeIs('student-material-explanations.show') || $request->is(
            'student/*', 'students-timetables/*', 'homepage/student', 'homepage/students-timetables',
        ) ? '/' : route('login', absolute: false);

        if ($request->header('X-Inertia') === 'true') {
            return response('', 409)->header('X-Inertia-Location', $destination);
        }

        return redirect()->guest($destination);
    }
}
