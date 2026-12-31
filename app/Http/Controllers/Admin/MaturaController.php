<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\MaturaSetupRequest;
use App\Http\Requests\MaturaActionRequest;
use App\Models\MaturaRoom;
use App\Models\MaturaSession;
use App\Models\MaturaStudent;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\Matura\MaturaAccessService;
use App\Services\Matura\MaturaAdditionalRoster;
use App\Services\Matura\MaturaDeskLayout;
use App\Services\Matura\MaturaReportService;
use App\Services\Matura\MaturaSeatAssignmentService;
use App\Services\Matura\MaturaSetupService;
use App\Services\Matura\MaturaWorkflowService;
use App\Services\SchoolToolModuleStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\PdfBuilder;

class MaturaController extends Controller
{
    public function __construct(
        private MaturaAccessService $access,
        private MaturaSetupService $setup,
        private MaturaWorkflowService $workflow,
        private MaturaReportService $reports,
        private MaturaAdditionalRoster $additionalRoster,
    ) {}

    public function index(Request $request, MaturaSeatAssignmentService $seats): JsonResponse
    {
        $user = $this->access->admin($request);
        if (! Schema::hasTable('matura_sessions')) {
            return response()->json(['ready' => false, 'sessions' => []]);
        }
        $data = $request->validate(['schoolyear_id' => ['required', 'integer']]);
        Schoolyear::query()->where('school_id', $user->school_id)->findOrFail($data['schoolyear_id']);

        $sessions = MaturaSession::query()->where('school_id', $user->school_id)
            ->where('schoolyear_id', $data['schoolyear_id'])
            ->when(! $user->hasAnyRole(['admin', 'super_admin']), fn ($query) => $query->where(fn ($query) => $query
                ->where('created_by', $user->id)->orWhereHas('accesses', fn ($access) => $access
                ->where('user_id', $user->id)->whereNull('revoked_at')->where('expires_at', '>', now()))))
            ->with([
                'latestSetupConfiguration:id,matura_session_id,details',
                'rooms' => fn ($rooms) => $rooms->select('id', 'matura_session_id', 'name', 'capacity')->withCount('students')->orderBy('name'),
            ])
            ->withCount('rooms', 'assignedStudents as students_count')->withExists('accesses')
            ->orderByDesc('exam_date')->orderByDesc('id')->get();

        $seatedStudents = $seats->seatedStudents($sessions, $user->school_id);
        $summaries = $sessions->map(function (MaturaSession $session) use ($user, $seatedStudents): array {
            $canManage = $this->access->canManage($session, $user);
            $configuration = $session->setupConfiguration();
            $selectedClasses = $configuration['selected_classes'];
            $summary = $session->makeHidden('accesses_exists')->attributesToArray() + [
                'can_manage' => $canManage,
                'selected_classes' => $selectedClasses,
                'exam_day' => $session->exam_date->toDateString(),
            ];
            if (! $canManage) {
                return $summary;
            }

            $students = $selectedClasses === [] ? [] : $this->setup->studentSelection($session, $user, $selectedClasses);
            $candidates = collect($this->setup->roomAssignmentStudents($session, $user, $students));
            $unassignedStudentsCount = $candidates->whereNull('student.matura_room_id')->count();
            $participants = $candidates->where('assignable', true)->pluck('student');
            $seatedCount = $participants->filter(fn (MaturaStudent $student): bool => isset($seatedStudents[$student->id]))->count();
            $studentsNeedingSeats = $session->students_count + $unassignedStudentsCount;
            $hasUncappedRoom = $session->rooms->contains(fn (MaturaRoom $room): bool => $room->capacity === null);

            return $summary + [
                'can_edit_metadata' => $session->status === 'draft' && ! $session->accesses_exists,
                'exam_start_time' => $configuration['exam_start_time'],
                'exam_end_time' => $configuration['exam_end_time'],
                'selected_students_count' => count($students['selected_student_ids'] ?? []) + count($students['selected_manual_student_ids'] ?? []),
                'available_students_count' => $students['available_students_count'] ?? 0,
                'unassigned_students_count' => $unassignedStudentsCount,
                'seated_students_count' => $seatedCount,
                'unseated_students_count' => $participants->count() - $seatedCount,
                'room_names' => $session->rooms->pluck('name')->all(),
                'room_occupancy' => $session->rooms->map(fn (MaturaRoom $room): array => [
                    'name' => $room->name,
                    'free_places' => $room->capacity === null ? null : max(0, $room->capacity - $room->students_count),
                ])->all(),
                'needs_rooms' => $session->rooms->isEmpty()
                    || (! $hasUncappedRoom && $session->rooms->sum('capacity') < $studentsNeedingSeats),
            ];
        });

        return response()->json(['ready' => true, 'can_plan' => $user->hasAnyRole(MaturaAccessService::PLANNER_ROLES), 'sessions' => $summaries]);
    }

    public function roster(Request $request): JsonResponse
    {
        $user = $this->access->planner($request);
        $data = $request->validate(['schoolyear_id' => ['required', 'integer']]);
        Schoolyear::query()->where('school_id', $user->school_id)->findOrFail($data['schoolyear_id']);

        return response()->json([
            'students' => $this->additionalRoster->imports($user->school_id, $data['schoolyear_id'], $user)
                ->orderBy('class')->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'class']),
            'supervisors' => User::query()->where('school_id', $user->school_id)->where('is_active', true)->with('roles')
                ->get(['id', 'first_name', 'last_name'])->filter(fn (User $user): bool => $user->hasAdminShellAccess())
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => trim($user->first_name.' '.$user->last_name)])->values(),
        ]);
    }

    public function store(MaturaSetupRequest $request): JsonResponse
    {
        $session = $this->setup->save($this->access->planner($request), $request->validated());

        return response()->json(['id' => $session->id], 201);
    }

    public function update(MaturaSetupRequest $request, MaturaSession $matura): JsonResponse
    {
        $this->setup->save($this->access->manager($request, $matura), $request->validated(), $matura);

        return response()->json(['id' => $matura->id]);
    }

    public function updateMetadata(Request $request, MaturaSession $matura): Response
    {
        $manager = $this->access->manager($request, $matura);
        $this->setup->updateMetadata($matura, $manager, $request->validate(MaturaSetupRequest::basicRules()));

        return response()->noContent();
    }

    public function classes(Request $request, MaturaSession $matura): JsonResponse
    {
        $viewer = $this->access->manager($request, $matura);

        return response()->json($this->setup->classSelection($matura, $viewer))->header('Cache-Control', 'no-store');
    }

    public function updateClasses(Request $request, MaturaSession $matura): JsonResponse
    {
        $manager = $this->access->manager($request, $matura);
        $data = $request->validate([
            'added_classes' => ['present', 'array', 'list', 'max:500'],
            'added_classes.*' => ['required', 'string', 'max:80', 'distinct'],
            'removed_classes' => ['present', 'array', 'list', 'max:500'],
            'removed_classes.*' => ['required', 'string', 'max:80', 'distinct'],
        ]);
        $selection = $this->setup->updateClasses($matura, $manager, $data['added_classes'], $data['removed_classes']);

        return response()->json(['id' => $matura->id] + $selection);
    }

    public function addAdditionalClass(Request $request, MaturaSession $matura): JsonResponse
    {
        $viewer = $this->access->rosterManager($request, $matura);
        $data = $request->validate(['name' => ['required', 'string', 'max:80', 'regex:/\S/u', 'not_regex:/\p{Cc}/u']]);
        $this->additionalRoster->addClass($matura, $data['name']);

        return response()->json($this->setup->classSelection($matura, $viewer), 201);
    }

    public function renameAdditionalClass(Request $request, MaturaSession $matura, int $class): JsonResponse
    {
        $viewer = $this->access->rosterManager($request, $matura);
        $data = $request->validate([
            'previous_name' => ['required', 'string', 'max:80'],
            'name' => ['required', 'string', 'max:80', 'regex:/\S/u', 'not_regex:/\p{Cc}/u'],
        ]);
        $this->additionalRoster->renameClass($matura, $class, $data['previous_name'], $data['name']);

        return response()->json($this->setup->classSelection($matura, $viewer))->header('Cache-Control', 'no-store');
    }

    public function archiveAdditionalClass(Request $request, MaturaSession $matura, int $class): JsonResponse
    {
        $viewer = $this->access->rosterManager($request, $matura);
        $data = $request->validate(['previous_name' => ['required', 'string', 'max:80']]);
        $this->additionalRoster->archiveClass($matura, $class, $data['previous_name']);

        return response()->json($this->setup->classSelection($matura, $viewer))->header('Cache-Control', 'no-store');
    }

    public function students(Request $request, MaturaSession $matura): JsonResponse
    {
        $viewer = $this->access->manager($request, $matura);

        return response()->json($this->setup->studentSelection($matura, $viewer))->header('Cache-Control', 'no-store');
    }

    public function updateStudents(Request $request, MaturaSession $matura): JsonResponse
    {
        $manager = $this->access->manager($request, $matura);
        $data = $request->validate([
            'added_student_ids' => ['present', 'array', 'list', 'max:5000'],
            'added_student_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'removed_student_ids' => ['present', 'array', 'list', 'max:5000'],
            'removed_student_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'added_manual_student_ids' => ['sometimes', 'array', 'list', 'max:5000'],
            'added_manual_student_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'removed_manual_student_ids' => ['sometimes', 'array', 'list', 'max:5000'],
            'removed_manual_student_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $this->setup->updateStudents($matura, $manager, array_map('intval', $data['added_student_ids']), array_map('intval', $data['removed_student_ids']),
            array_map('intval', $data['added_manual_student_ids'] ?? []), array_map('intval', $data['removed_manual_student_ids'] ?? []));

        return response()->json(['id' => $matura->id]);
    }

    public function additionalStudentOptions(Request $request, MaturaSession $matura): JsonResponse
    {
        $viewer = $this->access->manager($request, $matura);
        $data = $request->validate(['query' => ['required', 'string', 'min:2', 'max:80', 'regex:/\S/u']]);

        return response()->json($this->additionalRoster->importOptions($matura, $data['query'], $viewer))->header('Cache-Control', 'no-store');
    }

    public function storeAdditionalStudent(Request $request, MaturaSession $matura): JsonResponse
    {
        $viewer = $this->access->rosterManager($request, $matura);
        $this->additionalRoster->saveMember($matura, $this->additionalStudentData($request), $viewer);

        return response()->json($this->setup->studentSelection($matura, $viewer), 201)->header('Cache-Control', 'no-store');
    }

    public function updateAdditionalStudent(Request $request, MaturaSession $matura, int $member): JsonResponse
    {
        $viewer = $this->access->rosterManager($request, $matura);
        $this->additionalRoster->saveMember($matura, $this->additionalStudentData($request, updating: true), $viewer, $member);

        return response()->json($this->setup->studentSelection($matura, $viewer))->header('Cache-Control', 'no-store');
    }

    public function deleteAdditionalStudent(Request $request, MaturaSession $matura, int $member): JsonResponse
    {
        $viewer = $this->access->rosterManager($request, $matura);
        $this->additionalRoster->removeMember($matura, $member, $viewer);

        return response()->json($this->setup->studentSelection($matura, $viewer))->header('Cache-Control', 'no-store');
    }

    /** @return array{class_id: int, import116_id?: int, first_name?: string, last_name?: string, sex?: ?string} */
    private function additionalStudentData(Request $request, bool $updating = false): array
    {
        $name = ['sometimes', 'required', 'string', 'max:80', 'regex:/\S/u', 'not_regex:/\p{Cc}/u'];

        return $request->validate([
            'class_id' => ['required', 'integer', 'min:1'],
            'import116_id' => $updating ? ['prohibited'] : ['sometimes', 'required', 'integer', 'min:1', 'prohibits:first_name,last_name,sex'],
            'first_name' => $name,
            'last_name' => $name,
            'sex' => ['sometimes', 'nullable', Rule::in(['m', 'w', 'd'])],
        ]);
    }

    public function roomCatalog(Request $request, SchoolToolModuleStatusService $modules): JsonResponse
    {
        $planner = $this->access->planner($request);
        abort_unless(Schema::hasTable('matura_room_presets'), 503, 'Der Raumkatalog ist noch nicht verfügbar.');

        $showCapacity = $modules->versionFourFeatureEnabled('admin_design', $planner);

        $canManage = MaturaAccessService::hasSchoolRosterAccess($planner);

        return response()->json([
            'rooms' => $this->setup->roomCatalog($planner->school_id, $showCapacity, showDeskLayoutPreview: $canManage),
            'can_manage' => $canManage,
            ...($showCapacity ? ['max_room_capacity' => MaturaRoom::MAX_CAPACITY] : []),
        ])->header('Cache-Control', 'no-store');
    }

    public function storeCatalogRoom(Request $request, SchoolToolModuleStatusService $modules): JsonResponse
    {
        return $this->saveCatalogRoom($request, $modules, null);
    }

    public function updateCatalogRoom(Request $request, int $preset, SchoolToolModuleStatusService $modules): JsonResponse
    {
        return $this->saveCatalogRoom($request, $modules, $preset);
    }

    public function deleteCatalogRoom(Request $request, int $preset): Response
    {
        $this->setup->deleteCatalogRoom($this->access->roomCatalogManager($request), $preset);

        return response()->noContent();
    }

    public function catalogDeskLayout(Request $request, int $preset): JsonResponse
    {
        return $this->deskLayoutResponse(...$this->setup->catalogDeskLayout($this->access->roomCatalogManager($request), $preset));
    }

    public function updateCatalogDeskLayout(Request $request, int $preset): JsonResponse
    {
        $manager = $this->access->roomCatalogManager($request);
        $dimension = 'between:'.MaturaDeskLayout::MIN_DIMENSION.','.MaturaDeskLayout::MAX_DIMENSION;
        $index = 'between:0,'.(MaturaDeskLayout::MAX_DIMENSION - 1);
        $data = $request->validate([
            'revision' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'layout' => ['required', 'array:columns,rows,desks', 'required_array_keys:columns,rows,desks'],
            'layout.columns' => ['integer:strict', $dimension],
            'layout.rows' => ['integer:strict', $dimension],
            'layout.desks' => ['array', 'list', 'max:'.(MaturaDeskLayout::MAX_DIMENSION ** 2)],
            'layout.desks.*' => ['required', 'array:column,row,seats,orientation,usable_seats', 'required_array_keys:column,row,seats,orientation'],
            'layout.desks.*.column' => ['integer:strict', $index],
            'layout.desks.*.row' => ['integer:strict', $index],
            'layout.desks.*.seats' => ['integer:strict', 'between:1,2'],
            'layout.desks.*.orientation' => ['string', Rule::in(['horizontal', 'vertical'])],
            'layout.desks.*.usable_seats' => ['array', 'list', 'max:2'],
            'layout.desks.*.usable_seats.*' => ['integer:strict', 'between:1,2'],
        ]);
        MaturaDeskLayout::validatePositions($data['layout']);

        return $this->deskLayoutResponse(...$this->setup->saveCatalogDeskLayout($manager, $preset, $data['layout'], $data['revision']));
    }

    /** @param array<string, mixed> $layout */
    private function deskLayoutResponse(array $layout, ?int $capacity): JsonResponse
    {
        return response()->json([
            'layout' => $layout,
            'capacity' => $capacity,
            'desk_layout_preview' => MaturaDeskLayout::preview($layout, $capacity),
            'revision' => MaturaDeskLayout::revision($layout),
            'min_dimension' => MaturaDeskLayout::MIN_DIMENSION,
            'max_dimension' => MaturaDeskLayout::MAX_DIMENSION,
        ])->header('Cache-Control', 'no-store');
    }

    private function saveCatalogRoom(Request $request, SchoolToolModuleStatusService $modules, ?int $presetId): JsonResponse
    {
        $manager = $this->access->roomCatalogManager($request);
        $showCapacity = $modules->versionFourFeatureEnabled('admin_design', $manager);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'capacity' => $this->roomCapacityRules($showCapacity),
        ]);
        $room = $this->setup->saveCatalogRoom($manager, $data['name'], array_intersect_key($data, ['capacity' => true]), $presetId);

        return response()->json([
            'room' => $this->setup->catalogRoomData($room, $showCapacity, showDeskLayoutPreview: true),
        ], $presetId === null ? 201 : 200);
    }

    public function rooms(Request $request, MaturaSession $matura, SchoolToolModuleStatusService $modules): JsonResponse
    {
        $manager = $this->access->manager($request, $matura);

        return response()->json($this->setup->roomSelection($matura, $manager, $modules->versionFourFeatureEnabled('admin_design', $manager)))
            ->header('Cache-Control', 'no-store');
    }

    public function storeRoom(Request $request, MaturaSession $matura, SchoolToolModuleStatusService $modules): JsonResponse
    {
        $manager = $this->access->manager($request, $matura);
        $showCapacity = $modules->versionFourFeatureEnabled('admin_design', $manager);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'capacity' => $this->roomCapacityRules($showCapacity),
        ]);

        return response()->json($this->setup->saveRoom(
            $matura, $manager, $data['name'],
            capacity: array_intersect_key($data, ['capacity' => true]),
            showCapacity: $showCapacity,
        ), 201);
    }

    public function updateRoom(Request $request, MaturaSession $matura, int $room, SchoolToolModuleStatusService $modules): JsonResponse
    {
        $manager = $this->access->manager($request, $matura);
        $showCapacity = $modules->versionFourFeatureEnabled('admin_design', $manager);
        $data = $request->validate([
            'name' => ['required_without:manual_student_id', 'string', 'max:80'],
            'manual_student_id' => ['required_without:name', 'integer', 'min:1'],
            'capacity' => $this->roomCapacityRules($showCapacity),
        ]);

        return response()->json($this->setup->saveRoom(
            $matura, $manager, $data['name'] ?? null, $room,
            isset($data['manual_student_id']) ? (int) $data['manual_student_id'] : null,
            capacity: array_intersect_key($data, ['capacity' => true]),
            showCapacity: $showCapacity,
        ));
    }

    public function updateRoomSelection(Request $request, MaturaSession $matura, SchoolToolModuleStatusService $modules): JsonResponse
    {
        $manager = $this->access->manager($request, $matura);
        $data = $request->validate([
            'added_preset_ids' => ['present', 'array', 'list', 'max:40'],
            'added_preset_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'removed_room_ids' => ['present', 'array', 'list', 'max:40'],
            'removed_room_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        return response()->json($this->setup->updateRoomSelection(
            $matura, $manager, array_map('intval', $data['added_preset_ids']), array_map('intval', $data['removed_room_ids']),
            $modules->versionFourFeatureEnabled('admin_design', $manager),
        ));
    }

    public function deleteRoomPreset(Request $request, MaturaSession $matura, int $preset, SchoolToolModuleStatusService $modules): JsonResponse
    {
        $manager = $this->access->rosterManager($request, $matura);

        return response()->json($this->setup->deleteRoomPreset($matura, $manager, $preset, $modules->versionFourFeatureEnabled('admin_design', $manager)));
    }

    /** @return list<string> */
    private function roomCapacityRules(bool $showCapacity): array
    {
        return $showCapacity ? ['sometimes', 'nullable', 'integer:strict', 'between:1,'.MaturaRoom::MAX_CAPACITY] : ['missing'];
    }

    public function roomAssignments(Request $request, MaturaSession $matura): JsonResponse
    {
        $manager = $this->access->manager($request, $matura);

        return response()->json($this->setup->roomAssignments($matura, $manager))->header('Cache-Control', 'no-store');
    }

    public function updateRoomAssignments(Request $request, MaturaSession $matura): Response
    {
        $manager = $this->access->manager($request, $matura);
        $data = $request->validate([
            'changes' => ['required', 'array', 'list', 'max:5000'],
            'changes.*' => ['required', 'array:key,previous_room_id,room_id'],
            'changes.*.key' => ['required', 'string', 'regex:/^(import|additional|manual):[1-9][0-9]{0,18}$/D', 'distinct'],
            'changes.*.previous_room_id' => ['present', 'nullable', 'integer', 'min:1'],
            'changes.*.room_id' => ['present', 'nullable', 'integer', 'min:1'],
        ]);
        $this->setup->updateRoomAssignments($matura, $manager, $data['changes']);

        return response()->noContent();
    }

    public function seatAssignments(Request $request, MaturaSession $matura, MaturaSeatAssignmentService $seats): JsonResponse
    {
        $manager = $this->access->manager($request, $matura);

        return response()->json($seats->show($matura, $manager))->header('Cache-Control', 'no-store');
    }

    public function updateSeatAssignments(Request $request, MaturaSession $matura, MaturaSeatAssignmentService $seats): Response
    {
        $manager = $this->access->manager($request, $matura);
        $data = $request->validate([
            'changes' => ['required', 'array', 'list'],
            'changes.*' => ['required', 'array:room_id,revision,seats', 'required_array_keys:room_id,revision,seats'],
            'changes.*.room_id' => ['required', 'integer:strict', 'min:1', 'distinct'],
            'changes.*.revision' => ['required', 'string', 'size:64'],
            'changes.*.seats' => ['present', 'array', 'list', 'max:'.(MaturaDeskLayout::MAX_DIMENSION ** 2)],
            'changes.*.seats.*' => ['required', 'array:student_id,position', 'required_array_keys:student_id,position'],
            'changes.*.seats.*.student_id' => ['required', 'integer:strict', 'min:1'],
            'changes.*.seats.*.position' => ['required', 'string', 'regex:/\A[0-9]{1,2}:[0-9]{1,2}\z/'],
        ]);
        $seats->save($matura, $manager, $data['changes']);

        return response()->noContent();
    }

    public function show(Request $request, MaturaSession $matura): JsonResponse
    {
        return DB::transaction(fn (): JsonResponse => response()->json($this->reports->state(
            $matura, $this->access->actor($request, $matura)
        )))->header('Cache-Control', 'no-store');
    }

    public function action(MaturaActionRequest $request, MaturaSession $matura): JsonResponse
    {
        $this->workflow->execute($request, $matura->id, $request->validated());

        return $this->show($request, $matura->fresh());
    }

    public function lifecycle(Request $request, MaturaSession $matura): JsonResponse
    {
        $user = $this->access->manager($request, $matura);
        $data = $request->validate([
            'status' => ['required', Rule::in(['active', 'closed'])],
            'waiting_places' => ['required', 'integer', 'between:0,10'],
            'toilet_places' => ['sometimes', 'integer', 'between:1,10'],
        ]);
        $this->setup->lifecycle($matura, $user, $data['status'], $data['waiting_places'], $data['toilet_places'] ?? null);

        return $this->show($request, $matura->fresh());
    }

    public function invite(Request $request, MaturaSession $matura): JsonResponse
    {
        $user = $this->access->manager($request, $matura);
        $data = $request->validate([
            'room_id' => ['nullable', 'integer'], 'user_id' => ['nullable', 'integer'],
            'name' => ['required_without:user_id', 'nullable', 'string', 'max:180'],
            'hours' => ['required', 'integer', 'between:1,72'],
        ]);
        $result = $this->setup->invite($matura, $user, $data);

        return response()->json([
            'access' => $result['access'],
            'url' => $result['token'] ? route('matura.station').'#'.$result['token'] : null,
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $request, MaturaSession $matura, int $access): JsonResponse
    {
        $this->setup->revoke($matura, $this->access->manager($request, $matura), $access);

        return $this->show($request, $matura->fresh());
    }

    public function report(Request $request, MaturaSession $matura): JsonResponse
    {
        return response()->json($this->reportData($request, $matura))->header('Cache-Control', 'no-store');
    }

    public function pdf(Request $request, MaturaSession $matura): PdfBuilder
    {
        return Pdf::view('pdfs.matura-report', $this->reportData($request, $matura))
            ->driver('dompdf')->format('a4')->landscape()->name('00-Manager-'.$matura->exam_date->format('Y-m-d').'.pdf')->download();
    }

    /** @return array<string, mixed> */
    private function reportData(Request $request, MaturaSession $matura): array
    {
        $this->access->manager($request, $matura);
        $filters = $request->validate([
            'room_id' => ['nullable', 'integer'], 'student_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(array_keys(MaturaReportService::StatusLabels))],
        ]);

        return $this->reports->report($matura, array_filter($filters, fn ($value): bool => $value !== null && $value !== ''));
    }
}
