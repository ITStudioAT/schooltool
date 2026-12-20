<?php

use App\Http\Controllers\Admin\ABA\AbaAttachmentController;
use App\Http\Controllers\Admin\ABA\AbaChunkUploadController;
use App\Http\Controllers\Admin\ABA\AbaController;
use App\Http\Controllers\Admin\ABA\AbaExtractionController;
use App\Http\Controllers\Admin\ABA\AbaKnowledgeQueryController;
use App\Http\Controllers\Admin\ABA\AbaSettingsController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\AdminPasskeyController;
use App\Http\Controllers\Admin\AdminShellColorPreferenceController;
use App\Http\Controllers\Admin\CloudwaysSchoolSynchronizationController;
use App\Http\Controllers\Admin\ConnectionStatusController;
use App\Http\Controllers\Admin\GroupController;
use App\Http\Controllers\Admin\HealthController;
use App\Http\Controllers\Admin\ImpersonationController;
use App\Http\Controllers\Admin\LicenceController;
use App\Http\Controllers\Admin\LogController;
use App\Http\Controllers\Admin\ManagedAccountRecoveryController;
use App\Http\Controllers\Admin\ManagedAuthenticatorRecoveryController;
use App\Http\Controllers\Admin\Materials\MaterialChunkUploadController;
use App\Http\Controllers\Admin\Materials\MaterialClassificationController;
use App\Http\Controllers\Admin\Materials\MaterialController;
use App\Http\Controllers\Admin\Materials\MaterialFileSettingsController;
use App\Http\Controllers\Admin\Materials\MaterialShareController;
use App\Http\Controllers\Admin\Materials\MaterialShareLookupController;
use App\Http\Controllers\Admin\Materials\MaterialStatusController;
use App\Http\Controllers\Admin\Materials\MaterialStorageAuditController;
use App\Http\Controllers\Admin\Materials\MaterialTypeController;
use App\Http\Controllers\Admin\Materials\MaterialUserSettingsController;
use App\Http\Controllers\Admin\Materials\MaterialWorkspaceController;
use App\Http\Controllers\Admin\MaterialsV2\MaterialV2CategoryController;
use App\Http\Controllers\Admin\MaterialsV2\MaterialV2CloudCopyController;
use App\Http\Controllers\Admin\MaterialsV2\MaterialV2ItemController;
use App\Http\Controllers\Admin\MaterialsV2\MaterialV2LinkPreviewController;
use App\Http\Controllers\Admin\MultipleChoiceController;
use App\Http\Controllers\Admin\NavigationController;
use App\Http\Controllers\Admin\NetworkTestController;
use App\Http\Controllers\Admin\NetworkTestQuestionController;
use App\Http\Controllers\Admin\NumberSystemGameController;
use App\Http\Controllers\Admin\NumberSystemLocalProbeController;
use App\Http\Controllers\Admin\OvhStorageExplorerController;
use App\Http\Controllers\Admin\OvhStorageTestController;
use App\Http\Controllers\Admin\PersonalAuthenticatorController;
use App\Http\Controllers\Admin\RegisterDateBookingController;
use App\Http\Controllers\Admin\RegisterDateController;
use App\Http\Controllers\Admin\RegisterPrintController;
use App\Http\Controllers\Admin\RegisterUserController;
use App\Http\Controllers\Admin\Restaurant\RestaurantBillingController;
use App\Http\Controllers\Admin\Restaurant\RestaurantCategoryController;
use App\Http\Controllers\Admin\Restaurant\RestaurantCdgymLegacyImportController;
use App\Http\Controllers\Admin\Restaurant\RestaurantCdgymLegacyStatsController;
use App\Http\Controllers\Admin\Restaurant\RestaurantEatingTimeController;
use App\Http\Controllers\Admin\Restaurant\RestaurantFoodController;
use App\Http\Controllers\Admin\Restaurant\RestaurantFreeDayController;
use App\Http\Controllers\Admin\Restaurant\RestaurantGeneralSettingsController;
use App\Http\Controllers\Admin\Restaurant\RestaurantIngredientIconController;
use App\Http\Controllers\Admin\Restaurant\RestaurantMenuController;
use App\Http\Controllers\Admin\Restaurant\RestaurantMenuPlanController;
use App\Http\Controllers\Admin\Restaurant\RestaurantOnlineSettingsController;
use App\Http\Controllers\Admin\Restaurant\RestaurantSepaSettingsController;
use App\Http\Controllers\Admin\Restaurant\RestaurantSettingsController;
use App\Http\Controllers\Admin\Restaurant\RestaurantSynchronisationController;
use App\Http\Controllers\Admin\Restaurant\RestaurantUserController;
use App\Http\Controllers\Admin\Restaurant\RestaurantUserSettingsController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SchoolController;
use App\Http\Controllers\Admin\SchoolToolController;
use App\Http\Controllers\Admin\SchoolyearController;
use App\Http\Controllers\Admin\SpaRoleController;
use App\Http\Controllers\Admin\StudentsTimetables\AdminUserController as StudentsTimetablesAdminUserController;
use App\Http\Controllers\Admin\StudentsTimetables\RecognitionCsvUploadController;
use App\Http\Controllers\Admin\StudentsTimetables\SeppUsageController;
use App\Http\Controllers\Admin\StudentsTimetables\SeppWeekController;
use App\Http\Controllers\Admin\StudentsTimetables\StudentsTimetablesController;
use App\Http\Controllers\Admin\StudentsTimetables\StudentTimetableDataRefreshController;
use App\Http\Controllers\Admin\StudentsTimetables\StudentTimetableV3StateController;
use App\Http\Controllers\Admin\StudentsTimetables\StudentTimetableV3StudentInformationController;
use App\Http\Controllers\Admin\StudentsTimetables\StudentTimetableV3TestReadinessController;
use App\Http\Controllers\Admin\StudentsTimetables\StudentTimetableV3TestSummaryPdfController;
use App\Http\Controllers\Admin\StudentsTimetables\StudentTimetableV3TimetableController;
use App\Http\Controllers\Admin\StudentsTimetables\SubjectOverviewJsonUploadController;
use App\Http\Controllers\Admin\StudentsTimetables\TeacherAccountController;
use App\Http\Controllers\Admin\StudentsTimetables\TimetableFileUploadController;
use App\Http\Controllers\Admin\StudentsTimetables\TimetableImportController;
use App\Http\Controllers\Admin\TeacherController;
use App\Http\Controllers\Admin\TeachersListController;
use App\Http\Controllers\Admin\Teaching\CourseBehaviourEntryController;
use App\Http\Controllers\Admin\Teaching\CourseDateController;
use App\Http\Controllers\Admin\Teaching\CourseEvaluationController;
use App\Http\Controllers\Admin\Teaching\CourseStudentCategoryEvaluationController;
use App\Http\Controllers\Admin\Teaching\CourseStudentEntryNotificationController;
use App\Http\Controllers\Admin\Teaching\CourseStudentFileController;
use App\Http\Controllers\Admin\Teaching\CourseStudentSpecialInformationController;
use App\Http\Controllers\Admin\Teaching\CourseWorkController;
use App\Http\Controllers\Admin\Teaching\CurriculumController;
use App\Http\Controllers\Admin\Teaching\CurriculumDocumentController;
use App\Http\Controllers\Admin\Teaching\CurriculumExportController;
use App\Http\Controllers\Admin\Teaching\CurriculumUnitFileController;
use App\Http\Controllers\Admin\Teaching\FileUploadController;
use App\Http\Controllers\Admin\Teaching\HolidayController;
use App\Http\Controllers\Admin\Teaching\Import116Controller;
use App\Http\Controllers\Admin\Teaching\ImportedCurriculumController;
use App\Http\Controllers\Admin\Teaching\MyHolidayController;
use App\Http\Controllers\Admin\Teaching\PersonalAppointmentController;
use App\Http\Controllers\Admin\Teaching\PersonalTeachingBackupController;
use App\Http\Controllers\Admin\Teaching\PersonalTeachingBackupRecoveryController;
use App\Http\Controllers\Admin\Teaching\SchoolHourController;
use App\Http\Controllers\Admin\Teaching\SchoolHourImportsController;
use App\Http\Controllers\Admin\Teaching\StudentEmailZipImportController;
use App\Http\Controllers\Admin\Teaching\TeachingAssessmentRunController;
use App\Http\Controllers\Admin\Teaching\TeachingBackupController;
use App\Http\Controllers\Admin\Teaching\TeachingController;
use App\Http\Controllers\Admin\Teaching\TeachingCourseController;
use App\Http\Controllers\Admin\Teaching\TeachingCourseCurriculumController;
use App\Http\Controllers\Admin\Teaching\TeachingEntryAreaController;
use App\Http\Controllers\Admin\Teaching\TeachingEntryAreaEntryCopiesController;
use App\Http\Controllers\Admin\Teaching\TeachingEntryAreaImportsController;
use App\Http\Controllers\Admin\Teaching\TeachingEntryCalculationSettingsController;
use App\Http\Controllers\Admin\Teaching\TeachingEntryDefinitionController;
use App\Http\Controllers\Admin\Teaching\TeachingEntryGradingPartController;
use App\Http\Controllers\Admin\Teaching\TeachingEntryGradingPartEntryController;
use App\Http\Controllers\Admin\Teaching\TeachingReminderController;
use App\Http\Controllers\Admin\Teaching\TeachingSynchronisationController;
use App\Http\Controllers\Admin\Teaching\WarningReportOrderController;
use App\Http\Controllers\Admin\Teaching\WorkAssignmentMailController;
use App\Http\Controllers\Admin\Teaching\WorkDropboxController;
use App\Http\Controllers\Admin\Teaching\WorkGradeVisibilityController;
use App\Http\Controllers\Admin\Teaching\WorkResultNotificationController;
use App\Http\Controllers\Admin\Teaching\WorkSubmissionController;
use App\Http\Controllers\Admin\TeachingExplanationAssignmentController;
use App\Http\Controllers\Admin\TeachingExplanationController;
use App\Http\Controllers\Admin\TeachingExplanationGuestLinkController;
use App\Http\Controllers\Admin\TwoFactorAuthenticationController;
use App\Http\Controllers\Admin\TwoFactorChallengeController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\UserHopperAccountController;
use App\Http\Controllers\Admin\UserWithRoleController;
use App\Http\Controllers\Homepage\HomepageController;
use App\Http\Controllers\Homepage\NoteController;
use App\Http\Controllers\Homepage\RegisterController;
use App\Http\Controllers\Homepage\RestaurantBookingController;
use App\Http\Controllers\Homepage\StudentsTimetablesStudentController;
use App\Http\Controllers\Homepage\StudentTimetableV3StateController as HomepageStudentTimetableV3StateController;
use App\Http\Controllers\Homepage\StudentTimetableV3TimetableController as HomepageStudentTimetableV3TimetableController;
use App\Http\Controllers\Student\CourseController;
use App\Http\Controllers\Student\CourseStudentEntryController;
use App\Http\Controllers\Student\CourseWorkTaskController;
use App\Http\Controllers\Student\NetworkTestAttemptController;
use App\Http\Controllers\Student\StudentController;
use App\Http\Controllers\TeachingExplanationGuestController;
use App\Http\Middleware\EnsureTeachingCurriculaEnabled;
use App\Http\Middleware\EnsureTeachingExplanationSharingEnabled;
use App\Http\Middleware\LimitStudentTimetableCalculation;
use App\Http\Middleware\RequireImpersonationMfa;
use App\Http\Middleware\ThrottleAccountPassword;
use App\Services\TeachingStudentFiles;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

// Globales Throttle
Route::middleware(['api', 'throttle:global', 'throttle:api'])->group(function () {
    Route::get('/explanation-guest', [TeachingExplanationGuestController::class, 'show'])
        ->middleware('throttle:60,1')->name('explanation-guest.show');

    Route::get('admin/token', function (Request $request) {
        return csrf_token();
    });

    /***** OTHER ROUTES *****/
    Route::post('/admin/execute_logout', [AdminController::class, 'executeLogout']);

    /***** HOMEPAGE ROUTES *****/
    Route::get('/homepage/login_schools', [HomepageController::class, 'loginSchools'])->middleware(StartSession::class);
    Route::middleware([StartSession::class, 'throttle:authentication'])->group(function (): void {
        Route::post('/homepage/login_step_email', [HomepageController::class, 'homepageLoginStepEmail']);
        Route::post('/homepage/login_step_password', [HomepageController::class, 'homepageLoginStepPassword'])->middleware(ThrottleAccountPassword::class.':account-password');
        Route::post('/homepage/login_step_2fa', [HomepageController::class, 'homepageLoginStep2fa']);
    });
    Route::get('/homepage/config', [HomepageController::class, 'config']);
    Route::get('/homepage/load_schools_for_tool', [HomepageController::class, 'loadSchoolsForTool']);
    Route::get('/homepage/restaurant/menu-plans', [HomepageController::class, 'restaurantMenuPlans']);
    Route::get('/homepage/restaurant/menu-plans/{id}/print', [HomepageController::class, 'restaurantMenuPlanPrint'])
        ->middleware('throttle:restaurant-public-pdf');
    Route::post('/homepage/restaurant/check_email', [HomepageController::class, 'restaurantCheckEmail'])
        ->middleware(['tool-licensed:Restaurant', 'throttle:authentication'])->block();
    Route::post('/homepage/restaurant/send_login_code', [HomepageController::class, 'restaurantSendLoginCode'])
        ->middleware(['tool-licensed:Restaurant', 'throttle:authentication'])->block();
    Route::post('/homepage/restaurant/login_with_code', [HomepageController::class, 'restaurantLoginWithCode'])
        ->middleware(['tool-licensed:Restaurant', 'throttle:authentication'])->block();
    Route::post('/homepage/restaurant/login_with_password', [HomepageController::class, 'restaurantLoginWithPassword'])
        ->middleware(['tool-licensed:Restaurant', 'throttle:authentication', ThrottleAccountPassword::class.':account-password'])->block();
    Route::post('/homepage/restaurant/verify_password_code', [HomepageController::class, 'restaurantVerifyPasswordCode'])
        ->middleware(['tool-licensed:Restaurant', 'throttle:authentication'])->block();
    Route::post('/homepage/restaurant/change_password', [HomepageController::class, 'restaurantChangePassword'])->middleware(['auth:sanctum', 'tool-licensed:Restaurant,auth', 'throttle:password-confirmation']);
    Route::post('/homepage/restaurant/register', [HomepageController::class, 'restaurantRegisterUser'])
        ->middleware(['tool-licensed:Restaurant', 'throttle:authentication'])->block();
    Route::post('/homepage/restaurant/confirm_email', [HomepageController::class, 'restaurantConfirmEmail'])
        ->middleware(['tool-licensed:Restaurant', 'throttle:authentication'])->block();
    Route::post('/homepage/restaurant/sepa/store', [HomepageController::class, 'restaurantStoreSepaMandate'])->middleware(['tool-licensed:Restaurant', 'throttle:sepa-flow']);
    Route::post('/homepage/restaurant/sepa/confirm_code', [HomepageController::class, 'restaurantConfirmSepaMandateCode'])->middleware(['tool-licensed:Restaurant', 'throttle:sepa-flow']);
    Route::post('/homepage/restaurant/sepa/resend_code', [HomepageController::class, 'restaurantResendSepaMandateCode'])->middleware(['tool-licensed:Restaurant', 'throttle:sepa-flow']);
    Route::post('/homepage/restaurant/sepa/complete', [HomepageController::class, 'restaurantCompleteSepaMandate'])->middleware(['tool-licensed:Restaurant', 'throttle:sepa-flow']);

    // Restaurant booking routes
    Route::middleware(['auth:sanctum', 'tool-licensed:Restaurant,auth'])->group(function (): void {
        Route::post('/homepage/restaurant/bookings', [RestaurantBookingController::class, 'store']);
        Route::get('/homepage/restaurant/bookings', [RestaurantBookingController::class, 'index']);
        Route::get('/homepage/restaurant/print', [RestaurantBookingController::class, 'print']);
        Route::delete('/homepage/restaurant/bookings/{id}', [RestaurantBookingController::class, 'destroy']);
        Route::get('/homepage/restaurant/child-options', [RestaurantBookingController::class, 'childOptions']);
    });

    Route::post('/homepage/logout', [HomepageController::class, 'logout']);

    /***** STUDENT ROUTES *****/
    Route::middleware([StartSession::class, 'students-timetables-impersonation'])->group(function () {
        Route::get('/homepage/student/config', [StudentController::class, 'config']);
        Route::post('/homepage/student/login_step_email', [StudentController::class, 'loginStepEmail'])->middleware(['tool-licensed:Lehrertool', 'throttle:authentication']);
        Route::post('/homepage/student/login_step_code', [StudentController::class, 'loginStepCode'])->middleware(['tool-licensed:Lehrertool', 'throttle:authentication']);
        Route::post('/homepage/student/login_step_password', [StudentController::class, 'loginStepPassword'])->middleware(['tool-licensed:Lehrertool', 'throttle:authentication', ThrottleAccountPassword::class.':account-password']);
        Route::post('/homepage/student/login_step_parent_student', [StudentController::class, 'loginStepParentStudent'])->middleware(['tool-licensed:Lehrertool,parent', 'throttle:authentication']);
        Route::get('/homepage/student/parent_students', [StudentController::class, 'parentStudents'])->middleware(['tool-licensed:Lehrertool,parent', 'throttle:authentication']);
        Route::get('/homepage/student/user', [StudentController::class, 'user'])->middleware('tool-licensed:Lehrertool,student-session');
        Route::post('/homepage/student/change_password', [StudentController::class, 'changePassword'])->middleware(['auth:sanctum', 'tool-licensed:Lehrertool,auth', 'throttle:password-confirmation']);
        Route::get('/homepage/student/courses', [CourseController::class, 'index'])->middleware('tool-licensed:Lehrertool,student');
        Route::get('/homepage/student/courses/{courseId}', [CourseController::class, 'show'])->middleware('tool-licensed:Lehrertool,student');
        Route::patch('/homepage/student/courses/{courseId}/notifications/{notificationKey}/read', [CourseController::class, 'markNotificationRead'])
            ->whereNumber('courseId')->where('notificationKey', '[a-f0-9]{64}')
            ->middleware(['auth:sanctum', 'tool-licensed:Lehrertool,auth'])->name('student.course.notifications.read');
        Route::get('/homepage/student/courses/{courseId}/entries', [CourseStudentEntryController::class, 'index'])->middleware('tool-licensed:Lehrertool,student');
        Route::get('/homepage/student/courses/{courseId}/tasks', [CourseWorkTaskController::class, 'index'])->middleware('tool-licensed:Lehrertool,student')->name('student.course-work.tasks');
        Route::prefix('/homepage/student/courses/{courseId}/network-tests')
            ->middleware(['auth:sanctum', 'tool-licensed:Lehrertool,auth'])
            ->where(['courseId' => '[0-9]+', 'networkTest' => '[0-9]+'])
            ->name('student.network-tests.')->group(function (): void {
                Route::get('/', [NetworkTestAttemptController::class, 'index'])->name('index');
                Route::get('/{networkTest}/state', [NetworkTestAttemptController::class, 'state'])->name('state');
                Route::post('/{networkTest}/open', [NetworkTestAttemptController::class, 'open'])->name('open');
                Route::put('/{networkTest}/draft', [NetworkTestAttemptController::class, 'update'])->name('update');
                Route::post('/{networkTest}/submit', [NetworkTestAttemptController::class, 'submit'])->name('submit');
            });
        Route::post('/homepage/student/courses/{courseId}/works/{course_work}/start', [CourseWorkTaskController::class, 'start'])->middleware(['auth:sanctum', 'tool-licensed:Lehrertool,auth', 'throttle:30,1'])->name('student.course-work.start');
        Route::post('/homepage/student/courses/{courseId}/works/{course_work}/submissions', [CourseWorkTaskController::class, 'submit'])->middleware(['auth:sanctum', 'tool-licensed:Lehrertool,auth', 'throttle:30,1'])->name('student.course-work.submissions.store');
        Route::delete('/homepage/student/courses/{courseId}/works/{course_work}/submissions/{fileId}', [CourseWorkTaskController::class, 'submit'])->whereUuid('fileId')->middleware(['auth:sanctum', 'tool-licensed:Lehrertool,auth', 'throttle:30,1'])->name('student.course-work.submissions.withdraw');
        Route::get('/homepage/student/courses/{courseId}/works/{course_work}/tasks/{fileId}', [CourseWorkTaskController::class, 'download'])->middleware('tool-licensed:Lehrertool,student')->name('student.course-work.task-file');
        Route::get('/homepage/student/courses/{courseId}/works/{course_work}/groups-pdf', [CourseWorkTaskController::class, 'groupsPdf'])->whereNumber('courseId')->middleware('tool-licensed:Lehrertool,student')->name('student.course-work.groups-pdf');
        Route::get('/homepage/student/courses/{courseId}/works/{course_work}/evaluations/{sha256}', [CourseStudentEntryController::class, 'evaluationPdf'])->middleware('tool-licensed:Lehrertool,student')->name('student.course-work.evaluation-pdf');
        Route::get('/homepage/student/course-date-materials/attachments/{attachment}/preview', [CourseController::class, 'previewAdoptedAttachment'])->middleware('tool-licensed:Lehrertool,student');
        Route::get('/homepage/student/course-date-materials/attachments/{attachment}/download', [CourseController::class, 'downloadAdoptedAttachment'])->middleware('tool-licensed:Lehrertool,student');
    });

    /***** STUDENTS TIMETABLES STUDENT ROUTES *****/
    Route::middleware(StartSession::class)->group(function () {
        Route::get('/homepage/students-timetables/config', [StudentsTimetablesStudentController::class, 'config']);
        Route::post('/homepage/students-timetables/login_step_email', [StudentsTimetablesStudentController::class, 'loginStepEmail'])->middleware(['tool-licensed:StudentsTimetables,auto,studentstimetables_user', 'throttle:authentication']);
        Route::post('/homepage/students-timetables/login_step_code', [StudentsTimetablesStudentController::class, 'loginStepCode'])->middleware(['tool-licensed:StudentsTimetables,auto,studentstimetables_user', 'throttle:authentication']);
        Route::post('/homepage/students-timetables/login_step_password', [StudentsTimetablesStudentController::class, 'loginStepPassword'])->middleware(['tool-licensed:StudentsTimetables,auto,studentstimetables_user', 'throttle:authentication', ThrottleAccountPassword::class.':account-password']);
        Route::get('/homepage/students-timetables/user', [StudentsTimetablesStudentController::class, 'user'])->middleware('tool-licensed:StudentsTimetables,session,studentstimetables_user');
        Route::get('/homepage/students-timetables/overview', [StudentsTimetablesStudentController::class, 'overview'])->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user']);
        Route::post('/homepage/students-timetables/usage', [SeppUsageController::class, 'studentClick'])
            ->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user', 'throttle:120,1']);
        Route::put('/homepage/students-timetables/profile-selection', [StudentsTimetablesStudentController::class, 'updateProfileSelection'])->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user']);
        Route::delete('/homepage/students-timetables/profile-selection', [StudentsTimetablesStudentController::class, 'restoreProfileSelection'])->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user']);
        Route::post('/homepage/students-timetables/my-timetable', [StudentsTimetablesStudentController::class, 'adoptPublishedTimetable'])->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user']);
        Route::delete('/homepage/students-timetables/my-timetable', [StudentsTimetablesStudentController::class, 'deletePersonalTimetable'])->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user']);
        Route::post('/homepage/students-timetables/overview/pdf', [StudentsTimetablesStudentController::class, 'overviewPdf'])->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user']);
        Route::get('/homepage/students-timetables/evaluation-settings', [StudentsTimetablesStudentController::class, 'evaluationSettings'])->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user']);
        Route::put('/homepage/students-timetables/evaluation-settings', [StudentsTimetablesStudentController::class, 'updateEvaluationSettings'])->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user']);
        Route::middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user', 'throttle:student-timetable-calculations', LimitStudentTimetableCalculation::class])->group(function (): void {
            Route::post('/homepage/students-timetables/automatic-timetable', [StudentsTimetablesStudentController::class, 'automaticTimetable']);
            Route::post('/homepage/students-timetables/automatic-timetable-availability', [StudentsTimetablesStudentController::class, 'automaticTimetableAvailability']);
        });
        Route::get('/homepage/students-timetables/timetable-v3/state', [HomepageStudentTimetableV3StateController::class, 'show'])->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user']);
        Route::put('/homepage/students-timetables/timetable-v3/state', [HomepageStudentTimetableV3StateController::class, 'update'])
            ->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user', 'throttle:60,1']);
        Route::get('/homepage/students-timetables/timetable-v3/timetable', [HomepageStudentTimetableV3TimetableController::class, 'show'])->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user']);
        Route::put('/homepage/students-timetables/timetable-v3/timetable', [HomepageStudentTimetableV3TimetableController::class, 'update'])
            ->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user', 'throttle:10,1']);
        Route::post('/homepage/students-timetables/change_password', [StudentsTimetablesStudentController::class, 'changePassword'])->middleware(['auth:sanctum', 'tool-licensed:StudentsTimetables,auth,studentstimetables_user', 'throttle:password-confirmation']);
    });

    /***** ADMIN ROUTES *****/
    Route::get('/admin/config', [AdminController::class, 'config']);

    Route::prefix('/admin/teaching-explanation-access')->middleware([
        'auth:sanctum', 'students-timetables-impersonation', 'api-allowed:scope:teaching_access',
        'tool-licensed:Lehrertool,auth,scope:teaching_access',
    ])->name('admin.teaching-explanation-access.')->group(function (): void {
        Route::get('/', [TeachingExplanationAssignmentController::class, 'index'])->name('index');
        Route::get('/courses/{course}/dates', [TeachingExplanationAssignmentController::class, 'dates'])->whereNumber('course')->name('dates');
        Route::post('/courses/{course}/assignments', [TeachingExplanationAssignmentController::class, 'store'])->whereNumber('course')->name('assign');
        Route::get('/guest-links', [TeachingExplanationGuestLinkController::class, 'index'])->name('guest-links.index');
        Route::post('/guest-links', [TeachingExplanationGuestLinkController::class, 'store'])->middleware('throttle:15,1')->name('guest-links.store');
        Route::delete('/guest-links/{link}', [TeachingExplanationGuestLinkController::class, 'destroy'])->whereNumber('link')->name('guest-links.destroy');
    });

    Route::prefix('/admin/teaching-explanations')->middleware([
        EnsureTeachingExplanationSharingEnabled::class,
        'auth:sanctum', 'api-allowed:scope:teaching_access',
        'tool-licensed:Lehrertool,auth,scope:teaching_access',
    ])->name('admin.teaching-explanations.')->group(function (): void {
        Route::get('/{explanation}', [TeachingExplanationController::class, 'show'])->name('show');
        Route::post('/{explanation}/publication', [TeachingExplanationController::class, 'publish'])->name('publish');
        Route::delete('/{explanation}/publication', [TeachingExplanationController::class, 'revoke'])->name('revoke');
        Route::post('/{explanation}/email-preview', [TeachingExplanationController::class, 'emailPreview'])->name('emailPreview');
    });

    Route::prefix('/admin/teaching-tools/tests/networks/exams')->middleware([
        'auth:sanctum', 'api-allowed:scope:teaching_access',
        'tool-licensed:Lehrertool,auth,scope:teaching_access',
    ])->where(['networkTest' => '[0-9]+', 'attempt' => '[0-9]+'])->name('admin.teaching-tools.network-tests.')->group(function (): void {
        Route::get('/', [NetworkTestController::class, 'index'])->name('index');
        Route::post('/', [NetworkTestController::class, 'store'])->name('store');
        Route::post('/{networkTest}/start', [NetworkTestController::class, 'start'])->name('start');
        Route::get('/{networkTest}/state', [NetworkTestController::class, 'state'])->name('state');
        Route::patch('/{networkTest}/timing', [NetworkTestController::class, 'updateTiming'])->name('updateTiming');
        Route::get('/{networkTest}/dropbox-roots', [NetworkTestController::class, 'dropboxRoots'])->name('dropboxRoots');
        Route::post('/{networkTest}/dropbox-folder/retry', [NetworkTestController::class, 'retryDropboxFolder'])->name('retryDropboxFolder');
        Route::get('/{networkTest}/overview', [NetworkTestController::class, 'overview'])->name('overview');
        Route::get('/{networkTest}/documents/{document}', [NetworkTestController::class, 'document'])->name('document');
        Route::post('/{networkTest}/pause', [NetworkTestController::class, 'pause'])->name('pause');
        Route::post('/{networkTest}/resume', [NetworkTestController::class, 'resume'])->name('resume');
        Route::post('/{networkTest}/stop', [NetworkTestController::class, 'stop'])->name('stop');
        Route::get('/{networkTest}/participants', [NetworkTestController::class, 'participants'])->name('participants');
        Route::get('/{networkTest}/text-prompt', [NetworkTestController::class, 'courseTextPrompt'])->name('courseTextPrompt');
        Route::put('/{networkTest}/question-scoring', [NetworkTestController::class, 'confirmQuestionScoring'])->name('confirmQuestionScoring');
        Route::get('/{networkTest}/reopening-options', [NetworkTestController::class, 'reopeningOptions'])->name('reopeningOptions');
        Route::post('/{networkTest}/reopen', [NetworkTestController::class, 'reopenParticipants'])->name('reopenParticipants');
        Route::post('/{networkTest}/reopen/start', [NetworkTestController::class, 'startParticipantReopenings'])->name('startParticipantReopenings');
        Route::post('/{networkTest}/attempts/{attempt}/reopen', [NetworkTestController::class, 'reopenAttempt'])->name('reopenAttempt');
        Route::post('/{networkTest}/attempts/{attempt}/reopen/start', [NetworkTestController::class, 'startReopening'])->name('startReopening');
        Route::get('/{networkTest}/attempts', [NetworkTestController::class, 'attempts'])->name('attempts');
        Route::get('/{networkTest}/attempts/{attempt}', [NetworkTestController::class, 'attempt'])->name('attempt');
        Route::get('/{networkTest}/attempts/{attempt}/practical', [NetworkTestController::class, 'practicalAttempt'])->name('practicalAttempt');
        Route::get('/{networkTest}/attempts/{attempt}/text-prompt', [NetworkTestController::class, 'textPrompt'])->name('textPrompt');
    });

    Route::prefix('/admin/teaching-tools/tests/networks/device-questions')->middleware([
        'auth:sanctum', 'api-allowed:scope:teaching_access',
        'tool-licensed:Lehrertool,auth,scope:teaching_access',
    ])->name('admin.teaching-tools.network-device-questions.')->group(function (): void {
        Route::get('/', [NetworkTestQuestionController::class, 'index'])->name('index');
        Route::post('/', [NetworkTestQuestionController::class, 'store'])->name('store');
        Route::put('/{question}', [NetworkTestQuestionController::class, 'update'])->whereNumber('question')->name('update');
        Route::delete('/{question}', [NetworkTestQuestionController::class, 'destroy'])->whereNumber('question')->name('destroy');
    });

    Route::prefix('/admin/teaching-tools/tests/networks/additional-questions')->middleware([
        'auth:sanctum', 'api-allowed:scope:teaching_access',
        'tool-licensed:Lehrertool,auth,scope:teaching_access',
    ])->name('admin.teaching-tools.network-test-questions.')->group(function (): void {
        Route::get('/', [NetworkTestQuestionController::class, 'index'])->name('index');
        Route::post('/', [NetworkTestQuestionController::class, 'store'])->name('store');
        Route::put('/{question}', [NetworkTestQuestionController::class, 'update'])->whereNumber('question')->name('update');
        Route::delete('/{question}', [NetworkTestQuestionController::class, 'destroy'])->whereNumber('question')->name('destroy');
    });

    Route::prefix('/admin/number-systems')->middleware([
        'auth:sanctum', 'api-allowed:scope:teaching_access',
        'tool-licensed:Lehrertool,auth,scope:teaching_access',
    ])->name('admin.number-systems.')->group(function (): void {
        Route::prefix('/local-probes')->name('local-probes.')->group(function (): void {
            Route::post('/', [NumberSystemLocalProbeController::class, 'create'])->middleware('throttle:10,1')->name('create');
            Route::get('/{probe}', [NumberSystemLocalProbeController::class, 'show'])->whereUuid('probe')->name('show');
            Route::post('/{probe}/control', [NumberSystemLocalProbeController::class, 'control'])->whereUuid('probe')->name('control');
            Route::delete('/{probe}', [NumberSystemLocalProbeController::class, 'remove'])->whereUuid('probe')->name('remove');
            Route::get('/{probe}/players/{participant}', [NumberSystemLocalProbeController::class, 'player'])->whereUuid('probe')->whereIn('participant', ['1', '2'])->name('player');
            Route::post('/{probe}/players/{participant}/join', [NumberSystemLocalProbeController::class, 'join'])->whereUuid('probe')->whereIn('participant', ['1', '2'])->name('join');
            Route::post('/{probe}/players/{participant}/run', [NumberSystemLocalProbeController::class, 'update'])->whereUuid('probe')->whereIn('participant', ['1', '2'])->name('update');
            Route::post('/{probe}/players/{participant}/presence', [NumberSystemLocalProbeController::class, 'presence'])->whereUuid('probe')->whereIn('participant', ['1', '2'])->middleware('throttle:30,1')->name('presence');
        });
        Route::get('/', [NumberSystemGameController::class, 'index'])->name('index');
        Route::post('/sessions', [NumberSystemGameController::class, 'create'])->middleware('throttle:10,1')->name('create');
        Route::get('/sessions/{session}', [NumberSystemGameController::class, 'show'])->name('show');
        Route::patch('/sessions/{session}', [NumberSystemGameController::class, 'update'])->name('update');
        Route::get('/sessions/{session}/results/pdf', [NumberSystemGameController::class, 'resultsPdf'])->name('resultsPdf');
        Route::post('/sessions/{session}/control', [NumberSystemGameController::class, 'control'])->name('control');
        Route::delete('/sessions/{session}', [NumberSystemGameController::class, 'remove'])->name('remove');
    });

    Route::prefix('/admin/multiple-choice')->middleware([
        'auth:sanctum', 'api-allowed:scope:teaching_access',
        'tool-licensed:Lehrertool,auth,scope:teaching_access',
    ])->name('admin.multiple-choice.')->group(function (): void {
        Route::get('/', [MultipleChoiceController::class, 'index'])->name('index');
        Route::post('/catalogs', [MultipleChoiceController::class, 'createCatalog'])->name('catalogs.create');
        Route::patch('/catalogs/{catalog}', [MultipleChoiceController::class, 'updateCatalog'])->name('catalogs.update');
        Route::delete('/catalogs/{catalog}', [MultipleChoiceController::class, 'deleteCatalog'])->name('catalogs.delete');
        Route::post('/catalogs/{catalog}/sync-preview', [MultipleChoiceController::class, 'templateSyncPreview'])->middleware('throttle:10,1')->name('catalogs.sync-preview');
        Route::post('/catalogs/{catalog}/sync-apply', [MultipleChoiceController::class, 'templateSyncApply'])->name('catalogs.sync-apply');
        Route::delete('/catalogs/{catalog}/template-connection', [MultipleChoiceController::class, 'disconnectTemplate'])->name('catalogs.template-disconnect');
        Route::post('/catalogs/{catalog}/question-summary-preview', [MultipleChoiceController::class, 'questionSummaryPreview'])->middleware('throttle:10,1')->name('catalogs.question-summary-preview');
        Route::post('/catalogs/{catalog}/question-summary-apply', [MultipleChoiceController::class, 'questionSummaryApply'])->name('catalogs.question-summary-apply');
        Route::post('/import-preview', [MultipleChoiceController::class, 'previewImport'])->middleware('throttle:10,1')->name('import-preview');
        Route::post('/roster-preview', [MultipleChoiceController::class, 'rosterPreview'])->name('roster-preview');
        Route::get('/test-folder/folders', [MultipleChoiceController::class, 'testFolderFolders'])->middleware('throttle:60,1')->name('test-folder.folders');
        Route::post('/test-folder/preview', [MultipleChoiceController::class, 'testFolderPreview'])->middleware('throttle:10,1')->name('test-folder.preview');
        Route::post('/test-folder/resolve', [MultipleChoiceController::class, 'testFolderResolve'])->middleware('throttle:10,1')->name('test-folder.resolve');
        Route::post('/tests', [MultipleChoiceController::class, 'createTest'])->name('tests.create');
        Route::post('/tests/{test}/publish', [MultipleChoiceController::class, 'publishTest'])->name('tests.publish');
        Route::post('/tests/{test}/withdraw', [MultipleChoiceController::class, 'withdrawTest'])->name('tests.withdraw');
        Route::get('/tests/{test}', [MultipleChoiceController::class, 'showTest'])->name('tests.show');
        Route::get('/tests/{test}/exercise-export', [MultipleChoiceController::class, 'exportExercise'])->name('tests.exercise-export');
        Route::get('/tests/{test}/folder', [MultipleChoiceController::class, 'folderStatus'])->name('tests.folder.status');
        Route::put('/tests/{test}/folder', [MultipleChoiceController::class, 'folderStore'])->name('tests.folder.store');
        Route::post('/tests/{test}/folder/connect', [MultipleChoiceController::class, 'folderConnect'])->middleware(StartSession::class)->name('tests.folder.connect');
        Route::get('/tests/{test}/folder/folders', [MultipleChoiceController::class, 'folderList'])->name('tests.folder.folders');
        Route::post('/tests/{test}/folder/export', [MultipleChoiceController::class, 'folderExport'])->name('tests.folder.save');
        Route::post('/tests/{test}/folder/import', [MultipleChoiceController::class, 'folderImport'])->name('tests.folder.read');
        Route::post('/tests/{test}/folder/remember', [MultipleChoiceController::class, 'folderAcknowledge'])->name('tests.folder.remember');
        Route::post('/tests/{test}/folder/check-write', [MultipleChoiceController::class, 'folderCheckWrite'])->middleware('throttle:5,1')->name('tests.folder.check-write');
        Route::patch('/tests/{test}', [MultipleChoiceController::class, 'renameTest'])->name('tests.rename');
        Route::delete('/tests/{test}', [MultipleChoiceController::class, 'deleteTest'])->name('tests.delete');
        Route::patch('/tests/{test}/attempts/{attempt}/closing-deadline', [MultipleChoiceController::class, 'changeClosingDeadline'])->name('attempts.closing-deadline');
        Route::post('/tests/{test}/attempts/reopen', [MultipleChoiceController::class, 'reopenAttempts'])->name('attempts.reopen-selected');
        Route::post('/tests/{test}/attempts/control', [MultipleChoiceController::class, 'controlAttempts'])->name('attempts.control');
        Route::post('/tests/{test}/attempts/{attempt}/reopen', [MultipleChoiceController::class, 'reopenAttempt'])->name('attempts.reopen');
        Route::patch('/tests/{test}/access-links', [MultipleChoiceController::class, 'setAccessLinks'])->name('tests.access-links');
        Route::patch('/tests/{test}/settings', [MultipleChoiceController::class, 'updateTestSettings'])->name('tests.settings');
        Route::patch('/tests/{test}/exam-mode', [MultipleChoiceController::class, 'setExamMode'])->name('tests.exam-mode');
        Route::post('/tests/{test}/pause', [MultipleChoiceController::class, 'pauseTest'])->name('tests.pause');
        Route::post('/tests/{test}/resume', [MultipleChoiceController::class, 'resumeTest'])->name('tests.resume');
        Route::post('/tests/{test}/close', [MultipleChoiceController::class, 'closeTest'])->name('tests.close');
        Route::patch('/tests/{test}/remaining-time', [MultipleChoiceController::class, 'changeRemainingTime'])->name('tests.remaining-time');
        Route::post('/tests/{test}/countdown', [MultipleChoiceController::class, 'countdown'])->name('tests.countdown');
        Route::get('/tests/{test}/invitations', [MultipleChoiceController::class, 'invitations'])->name('tests.invitations');
        Route::post('/tests/{test}/invitations', [MultipleChoiceController::class, 'sendInvitations'])->middleware('throttle:5,1')->name('tests.invite');
        Route::post('/tests/{test}/release-results', [MultipleChoiceController::class, 'releaseResults'])->name('tests.release');
        Route::delete('/tests/{test}/release-results', [MultipleChoiceController::class, 'revokeRelease'])->name('tests.revoke-release');
    });

    Route::middleware(['auth:sanctum', 'api-allowed:scope:students_timetables_access', 'tool-licensed:StudentsTimetables,auth,scope:students_timetables_access'])->group(function () {
        Route::get('/admin/students-timetables', [StudentsTimetablesController::class, 'index']);
        Route::get('/admin/students-timetables/usage', [SeppUsageController::class, 'index'])
            ->middleware('api-allowed:scope:students_timetables_statistics_access');
        Route::post('/admin/students-timetables/usage', [SeppUsageController::class, 'teacherClick'])
            ->middleware('throttle:120,1');
        Route::get('/admin/students-timetables/admin-users', [StudentsTimetablesAdminUserController::class, 'index'])
            ->defaults('managedRole', 'studentstimetables_admin');
        Route::post('/admin/students-timetables/admin-users', [StudentsTimetablesAdminUserController::class, 'store'])
            ->defaults('managedRole', 'studentstimetables_admin');
        Route::put('/admin/students-timetables/admin-users/{adminUser}', [StudentsTimetablesAdminUserController::class, 'update'])
            ->defaults('managedRole', 'studentstimetables_admin');
        Route::post('/admin/students-timetables/admin-users/toggle-active', [StudentsTimetablesAdminUserController::class, 'setActive'])
            ->defaults('managedRole', 'studentstimetables_admin')->middleware(StartSession::class)
            ->name('admin.students-timetables.admin-users.set-active');
        Route::get('/admin/students-timetables/moderator-users', [StudentsTimetablesAdminUserController::class, 'index'])
            ->defaults('managedRole', 'studentstimetables_moderator');
        Route::get('/admin/students-timetables/teacher-list', [TeacherAccountController::class, 'index']);
        Route::post('/admin/students-timetables/teacher-list', [TeacherAccountController::class, 'store']);
        Route::post('/admin/students-timetables/teacher-list/active-state/preview', [TeacherAccountController::class, 'previewActiveState']);
        Route::put('/admin/students-timetables/teacher-list/active-state', [TeacherAccountController::class, 'setActiveState']);
        Route::put('/admin/students-timetables/teacher-list/users/{teacherUser}', [TeacherAccountController::class, 'updateUser']);
        Route::put('/admin/students-timetables/teacher-list/{teacher}', [TeacherAccountController::class, 'update']);
        Route::delete('/admin/students-timetables/teacher-list/users/{teacherUser}', [TeacherAccountController::class, 'destroyUser'])->middleware(StartSession::class);
        Route::post('/admin/students-timetables/teacher-list/{teacher}/remove-preview', [TeacherAccountController::class, 'previewImportedTeacherRemoval']);
        Route::delete('/admin/students-timetables/teacher-list/{teacher}', [TeacherAccountController::class, 'destroy'])->middleware(StartSession::class);
        Route::post('/admin/students-timetables/teacher-list/{teacher}/activate', [TeacherAccountController::class, 'activate']);
        Route::post('/admin/students-timetables/teacher-list/users/{teacherUser}/toggle-active', [TeacherAccountController::class, 'toggleActive']);
        Route::post('/admin/students-timetables/teacher-list/users/{teacherUser}/toggle-teacher-role', [TeacherAccountController::class, 'toggleTeacherRole']);
        Route::put('/admin/students-timetables/teacher-list/users/{teacherUser}/role', [TeacherAccountController::class, 'setRole']);
        Route::post('/admin/students-timetables/moderator-users', [StudentsTimetablesAdminUserController::class, 'store'])
            ->defaults('managedRole', 'studentstimetables_moderator');
        Route::put('/admin/students-timetables/moderator-users/{adminUser}', [StudentsTimetablesAdminUserController::class, 'update'])
            ->defaults('managedRole', 'studentstimetables_moderator');
        Route::post('/admin/students-timetables/moderator-users/toggle-active', [StudentsTimetablesAdminUserController::class, 'setActive'])
            ->defaults('managedRole', 'studentstimetables_moderator')->middleware(StartSession::class)
            ->name('admin.students-timetables.moderator-users.set-active');
        Route::get('/admin/students-timetables/weeks', [SeppWeekController::class, 'show'])
            ->middleware('api-allowed:scope:students_timetables_weeks_access');
        Route::put('/admin/students-timetables/weeks', [SeppWeekController::class, 'update'])
            ->middleware('api-allowed:scope:students_timetables_weeks_access');
        Route::get('/admin/students-timetables/school-hours', [StudentsTimetablesController::class, 'schoolHours']);
        Route::get('/admin/students-timetables/course-groups', [StudentsTimetablesController::class, 'courseGroups']);
        Route::get('/admin/students-timetables/robot/students', [StudentsTimetablesController::class, 'robotStudents']);
        Route::post('/admin/students-timetables/robot/students/impersonate', [StudentsTimetablesController::class, 'impersonateStudent'])
            ->middleware([StartSession::class, RequireImpersonationMfa::class]);
        Route::get('/admin/students-timetables/robot/student-completed-courses', [StudentsTimetablesController::class, 'robotStudentCompletedCourses']);
        Route::get('/admin/students-timetables/robot/student-overview', [StudentsTimetablesController::class, 'robotStudentOverview']);
        Route::post('/admin/students-timetables/robot/backend-timetable', [StudentsTimetablesController::class, 'robotBackendTimetable']);
        Route::post('/admin/students-timetables/robot/backend-timetable-availability', [StudentsTimetablesController::class, 'robotBackendTimetableAvailability']);
        Route::post('/admin/students-timetables/robot/quality-counters', [StudentsTimetablesController::class, 'robotQualityCounters']);
        Route::post('/admin/students-timetables/robot/full-green-count', [StudentsTimetablesController::class, 'robotFullGreenCount']);
        Route::get('/admin/students-timetables/evaluation-settings', [StudentsTimetablesController::class, 'evaluationSettings']);
        Route::put('/admin/students-timetables/evaluation-settings', [StudentsTimetablesController::class, 'updateEvaluationSettings']);
        Route::get('/admin/students-timetables/overview-selections', [StudentsTimetablesController::class, 'overviewSelections']);
        Route::put('/admin/students-timetables/overview-selections', [StudentsTimetablesController::class, 'updateOverviewSelections']);
        Route::get('/admin/students-timetables/tt-entry-remembered-offers', [StudentsTimetablesController::class, 'ttEntryRememberedOffers']);
        Route::put('/admin/students-timetables/tt-entry-remembered-offers', [StudentsTimetablesController::class, 'updateTtEntryRememberedOffers']);
        Route::get('/admin/students-timetables/timetable-v2-selection-bootstrap', [StudentsTimetablesController::class, 'timetableV2SelectionBootstrap']);
        Route::get('/admin/students-timetables/timetable-v2-state', [StudentsTimetablesController::class, 'timetableV2State']);
        Route::put('/admin/students-timetables/timetable-v2-state', [StudentsTimetablesController::class, 'updateTimetableV2State']);
        Route::get('/admin/students-timetables/timetable-v3-state', [StudentTimetableV3StateController::class, 'show']);
        Route::put('/admin/students-timetables/timetable-v3-state', [StudentTimetableV3StateController::class, 'update']);
        Route::post('/admin/students-timetables/timetable-v3/student-information', [StudentTimetableV3StudentInformationController::class, 'store'])
            ->middleware('api-allowed:scope:students_timetables_tests_v3_access');
        Route::get('/admin/students-timetables/tests-v3/readiness', StudentTimetableV3TestReadinessController::class)
            ->middleware('api-allowed:scope:students_timetables_tests_v3_access');
        Route::get('/admin/students-timetables/timetable-v3/student-information', [StudentTimetableV3StudentInformationController::class, 'show']);
        Route::put('/admin/students-timetables/timetable-v3/student-information/school-level', [StudentTimetableV3StudentInformationController::class, 'updateSchoolLevel']);
        Route::post('/admin/students-timetables/tests-v3/summary/pdf', [StudentTimetableV3TestSummaryPdfController::class, '__invoke'])
            ->middleware('api-allowed:scope:students_timetables_tests_v3_access');
        Route::get('/admin/students-timetables/timetable-v3/timetable', [StudentTimetableV3TimetableController::class, 'show']);
        Route::put('/admin/students-timetables/timetable-v3/timetable', [StudentTimetableV3TimetableController::class, 'update'])
            ->middleware('throttle:10,1');
        Route::get('/admin/students-timetables/overview/student-timetable', [StudentsTimetablesController::class, 'publishedStudentTimetable']);
        Route::post('/admin/students-timetables/overview/student-timetable', [StudentsTimetablesController::class, 'publishStudentTimetable']);
        Route::delete('/admin/students-timetables/overview/student-timetable', [StudentsTimetablesController::class, 'deletePublishedStudentTimetable']);
        Route::post('/admin/students-timetables/overview/pdf', [StudentsTimetablesController::class, 'overviewPdf']);
        Route::get('/admin/students-timetables/subjects-overview-json/{studyProgram?}', [SubjectOverviewJsonUploadController::class, 'index']);
        Route::post('/admin/students-timetables/subjects-overview-json/{studyProgram?}', [SubjectOverviewJsonUploadController::class, 'upload'])
            ->middleware('throttle:uploads');
        Route::patch('/admin/students-timetables/subjects-overview-json/{studyProgram?}', [SubjectOverviewJsonUploadController::class, 'uploadNext'])
            ->middleware('throttle:uploads');
        Route::get('/admin/students-timetables/subjects-overview-settings/{studyProgram?}', [SubjectOverviewJsonUploadController::class, 'settings']);
        Route::post('/admin/students-timetables/subjects-overview-settings/carry-forward', [SubjectOverviewJsonUploadController::class, 'carryForwardSubjectPlan']);
        Route::put('/admin/students-timetables/subjects-overview-settings/subjects/{studyProgram?}', [SubjectOverviewJsonUploadController::class, 'updateSubjects']);
        Route::put('/admin/students-timetables/subjects-overview-settings/rules/{studyProgram?}', [SubjectOverviewJsonUploadController::class, 'updateRules']);
        Route::put('/admin/students-timetables/subjects-overview-settings/mappings/{studyProgram?}', [SubjectOverviewJsonUploadController::class, 'updateMappings']);
        Route::post('/admin/students-timetables/upload', [TimetableFileUploadController::class, 'upload'])
            ->middleware('throttle:uploads');
        Route::patch('/admin/students-timetables/upload', [TimetableFileUploadController::class, 'uploadNext'])
            ->middleware('throttle:uploads');
        Route::get('/admin/students-timetables/recognitions-csv', [RecognitionCsvUploadController::class, 'index']);
        Route::post('/admin/students-timetables/recognitions-csv', [RecognitionCsvUploadController::class, 'upload'])
            ->middleware('throttle:uploads');
        Route::patch('/admin/students-timetables/recognitions-csv', [RecognitionCsvUploadController::class, 'uploadNext'])
            ->middleware('throttle:uploads');
        Route::get('/admin/students-timetables/recognitions-csv/{recognitionImport}/download', [RecognitionCsvUploadController::class, 'downloadSource'])
            ->whereNumber('recognitionImport');
        Route::delete('/admin/students-timetables/recognitions-csv/{recognitionImport}', [RecognitionCsvUploadController::class, 'destroy'])
            ->whereNumber('recognitionImport');
        Route::get('/admin/students-timetables/imports', [TimetableImportController::class, 'index']);
        Route::get('/admin/students-timetables/data-refreshes', [StudentTimetableDataRefreshController::class, 'index']);
        Route::post('/admin/students-timetables/data-refreshes', [StudentTimetableDataRefreshController::class, 'store'])
            ->middleware('throttle:10,1');
        Route::put('/admin/students-timetables/imports/single-date-appointments', [TimetableImportController::class, 'updateSingleDateAppointments']);
        Route::get('/admin/students-timetables/imports/{timetableImport}/download', [TimetableImportController::class, 'downloadSource'])
            ->whereNumber('timetableImport');
        Route::get('/admin/students-timetables/imports/{timetableImport}', [TimetableImportController::class, 'show']);
        Route::get('/admin/students-timetables/imports/{timetableImport}/comparison', [TimetableImportController::class, 'comparison'])
            ->whereNumber('timetableImport');
        Route::post('/admin/students-timetables/imports/{timetableImport}/confirm', [TimetableImportController::class, 'confirm'])
            ->whereNumber('timetableImport');
        Route::delete('/admin/students-timetables/imports/{timetableImport}', [TimetableImportController::class, 'destroy']);

        Route::post('/admin/students-timetables/import116-upload/{slug}', [FileUploadController::class, 'upload'])
            ->middleware('throttle:uploads')
            ->whereIn('slug', ['116']);
        Route::patch('/admin/students-timetables/import116-upload/{slug}', [FileUploadController::class, 'uploadNext'])
            ->middleware('throttle:uploads')
            ->whereIn('slug', ['116']);
        Route::match(['HEAD'], '/admin/students-timetables/import116-upload/116', [FileUploadController::class, 'resumeImport116'])
            ->middleware('throttle:uploads');
        Route::get('/admin/students-timetables/import116/runs', [Import116Controller::class, 'runs']);
        Route::get('/admin/students-timetables/import116/runs/{import116_run}/download', [Import116Controller::class, 'downloadSource'])
            ->middleware(StartSession::class)
            ->whereNumber('import116_run');
        Route::get('/admin/students-timetables/import116/runs/{import116_run}', [Import116Controller::class, 'runDetails']);
        Route::post('/admin/students-timetables/import116/runs/reset-preview', [Import116Controller::class, 'previewResetRuns'])->name('admin.students-timetables.import116.preview-reset');
        Route::post('/admin/students-timetables/import116/runs/reset', [Import116Controller::class, 'resetRuns'])->middleware(StartSession::class)->name('admin.students-timetables.import116.reset');
        Route::delete('/admin/students-timetables/import116/runs/{import116_run}', [Import116Controller::class, 'destroyRun'])
            ->middleware(StartSession::class)->name('admin.students-timetables.import116.destroy-run');
    });

    Route::post('/admin/login_step_email', [AdminController::class, 'loginStepEmail'])->middleware('throttle:authentication');
    Route::post('/admin/login_step_2', [AdminController::class, 'loginStep2'])->middleware([StartSession::class, 'throttle:authentication', ThrottleAccountPassword::class.':account-password']);
    Route::post('/admin/login_step_3', [AdminController::class, 'loginStep3'])->middleware([StartSession::class, 'throttle:authentication', ThrottleAccountPassword::class.':account-password']);
    Route::post('/admin/two-factor-challenge', TwoFactorChallengeController::class)
        ->middleware([StartSession::class, 'throttle:two-factor-challenge']);
    Route::post('/admin/two-factor-passkey/options', [TwoFactorChallengeController::class, 'passkeyOptions'])
        ->middleware([StartSession::class, 'throttle:two-factor-passkey-options']);
    Route::post('/admin/authenticator-enrollment', [AdminController::class, 'confirmAuthenticatorEnrollment'])
        ->middleware([StartSession::class, 'throttle:authentication', 'throttle:two-factor-management']);
    Route::middleware([StartSession::class, 'throttle:authentication'])->group(function (): void {
        Route::post('/admin/specialist-setup/start', [AdminController::class, 'startSpecialistSetup']);
        Route::post('/admin/specialist-setup/finish', [AdminController::class, 'finishSpecialistSetup']);
    });

    Route::middleware([StartSession::class, 'throttle:authentication'])->group(function (): void {
        Route::post('/admin/new_teacher_step_email', [AdminController::class, 'newTeacherStepEmail']);
        Route::post('/admin/new_teacher_step_school', [AdminController::class, 'newTeacherStepSchool']);
        Route::post('/admin/new_teacher_step_code', [AdminController::class, 'newTeacherStepCode']);
    });

    Route::middleware([StartSession::class, 'throttle:authentication'])->group(function (): void {
        Route::post('/admin/password_unknown_step_email', [AdminController::class, 'passwordUnknownStepEmail']);
        Route::post('/admin/password_unknown_step_school', [AdminController::class, 'passwordUnknownStepSchool']);
        Route::post('/admin/password_unknown_step_token', [AdminController::class, 'passwordUnknownStepToken']);
        Route::post('/admin/password_unknown_step_token_2', [AdminController::class, 'passwordUnknownStepToken2']);
        Route::post('/admin/password_unknown_step_password', [AdminController::class, 'passwordUnknownStepPassword'])->middleware('auth:sanctum');
    });

    Route::middleware([StartSession::class, 'throttle:authentication'])->group(function (): void {
        Route::post('/admin/register_step_1', [AdminController::class, 'registerStep1']);
        Route::post('/admin/register_step_2', [AdminController::class, 'registerStep2']);
        Route::post('/admin/register_step_3', [AdminController::class, 'registerStep3']);
    });

    /* vom User ausgelöste APis zur E-Mail-Verifikation */
    Route::post('/admin/users/send_verification_email_initialized_from_user', [UserController::class, 'sendVerificationEmailInitializedFromUser'])->middleware('throttle:authentication');
    Route::post('/admin/users/email_verification', [UserController::class, 'emailVerification'])->middleware('throttle:authentication');

    /* homepage/register */
    Route::prefix('homepage/register')->middleware(StartSession::class)->group(function (): void {
        Route::get('/config', [RegisterController::class, 'config'])->middleware('tool-licensed:Anmeldetool');

        Route::middleware(['tool-licensed:Anmeldetool', 'throttle:authentication'])->group(function (): void {
            Route::post('/check_email', [RegisterController::class, 'checkEmail']);
            Route::post('/confirm_email', [RegisterController::class, 'confirmEmail']);
            Route::post('/save_user_data', [RegisterController::class, 'saveUserData']);
            Route::post('/login_token', [RegisterController::class, 'loginToken']);
        });

        Route::middleware(['auth:register,sanctum', 'tool-licensed:Anmeldetool,auth'])->group(function (): void {
            Route::get('/load_register_and_user', [RegisterController::class, 'loadRegisterAndUser']);
            Route::post('/book', [RegisterController::class, 'book']);
            Route::post('/delete_booking', [RegisterController::class, 'deleteBooking']);
        });
    });

    // Public: returns a guest-safe "not impersonating" response when unauthenticated.
    Route::get('/admin/impersonation/status', [ImpersonationController::class, 'status'])
        ->middleware(StartSession::class);

    /* SANCTUM */
    Route::middleware(['auth:sanctum'])->group(function () {

        // navigation, menus
        Route::get('/admin/navigation/profile_menu', [NavigationController::class, 'profileMenu']);
        Route::get('/admin/navigation/user_menu', [NavigationController::class, 'userMenu']);

        // users
        Route::apiResource('/admin/users', UserController::class)->middlewareFor('update', StartSession::class)->names('admin.users');
        Route::post('/admin/impersonation/stop', [ImpersonationController::class, 'stop'])
            ->middleware(StartSession::class);

        Route::get('/admin/health/status', [HealthController::class, 'status'])
            ->middleware('api-allowed:scope:admin_shell_access');
        Route::get('/admin/connections', [ConnectionStatusController::class, '__invoke'])
            ->middleware('api-allowed:scope:super_admin_access')->name('admin.connections.status');
        Route::post('/admin/connections/check', [ConnectionStatusController::class, '__invoke'])
            ->middleware(['api-allowed:scope:super_admin_access', 'throttle:10,1'])->name('admin.connections.check');
        Route::post('/admin/connections/dropbox/connect', [ConnectionStatusController::class, 'connect'])
            ->middleware(['api-allowed:scope:super_admin_access', StartSession::class])->name('admin.connections.connect');
        Route::post('/admin/health/test-queue', [HealthController::class, 'testQueue'])
            ->middleware(['api-allowed:scope:admin_or_super_admin_access', 'throttle:health-queue-tests']);
        Route::get('/admin/health/test-queue/check', [HealthController::class, 'checkQueueTest'])
            ->middleware('api-allowed:scope:admin_or_super_admin_access');

        // Notes API - Accessible to all authenticated users
        Route::apiResource('/homepage/notes', NoteController::class);
        Route::post('/homepage/notes/{note}/toggle-pin', [NoteController::class, 'togglePin']);

        Route::middleware(StartSession::class)->group(function () {
            Route::middleware('throttle:two-factor-management')->group(function () {
                Route::get('/admin/passkeys', [AdminPasskeyController::class, 'index']);
                Route::post('/admin/passkeys/options', [AdminPasskeyController::class, 'options']);
                Route::post('/admin/passkeys', [AdminPasskeyController::class, 'store']);
                Route::delete('/admin/passkeys/{passkey}', [AdminPasskeyController::class, 'destroy'])->whereNumber('passkey');
            });
            Route::get('/admin/two-factor-authentication', [TwoFactorAuthenticationController::class, 'status']);
            Route::get('/admin/personal-authenticator', [PersonalAuthenticatorController::class, 'index']);
            Route::middleware('throttle:two-factor-management')->group(function () {
                Route::post('/admin/personal-authenticator', [PersonalAuthenticatorController::class, 'store']);
                Route::post('/admin/personal-authenticator/setup', [PersonalAuthenticatorController::class, 'beginSetup']);
                Route::post('/admin/personal-authenticator/confirm', [PersonalAuthenticatorController::class, 'finishSetup']);
                Route::delete('/admin/personal-authenticator/setup', [PersonalAuthenticatorController::class, 'cancelSetup']);
            });
            Route::post('/admin/confirm-password', [TwoFactorAuthenticationController::class, 'confirmPassword'])
                ->middleware('throttle:password-confirmation');

            Route::middleware(['password.confirm', 'throttle:two-factor-management'])->group(function () {
                Route::put('/admin/two-factor-authentication/login-preference', [TwoFactorAuthenticationController::class, 'updateLoginPreference']);
                Route::post('/admin/two-factor-authentication', [TwoFactorAuthenticationController::class, 'store']);
                Route::delete('/admin/two-factor-authentication/setup', [TwoFactorAuthenticationController::class, 'cancel']);
                Route::get('/admin/two-factor-authentication/recovery-codes', [TwoFactorAuthenticationController::class, 'recoveryCodes']);
                Route::post('/admin/two-factor-authentication/recovery-codes', [TwoFactorAuthenticationController::class, 'regenerateRecoveryCodes']);
                Route::delete('/admin/two-factor-authentication', [TwoFactorAuthenticationController::class, 'destroy']);
            });

            Route::post('/admin/two-factor-authentication/confirm', [TwoFactorAuthenticationController::class, 'confirm'])
                ->middleware(['password.confirm', 'throttle:two-factor-confirmation']);
        });
    });

    /* SANCTUM - aba_teacher */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:aba_teacher_access', 'tool-licensed:ABA,auth,scope:aba_teacher_access'])->group(function () {
        Route::get('/admin/aba/settings', [AbaSettingsController::class, 'index']);
        Route::get('/admin/aba/schoolyears', [SchoolyearController::class, 'index']);
        Route::post('/admin/aba/schoolyears/set_active', [SchoolyearController::class, 'setActiveSchoolyear']);

        // ABA CRUD
        Route::get('/admin/abas', [AbaController::class, 'index']);
        Route::post('/admin/abas', [AbaController::class, 'store']);
        Route::get('/admin/abas/{aba}', [AbaController::class, 'show']);
        Route::put('/admin/abas/{aba}', [AbaController::class, 'update']);
        Route::delete('/admin/abas/{aba}', [AbaController::class, 'destroy']);
        Route::get('/admin/abas/{aba}/extraction', [AbaExtractionController::class, 'show']);
        Route::post('/admin/abas/{aba}/extraction', [AbaExtractionController::class, 'store']);
        Route::get('/admin/abas/{aba}/extraction/parsel', [AbaExtractionController::class, 'showParsel']);
        Route::post('/admin/abas/{aba}/extraction/parsel', [AbaExtractionController::class, 'storeParsel']);
        Route::get('/admin/abas/{aba}/extraction/compare', [AbaExtractionController::class, 'compare']);
        Route::get('/admin/abas/{aba}/extraction-runs/{run}/title-page-assets/{assetIndex}', [AbaExtractionController::class, 'titlePageAsset'])->whereNumber('assetIndex');
        Route::post('/admin/abas/{aba}/attachments/from-temp', [AbaAttachmentController::class, 'storeFromTemp']);
        Route::delete('/admin/abas/{aba}/attachments/{attachment}', [AbaAttachmentController::class, 'destroy']);

        // ABA chunk upload for FilePond
        Route::post('/admin/aba/uploads/chunk', [AbaChunkUploadController::class, 'upload'])
            ->middleware('throttle:uploads');
        Route::patch('/admin/aba/uploads/chunk', [AbaChunkUploadController::class, 'uploadNext'])
            ->middleware('throttle:uploads');
        Route::delete('/admin/aba/uploads/chunk/{upload_id}', [AbaChunkUploadController::class, 'destroy']);
    });

    /* SANCTUM - admin shell profile */
    Route::middleware(['auth:sanctum'])->group(function () {
        Route::put('/admin/user-preferences/admin-shell-color', [AdminShellColorPreferenceController::class, 'update']);
        Route::put('/admin/user-preferences/admin-tile-color-scheme', [AdminShellColorPreferenceController::class, 'updateTileColorScheme']);
        Route::put('/admin/user-preferences/admin-tile-animations', [AdminShellColorPreferenceController::class, 'updateTileAnimations']);
        Route::put('/admin/users/update_profile/{user}', [UserController::class, 'updateProfile'])->middleware(StartSession::class);
        Route::post('/admin/users/confirm-security', [UserController::class, 'confirmProfileSecurity'])
            ->middleware([StartSession::class, 'throttle:password-confirmation'])
            ->name('admin.profile.confirm-security');
        Route::post('/admin/users/update_with_code', [UserController::class, 'updateWithCode'])->middleware(StartSession::class);
        Route::post('/admin/users/save_password', [UserController::class, 'savePassword'])->middleware([StartSession::class, 'throttle:password-confirmation']);
        Route::post('/admin/users/save_password_with_code', [UserController::class, 'savePasswordWithCode'])->middleware([StartSession::class, 'throttle:password-confirmation']);
        Route::post('/admin/users/save_2fa', [UserController::class, 'save2Fa'])->middleware(StartSession::class);
        Route::post('/admin/users/save_2fa_with_code', [UserController::class, 'save2FaWithCode'])->middleware(StartSession::class);
        Route::get('/admin/hopper_accounts', [UserHopperAccountController::class, 'index']);
        Route::post('/admin/hopper_accounts', [UserHopperAccountController::class, 'store'])
            ->middleware([StartSession::class, 'throttle:hopper-enrollment']);
        Route::delete('/admin/hopper_accounts', [UserHopperAccountController::class, 'destroy']);
        Route::post('/admin/hopper_accounts/switch', [UserHopperAccountController::class, 'switch'])->middleware(StartSession::class);
        Route::get('/admin/hopper_accounts/schools', [UserHopperAccountController::class, 'schools']);
    });

    /* SANCTUM - user */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:admin_user_profile_access'])->group(function () {
        // RegisterUsers
        Route::get('/admin/register_users', [RegisterUserController::class, 'index'])->middleware('tool-licensed:Anmeldetool,auto,scope:admin_user_profile_access');
        Route::post('/admin/register_users/delete_register_users', [RegisterUserController::class, 'deleteRegisterUsers'])->middleware('tool-licensed:Anmeldetool,auto,scope:admin_user_profile_access');
    });

    Route::middleware(['auth:sanctum', 'api-allowed:scope:admin_or_super_admin_access'])->group(function (): void {
        Route::get('/admin/users20/schools', [UserController::class, 'managementSchools']);
        Route::get('/admin/users20/load_users', [UserController::class, 'loadUsers']);
        Route::get('/admin/users20/{account}', [UserController::class, 'editDetails'])->whereNumber('account');
        Route::post('/admin/users20/{account}/specialist-invitation', [UserController::class, 'inviteSpecialist'])
            ->middleware([StartSession::class, 'throttle:password-confirmation'])->whereNumber('account');
        Route::post('/admin/users20/{account}/recovery', [ManagedAccountRecoveryController::class, 'issue'])
            ->middleware([StartSession::class, 'throttle:password-confirmation'])->whereNumber('account');
        Route::post('/admin/users20/{account}/authenticator-recovery', [ManagedAuthenticatorRecoveryController::class, 'issue'])
            ->middleware(['api-allowed:scope:super_admin_access', StartSession::class, 'throttle:password-confirmation'])->whereNumber('account');
        Route::post('/admin/users20/update', [UserController::class, 'updateUser'])->middleware(StartSession::class);
        Route::post('/admin/users20/store', [UserController::class, 'storeUser'])->middleware(StartSession::class);
        Route::post('/admin/users20/delete_users', [UserController::class, 'deleteUsers'])->middleware(StartSession::class);
        Route::post('/admin/users20/mark_account_status', [UserController::class, 'markAccountStatus'])
            ->middleware(StartSession::class)->name('admin.accounts.mark-status');
        Route::post('/admin/users20/toggle_is_active', [UserController::class, 'toggleIsActive'])->middleware(StartSession::class);
    });

    /* SANCTUM - admin */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:admin_access'])->group(function () {
        // teachers, teachers_list
        Route::get('/admin/teachers/export', [TeacherController::class, 'exportCsv'])->name('admin.teachers.export');
        Route::put('/admin/teachers/{user}/class-head', [TeacherController::class, 'updateClassHead'])->name('admin.teachers.classHead.update');
        Route::apiResource('/admin/teachers', TeacherController::class)->parameters(['teachers' => 'user']);
        Route::post('/admin/teachers/preview_delete_teachers', [TeacherController::class, 'previewDeleteTeachers']);
        Route::post('/admin/teachers/delete_teachers', [TeacherController::class, 'deleteTeachers']);
        Route::apiResource('/admin/teachers_list', TeachersListController::class);
        Route::post('/admin/teachers_list/{teacher}/activation-code', [TeachersListController::class, 'issueActivationCode'])
            ->middleware([StartSession::class, 'throttle:two-factor-management']);
        Route::post('/admin/teachers_list/preview_delete_teachers', [TeachersListController::class, 'previewDeleteTeachers']);
        Route::post('/admin/teachers_list/delete_teachers', [TeachersListController::class, 'deleteTeachers'])
            ->middleware(StartSession::class)->name('admin.teachers-list.delete');

        Route::post('/admin/teachers_list_upload', [TeachersListController::class, 'upload'])
            ->middleware('throttle:uploads');
        Route::patch('/admin/teachers_list_upload', [TeachersListController::class, 'uploadNext'])
            ->middleware('throttle:uploads');
        Route::get('/admin/teachers_list_import_status', [TeachersListController::class, 'importStatus']);
        Route::post('/admin/teachers_list/confirm_import', [TeachersListController::class, 'confirmImport'])->middleware(StartSession::class);

        // SchoolTool - Active Schoolyear
        Route::post('/admin/school_tools/set_active_schoolyear', [SchoolToolController::class, 'setActiveSchoolyear']);
    });

    /* SANCTUM - admin, teaching_admin */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:teaching_upload_access', 'tool-licensed:Lehrertool,auto,scope:teaching_upload_access'])->group(function () {
        Route::post('/admin/teaching/student-emails/import', StudentEmailZipImportController::class)
            ->name('admin.teaching.studentEmails.import')
            ->middleware([StartSession::class, 'throttle:uploads']);
        Route::post('/admin/teaching_upload/{slug}', [FileUploadController::class, 'upload'])
            ->middleware('throttle:uploads');
        Route::patch('/admin/teaching_upload/{slug}', [FileUploadController::class, 'uploadNext'])
            ->middleware('throttle:uploads');
        Route::match(['HEAD'], '/admin/teaching_upload/116', [FileUploadController::class, 'resumeImport116'])
            ->middleware('throttle:uploads');
    });

    /* SANCTUM - admin, lunch_admin */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:restaurant_access', 'tool-licensed:Restaurant,auto,scope:restaurant_access'])->group(function () {
        Route::get('/admin/restaurant/settings', [RestaurantSettingsController::class, 'index']);
        Route::get('/admin/restaurant/cdgym/legacy-stats', RestaurantCdgymLegacyStatsController::class);
        Route::post('/admin/restaurant/cdgym/legacy-import', RestaurantCdgymLegacyImportController::class);
        Route::get('/admin/restaurant/users', [RestaurantUserController::class, 'index']);
        Route::get('/admin/restaurant/users/{user}/children', [RestaurantUserController::class, 'children']);
        Route::get('/admin/restaurant/sepa-users', [RestaurantUserController::class, 'sepaUsers']);
        Route::post('/admin/restaurant/sepa-users/{flowUuid}/preview', [RestaurantUserController::class, 'previewSepaMandate'])
            ->middleware(StartSession::class);
        Route::post('/admin/restaurant/sepa-users/{flowUuid}/archive', [RestaurantUserController::class, 'archiveSepaMandate'])
            ->middleware(StartSession::class);
        Route::put('/admin/restaurant/users/{user}/confirm', [RestaurantUserController::class, 'confirm']);
        Route::delete('/admin/restaurant/users/{user}', [RestaurantUserController::class, 'destroy'])->middleware(StartSession::class);
        Route::put('/admin/restaurant/users/{user}/sepa', [RestaurantUserController::class, 'updateSepa'])->middleware(StartSession::class);
        Route::put('/admin/restaurant/general-settings', [RestaurantGeneralSettingsController::class, 'update']);
        Route::get('/admin/restaurant/sepa-settings/preview', [RestaurantSepaSettingsController::class, 'preview']);
        Route::put('/admin/restaurant/sepa-settings', [RestaurantSepaSettingsController::class, 'update'])->middleware(StartSession::class);
        Route::put('/admin/restaurant/online-settings', [RestaurantOnlineSettingsController::class, 'update']);
        Route::put('/admin/restaurant/user-settings', [RestaurantUserSettingsController::class, 'update']);
        Route::get('/admin/restaurant/free-days', [RestaurantFreeDayController::class, 'index']);
        Route::post('/admin/restaurant/free-days', [RestaurantFreeDayController::class, 'store']);
        Route::apiResource('/admin/restaurant/foods', RestaurantFoodController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::apiResource('/admin/restaurant/menus', RestaurantMenuController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::apiResource('/admin/restaurant/categories', RestaurantCategoryController::class)->only(['store', 'update', 'destroy']);
        Route::get('/admin/restaurant/ingredient_icons/private-directory', [RestaurantIngredientIconController::class, 'privateDirectory']);
        Route::post('/admin/restaurant/ingredient_icons/sync-private', [RestaurantIngredientIconController::class, 'syncFromPrivateDirectory']);
        Route::apiResource('/admin/restaurant/ingredient_icons', RestaurantIngredientIconController::class)->only(['store', 'update', 'destroy']);
        Route::apiResource('/admin/restaurant/eating-times', RestaurantEatingTimeController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::get('/admin/restaurant/billings/preview', [RestaurantBillingController::class, 'preview']);
        Route::get('/admin/restaurant/billings/{id}/print', [RestaurantBillingController::class, 'print']);
        Route::apiResource('/admin/restaurant/billings', RestaurantBillingController::class)->only(['index', 'store']);
        Route::get('/admin/restaurant/bookings', [RestaurantMenuPlanController::class, 'bookings'])->name('restaurant.bookings');
        Route::post('/admin/restaurant/synchronisation/preview', [RestaurantSynchronisationController::class, 'preview'])->name('restaurant.synchronisation.preview');
        Route::post('/admin/restaurant/synchronisation/apply', [RestaurantSynchronisationController::class, 'apply'])->name('restaurant.synchronisation.apply');
        Route::get('/admin/restaurant/menu-plans/{id}/print', [RestaurantMenuPlanController::class, 'print']);
        Route::get('/admin/restaurant/menu-plans/{planId}/entries/{entryId}/booking-users', [RestaurantMenuPlanController::class, 'searchEntryBookingUsers']);
        Route::get('/admin/restaurant/menu-plans/{planId}/entries/{entryId}/bookings', [RestaurantMenuPlanController::class, 'entryBookings']);
        Route::post('/admin/restaurant/menu-plans/{planId}/entries/{entryId}/bookings', [RestaurantMenuPlanController::class, 'storeEntryBooking']);
        Route::delete('/admin/restaurant/menu-plans/{planId}/entries/{entryId}/bookings/{bookingId}', [RestaurantMenuPlanController::class, 'destroyEntryBooking']);
        Route::get('/admin/restaurant/menu-plans/{planId}/entries/{entryId}/booking-portions', [RestaurantMenuPlanController::class, 'entryBookingPortions']);
        Route::delete('/admin/restaurant/menu-plans/{planId}/entries/{entryId}/bookings/{bookingId}/portions/{portionIndex}', [RestaurantMenuPlanController::class, 'destroyEntryBookingPortion']);
        Route::post('/admin/restaurant/menu-plans/{id}/toggle-lock', [RestaurantMenuPlanController::class, 'toggleLock']);
        Route::apiResource('/admin/restaurant/menu-plans', RestaurantMenuPlanController::class);
    });

    /* SANCTUM - admin, register_admin */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:school_tool_access'])->group(function () {
        Route::get('/admin/school_tools/load_config', [SchoolToolController::class, 'loadConfig']);
    });

    Route::middleware(['auth:sanctum', 'api-allowed:scope:admin_or_super_admin_access'])->group(function () {
        Route::post('/admin/school_tools/save_module_statuses', [SchoolToolController::class, 'saveModuleStatuses']);
    });

    /* SANCTUM - admin, materials_admin, materials_moderator */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:materials_access'])->group(function () {
        Route::apiResource('/admin/groups', GroupController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::get('/admin/groups/{group}/members', [GroupController::class, 'members']);
        Route::get('/admin/groups/{group}/source-members', [GroupController::class, 'sourceMembers']);
        Route::delete('/admin/groups/{group}/members/{member}', [GroupController::class, 'removeMember']);
        Route::post('/admin/groups/{group}/remove-users', [GroupController::class, 'removeMembers']);
        Route::get('/admin/groups/{group}/assignable-users', [GroupController::class, 'assignableUsers']);
        Route::post('/admin/groups/{group}/assign-users', [GroupController::class, 'assignUsers']);
        Route::get('/admin/groups/{group}/assignable-groups', [GroupController::class, 'assignableGroups']);
        Route::post('/admin/groups/{group}/assign-from-group', [GroupController::class, 'assignFromGroup']);
        Route::get('/admin/groups/{group}/my-teaching-courses', [GroupController::class, 'myTeachingCourses']);
    });

    /* SANCTUM - admin, teaching_admin, teacher */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:teaching_access', 'tool-licensed:Lehrertool,auto,scope:teaching_access'])->group(function () {
        Route::get('/admin/teaching/synchronisation/status', [TeachingSynchronisationController::class, 'status'])->name('teaching.synchronisation.status');
        Route::post('/admin/teaching/synchronisation/preview', [TeachingSynchronisationController::class, 'preview'])->name('teaching.synchronisation.preview');
        Route::post('/admin/teaching/synchronisation/apply', [TeachingSynchronisationController::class, 'apply'])->name('teaching.synchronisation.apply');
        Route::post('/admin/teaching/synchronisation/run', [TeachingSynchronisationController::class, 'run'])->name('teaching.synchronisation.run');
        Route::get('/admin/teaching/synchronisation/backups/{backup}', [TeachingSynchronisationController::class, 'downloadBackup'])->name('teaching.synchronisation.backup');
        Route::get('/admin/teaching/search116', [TeachingController::class, 'search116']);
        Route::get('/admin/teaching/reminders/due', [TeachingReminderController::class, 'index'])->name('teaching.reminders.due');
        Route::get('/admin/teaching/load_settings', [TeachingController::class, 'loadSettings']);
        Route::post('/admin/teaching/save_settings', [TeachingController::class, 'saveSettings']);
        Route::post('/admin/teaching/import_behaviour', [TeachingController::class, 'importBehaviour']);
        Route::post('/admin/teaching/reset_behaviour', [TeachingController::class, 'resetBehaviour']);
        Route::post('/admin/teaching/import_notifications', [TeachingController::class, 'importNotifications']);
        Route::post('/admin/teaching/reset_notifications', [TeachingController::class, 'resetNotifications']);
        Route::post('/admin/teaching/import_schema', [TeachingController::class, 'importSchema']);
        Route::post('/admin/teaching/reset_schema', [TeachingController::class, 'resetSchema']);
        Route::post('/admin/teaching/save_active_semester', [TeachingController::class, 'saveActiveSemester']);
        Route::post('/admin/teaching/save_semester_2_date', [TeachingController::class, 'saveSemester2Date']);
        Route::get('/admin/teaching/personal-backups', [PersonalTeachingBackupController::class, 'index'])->name('admin.teaching.personalBackups.index');
        Route::post('/admin/teaching/personal-backups', [PersonalTeachingBackupController::class, 'store'])->name('admin.teaching.personalBackups.store');
        Route::post('/admin/teaching/personal-backups/{backup}/send-to-mailbox', [PersonalTeachingBackupController::class, 'sendToMailbox'])
            ->whereNumber('backup')->middleware([StartSession::class, 'throttle:6,1,personal-backup-mail'])->name('admin.teaching.personalBackups.sendToMailbox');
        Route::match(['post', 'put'], '/admin/teaching/personal-backups/import', [PersonalTeachingBackupController::class, 'import'])->name('admin.teaching.personalBackups.import');
        Route::delete('/admin/teaching/personal-backups/{backup}', [PersonalTeachingBackupController::class, 'destroy'])
            ->whereNumber('backup')->name('admin.teaching.personalBackups.destroy');
        Route::get('/admin/teaching/personal-backups/{backup}/download', [PersonalTeachingBackupController::class, 'download'])
            ->middleware(StartSession::class)->name('admin.teaching.personalBackups.download');
        Route::get('/admin/teaching/personal-backups/{backup}/restore-review', [PersonalTeachingBackupController::class, 'restoreReview'])
            ->name('admin.teaching.personalBackups.restoreReview');
        Route::post('/admin/teaching/personal-backups/{backup}/restore', [PersonalTeachingBackupController::class, 'restore'])
            ->middleware(StartSession::class)->name('admin.teaching.personalBackups.restore');
        Route::post('/admin/teaching/personal-backups/{backup}/request-recovery', [PersonalTeachingBackupRecoveryController::class, 'requestRecovery'])->name('admin.teaching.personalBackupRecovery.request');
        Route::get('/admin/teaching/personal-backup-recovery', [PersonalTeachingBackupRecoveryController::class, 'index'])->name('admin.teaching.personalBackupRecovery.index');
        Route::post('/admin/teaching/personal-backup-recovery/{backup}/resolve', [PersonalTeachingBackupRecoveryController::class, 'resolve'])
            ->middleware(StartSession::class)->name('admin.teaching.personalBackupRecovery.resolve');
        Route::get('/admin/teaching/backups', [TeachingBackupController::class, 'index']);
        Route::post('/admin/teaching/backups', [TeachingBackupController::class, 'store']);
        Route::post('/admin/teaching/backups/import', [TeachingBackupController::class, 'import'])->middleware(StartSession::class);
        Route::get('/admin/teaching/backups/restore-runs', [TeachingBackupController::class, 'restoreRuns']);
        Route::get('/admin/teaching/backups/{backup}/preview', [TeachingBackupController::class, 'preview']);
        Route::post('/admin/teaching/backups/{backup}/restore', [TeachingBackupController::class, 'restore'])->middleware(StartSession::class);
        Route::post('/admin/teaching/backups/{backup}/restore-full', [TeachingBackupController::class, 'restoreFull'])->middleware(StartSession::class);
        Route::post('/admin/teaching/backups/{backup}/recover-portal-files', [TeachingBackupController::class, 'recoverPortalFiles'])->middleware(StartSession::class);
        Route::delete('/admin/teaching/backups/{backup}', [TeachingBackupController::class, 'destroy'])->middleware(StartSession::class);
        Route::get('/admin/teaching/backups/{backup}/download', [TeachingBackupController::class, 'download'])
            ->middleware(StartSession::class);
        Route::get('/admin/teaching/courses/{course}/performances_pdf', [TeachingCourseController::class, 'coursePerformancesPdf']);
        Route::get('/admin/teaching/courses/{course}/grades_pdf', [TeachingCourseController::class, 'courseGradesPdf']);
        Route::get('/admin/teaching/courses/{course}/overview_pdf', [TeachingCourseController::class, 'courseOverviewPdf']);
        Route::get('/admin/teaching/courses/{course}/students/{course_student}/performances_pdf', [TeachingCourseController::class, 'studentPerformancesPdf']);
        Route::get('/admin/teaching/courses/{course}/student-login-dates', [TeachingCourseController::class, 'studentLoginDates']);
        Route::delete('/admin/teaching/courses/{course}/curriculum', [TeachingCourseCurriculumController::class, 'destroy'])
            ->middleware(EnsureTeachingCurriculaEnabled::class);
        Route::apiResource('/admin/teaching/courses', TeachingCourseController::class);
        Route::middleware(EnsureTeachingCurriculaEnabled::class)->group(function (): void {
            Route::apiResource('/admin/teaching/curricula', CurriculumController::class)->parameters(['curricula' => 'curriculum']);
            Route::post('/admin/teaching/curricula/{curriculum}/copy-content', [CurriculumController::class, 'copyContent']);
            Route::get('/admin/teaching/imported-curricula', [ImportedCurriculumController::class, 'index']);
            Route::post('/admin/teaching/imported-curricula/import', [ImportedCurriculumController::class, 'import']);
            Route::post('/admin/teaching/imported-curricula/{imported_curriculum}/adopt', [ImportedCurriculumController::class, 'adopt']);
            Route::delete('/admin/teaching/imported-curricula/{imported_curriculum}', [ImportedCurriculumController::class, 'destroy']);
            Route::get('/admin/teaching/curricula/{curriculum}/materials/config', [CurriculumController::class, 'materialsConfig']);
            Route::get('/admin/teaching/curricula/{curriculum}/materials/cards', [CurriculumController::class, 'materialsIndex']);
            Route::get('/admin/teaching/curricula/{curriculum}/materials/cards/{material_card}', [CurriculumController::class, 'showMaterialCard']);
            Route::get('/admin/teaching/curricula/{curriculum}/materials/attachments/{material_card_attachment}/preview', [CurriculumController::class, 'previewMaterialAttachment']);
            Route::get('/admin/teaching/curricula/{curriculum}/materials/attachments/{material_card_attachment}/download', [CurriculumController::class, 'downloadMaterialAttachment']);
            Route::get('/admin/teaching/curricula/{curriculum}/documents', [CurriculumDocumentController::class, 'index']);
            Route::post('/admin/teaching/curricula/{curriculum}/documents/upload', [CurriculumDocumentController::class, 'upload'])
                ->middleware('throttle:uploads');
            Route::patch('/admin/teaching/curricula/{curriculum}/documents/upload', [CurriculumDocumentController::class, 'uploadNext'])
                ->middleware('throttle:uploads');
            Route::post('/admin/teaching/curricula/{curriculum}/documents/attach-material', [CurriculumDocumentController::class, 'attachMaterial']);
            Route::get('/admin/teaching/curricula/{curriculum}/documents/{document}/preview', [CurriculumDocumentController::class, 'preview']);
            Route::get('/admin/teaching/curricula/{curriculum}/documents/{document}/material-attachments', [CurriculumDocumentController::class, 'materialAttachments']);
            Route::patch('/admin/teaching/curricula/{curriculum}/documents/{document}/material-attachment', [CurriculumDocumentController::class, 'updateMaterialAttachment']);
            Route::get('/admin/teaching/curricula/{curriculum}/documents/{document}/download', [CurriculumDocumentController::class, 'download']);
            Route::delete('/admin/teaching/curricula/{curriculum}/documents/{document}', [CurriculumDocumentController::class, 'destroy']);
            Route::get('/admin/teaching/curricula/{curriculum}/topics/{topicId}/units/{unitId}/files', [CurriculumUnitFileController::class, 'index']);
            Route::post('/admin/teaching/curricula/{curriculum}/topics/{topicId}/units/{unitId}/files', [CurriculumUnitFileController::class, 'store']);
            Route::post('/admin/teaching/curricula/{curriculum}/topics/{topicId}/units/{unitId}/explanations', [CurriculumUnitFileController::class, 'storeExplanation']);
            Route::get('/admin/teaching/curricula/{curriculum}/topics/{topicId}/units/{unitId}/files/{file}/preview', [CurriculumUnitFileController::class, 'preview']);
            Route::get('/admin/teaching/curricula/{curriculum}/topics/{topicId}/units/{unitId}/files/{file}/download', [CurriculumUnitFileController::class, 'download']);
            Route::patch('/admin/teaching/curricula/{curriculum}/topics/{topicId}/units/{unitId}/files/{file}', [CurriculumUnitFileController::class, 'update']);
            Route::delete('/admin/teaching/curricula/{curriculum}/topics/{topicId}/units/{unitId}/files/{file}', [CurriculumUnitFileController::class, 'destroy']);
            Route::get('/admin/teaching/curricula/{curriculum}/export/json', [CurriculumExportController::class, 'json']);
            Route::get('/admin/teaching/curricula/{curriculum}/export/word', [CurriculumExportController::class, 'word']);
            Route::get('/admin/teaching/curricula/{curriculum}/export/pdf', [CurriculumExportController::class, 'pdf']);
        });
        Route::delete('/admin/teaching/course_dates', [CourseDateController::class, 'destroyAll']);
        Route::apiResource('/admin/teaching/course_dates', CourseDateController::class);
        Route::patch('/admin/teaching/course_dates/{course_date}/status', [CourseDateController::class, 'updateStatus']);
        Route::post('/admin/teaching/course_dates/{course_date}/games', [CourseDateController::class, 'addGame']);
        Route::delete('/admin/teaching/course_dates/{course_date}/games', [CourseDateController::class, 'removeGame']);
        Route::middleware(EnsureTeachingCurriculaEnabled::class)->group(function (): void {
            Route::post('/admin/teaching/course_dates/{course_date}/adopt-curriculum-content', [CourseDateController::class, 'adoptCurriculumContent']);
            Route::put('/admin/teaching/course_dates/{course_date}/curriculum-files/{file}/visibility', [CourseDateController::class, 'setCurriculumFileVisibility']);
            Route::post('/admin/teaching/course_date_materials/attachments/{attachment}/toggle-visibility', [CourseDateController::class, 'toggleAttachmentVisibility']);
            Route::delete('/admin/teaching/course_date_materials/{material}', [CourseDateController::class, 'destroyAdoptedMaterial']);
            Route::get('/admin/teaching/course_date_materials/attachments/{attachment}/preview', [CourseDateController::class, 'previewAdoptedAttachment']);
            Route::get('/admin/teaching/course_date_materials/attachments/{attachment}/download', [CourseDateController::class, 'downloadAdoptedAttachment']);
        });
        Route::get('/admin/teaching/holidays/export', [HolidayController::class, 'exportFile'])->name('teaching.holidays.export');
        Route::post('/admin/teaching/holidays/import', [HolidayController::class, 'importFile'])->name('teaching.holidays.import');
        Route::apiResource('/admin/teaching/holidays', HolidayController::class)->only(['index', 'store', 'destroy']);
        Route::apiResource('/admin/teaching/school_hours', SchoolHourController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::post('/admin/teaching/school-hour-imports', [SchoolHourImportsController::class, 'store']);
        Route::put('/admin/teaching/entry_definitions/{entryDefinition}/calculation-settings', [TeachingEntryCalculationSettingsController::class, 'update']);
        Route::apiResource('/admin/teaching/entry_definitions', TeachingEntryDefinitionController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->parameters(['entry_definitions' => 'entryDefinition']);
        Route::apiResource('/admin/teaching/entry_areas', TeachingEntryAreaController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->parameters(['entry_areas' => 'entryArea']);
        Route::post('/admin/teaching/entry_grading_parts/{entryGradingPart}/entries', [TeachingEntryGradingPartEntryController::class, 'store']);
        Route::delete('/admin/teaching/entry_grading_parts/{entryGradingPart}/entries/{entryDefinition}', [TeachingEntryGradingPartEntryController::class, 'destroy']);
        Route::apiResource('/admin/teaching/entry_grading_parts', TeachingEntryGradingPartController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->parameters(['entry_grading_parts' => 'entryGradingPart']);
        Route::post('/admin/teaching/entry-area-imports', [TeachingEntryAreaImportsController::class, 'store']);
        Route::post('/admin/teaching/entry_areas/{entryArea}/entry-copies', [TeachingEntryAreaEntryCopiesController::class, 'store']);
        Route::apiResource('/admin/teaching/my_holidays', MyHolidayController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->parameters(['my_holidays' => 'my_holiday']);
        Route::apiResource('/admin/teaching/personal_appointments', PersonalAppointmentController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->parameters(['personal_appointments' => 'personalAppointment']);
        Route::put('/admin/teaching/personal_appointments/{personalAppointment}/occurrence', [PersonalAppointmentController::class, 'updateOccurrence']);
        Route::get('/admin/teaching/load_class_students', [App\Http\Controllers\Admin\Teaching\StudentController::class, 'loadClassStudents']);
        Route::get('/admin/teaching/import116/load_class_students', [Import116Controller::class, 'loadClassStudents']);
        Route::get('/admin/teaching/import116/runs', [Import116Controller::class, 'runs']);
        Route::get('/admin/teaching/import116/runs/{import116_run}', [Import116Controller::class, 'runDetails']);
        Route::post('/admin/teaching/import116/runs/reset-preview', [Import116Controller::class, 'previewResetRuns'])->name('admin.teaching.import116.preview-reset');
        Route::post('/admin/teaching/import116/runs/reset', [Import116Controller::class, 'resetRuns'])->middleware(StartSession::class)->name('admin.teaching.import116.reset');
        Route::delete('/admin/teaching/import116/runs/{import116_run}', [Import116Controller::class, 'destroyRun'])
            ->middleware(StartSession::class)->name('admin.teaching.import116.destroy-run');
        Route::get('/admin/teaching/course_works/{course_work}/ai-export', [CourseWorkController::class, 'aiExport'])->name('teaching.course-works.ai-export');
        Route::get('/admin/teaching/course_works/{course_work}/groups-pdf', [CourseWorkController::class, 'groupsPdf'])->name('teaching.course-works.groups-pdf');
        Route::get('/admin/teaching/course_works/{course_work}/email-preparation-preview', [CourseWorkController::class, 'emailPreparationPreview'])->name('teaching.course-works.email-preparation-preview');
        Route::post('/admin/teaching/course_works/{course_work}/postmark-test/preview', [ConnectionStatusController::class, 'prepareWorkPostmarkTest'])
            ->middleware([StartSession::class, 'throttle:10,1'])->name('teaching.course-works.postmark-test.preview');
        Route::post('/admin/teaching/course_works/{course_work}/postmark-test/send', [ConnectionStatusController::class, 'sendWorkPostmarkTest'])
            ->middleware([StartSession::class, 'throttle:5,1'])->name('teaching.course-works.postmark-test.send');
        Route::get('/admin/teaching/course_works/test-options', [CourseWorkController::class, 'testOptions'])->name('teaching.course-works.test-options');
        Route::post('/admin/teaching/course_works/module-preview', [CourseWorkController::class, 'previewCreationModule'])
            ->middleware('throttle:20,1')->name('teaching.course-works.module-preview');
        Route::get('/admin/teaching/course_works/{course_work}/exercise-options', [CourseWorkController::class, 'exerciseOptions'])->name('teaching.course-works.exercise-options');
        Route::post('/admin/teaching/course_works/{course_work}/prepare-exercise', [CourseWorkController::class, 'prepareExercise'])->middleware('throttle:10,1')->name('teaching.course-works.prepare-exercise');
        Route::post('/admin/teaching/course_works/{course_work}/store-exercise', [CourseWorkController::class, 'storeExercise'])->name('teaching.course-works.store-exercise');
        Route::get('/admin/teaching/course_works/{course_work}/exercise-run', [TeachingAssessmentRunController::class, 'show'])->name('teaching.course-works.exercise-run.show');
        Route::post('/admin/teaching/course_works/{course_work}/exercise-run', [TeachingAssessmentRunController::class, 'store'])->name('teaching.course-works.exercise-run.store');
        Route::delete('/admin/teaching/course_works/{course_work}/exercise', [WorkDropboxController::class, 'destroyExercise'])->name('teaching.course-works.exercise.destroy');
        Route::post('/admin/teaching/course_works/{course_work}/import-evaluations', [CourseWorkController::class, 'importEvaluations'])->name('teaching.course-works.import-evaluations');
        Route::post('/admin/teaching/course_works/{course_work}/import-folder', [CourseWorkController::class, 'importFolder'])->name('teaching.course-works.import-folder');
        Route::post('/admin/teaching/course_works/{course_work}/import-json', [CourseWorkController::class, 'importJson'])->name('teaching.course-works.import-json');
        Route::get('/admin/teaching/course_works/{course_work}/student-distribution-preview', [CourseWorkController::class, 'studentDistributionPreview'])->name('teaching.work-student-distribution-preview');
        Route::put('/admin/teaching/course_works/{course_work}/provision-method', [WorkSubmissionController::class, 'updateProvisionMethod'])->name('teaching.work-provision-method.update');
        Route::put('/admin/teaching/course_works/{course_work}/submission-method', [WorkSubmissionController::class, 'update'])->name('teaching.work-submission-method.update');
        Route::get('/admin/teaching/course_works/{course_work}/submission-reopening', [WorkSubmissionController::class, 'reopeningOptions'])->name('teaching.work-submissions.reopening-options');
        Route::post('/admin/teaching/course_works/{course_work}/submission-reopening', [WorkSubmissionController::class, 'reopen'])->middleware('throttle:20,1')->name('teaching.work-submissions.reopen');
        Route::post('/admin/teaching/course_works/{course_work}/submissions/copy', [WorkSubmissionController::class, 'preparePortalCopy'])->name('teaching.work-submissions.copy.prepare');
        Route::post('/admin/teaching/course_works/{course_work}/submissions/copy/file', [WorkSubmissionController::class, 'copyPortalFile'])->name('teaching.work-submissions.copy.file');
        Route::get('/admin/teaching/course_works/{course_work}/submissions/{fileId}', [WorkSubmissionController::class, 'download'])->whereUuid('fileId')->name('teaching.work-submissions.download');
        Route::post('/admin/teaching/course_works/{course_work}/student-distribution', [CourseWorkController::class, 'studentDistribution'])->name('teaching.work-student-distribution');
        Route::get('/admin/teaching/course_works/{course_work}/student-distribution/files/{fileId}', [CourseWorkController::class, 'downloadStudentTaskFile'])
            ->name('teaching.work-student-distribution.files.download');
        Route::post('/admin/teaching/course_works/{course_work}/student-distribution/test-action', [CourseWorkController::class, 'studentDistributionTestAction'])->name('teaching.work-student-distribution.test-action');
        Route::delete('/admin/teaching/course_works/{course_work}/student-distribution/preparation', [CourseWorkController::class, 'deleteStudentDistributionPreparation'])->name('teaching.work-student-distribution-preparation.delete');
        Route::patch('/admin/teaching/course_works/{course_work}/grade-visibility', [WorkGradeVisibilityController::class, 'update'])->name('teaching.work-results.visibility');
        Route::put('/admin/teaching/course_works/{course_work}/grade-notice', [WorkGradeVisibilityController::class, 'notice'])->name('teaching.work-results.notice');
        Route::prefix('/admin/teaching/course_works/{course_work}/assignment-mail')->name('teaching.work-assignment-mail.')->group(function (): void {
            Route::get('/', [WorkAssignmentMailController::class, 'show'])->name('show');
            Route::get('/{batch}/attachments/{index}', [WorkAssignmentMailController::class, 'attachment'])
                ->whereUuid('batch')->whereNumber('index')->name('attachment');
            Route::post('/prepare', [WorkAssignmentMailController::class, 'prepare'])->middleware('throttle:12,1')->name('prepare');
            Route::post('/action', [WorkAssignmentMailController::class, 'act'])->middleware('throttle:30,1')->name('act');
        });
        Route::prefix('/admin/teaching/course_works/{course_work}/result-notifications')->name('teaching.work-results.')->group(function (): void {
            Route::get('/delivery-status', [WorkResultNotificationController::class, 'deliveryStatus'])->name('delivery-status');
            Route::post('/delivery-status', [WorkResultNotificationController::class, 'refreshPostmark'])->middleware('throttle:6,1,result-mail-status')->name('refresh-status');
            Route::get('/draft', [WorkResultNotificationController::class, 'draft'])->name('draft');
            Route::post('/preview', [WorkResultNotificationController::class, 'preview'])->name('preview');
            Route::post('/confirm', [WorkResultNotificationController::class, 'confirm'])->middleware('throttle:5,1,result-mail-confirm')->name('confirm');
            Route::post('/prepare', [WorkResultNotificationController::class, 'prepare'])->middleware('throttle:12,1,result-mail-prepare')->name('prepare');
            Route::post('/reconcile', [WorkResultNotificationController::class, 'reconcile'])->middleware('throttle:5,1,result-mail-reconcile')->name('reconcile');
            Route::post('/send', [WorkResultNotificationController::class, 'send'])->middleware('throttle:5,1,result-mail-send')->name('send');
        });
        Route::prefix('/admin/teaching/course_works/{course_work}/dropbox')->name('teaching.work-dropbox.')->group(function (): void {
            Route::get('/', [WorkDropboxController::class, 'show'])->name('show');
            Route::post('/refresh', [WorkDropboxController::class, 'refresh'])->name('refresh');
            Route::get('/refresh-progress/{progress_id}', [WorkDropboxController::class, 'refreshProgress'])->name('refresh-progress');
            Route::post('/connect', [WorkDropboxController::class, 'connect'])->middleware(StartSession::class)->name('connect');
            Route::get('/folders', [WorkDropboxController::class, 'folders'])->name('folders');
            Route::post('/folder', [WorkDropboxController::class, 'storeFolder'])->name('store-folder');
            Route::delete('/connection', [WorkDropboxController::class, 'disconnect'])->name('disconnect');
            Route::post('/import', [WorkDropboxController::class, 'import'])->name('import');
        });
        Route::post('/admin/teaching/course_works/{course_work}/import-dispatch', [CourseWorkController::class, 'importDispatch'])->name('teaching.course-works.import-dispatch');
        Route::get('/admin/teaching/course_works/{course_work}/dispatch/{sha256}', [CourseWorkController::class, 'downloadDispatch'])->name('teaching.course-works.download-dispatch');
        Route::get('/admin/teaching/course_works/{course_work}/evaluations/{sha256}', [CourseWorkController::class, 'downloadEvaluation'])->name('teaching.course-works.download-evaluation');
        Route::apiResource('/admin/teaching/course_works', CourseWorkController::class);
        Route::get('/admin/teaching/courses/{course}/evaluations', [CourseEvaluationController::class, 'show'])->name('admin.teaching.courses.evaluations');
        Route::get('/admin/teaching/course_student_entry_notification_recipients', [CourseStudentEntryNotificationController::class, 'preview']);
        Route::get('/admin/teaching/course_student_entries/{courseStudentEntry}/notifications', [CourseStudentEntryNotificationController::class, 'index']);
        Route::post('/admin/teaching/course_student_entries/{courseStudentEntry}/notifications', [CourseStudentEntryNotificationController::class, 'store']);
        Route::patch('/admin/teaching/course_student_entries/{courseStudentEntry}/notifications/{notification}', [CourseStudentEntryNotificationController::class, 'update']);
        Route::post('/admin/teaching/warning-orders/preview', [WarningReportOrderController::class, 'preview']);
        Route::post('/admin/teaching/warning-orders', [WarningReportOrderController::class, 'store']);
        Route::post('/admin/teaching/course_student_entries/{course_student_entry}/transfer', [App\Http\Controllers\Admin\Teaching\CourseStudentEntryController::class, 'transfer']);
        Route::get('/admin/teaching/course_student_entries/{course_student_entry}/sokrates-pdf/status', [App\Http\Controllers\Admin\Teaching\CourseStudentEntryController::class, 'sokratesPdfStatus'])
            ->name('teaching.course-student-entries.sokrates-pdf-status');
        Route::apiResource('/admin/teaching/course_student_entries', App\Http\Controllers\Admin\Teaching\CourseStudentEntryController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::apiResource('/admin/teaching/course_student_category_evaluations', CourseStudentCategoryEvaluationController::class)->only(['index', 'store']);
        Route::post('/admin/teaching/course_behaviour_entries/{course_behaviour_entry}/transfer', [CourseBehaviourEntryController::class, 'transfer']);
        Route::apiResource('/admin/teaching/course_behaviour_entries', CourseBehaviourEntryController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::get('/admin/teaching/courses/{course}/students/{courseStudent}/special-information', [CourseStudentSpecialInformationController::class, 'show']);
        Route::put('/admin/teaching/courses/{course}/students/{courseStudent}/special-information', [CourseStudentSpecialInformationController::class, 'update']);
        Route::patch('/admin/teaching/courses/{course}/students/{courseStudent}/grades', [TeachingCourseController::class, 'updateStudentGrades']);
        Route::get('/admin/teaching/courses/{course}/students/{courseStudent}/files', [CourseStudentFileController::class, 'index'])
            ->name('teaching.course-student-files.index');
        Route::post('/admin/teaching/courses/{course}/students/{courseStudent}/files', [CourseStudentFileController::class, 'store'])
            ->middleware('throttle:30,1')->name('teaching.course-student-files.store');
        Route::get('/admin/teaching/courses/{course}/students/{courseStudent}/files/{documentId}', [CourseStudentFileController::class, 'download'])
            ->whereUuid('documentId')->name('teaching.course-student-files.download');
        Route::get('/admin/teaching/courses/{course}/students/{courseStudent}/warnings/{folder}', [CourseStudentFileController::class, 'directWarnings'])
            ->whereIn('folder', TeachingStudentFiles::WarningFolders)->name('teaching.course-student-files.direct-warnings');
    });

    Route::middleware(['auth:sanctum', 'api-allowed:scope:materials_access', 'tool-licensed:Materialientool,auto,scope:materials_access'])->group(function () {
        Route::get('/admin/materials-v2/config', [MaterialV2ItemController::class, 'config']);
        Route::post('/admin/materials-v2/cloud-copy/preview', [MaterialV2CloudCopyController::class, 'preview']);
        Route::post('/admin/materials-v2/cloud-copy/apply', [MaterialV2CloudCopyController::class, 'apply']);
        Route::post('/admin/materials-v2/categories', [MaterialV2CategoryController::class, 'store']);
        Route::put('/admin/materials-v2/categories', [MaterialV2CategoryController::class, 'update']);
        Route::delete('/admin/materials-v2/categories', [MaterialV2CategoryController::class, 'destroy']);
        Route::get('/admin/materials-v2/items', [MaterialV2ItemController::class, 'index']);
        Route::post('/admin/materials-v2/items', [MaterialV2ItemController::class, 'store'])
            ->middleware(HandlePrecognitiveRequests::class);
        Route::post('/admin/materials-v2/link-preview', MaterialV2LinkPreviewController::class)
            ->middleware('throttle:20,1');
        Route::get('/admin/materials-v2/items/{materialV2Item}', [MaterialV2ItemController::class, 'show']);
        Route::patch('/admin/materials-v2/items/{materialV2Item}/todo', [MaterialV2ItemController::class, 'updateTodo']);
        Route::put('/admin/materials-v2/items/{materialV2Item}', [MaterialV2ItemController::class, 'update'])
            ->middleware(HandlePrecognitiveRequests::class);
        Route::delete('/admin/materials-v2/items/{materialV2Item}', [MaterialV2ItemController::class, 'destroy']);
        Route::post('/admin/materials-v2/items/{materialV2Item}/attachments', [MaterialV2ItemController::class, 'storeAttachments']);
        Route::post('/admin/materials-v2/items/{materialV2Item}/retry-processing', [MaterialV2ItemController::class, 'retryProcessing']);
        Route::post('/admin/materials-v2/items/{materialV2Item}/recalculate-automatic-tags', [MaterialV2ItemController::class, 'recalculateAutomaticTags']);
        Route::delete('/admin/materials-v2/items/{materialV2Item}/automatic-tags', [MaterialV2ItemController::class, 'destroyAutomaticTag']);
        Route::post('/admin/materials-v2/items/{materialV2Item}/automatic-tags/convert', [MaterialV2ItemController::class, 'convertAutomaticTag']);
        Route::get('/admin/materials-v2/attachments/{materialV2Attachment}/preview', [MaterialV2ItemController::class, 'previewAttachment']);
        Route::get('/admin/materials-v2/attachments/{materialV2Attachment}/download', [MaterialV2ItemController::class, 'downloadAttachment']);
        Route::delete('/admin/materials-v2/attachments/{materialV2Attachment}', [MaterialV2ItemController::class, 'destroyAttachment']);
    });

    Route::get('/admin/materials/storage-audit', [MaterialStorageAuditController::class, 'show'])->middleware(['auth:sanctum']);
    Route::post('/admin/materials/storage-audit/start', [MaterialStorageAuditController::class, 'startAudit'])->middleware(['auth:sanctum']);
    Route::get('/admin/materials/storage-audit/operations/{operationId}', [MaterialStorageAuditController::class, 'auditStatus'])->middleware(['auth:sanctum']);
    Route::post('/admin/materials/storage-audit/purge', [MaterialStorageAuditController::class, 'purge'])->middleware(['auth:sanctum']);
    Route::post('/admin/materials/storage-audit/sync-local', [MaterialStorageAuditController::class, 'syncLocal'])->middleware(['auth:sanctum']);
    Route::get('/admin/materials/storage-audit/sync-operations/{operationId}', [MaterialStorageAuditController::class, 'syncStatus'])->middleware(['auth:sanctum']);
    Route::delete('/admin/materials/storage-audit/database-only-materials', [MaterialStorageAuditController::class, 'destroyDatabaseOnlyMaterials'])->middleware(['auth:sanctum']);
    Route::delete('/admin/materials/storage-audit/database-only-attachments/{attachmentId}', [MaterialStorageAuditController::class, 'destroyDatabaseOnlyAttachment'])->middleware(['auth:sanctum']);
    Route::get('/admin/materials/attachments/{material_card_attachment}/word-document.docx', [MaterialController::class, 'openAttachmentInWord'])
        ->middleware('signed')
        ->name('admin.materials.attachments.openInWord');

    /* SANCTUM - admin, materials_admin, materials_moderator */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:materials_access', 'tool-licensed:Materialientool,auto,scope:materials_access'])->group(function () {
        Route::get('/admin/materials/config', [MaterialController::class, 'config']);
        Route::post('/admin/materials/workspaces', [MaterialWorkspaceController::class, 'store']);
        Route::put('/admin/materials/workspaces/{material_workspace}', [MaterialWorkspaceController::class, 'update']);
        Route::delete('/admin/materials/workspaces/{material_workspace}', [MaterialWorkspaceController::class, 'destroy']);
        Route::post('/admin/materials/subjects', [MaterialClassificationController::class, 'storeSubject']);
        Route::put('/admin/materials/subjects/{material_subject}', [MaterialClassificationController::class, 'updateSubject']);
        Route::delete('/admin/materials/subjects/{material_subject}', [MaterialClassificationController::class, 'destroySubject']);
        Route::post('/admin/materials/subjects/{material_subject}/move', [MaterialClassificationController::class, 'moveSubject']);
        Route::post('/admin/materials/subjects/{material_subject}/convert-to-topic', [MaterialClassificationController::class, 'convertSubjectToTopic']);
        Route::post('/admin/materials/topics', [MaterialClassificationController::class, 'storeTopic']);
        Route::put('/admin/materials/topics/{material_topic}', [MaterialClassificationController::class, 'updateTopic']);
        Route::delete('/admin/materials/topics/{material_topic}', [MaterialClassificationController::class, 'destroyTopic']);
        Route::post('/admin/materials/topics/{material_topic}/move', [MaterialClassificationController::class, 'moveTopic']);
        Route::post('/admin/materials/topics/{material_topic}/unlink', [MaterialController::class, 'unlinkTopic']);
        Route::post('/admin/materials/topics/{material_topic}/move-to-subject', [MaterialClassificationController::class, 'moveTopicToSubject']);
        Route::post('/admin/materials/topics/{material_topic}/convert-to-subject', [MaterialClassificationController::class, 'convertTopicToSubject']);
        Route::post('/admin/materials/topics/{material_topic}/convert-to-unit', [MaterialClassificationController::class, 'convertTopicToUnit']);
        Route::post('/admin/materials/units', [MaterialClassificationController::class, 'storeUnit']);
        Route::put('/admin/materials/units/{material_unit}', [MaterialClassificationController::class, 'updateUnit']);
        Route::delete('/admin/materials/units/{material_unit}', [MaterialClassificationController::class, 'destroyUnit']);
        Route::post('/admin/materials/units/{material_unit}/move', [MaterialClassificationController::class, 'moveUnit']);
        Route::post('/admin/materials/units/{material_unit}/move-to-topic', [MaterialClassificationController::class, 'moveUnitToTopic']);
        Route::post('/admin/materials/units/{material_unit}/convert-to-topic', [MaterialClassificationController::class, 'convertUnitToTopic']);
        Route::post('/admin/materials/units/{material_unit}/unlink', [MaterialController::class, 'unlinkUnit']);
        Route::put('/admin/materials/user-settings', [MaterialUserSettingsController::class, 'update']);
        Route::get('/admin/materials/cards', [MaterialController::class, 'index']);
        Route::post('/admin/materials/cards', [MaterialController::class, 'store']);
        Route::post('/admin/materials/cards/quick_store', [MaterialController::class, 'quickStore']);
        Route::get('/admin/materials/cards/deleted-restore-list', [MaterialController::class, 'deletedRestoreList']);
        Route::get('/admin/materials/deleted-restore-list', [MaterialController::class, 'deletedWorkspaceRestoreList']);
        Route::get('/admin/materials/cards/last-deleted-restore-info', [MaterialController::class, 'lastDeletedRestoreInfo']);
        Route::post('/admin/materials/cards/restore-last-deleted', [MaterialController::class, 'restoreLastDeleted']);
        Route::post('/admin/materials/cards/restore-deleted/{card_id}', [MaterialController::class, 'restoreDeletedById'])->whereNumber('card_id');
        Route::post('/admin/materials/restore-deleted', [MaterialController::class, 'restoreDeletedWorkspaceItem']);
        Route::delete('/admin/materials/cards/deleted/{card_id}', [MaterialController::class, 'purgeDeletedById'])->whereNumber('card_id');
        Route::delete('/admin/materials/deleted', [MaterialController::class, 'purgeDeletedWorkspaceItem']);
        Route::get('/admin/materials/cards/{material_card}', [MaterialController::class, 'show']);
        Route::put('/admin/materials/cards/{material_card}', [MaterialController::class, 'update']);
        Route::post('/admin/materials/cards/{material_card}/unlink', [MaterialController::class, 'unlink']);
        Route::delete('/admin/materials/cards/{material_card}', [MaterialController::class, 'destroy']);
        Route::post('/admin/materials/cards/{material_card}/attachments/link', [MaterialController::class, 'storeLinkAttachment']);
        Route::post('/admin/materials/cards/{material_card}/attachments/image-url', [MaterialController::class, 'storeRemoteImageAttachment']);
        Route::post('/admin/materials/cards/{material_card}/attachments/file', [MaterialController::class, 'storeFileAttachment']);
        Route::post('/admin/materials/cards/{material_card}/attachments/file-temp', [MaterialController::class, 'storeTempFileAttachment']);
        Route::post('/admin/materials/attachments/{material_card_attachment}/file', [MaterialController::class, 'replaceFileAttachment']);
        Route::patch('/admin/materials/attachments/{material_card_attachment}', [MaterialController::class, 'updateAttachment']);
        Route::get('/admin/materials/attachments/{material_card_attachment}/text-content', [MaterialController::class, 'textAttachmentContent']);
        Route::patch('/admin/materials/attachments/{material_card_attachment}/text-content', [MaterialController::class, 'updateTextAttachmentContent']);
        Route::delete('/admin/materials/attachments/{material_card_attachment}', [MaterialController::class, 'destroyAttachment']);
        Route::get('/admin/materials/attachments/{material_card_attachment}/preview', [MaterialController::class, 'previewAttachment']);
        Route::get('/admin/materials/attachments/{material_card_attachment}/download', [MaterialController::class, 'downloadAttachment']);
        Route::get('/admin/materials/attachments/{material_card_attachment}/download-docx', [MaterialController::class, 'downloadAttachmentDocx']);
        Route::get('/admin/materials/attachments/{material_card_attachment}/word-desktop-url', [MaterialController::class, 'wordDesktopUrl']);
        Route::get('/admin/materials/shares', [MaterialShareController::class, 'index']);
        Route::patch('/admin/materials/shares/{material_share_rule}', [MaterialShareController::class, 'updateRule']);
        Route::post('/admin/materials/shares/targets', [MaterialShareController::class, 'storeTarget']);
        Route::patch('/admin/materials/shares/targets/{material_share_target}', [MaterialShareController::class, 'updateTarget']);
        Route::delete('/admin/materials/shares/targets/{material_share_target}', [MaterialShareController::class, 'destroyTarget']);
        Route::get('/admin/materials/shares/lookup-users', [MaterialShareLookupController::class, 'users']);
        Route::get('/admin/materials/shares/lookup-groups', [MaterialShareController::class, 'lookupGroups']);
        Route::get('/admin/materials/shares/lookup-group-members', [MaterialShareController::class, 'lookupGroupMembers']);
        Route::get('/admin/materials/shares/lookup-schools', [MaterialShareLookupController::class, 'schools']);
        Route::post('/admin/materials/shares/external-consent', [MaterialShareLookupController::class, 'issueExternalConsent'])->middleware('throttle:6,1');
        Route::post('/admin/materials/shares/lookup-external-user', [MaterialShareLookupController::class, 'externalUser'])->middleware('throttle:20,1');
        Route::get('/admin/materials/shares/inbox-users', [MaterialShareController::class, 'inboxUsers']);
        Route::get('/admin/materials/shares/inbox/material-attachments', [MaterialShareController::class, 'inboxMaterialAttachments']);
        Route::get('/admin/materials/shares/inbox/material-detail', [MaterialShareController::class, 'inboxMaterialDetail']);
        Route::put('/admin/materials/shares/inbox/material-detail', [MaterialShareController::class, 'updateInboxMaterialDetail']);
        Route::delete('/admin/materials/shares/inbox/material-detail', [MaterialShareController::class, 'destroyInboxMaterialDetail']);
        Route::post('/admin/materials/shares/inbox/subjects', [MaterialShareController::class, 'storeInboxSubject']);
        Route::post('/admin/materials/shares/inbox/topics', [MaterialShareController::class, 'storeInboxTopic']);
        Route::post('/admin/materials/shares/inbox/units', [MaterialShareController::class, 'storeInboxUnit']);
        Route::post('/admin/materials/shares/inbox/subjects/{material_subject}/move', [MaterialShareController::class, 'moveInboxSubject']);
        Route::post('/admin/materials/shares/inbox/topics/{material_topic}/move', [MaterialShareController::class, 'moveInboxTopic']);
        Route::post('/admin/materials/shares/inbox/units/{material_unit}/move', [MaterialShareController::class, 'moveInboxUnit']);
        Route::post('/admin/materials/shares/inbox/workspaces/{material_share_rule}/insert-tree', [MaterialShareController::class, 'insertInboxWorkspaceTree']);
        Route::post('/admin/materials/shares/inbox/subjects/{material_subject}/insert-tree', [MaterialShareController::class, 'insertInboxSubjectTree']);
        Route::post('/admin/materials/shares/inbox/topics/{material_topic}/insert-tree', [MaterialShareController::class, 'insertInboxTopicTree']);
        Route::post('/admin/materials/shares/inbox/units/{material_unit}/insert-tree', [MaterialShareController::class, 'insertInboxUnitTree']);
        Route::get('/admin/materials/shares/inbox/import-operations/{operationId}', [MaterialShareController::class, 'inboxInsertOperationStatus']);
        Route::put('/admin/materials/shares/inbox/subjects/{material_subject}', [MaterialShareController::class, 'updateInboxSubject']);
        Route::put('/admin/materials/shares/inbox/topics/{material_topic}', [MaterialShareController::class, 'updateInboxTopic']);
        Route::put('/admin/materials/shares/inbox/units/{material_unit}', [MaterialShareController::class, 'updateInboxUnit']);
        Route::post('/admin/materials/shares/inbox/subjects/{material_subject}/materials', [MaterialShareController::class, 'storeInboxSubjectMaterial']);
        Route::post('/admin/materials/shares/inbox/topics/{material_topic}/materials', [MaterialShareController::class, 'storeInboxTopicMaterial']);
        Route::post('/admin/materials/shares/inbox/units/{material_unit}/materials', [MaterialShareController::class, 'storeInboxUnitMaterial']);
        Route::delete('/admin/materials/shares/inbox/subjects/{material_subject}', [MaterialShareController::class, 'destroyInboxSubject']);
        Route::delete('/admin/materials/shares/inbox/topics/{material_topic}', [MaterialShareController::class, 'destroyInboxTopic']);
        Route::delete('/admin/materials/shares/inbox/units/{material_unit}', [MaterialShareController::class, 'destroyInboxUnit']);
        Route::get('/admin/materials/shares/inbox/deleted-restore-list', [MaterialShareController::class, 'deletedInboxRestoreList']);
        Route::post('/admin/materials/shares/inbox/restore-deleted', [MaterialShareController::class, 'restoreDeletedInboxItem']);
        Route::delete('/admin/materials/shares/inbox/deleted', [MaterialShareController::class, 'purgeDeletedInboxItem']);
        Route::post('/admin/materials/shares/inbox/material-attachments/link', [MaterialShareController::class, 'storeInboxLinkAttachment']);
        Route::post('/admin/materials/shares/inbox/material-attachments/image-url', [MaterialShareController::class, 'storeInboxRemoteImageAttachment']);
        Route::post('/admin/materials/shares/inbox/material-attachments/file', [MaterialShareController::class, 'storeInboxFileAttachment']);
        Route::post('/admin/materials/shares/inbox/material-attachments/file-temp', [MaterialShareController::class, 'storeInboxTempFileAttachment']);
        Route::patch('/admin/materials/shares/inbox/material-attachments/{material_card_attachment}', [MaterialShareController::class, 'updateInboxAttachment']);
        Route::delete('/admin/materials/shares/inbox/material-attachments/{material_card_attachment}', [MaterialShareController::class, 'destroyInboxAttachment']);
        Route::get('/admin/materials/shares/inbox/material-attachments/{material_card_attachment}/text-content', [MaterialShareController::class, 'inboxTextAttachmentContent']);
        Route::patch('/admin/materials/shares/inbox/material-attachments/{material_card_attachment}/text-content', [MaterialShareController::class, 'updateInboxTextAttachmentContent']);
        Route::post('/admin/materials/shares/inbox/archive', [MaterialShareController::class, 'archiveInboxRule']);
        Route::post('/admin/materials/shares/inbox/unarchive', [MaterialShareController::class, 'unarchiveInboxRule']);
        Route::post('/admin/materials/shares/inbox/material-original-copy', [MaterialShareController::class, 'copyInboxMaterialAsOriginal']);
        Route::post('/admin/materials/shares/inbox/material-insert', [MaterialShareController::class, 'insertInboxMaterial']);
        Route::post('/admin/materials/uploads/chunk', [MaterialChunkUploadController::class, 'upload'])
            ->middleware('throttle:uploads');
        Route::patch('/admin/materials/uploads/chunk', [MaterialChunkUploadController::class, 'uploadNext'])
            ->middleware('throttle:uploads');
        Route::delete('/admin/materials/uploads/chunk/{upload_id}', [MaterialChunkUploadController::class, 'destroy']);
    });

    /* SANCTUM - admin, materials_admin, materials_moderator */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:materials_access', 'tool-licensed:Materialientool,auto,scope:materials_access'])->group(function () {
        Route::get('/admin/materials/types', [MaterialTypeController::class, 'index']);
        Route::post('/admin/materials/types', [MaterialTypeController::class, 'store']);
        Route::put('/admin/materials/types/{material_type}', [MaterialTypeController::class, 'update']);
        Route::delete('/admin/materials/types/{material_type}', [MaterialTypeController::class, 'destroy']);
    });

    /* SANCTUM - admin */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:admin_access', 'tool-licensed:Materialientool,auto,scope:admin_access'])->group(function () {
        Route::get('/admin/materials/statuses', [MaterialStatusController::class, 'index']);
        Route::post('/admin/materials/statuses', [MaterialStatusController::class, 'store']);
        Route::put('/admin/materials/statuses/{material_status}', [MaterialStatusController::class, 'update']);
        Route::delete('/admin/materials/statuses/{material_status}', [MaterialStatusController::class, 'destroy']);
        Route::put('/admin/materials/file-settings', [MaterialFileSettingsController::class, 'update']);
    });

    /* SANCTUM - schoolyear selectors */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:schoolyear_access'])->group(function () {
        Route::apiResource('/admin/schoolyears', SchoolyearController::class)->only(['index']);
        Route::post('/admin/schoolyears/set_active', [SchoolyearController::class, 'setActiveSchoolyear']);
    });

    /* SANCTUM - admin, register_admin, teaching_admin, materials_admin, materials_moderator, teacher */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:staff_admin_access'])->group(function () {

        // Roles
        Route::get('/admin/roles/load_roles', [RoleController::class, 'loadRoles']);

        // licences
        Route::apiResource('/admin/licences', LicenceController::class);
        Route::post('/admin/licences/load_licences', [LicenceController::class, 'loadLicences']);
        Route::post('/admin/licences/delete_licences', [LicenceController::class, 'deleteLicences']);
        Route::put('/admin/licences/{licence}/save_licence_model', [LicenceController::class, 'saveLicenceModel']);

        // schools
        Route::apiResource('/admin/schools', SchoolController::class);
        Route::post('/admin/schools_upload/uploadLogo', [SchoolController::class, 'uploadLogo'])
            ->middleware('throttle:uploads');
        Route::patch('/admin/schools_upload/uploadLogo', [SchoolController::class, 'uploadLogoNext'])
            ->middleware('throttle:uploads');
        Route::post('/admin/schools/lifecycle-preview', [SchoolController::class, 'previewSchoolLifecycle'])
            ->name('schools.lifecycle-preview');
        Route::post('/admin/schools/delete_schools', [SchoolController::class, 'deleteSchools']);
        Route::post('/admin/schools/load_switchable_schools', [SchoolController::class, 'loadSwitchableSchools']);
        Route::post('/admin/schools/search_switch_users', [SchoolController::class, 'searchSwitchUsers']);
        Route::post('/admin/schools/switch_school', [SchoolController::class, 'switchSchool'])->middleware(StartSession::class);
        Route::post('/admin/schools/add_licence', [SchoolController::class, 'addLicence']);
        Route::post('/admin/schools/delete_licence', [SchoolController::class, 'deleteLicence']);
        Route::put('/admin/school_licences/{school_licence}/save_school', [SchoolController::class, 'saveSchoolLicenceSchool']);
        Route::put('/admin/school_licences/{school_licence}/save_licence_model', [SchoolController::class, 'saveSchoolLicenceModel']);
        Route::get('/admin/school_licences/{school_licence}/users', [SchoolController::class, 'loadSchoolLicenceUsers']);
        Route::get('/admin/school_licences/{school_licence}/users/{user}/roles', [SchoolController::class, 'loadSchoolLicenceUserRoles']);
        Route::put('/admin/school_licences/{school_licence}/users/{user}/roles', [SchoolController::class, 'saveSchoolLicenceUserRoles']);
        Route::put('/admin/school_licences/{school_licence}/users/{user}/spatie_roles', [SchoolController::class, 'saveSchoolLicenceUserSpatieRoles']);
        Route::post('/admin/school_licences/{school_licence}/activate_user_licence', [SchoolController::class, 'activateCurrentUserLicence']);
        Route::post('/admin/school_licences/{school_licence}/renew_user_licence', [SchoolController::class, 'renewCurrentUserLicence']);
        Route::post('/admin/school_licences/{school_licence}/deactivate_user_licence', [SchoolController::class, 'deactivateCurrentUserLicence']);
        Route::post('/admin/schools/add_admin', [SchoolController::class, 'addAdmin']);
        Route::post('/admin/schools/delete_admin', [SchoolController::class, 'deleteAdmin']);

        // schoolyears
        Route::apiResource('/admin/schoolyears', SchoolyearController::class)->except(['index']);
        Route::get('/admin/schoolyears_paginate', [SchoolyearController::class, 'indexPaginate']);
        Route::post('/admin/schoolyears/delete-preview', [SchoolyearController::class, 'previewDeletion']);
        Route::post('/admin/schoolyears/delete', [SchoolyearController::class, 'destroySelection']);

        // registers
        Route::apiResource('/admin/registers', App\Http\Controllers\Admin\RegisterController::class)->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/registers/set_active', [App\Http\Controllers\Admin\RegisterController::class, 'setActiveRegister'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/registers/get_active', [App\Http\Controllers\Admin\RegisterController::class, 'getActiveRegisters'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/registers/toggle', [App\Http\Controllers\Admin\RegisterController::class, 'toggleRegister'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/registers/print_excel', [RegisterPrintController::class, 'printExcel'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/registers/print_supervisor', [RegisterPrintController::class, 'printSupervisor'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/registers/print_date', [RegisterPrintController::class, 'printDate'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');

        // register_dates
        Route::apiResource('/admin/register_dates', RegisterDateController::class)->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/register_dates/create_dates', [RegisterDateController::class, 'createDates'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/register_dates/load_days', [RegisterDateController::class, 'loadDays'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/register_dates/filter_register_dates', [RegisterDateController::class, 'filterRegisterDates'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/register_dates/lock_register_dates', [RegisterDateController::class, 'lockRegisterDates'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/register_dates/unlock_register_dates', [RegisterDateController::class, 'unlockRegisterDates'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/register_dates/delete_register_dates', [RegisterDateController::class, 'deleteRegisterDates'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');

        // register_date_bookings
        Route::apiResource('/admin/register_date_bookings', RegisterDateBookingController::class)->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/register_date_bookings/get_user_with_email', [RegisterDateBookingController::class, 'getUserWithEmail'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/register_date_bookings/update_or_create_user', [RegisterDateBookingController::class, 'updateOrCreateUser'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
        Route::post('/admin/register_date_bookings/delete_bookings', [RegisterDateBookingController::class, 'deleteBookings'])->middleware('tool-licensed:Anmeldetool,auto,scope:staff_admin_access');
    });

    /* SANCTUM - admin, register_admin, teaching_admin, materials_admin, materials_moderator, teacher, lunch_admin */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:admin_shell_access'])->group(function () {
        Route::post('/admin/schools/load_school_infos', [SchoolController::class, 'loadSchoolInfos']);
        Route::get('/admin/helpers/classes', [SchoolyearController::class, 'classes'])->middleware('can:use-class-speaker-election')->name('admin.helpers.classes');
    });

    /* SANCTUM - admin */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:admin_access'])->group(function () {

        // users
        Route::post('/admin/users/destroy_multiple', [UserController::class, 'destroyMultiple'])->middleware(StartSession::class);
        Route::post('/admin/users/send_verification_email', [UserController::class, 'sendVerificationEmail']);
        Route::post('/admin/users/confirm', [UserController::class, 'confirm']);
        Route::post('/admin/users/save_user_roles', [UserController::class, 'saveUserRoles'])->middleware(StartSession::class);

        // roles
        Route::apiResource('/admin/roles', SpaRoleController::class)->middleware(StartSession::class);
        Route::post('/admin/roles/destroy_multiple', [SpaRoleController::class, 'destroyMultiple'])->middleware(StartSession::class);
        Route::post('/admin/load_roles', [AdminController::class, 'loadRoles']);

        // users_with_roles
        Route::get('/admin/users_with_roles/roles', [UserWithRoleController::class, 'roles']);
        Route::post('/admin/users_with_roles/roles', [UserWithRoleController::class, 'saveUserRoles'])->middleware(StartSession::class);
        Route::apiResource('/admin/users_with_roles', UserWithRoleController::class)
            ->middlewareFor('update', StartSession::class)
            ->middlewareFor('destroy', StartSession::class)
            ->parameters(['users_with_roles' => 'user']);
    });

    /* SANCTUM - super_admin */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:super_admin_access'])->group(function () {
        Route::get('/admin/speicher/ovh-explorer', [OvhStorageExplorerController::class, 'index'])
            ->name('admin.ovh-storage-explorer.index');
        Route::get('/admin/speicher/ovh-explorer/download', [OvhStorageExplorerController::class, 'downloadFile'])
            ->name('admin.ovh-storage-explorer.download-file');
        Route::post('/admin/speicher/meine-daten/ordner', [OvhStorageExplorerController::class, 'createFolder'])
            ->name('admin.ovh-storage-explorer.create-folder');
        Route::patch('/admin/speicher/meine-daten/ordner', [OvhStorageExplorerController::class, 'renameFolder'])
            ->name('admin.ovh-storage-explorer.rename-folder');
        Route::post('/admin/speicher/meine-daten/ordner/loeschvorschau', [OvhStorageExplorerController::class, 'previewFolderDeletion'])
            ->name('admin.ovh-storage-explorer.preview-folder-deletion');
        Route::delete('/admin/speicher/meine-daten/ordner', [OvhStorageExplorerController::class, 'deleteFolder'])
            ->name('admin.ovh-storage-explorer.delete-folder');
        Route::post('/admin/speicher/meine-daten/dateien', [OvhStorageExplorerController::class, 'uploadFile'])
            ->name('admin.ovh-storage-explorer.upload-file');
        Route::patch('/admin/speicher/meine-daten/dateien', [OvhStorageExplorerController::class, 'renameFile'])
            ->name('admin.ovh-storage-explorer.rename-file');
        Route::post('/admin/speicher/meine-daten/dateien/loeschvorschau', [OvhStorageExplorerController::class, 'previewFileDeletion'])
            ->name('admin.ovh-storage-explorer.preview-file-deletion');
        Route::delete('/admin/speicher/meine-daten/dateien', [OvhStorageExplorerController::class, 'deleteFile'])
            ->name('admin.ovh-storage-explorer.delete-file');
        Route::post('/admin/speicher/meine-daten/uebertragen', [OvhStorageExplorerController::class, 'transferEntry'])
            ->name('admin.ovh-storage-explorer.transfer-entry');

        Route::prefix('/admin/speicher/ovh-test')->name('admin.ovh-storage-test.')
            ->withoutMiddleware('throttle:api')
            ->middleware('throttle:450,1,ovh-storage-test')
            ->controller(OvhStorageTestController::class)
            ->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('/inventory', 'inventory')->name('inventory');
                Route::get('/automatic', 'automaticOverview')->name('automatic-overview');
                Route::post('/automatic', 'startAutomatic')->name('start-automatic');
                Route::get('/automatic/{run}', 'automaticStatus')->whereUlid('run')->name('automatic-status');
                Route::post('/runs', 'start')->name('start');
                Route::get('/runs/{run}', 'files')->whereUlid('run')->name('files');
                Route::post('/runs/{run}/files', 'store')->whereUlid('run')->name('store');
                Route::get('/runs/{run}/files/{file}', 'download')->whereUlid('run')
                    ->where('file', '[A-Za-z0-9_-]{1,1400}')->name('download');
                Route::delete('/runs/{run}/files/{file}', 'destroy')->whereUlid('run')
                    ->where('file', '[A-Za-z0-9_-]{1,1400}')->name('destroy');
            });

        Route::post('/admin/schools/{school}/cloudways-sync/preview', [CloudwaysSchoolSynchronizationController::class, 'preview']);
        Route::post('/admin/schools/{school}/cloudways-sync', [CloudwaysSchoolSynchronizationController::class, 'store']);
        Route::get('/admin/get_log', [LogController::class, 'getLog']);
        Route::get('/admin/list_logs', [LogController::class, 'listLogs']);
        Route::delete('/admin/delete_log', [LogController::class, 'deleteLog']);
        Route::post('/admin/restart_queues', [LogController::class, 'restartQueues']);
        Route::get('/admin/impersonation/schools', [ImpersonationController::class, 'schools']);
        Route::get('/admin/impersonation/users', [ImpersonationController::class, 'users']);
        Route::post('/admin/impersonation/start', [ImpersonationController::class, 'start'])
            ->middleware([StartSession::class, RequireImpersonationMfa::class]);
    });

    /* SANCTUM - super_admin, admin */
    Route::middleware(['auth:sanctum', 'api-allowed:scope:admin_or_super_admin_access'])->group(function () {
        Route::get('/admin/aba/knowledge', [AbaKnowledgeQueryController::class, 'index']);
        Route::post('/admin/aba/knowledge/query', [AbaKnowledgeQueryController::class, 'query']);
    });
});

require __DIR__.'/windows-explorer-api.php';
