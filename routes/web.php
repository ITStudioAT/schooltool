<?php

use App\Http\Controllers\Admin\LocalOutlookPilotController;
use App\Http\Controllers\Admin\ManagedAccountRecoveryController;
use App\Http\Controllers\Admin\ManagedAuthenticatorRecoveryController;
use App\Http\Controllers\Admin\MaturaAreaController;
use App\Http\Controllers\Admin\MaturaController;
use App\Http\Controllers\Admin\MaturaLessonTimeController;
use App\Http\Controllers\Admin\Teaching\CourseDateController;
use App\Http\Controllers\Admin\Teaching\CourseStudentEntryController;
use App\Http\Controllers\Admin\Teaching\CourseStudentFileController;
use App\Http\Controllers\Admin\Teaching\CurriculumUnitFileController;
use App\Http\Controllers\Admin\Teaching\DatabaseLabPilotController;
use App\Http\Controllers\Admin\Teaching\WebUntisOpenLessonsController;
use App\Http\Controllers\Admin\Teaching\WebUntisStoffController;
use App\Http\Controllers\Admin\Teaching\WorkDropboxController;
use App\Http\Controllers\Admin\Teaching\WorkSubmissionController;
use App\Http\Controllers\Admin\WebUntisClassAdministrationController;
use App\Http\Controllers\Admin\WebUntisExportController;
use App\Http\Controllers\Homepage\HomepageController;
use App\Http\Controllers\Homepage\RestaurantSepaReceiptController;
use App\Http\Controllers\MaturaStationController;
use App\Http\Controllers\MultipleChoiceParticipantController;
use App\Http\Controllers\NumberSystemPlayerController;
use App\Http\Controllers\PasswordThrottleRecoveryController;
use App\Http\Controllers\RestaurantIngredientImageController;
use App\Http\Controllers\SharedTeachingExplanationController;
use App\Http\Controllers\Student\CourseController;
use App\Http\Controllers\TeachingCourseStudentEntryNotificationConfirmationController;
use App\Http\Controllers\TeachingExplanationGuestController;
use App\Http\Middleware\EnsureTeachingCurriculaEnabled;
use App\Http\Middleware\EnsureTeachingExplanationSharingEnabled;
use App\Services\AccessScopeService;
use App\Services\FeatureRolloutService;
use App\Services\ParentStudentAccessService;
use App\Services\TeachingStudentFiles;
use App\Services\WebUntisClassAdministration;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Broadcasting wird vom BroadcastServiceProvider gehandhabt

require __DIR__.'/windows-explorer.php';

// Alles wird gethrottlet
Route::middleware(['throttle:global', 'throttle:web'])->group(function () {
    if (app()->isLocal()) {
        Route::get('/database-workshop-dev-worker.js', function () {
            abort_unless(app()->isLocal(), 404);

            return response()->file(resource_path('js/pages/admin/teachingTools/databaseWorkshopDevBridge.js'), [
                'Content-Type' => 'application/javascript',
                'Cache-Control' => 'no-store',
            ]);
        });
    }

    Route::get('/anmeldung-freigeben', [PasswordThrottleRecoveryController::class, 'show'])->name('password-throttle.show');
    Route::post('/anmeldung-freigeben', [PasswordThrottleRecoveryController::class, 'send'])
        ->middleware('throttle:authentication')->name('password-throttle.send');
    Route::post('/anmeldung-freigeben/bestaetigen', [PasswordThrottleRecoveryController::class, 'verify'])
        ->middleware('throttle:authentication')->name('password-throttle.verify');
    Route::post('/anmeldung-freigeben/authenticator', [PasswordThrottleRecoveryController::class, 'verifyAuthenticator'])
        ->middleware('throttle:authentication')->name('password-throttle.authenticator');
    Route::get('/assets/restaurant/ingredient-icons/{icon}', RestaurantIngredientImageController::class)
        ->whereNumber('icon')->name('restaurant.ingredient-icon');

    Route::middleware('can:use-matura')->group(function (): void {
        Route::get('/00-manager', [MaturaStationController::class, 'page'])->name('matura.station');
        Route::post('/00-manager/login', [MaturaStationController::class, 'login'])->middleware('throttle:60,1')->name('matura.login');
        Route::post('/00-manager/logout', [MaturaStationController::class, 'logout'])->name('matura.logout');
        Route::get('/00-manager/state', [MaturaStationController::class, 'state'])->withoutMiddleware('throttle:web')->middleware('throttle:matura')->name('matura.state');
        Route::post('/00-manager/action', [MaturaStationController::class, 'action'])->withoutMiddleware('throttle:web')->middleware('throttle:matura')->name('matura.action');
    });

    Route::prefix('/admin/helpers/00-manager')->middleware(['auth:sanctum', 'web-allowed:scope:admin_shell_access', 'can:use-matura'])->name('admin.matura.')->group(function (): void {
        Route::get('/', [MaturaController::class, 'index'])->name('index');
        Route::get('/roster', [MaturaController::class, 'roster'])->name('roster');
        Route::get('/room-catalog', [MaturaController::class, 'roomCatalog'])->name('room_catalog');
        Route::post('/room-catalog', [MaturaController::class, 'storeCatalogRoom'])->name('store_catalog_room');
        Route::patch('/room-catalog/{preset}', [MaturaController::class, 'updateCatalogRoom'])->whereNumber('preset')->name('update_catalog_room');
        Route::delete('/room-catalog/{preset}', [MaturaController::class, 'deleteCatalogRoom'])->whereNumber('preset')->name('delete_catalog_room');
        Route::get('/room-catalog/{preset}/desk-layout', [MaturaController::class, 'catalogDeskLayout'])->whereNumber('preset')->name('catalog_desk_layout');
        Route::put('/room-catalog/{preset}/desk-layout', [MaturaController::class, 'updateCatalogDeskLayout'])->whereNumber('preset')->name('update_catalog_desk_layout');
        Route::get('/areas', [MaturaAreaController::class, 'index'])->name('areas.index');
        Route::post('/areas', [MaturaAreaController::class, 'store'])->name('areas.store');
        Route::patch('/areas/{area}', [MaturaAreaController::class, 'update'])->whereNumber('area')->name('areas.update');
        Route::get('/lesson-times', [MaturaLessonTimeController::class, 'index'])->name('lesson_times.index');
        Route::post('/lesson-times', [MaturaLessonTimeController::class, 'store'])->name('lesson_times.store');
        Route::post('/lesson-times/batch', [MaturaLessonTimeController::class, 'saveBatch'])->name('lesson_times.batch');
        Route::patch('/lesson-times/{lessonTime}', [MaturaLessonTimeController::class, 'update'])->whereNumber('lessonTime')->name('lesson_times.update');
        Route::post('/', [MaturaController::class, 'store'])->name('store');
        Route::get('/{matura}', [MaturaController::class, 'show'])->name('show');
        Route::put('/{matura}', [MaturaController::class, 'update'])->name('update');
        Route::patch('/{matura}/metadata', [MaturaController::class, 'updateMetadata'])->name('update_metadata');
        Route::get('/{matura}/classes', [MaturaController::class, 'classes'])->name('classes');
        Route::patch('/{matura}/classes', [MaturaController::class, 'updateClasses'])->name('update_classes');
        Route::post('/{matura}/classes/additional', [MaturaController::class, 'addAdditionalClass'])->name('add_additional_class');
        Route::patch('/{matura}/classes/additional/{class}', [MaturaController::class, 'renameAdditionalClass'])->whereNumber('class')->name('rename_additional_class');
        Route::delete('/{matura}/classes/additional/{class}', [MaturaController::class, 'archiveAdditionalClass'])->whereNumber('class')->name('archive_additional_class');
        Route::get('/{matura}/students', [MaturaController::class, 'students'])->name('students');
        Route::patch('/{matura}/students', [MaturaController::class, 'updateStudents'])->name('update_students');
        Route::get('/{matura}/students/additional-options', [MaturaController::class, 'additionalStudentOptions'])->name('additional_student_options');
        Route::post('/{matura}/students/additional', [MaturaController::class, 'storeAdditionalStudent'])->name('store_additional_student');
        Route::patch('/{matura}/students/additional/{member}', [MaturaController::class, 'updateAdditionalStudent'])->whereNumber('member')->name('update_additional_student');
        Route::delete('/{matura}/students/additional/{member}', [MaturaController::class, 'deleteAdditionalStudent'])->whereNumber('member')->name('delete_additional_student');
        Route::get('/{matura}/rooms', [MaturaController::class, 'rooms'])->name('rooms');
        Route::post('/{matura}/rooms', [MaturaController::class, 'storeRoom'])->name('store_room');
        Route::patch('/{matura}/rooms', [MaturaController::class, 'updateRoomSelection'])->name('update_room_selection');
        Route::patch('/{matura}/rooms/{room}', [MaturaController::class, 'updateRoom'])->whereNumber('room')->name('update_room');
        Route::delete('/{matura}/rooms/catalog/{preset}', [MaturaController::class, 'deleteRoomPreset'])->whereNumber('preset')->name('delete_room_preset');
        Route::get('/{matura}/room-assignments', [MaturaController::class, 'roomAssignments'])->name('room_assignments');
        Route::patch('/{matura}/room-assignments', [MaturaController::class, 'updateRoomAssignments'])->name('update_room_assignments');
        Route::get('/{matura}/seat-assignments', [MaturaController::class, 'seatAssignments'])->name('seat_assignments');
        Route::patch('/{matura}/seat-assignments', [MaturaController::class, 'updateSeatAssignments'])->name('update_seat_assignments');
        Route::post('/{matura}/action', [MaturaController::class, 'action'])->name('action');
        Route::put('/{matura}/lifecycle', [MaturaController::class, 'lifecycle'])->name('lifecycle');
        Route::post('/{matura}/accesses', [MaturaController::class, 'invite'])->name('invite');
        Route::delete('/{matura}/accesses/{access}', [MaturaController::class, 'revoke'])->name('revoke');
        Route::get('/{matura}/report', [MaturaController::class, 'report'])->name('report');
        Route::get('/{matura}/pdf', [MaturaController::class, 'pdf'])->name('pdf');
    });
    Route::get('/explanations/guest', [TeachingExplanationGuestController::class, 'entry'])->name('explanation-guest.entry');
    Route::middleware(EnsureTeachingExplanationSharingEnabled::class)->group(function (): void {
        Route::get('/explanations/{token}', [SharedTeachingExplanationController::class, 'entry'])->where('token', '[A-Za-z0-9]{48}')->name('explanations.entry');
        Route::get('/api/explanations/{token}', [SharedTeachingExplanationController::class, 'show'])->where('token', '[A-Za-z0-9]{48}')->name('explanations.show');
    });

    Route::middleware(['auth', 'students-timetables-impersonation', 'api-allowed:scope:teaching_access', 'tool-licensed:Lehrertool,auth,scope:teaching_access'])->group(function (): void {
        Route::get('/learning-materials/curriculum/{file}', [CurriculumUnitFileController::class, 'explanation'])
            ->whereNumber('file')->middleware(EnsureTeachingCurriculaEnabled::class)->name('curriculum-explanations.show');
        Route::get('/learning-materials/teaching/{attachment}', [CourseDateController::class, 'explanation'])
            ->whereNumber('attachment')->middleware(EnsureTeachingCurriculaEnabled::class)->name('teaching-material-explanations.show');
    });
    Route::get('/learning-materials/course/{attachment}', [CourseController::class, 'explanation'])
        ->whereNumber('attachment')->middleware(['auth', 'students-timetables-impersonation', 'tool-licensed:Lehrertool,auth'])->name('student-material-explanations.show');

    /***** ADMIN ROUTES *****/
    /* auth-routes */
    Route::get('/admin/kontowiederherstellung/{account}', [ManagedAccountRecoveryController::class, 'show'])
        ->whereNumber('account')->name('admin.account-recovery.show');
    Route::post('/admin/kontowiederherstellung/{account}', [ManagedAccountRecoveryController::class, 'finish'])
        ->whereNumber('account')->middleware('throttle:authentication')->name('admin.account-recovery.finish');
    Route::prefix('/admin/authenticator-neueinrichtung')->name('admin.authenticator-recovery.')->group(function (): void {
        Route::get('/{account}', [ManagedAuthenticatorRecoveryController::class, 'show'])->whereNumber('account')->name('show');
        Route::post('/{account}', [ManagedAuthenticatorRecoveryController::class, 'start'])
            ->whereNumber('account')->middleware('throttle:authentication')->name('start');
        Route::post('/{account}/bestaetigen', [ManagedAuthenticatorRecoveryController::class, 'finish'])
            ->whereNumber('account')->middleware('throttle:authentication')->name('finish');
    });

    Route::get('/admin/login', function () {
        return view('spa::admin');
    })->name('login');

    Route::get('/admin/unknown_password', function () {
        return view('spa::admin');
    });

    Route::get('/admin/register', function () {
        abort_unless(config('spa.register_admin_allowed'), 403);

        return view('spa::admin');
    });

    Route::get('/admin/email_verification', function () {
        return view('spa::admin');
    });

    /* restliche admin-Routen */
    Route::get('/admin/register_system/{any?}', function () {
        return view('spa::admin');
    })->where('any', '.*')->middleware([
        'auth:sanctum',
        'web-allowed:scope:tool_web_access',
        'tool-licensed:Anmeldetool,auth,scope:tool_web_access',
    ]);

    Route::get('/admin/teaching/administration', function () {
        return view('spa::admin');
    })->middleware([
        'auth:sanctum',
        'web-allowed:scope:teaching_administration_access',
        'tool-licensed:Lehrertool,auth,scope:teaching_administration_access',
    ])->name('admin.teaching.administration');

    Route::get('/admin/teaching/dropbox/callback', [WorkDropboxController::class, 'callback'])
        ->middleware(['auth:sanctum', 'web-allowed:scope:tool_web_access', 'tool-licensed:Lehrertool,auth,scope:tool_web_access'])
        ->name('teaching.dropbox.callback');

    Route::prefix('/admin/teaching/student-file-downloads')->name('browser.teaching.')
        ->middleware(['auth:web', 'api-allowed:scope:teaching_access', 'tool-licensed:Lehrertool,auto,scope:teaching_access'])
        ->group(function (): void {
            Route::get('/courses/{course}/students/{courseStudent}/documents/{documentId}', [CourseStudentFileController::class, 'download'])
                ->whereUuid('documentId')->name('course-student-files.download');
            Route::get('/courses/{course}/students/{courseStudent}/warnings/{folder}/{filename}', [CourseStudentFileController::class, 'downloadDirectWarning'])
                ->whereIn('folder', TeachingStudentFiles::WarningFolders)
                ->where('filename', TeachingStudentFiles::WarningDocumentFilename)->name('course-student-files.direct-warning');
            Route::get('/entries/{course_student_entry}/warning', [CourseStudentEntryController::class, 'downloadSokratesPdf'])
                ->whereNumber('course_student_entry')->name('course-student-entries.sokrates-pdf');
            Route::get('/works/{course_work}/submissions/{fileId}', [WorkSubmissionController::class, 'download'])
                ->whereUuid('fileId')->name('work-submissions.download');
        });

    // The course table and already open tabs use these URLs for browser navigations without Referer or Origin.
    Route::prefix('/api/admin/teaching')->name('teaching.')
        ->middleware(['auth:sanctum', 'throttle:api', 'api-allowed:scope:teaching_access', 'tool-licensed:Lehrertool,auto,scope:teaching_access'])
        ->withoutMiddleware('throttle:web')->group(function (): void {
            Route::get('/course_student_entries/{course_student_entry}/sokrates-pdf', [CourseStudentEntryController::class, 'downloadSokratesPdf'])
                ->whereNumber('course_student_entry')->name('course-student-entries.sokrates-pdf');
            Route::get('/courses/{course}/students/{courseStudent}/warnings/{folder}/{filename}', [CourseStudentFileController::class, 'downloadDirectWarning'])
                ->whereIn('folder', TeachingStudentFiles::WarningFolders)
                ->where('filename', TeachingStudentFiles::WarningDocumentId.'(?:\.pdf)?')->name('course-student-files.direct-warning');
        });

    Route::post('/admin/teaching/course-dates/{courseDate}/webuntis-stoff', WebUntisStoffController::class)
        ->middleware(['auth:web', 'web-allowed:scope:admin_shell_access', 'throttle:6,1,local-webuntis-stoff'])
        ->name('admin.teaching.webuntis-stoff');
    Route::get('/admin/teaching/course-dates/{courseDate}/webuntis-stoff', [WebUntisStoffController::class, 'status'])
        ->middleware(['auth:web', 'web-allowed:scope:admin_shell_access', 'throttle:90,1,webuntis-stoff-status'])
        ->name('admin.teaching.webuntis-stoff-status');
    Route::get('/admin/teaching/course-dates/{courseDate}/webuntis-stoff/login', [WebUntisStoffController::class, 'login'])
        ->middleware(['auth:web', 'web-allowed:scope:admin_shell_access', 'throttle:20,1,webuntis-stoff-login'])
        ->name('admin.teaching.webuntis-stoff-login');
    Route::post('/admin/teaching/course-dates/{courseDate}/webuntis-stoff/input', [WebUntisStoffController::class, 'input'])
        ->middleware(['auth:web', 'web-allowed:scope:admin_shell_access', 'throttle:240,1,webuntis-stoff-input'])
        ->name('admin.teaching.webuntis-stoff-input');

    Route::post('/admin/teaching/webuntis/open-lessons', WebUntisOpenLessonsController::class)
        ->middleware(['auth:web', 'api-allowed:scope:teaching_access', 'tool-licensed:Lehrertool,auth,scope:teaching_access', 'throttle:6,1,webuntis-open-lessons'])
        ->name('admin.teaching.webuntis-open-lessons');
    Route::get('/admin/teaching/webuntis/open-lessons/login', [WebUntisOpenLessonsController::class, 'login'])
        ->middleware(['auth:web', 'web-allowed:scope:teaching_access', 'tool-licensed:Lehrertool,auth,scope:teaching_access'])
        ->name('admin.teaching.webuntis-open-lessons-login');

    Route::get('/admin/teaching/{any?}', function () {
        return view('spa::admin');
    })->where('any', '.*')->middleware([
        'auth:sanctum',
        'web-allowed:scope:tool_web_access',
        'tool-licensed:Lehrertool,auth,scope:tool_web_access',
    ]);

    Route::get('/admin/teaching-tools/simulator', fn () => redirect('/admin/teaching-tools/multiple-choice'))->middleware([
        'auth:sanctum',
        'web-allowed:scope:tool_web_access',
        'tool-licensed:Lehrertool,auth,scope:tool_web_access',
    ])->name('admin.teaching-tools.simulator');

    Route::get('/admin/teaching-tools/database-lab-pilot', DatabaseLabPilotController::class)->middleware([
        'auth:web',
        'web-allowed:scope:tool_web_access',
        'tool-licensed:Lehrertool,auth,scope:tool_web_access',
    ])->name('admin.teaching-tools.database-lab-pilot');

    Route::get('/admin/teaching-tools/{any?}', function (): View {
        return view('spa::admin');
    })->where('any', '.*')->middleware([
        'auth:sanctum',
        'web-allowed:scope:tool_web_access',
        'tool-licensed:Lehrertool,auth,scope:tool_web_access',
    ])->name('admin.teaching-tools');

    Route::get('/admin/materials-v2/{any?}', function () {
        return view('spa::admin');
    })->where('any', '.*')->middleware([
        'auth:sanctum',
        'web-allowed:scope:materials_access',
        'tool-licensed:Materialientool,auth,scope:materials_access',
    ]);

    Route::get('/admin/restaurant/{any?}', function () {
        return view('spa::admin');
    })->where('any', '.*')->middleware([
        'auth:sanctum',
        'web-allowed:scope:restaurant_access',
        'tool-licensed:Restaurant,auth,scope:restaurant_access',
    ]);

    Route::get('/admin/students-timetables/{any?}', function () {
        return view('spa::admin');
    })->where('any', '.*')->middleware([
        'auth:sanctum',
        'web-allowed:scope:students_timetables_access',
        'tool-licensed:StudentsTimetables,auth,scope:students_timetables_access',
    ]);

    Route::get('/admin/aba/{any?}', function () {
        return view('spa::admin');
    })->where('any', '.*')->middleware(['auth:sanctum', 'aba-access']);

    Route::view('/admin/nachhilfe', 'spa::admin')
        ->middleware(['auth:sanctum', 'web-allowed:scope:admin_shell_access', 'can:use-tutoring-dashboard'])
        ->name('admin.nachhilfe');

    Route::get('/admin/verwaltung', function (Request $request, AccessScopeService $accessScopeService, WebUntisClassAdministration $administration): View {
        $user = $request->user();
        abort_unless($user->hasAnyRole($accessScopeService->roleNamesForScope('admin_or_super_admin_access'))
            || (in_array($request->query('panel'), [null, 'overview', 'webuntis', 'contacts', 'absences', 'messages'], true)
                && $administration->isClassHead($user)), 403);

        return view('spa::admin');
    })->middleware(['auth:sanctum', 'web-allowed:scope:admin_shell_access'])->name('admin.administration');

    Route::prefix('/admin/verwaltung/webuntis')->name('admin.administration.webuntis.')
        ->middleware(['auth:web', 'web-allowed:scope:admin_shell_access'])
        ->group(function (): void {
            Route::get('/', [WebUntisClassAdministrationController::class, 'index'])->name('index');
            Route::get('/abrufstatus', [WebUntisClassAdministrationController::class, 'workflowStatus'])->name('workflow-status');
            Route::get('/belege/{message}/anhaenge/{attachment}', [WebUntisClassAdministrationController::class, 'evidenceAttachment'])
                ->whereNumber(['message', 'attachment'])->name('evidence-attachment');
            Route::post('/fehlzeiten', [WebUntisClassAdministrationController::class, 'store'])->name('store');
            Route::post('/fehlzeiten/importieren', [WebUntisClassAdministrationController::class, 'importOpen'])
                ->middleware('throttle:6,1,webuntis-absence-import')->name('import-open');
            Route::put('/fehlzeiten/{absence}', [WebUntisClassAdministrationController::class, 'update'])->whereNumber('absence')->name('update');
            Route::delete('/fehlzeiten/{absence}', [WebUntisClassAdministrationController::class, 'destroy'])->whereNumber('absence')->name('destroy');
        });

    Route::post('/admin/verwaltung/webuntis-export', WebUntisExportController::class)
        ->middleware(['auth:web', 'web-allowed:scope:admin_shell_access', 'throttle:6,1,local-webuntis-export'])
        ->name('admin.administration.webuntis-export');

    Route::prefix('/admin/verwaltung/outlook')->name('admin.administration.outlook.')
        ->middleware(['auth:web', 'web-allowed:scope:admin_shell_access', 'throttle:12,1,local-outlook-pilot'])
        ->group(function (): void {
            Route::get('/', [LocalOutlookPilotController::class, 'index'])->name('index');
            Route::put('/', [LocalOutlookPilotController::class, 'update'])->name('update');
            Route::post('/eltern-mails', [LocalOutlookPilotController::class, 'parentMailForAll'])->name('parent-mail-all');
            Route::post('/subjects', [LocalOutlookPilotController::class, 'subjectsForAll'])->name('subjects-all');
            Route::post('/{slot}/connect', [LocalOutlookPilotController::class, 'connect'])->whereIn('slot', ['1', '2', '3'])->name('connect');
            Route::post('/{slot}/subjects', [LocalOutlookPilotController::class, 'subjects'])->whereIn('slot', ['1', '2', '3'])->name('subjects');
        });

    Route::middleware(['auth:sanctum', 'web-allowed:scope:admin_shell_access'])->group(function (): void {
        $superAdminPage = static function (): View {
            abort_unless(auth()->user()?->hasRole('super_admin'), 403);

            return view('spa::admin');
        };

        Route::get('/admin/spiele/{any?}', $superAdminPage)->where('any', '.*')->name('admin.games');
        Route::get('/admin/speicher/{any?}', $superAdminPage)->where('any', '.*')->name('admin.storage');
        Route::get('/admin/lizenzverwaltung', $superAdminPage)->name('admin.licenceManagement');
        Route::get('/admin/userlizenzen', $superAdminPage)->name('admin.userLicenceManagement');
        Route::get('/admin/userlizenzen/altbestand', $superAdminPage)->name('admin.legacyUserLicenceManagement');
    });

    Route::get('/admin/groups', function (): View {
        abort_unless(auth()->user()?->hasRole('super_admin'), 403);

        return view('spa::admin');
    })->middleware(['auth:sanctum', 'web-allowed:scope:super_admin_access'])->name('admin.groups');

    Route::get('/admin/funktionsfreigaben', function (): View {
        abort_unless(app(FeatureRolloutService::class)->canManage(auth()->user()), 403);

        return view('spa::admin');
    })->middleware(['auth:sanctum', 'web-allowed:scope:admin_shell_access'])->name('admin.featureRollouts');

    Route::get('/admin/{any?}', function () {
        return view('spa::admin');
    })->where('any', '(?!materials(?:/|$)).*')->middleware([
        'auth:sanctum',
        'web-allowed:scope:admin_shell_access',
    ]);

    /* APPLICATION ROUTES */
    Route::get('/application/{any?}', function () {
        return view('spa::application');
    })->where('any', '.*');

    Route::get('/homepage/register/', function () {
        return view('homepage');
    })->middleware('tool-licensed:Anmeldetool');

    Route::get('/homepage/register2/', function () {
        return view('homepage');
    })->middleware('tool-licensed:Anmeldetool');

    Route::get('teaching/entry-notifications/{notification}/confirm', [TeachingCourseStudentEntryNotificationConfirmationController::class, 'show'])
        ->middleware('signed')
        ->name('teaching-entry-notifications.confirm.show');
    Route::get('teaching/entry-notifications/{notification}/open', [TeachingCourseStudentEntryNotificationConfirmationController::class, 'open'])
        ->middleware('signed')
        ->name('teaching-entry-notifications.open');
    Route::post('teaching/entry-notifications/{notification}/confirm', [TeachingCourseStudentEntryNotificationConfirmationController::class, 'store'])
        ->middleware('signed')
        ->name('teaching-entry-notifications.confirm.store');

    Route::prefix('homepage/restaurant')->group(function () {
        Route::get('sepa/receipt', [RestaurantSepaReceiptController::class, 'current']);
        Route::match(['get', 'post'], 'sepa/receipt/{flowUuid}', [RestaurantSepaReceiptController::class, 'receipt'])
            ->whereUuid('flowUuid')
            ->middleware(['signed:relative', 'throttle:password-confirmation'])
            ->name('homepage.restaurant.sepa.receipt');
        Route::get('confirm-user', [HomepageController::class, 'restaurantConfirmUserPrompt'])
            ->middleware(['signed', 'auth'])
            ->name('homepage.restaurant.confirm-user');
        Route::post('confirm-user', [HomepageController::class, 'restaurantConfirmUser'])
            ->middleware(['signed', 'auth'])
            ->name('homepage.restaurant.confirm-user.store');
        Route::get('reject-user', [HomepageController::class, 'restaurantRejectUserPrompt'])
            ->middleware(['signed', 'auth'])
            ->name('homepage.restaurant.reject-user');
        Route::post('reject-user', [HomepageController::class, 'restaurantRejectUser'])
            ->middleware(['signed', 'auth'])
            ->name('homepage.restaurant.reject-user.store');
    });

    Route::get('/homepage/cashier/', function () {
        return view('homepage');
    });

    Route::get('/', function () {
        return view('homepage');
    });

    Route::get('/student/games/number-systems/{run?}', function (): View {
        return view('homepage');
    })->whereNumber('run')->middleware('students-timetables-impersonation')->name('number-systems.entry');

    Route::get('/student/{any?}', function (Request $request) {
        if ($request->is('student/overview', 'student/password', 'student/profile', 'student/course/*')
            && ! $request->user('web') && ! app(ParentStudentAccessService::class)->currentStudent()) {
            throw new AuthenticationException;
        }

        return view('homepage');
    })->where('any', '.*')->middleware('students-timetables-impersonation');

    Route::prefix('/api/number-systems')->middleware(['students-timetables-impersonation', 'throttle:120,1'])->name('number-systems.')->group(function (): void {
        Route::get('/', [NumberSystemPlayerController::class, 'index'])->name('index');
        Route::post('/join', [NumberSystemPlayerController::class, 'join'])->middleware('throttle:15,1')->name('join');
        Route::post('/lookup', [NumberSystemPlayerController::class, 'lookup'])->middleware('throttle:20,1')->name('lookup');
        Route::get('/runs/{run}', [NumberSystemPlayerController::class, 'show'])->name('show');
        Route::post('/runs/{run}', [NumberSystemPlayerController::class, 'update'])->name('update');
        Route::post('/runs/{run}/presence', [NumberSystemPlayerController::class, 'presence'])->name('presence');
    });

    Route::get('/multiple-choice', function (): View {
        return view('homepage');
    })->middleware('students-timetables-impersonation')->name('multiple-choice.entry');

    Route::prefix('/api/multiple-choice')->middleware(['students-timetables-impersonation', 'throttle:multiple-choice'])->name('multiple-choice.')->group(function (): void {
        Route::get('/attempts', [MultipleChoiceParticipantController::class, 'index'])->name('index');
        Route::get('/access', [MultipleChoiceParticipantController::class, 'access'])->middleware('throttle:multiple-choice-access')->name('access');
        Route::get('/attempts/{attempt}', [MultipleChoiceParticipantController::class, 'show'])->name('show');
        Route::post('/attempts/{attempt}/activity', [MultipleChoiceParticipantController::class, 'activity'])->middleware('throttle:multiple-choice-activity')->name('activity');
        Route::post('/attempts/{attempt}/start', [MultipleChoiceParticipantController::class, 'start'])->name('start');
        Route::post('/attempts/{attempt}/ready', [MultipleChoiceParticipantController::class, 'ready'])->name('ready');
        Route::put('/attempts/{attempt}/answers', [MultipleChoiceParticipantController::class, 'save'])->name('save');
        Route::post('/attempts/{attempt}/submit', [MultipleChoiceParticipantController::class, 'submit'])->name('submit');
    });

    Route::view('/students-timetables/{page}', 'homepage')
        ->where('page', 'overview(?:-v[12])?|create(?:/(?:results|adoption))?|password|profile')
        ->middleware('auth:web');

    Route::get('/students-timetables/{any?}', function () {
        return view('homepage');
    })->where('any', '.*');

    Route::get('/homepage/students-timetables/{any?}', function () {
        return view('homepage');
    })->where('any', '.*');

    Route::get('/homepage/{any?}', [HomepageController::class, 'routing']);
});
