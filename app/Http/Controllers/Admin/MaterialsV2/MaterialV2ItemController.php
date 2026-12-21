<?php

namespace App\Http\Controllers\Admin\MaterialsV2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\MaterialsV2\MaterialV2AttachmentStoreRequest;
use App\Http\Requests\Admin\MaterialsV2\MaterialV2AutomaticTagRequest;
use App\Http\Requests\Admin\MaterialsV2\MaterialV2IndexRequest;
use App\Http\Requests\Admin\MaterialsV2\MaterialV2StoreRequest;
use App\Http\Requests\Admin\MaterialsV2\MaterialV2UpdateRequest;
use App\Http\Resources\Admin\MaterialsV2\MaterialV2ItemResource;
use App\Jobs\MaterialsV2\ProcessMaterialV2Item;
use App\Models\MaterialV2Attachment;
use App\Models\MaterialV2Cluster;
use App\Models\MaterialV2Item;
use App\Models\User;
use App\Services\Materials\MaterialAttachmentPreviewService;
use App\Services\MaterialsV2\MaterialV2CategoryService;
use App\Services\MaterialsV2\MaterialV2ClusterService;
use App\Services\MaterialsV2\MaterialV2KeywordService;
use App\Services\MaterialsV2\MaterialV2ReadScope;
use App\Services\MaterialsV2\MaterialV2ScoutSearchService;
use App\Services\MaterialsV2\MaterialV2StorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MaterialV2ItemController extends Controller
{
    public function config(
        Request $request,
        MaterialV2CategoryService $categoryService,
        MaterialV2ClusterService $clusterService,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate(['source_school_id' => ['nullable', 'integer', 'min:1']]);
        $sourceSchoolId = isset($validated['source_school_id']) ? (int) $validated['source_school_id'] : null;
        $maxUploadSizeKb = (int) ($user->selectedSchool?->schoolTool?->material_max_file_upload_size ?? 0);
        $scope = MaterialV2ReadScope::includingHopperAccounts($user);
        $filteredScope = $scope->forSchool($sourceSchoolId);
        $categoryDetails = $categoryService->categoryDetails($user, $filteredScope);
        $combinedCategoryDetails = [...$categoryDetails['system'], ...$categoryDetails['custom']];
        $ownCategoryDetails = $scope->includesLinkedAccounts()
            ? $categoryService->categoryDetails($user)
            : $categoryDetails;
        $clusterDetails = $clusterService->clusterDetails($user, $filteredScope);
        $items = MaterialV2Item::query()->whereNull('appointment_completed_at');
        $filteredScope->constrain($items);

        return response()->json([
            'module' => 'materials_v2',
            'show_timetable' => (bool) $user->materials_calendar_show_timetable,
            'show_month_timetable' => (bool) $user->materials_calendar_show_month_timetable,
            'storage_disk' => (string) config('filesystems.default', 'local'),
            'max_file_upload_size_kb' => $maxUploadSizeKb > 0 ? $maxUploadSizeKb : 20480,
            'categories' => collect($combinedCategoryDetails)->pluck('name')->unique()->values()->all(),
            'items_count' => $items->count(),
            'category_details' => $combinedCategoryDetails,
            'system_category_details' => $categoryDetails['system'],
            'custom_category_details' => $categoryDetails['custom'],
            'own_custom_category_details' => $ownCategoryDetails['custom'],
            'cluster_details' => $clusterDetails,
            'own_cluster_details' => $scope->includesLinkedAccounts() && $sourceSchoolId !== (int) $user->school_id
                ? $clusterService->clusterDetails($user, MaterialV2ReadScope::forAccount($user))
                : $clusterDetails,
            'source_schools' => $scope->schools(),
            'automatic_tag_extraction' => 'local',
            'ai_keyword_enrichment' => false,
        ]);
    }

    public function updateTimetablePreference(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'show_timetable' => ['required', 'boolean'],
            'view' => ['sometimes', 'in:week,month'],
        ]);
        $user = $request->user();
        $column = ($validated['view'] ?? 'week') === 'month' ? 'materials_calendar_show_month_timetable' : 'materials_calendar_show_timetable';
        $user->{$column} = (bool) $validated['show_timetable'];
        $user->save();

        return response()->json(['show_timetable' => $user->{$column}]);
    }

    public function index(
        MaterialV2IndexRequest $request,
        MaterialV2ScoutSearchService $searchService,
    ): AnonymousResourceCollection {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $sourceSchoolId = isset($validated['source_school_id']) ? (int) $validated['source_school_id'] : null;

        $items = $searchService->search(
            user: $user,
            search: trim((string) ($validated['search'] ?? '')),
            page: (int) ($validated['page'] ?? 1),
            perPage: (int) ($validated['per_page'] ?? 18),
            category: trim((string) ($validated['category'] ?? '')),
            clusterId: (int) ($validated['cluster_id'] ?? 0),
            reminderFrom: trim((string) ($validated['reminder_from'] ?? '')),
            reminderTo: trim((string) ($validated['reminder_to'] ?? '')),
            reminderOrder: trim((string) ($validated['reminder_order'] ?? '')),
            readScope: $request->readScope()->forSchool($sourceSchoolId),
            systemCategory: (string) ($validated['system_category'] ?? ''),
            customCategory: trim((string) ($validated['custom_category'] ?? '')),
            orderByTitle: true,
            systemCategories: $validated['system_categories'] ?? [],
            reminderKind: (string) ($validated['reminder_kind'] ?? ''),
        );

        return MaterialV2ItemResource::collection($items);
    }

    public function store(
        MaterialV2StoreRequest $request,
        MaterialV2StorageService $storageService,
        MaterialV2CategoryService $categoryService,
        MaterialV2ClusterService $clusterService,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $systemCategory = $validated['system_category'] ?? null;
        $files = $request->file('attachments', []);
        $files = is_array($files) ? $files : [$files];
        $categoryResolution = $categoryService->resolve(
            $user,
            $validated['custom_category'] ?? null,
            (bool) ($validated['force_new_category'] ?? false),
        );

        if ($categoryResolution['suggestion'] !== null) {
            return $this->categoryConflictResponse($categoryResolution);
        }

        $isReminder = $categoryService->isReminderCategory($systemCategory);
        $isTodo = ($validated['reminder_kind'] ?? null) === 'todo';
        $isScreenshot = $categoryService->isScreenshotCategory($systemCategory);
        $isLink = $categoryService->usesLinkUrl($systemCategory);
        $isVideo = $categoryService->isVideoCategory($systemCategory);
        $isNote = $categoryService->isNoteCategory($systemCategory);
        $skipsProcessing = $isReminder || $isScreenshot || $isLink || $isNote;
        $this->validateReminder($validated, $isReminder, $isTodo);
        $this->validateClusterAssignment(
            $validated['cluster_name'] ?? null,
            $systemCategory,
            $categoryService,
        );
        $clusterResolution = $clusterService->resolve(
            $user,
            $validated['cluster_name'] ?? null,
            (bool) ($validated['force_new_cluster'] ?? false),
        );

        if ($clusterResolution['suggestion'] !== null) {
            return $this->clusterConflictResponse($clusterResolution);
        }

        $item = DB::transaction(function () use (
            $user,
            $validated,
            $files,
            $storageService,
            $categoryResolution,
            $systemCategory,
            $clusterResolution,
            $clusterService,
            $isReminder,
            $isTodo,
            $isLink,
            $isVideo,
            $skipsProcessing,
        ): MaterialV2Item {
            $cluster = $clusterService->persist($user, $clusterResolution);
            $item = MaterialV2Item::query()->create([
                'school_id' => $user->school_id,
                'user_id' => $user->id,
                'material_v2_cluster_id' => $cluster?->id,
                'title' => Str::squish($validated['title']),
                'category' => $categoryResolution['category'],
                'system_category' => $systemCategory ?? '',
                'description' => $this->nullableString($validated['description'] ?? null),
                'reminder_date' => $isReminder && ! $isTodo ? $validated['reminder_date'] : null,
                'reminder_time' => $isReminder
                    ? $this->nullableString($validated['reminder_time'] ?? null)
                    : null,
                'todo_priority' => $isTodo ? ($validated['todo_priority'] ?? MaterialV2Item::DEFAULT_TODO_PRIORITY) : null,
                'reminder_end_time' => $isReminder && ! $isTodo ? ($validated['reminder_end_time'] ?? null) : null,
                'link_url' => $isLink
                    ? $this->nullableString($validated['link_url'] ?? null)
                    : null,
                ...($isVideo && isset($validated['duration_seconds'])
                    ? ['duration_seconds' => $validated['duration_seconds']]
                    : []),
                'user_keywords' => $skipsProcessing
                    ? []
                    : $this->normalizeKeywords($validated['user_keywords'] ?? []),
                'generated_keywords' => [],
                'processing_status' => $skipsProcessing
                    ? MaterialV2Item::STATUS_READY
                    : MaterialV2Item::STATUS_PENDING,
                'processed_at' => $skipsProcessing ? now() : null,
            ]);

            $storageService->store($item, $files);

            return $item;
        });

        if (! $skipsProcessing) {
            $this->dispatchProcessing($item);
        }

        return (new MaterialV2ItemResource($item->load(['attachments', 'automaticTagSuggestions', 'cluster'])))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, MaterialV2Item $materialV2Item): MaterialV2ItemResource
    {
        $this->authorizeItemRead($request, $materialV2Item);

        return new MaterialV2ItemResource(
            $materialV2Item->load(['attachments', 'automaticTagSuggestions', 'cluster']),
        );
    }

    public function update(
        MaterialV2UpdateRequest $request,
        MaterialV2Item $materialV2Item,
        MaterialV2CategoryService $categoryService,
        MaterialV2ClusterService $clusterService,
        MaterialV2KeywordService $keywordService,
    ): MaterialV2ItemResource|JsonResponse {
        $validated = $request->validated();
        $systemCategory = $validated['system_category'] ?? null;
        /** @var User $user */
        $user = $request->user();
        $categoryResolution = $categoryService->resolve(
            $user,
            $validated['custom_category'] ?? null,
            (bool) ($validated['force_new_category'] ?? false),
        );

        if ($categoryResolution['suggestion'] !== null) {
            return $this->categoryConflictResponse($categoryResolution);
        }

        $isReminder = $categoryService->isReminderCategory($systemCategory);
        $isScreenshot = $categoryService->isScreenshotCategory($systemCategory);
        $isLink = $categoryService->usesLinkUrl($systemCategory);
        $isVideo = $categoryService->isVideoCategory($systemCategory);
        $isNote = $categoryService->isNoteCategory($systemCategory);
        $skipsProcessing = $isReminder || $isScreenshot || ($isLink && filled($validated['link_url'] ?? null)) || $isNote;
        $this->validateCategoryChange($materialV2Item, $systemCategory, $categoryService);
        $this->validateReminder($validated, $isReminder, $materialV2Item->isTodo());
        $clusterName = array_key_exists('cluster_name', $validated)
            ? $validated['cluster_name']
            : $materialV2Item->cluster()->whereBelongsTo($user)->where('school_id', $user->school_id)->value('name');
        $this->validateClusterAssignment(
            $clusterName,
            $systemCategory,
            $categoryService,
        );
        $clusterResolution = $clusterService->resolve(
            $user,
            $clusterName,
            (bool) ($validated['force_new_cluster'] ?? false),
        );

        if ($clusterResolution['suggestion'] !== null) {
            return $this->clusterConflictResponse($clusterResolution);
        }

        $previousTitle = $materialV2Item->title;
        $previousDescription = $materialV2Item->description;
        $previousSystemCategory = $categoryService->systemCategory($materialV2Item);
        $wasReminder = $categoryService->isReminderCategory($previousSystemCategory);
        $wasScreenshot = $categoryService->isScreenshotCategory($previousSystemCategory);
        $wasLink = $categoryService->usesLinkUrl($previousSystemCategory) && filled($materialV2Item->link_url);
        $wasNote = $categoryService->isNoteCategory($previousSystemCategory);
        $previouslySkippedProcessing = $wasReminder || $wasScreenshot || $wasLink || $wasNote;

        DB::transaction(function () use (
            $clusterService,
            $user,
            $clusterResolution,
            $materialV2Item,
            $validated,
            $categoryResolution,
            $systemCategory,
            $isReminder,
            $isLink,
            $isVideo,
        ): void {
            $cluster = $clusterService->persist($user, $clusterResolution);

            if ($materialV2Item->isTodo() && array_key_exists('completed', $validated)) {
                $materialV2Item->setTodoCompleted((bool) $validated['completed']);
            }

            $materialV2Item->update([
                'material_v2_cluster_id' => $cluster?->id,
                'title' => Str::squish($validated['title']),
                'category' => $categoryResolution['category'],
                'system_category' => $systemCategory ?? '',
                'description' => ($validated['description'] ?? null) === $materialV2Item->description
                    ? $materialV2Item->description
                    : $this->nullableString($validated['description'] ?? null),
                'reminder_date' => $isReminder ? ($validated['reminder_date'] ?? null) : $materialV2Item->reminder_date,
                'reminder_time' => $isReminder
                    ? $this->nullableString($validated['reminder_time'] ?? null)
                    : $materialV2Item->reminder_time,
                'reminder_end_time' => $isReminder ? ($validated['reminder_end_time'] ?? null) : $materialV2Item->reminder_end_time,
                ...($materialV2Item->isTodo() && array_key_exists('todo_priority', $validated)
                    ? ['todo_priority' => $validated['todo_priority']]
                    : []),
                'link_url' => $isLink
                    ? $this->nullableString($validated['link_url'] ?? null)
                    : $materialV2Item->link_url,
                ...($isVideo && array_key_exists('duration_seconds', $validated)
                    ? ['duration_seconds' => $validated['duration_seconds']]
                    : []),
                'user_keywords' => array_key_exists('user_keywords', $validated)
                    ? $this->normalizeKeywords($validated['user_keywords'] ?? [])
                    : $materialV2Item->user_keywords,
            ]);
        });

        $requiresTagExtraction = ! $skipsProcessing && (
            $previousTitle !== $materialV2Item->title
            || $previousDescription !== $materialV2Item->description
            || $previouslySkippedProcessing
        );

        $materialV2Item->search_text = $keywordService->rebuildSearchText($materialV2Item);
        $materialV2Item->save();

        if ($requiresTagExtraction) {
            $materialV2Item->update([
                'processing_status' => MaterialV2Item::STATUS_PENDING,
                'processing_error' => null,
            ]);
            $this->dispatchProcessing($materialV2Item);
        } elseif ($skipsProcessing && ! $previouslySkippedProcessing) {
            $materialV2Item->update([
                'processing_status' => MaterialV2Item::STATUS_READY,
                'processing_error' => null,
                'processed_at' => now(),
            ]);
        }

        return new MaterialV2ItemResource(
            $materialV2Item->load(['attachments', 'automaticTagSuggestions', 'cluster']),
        );
    }

    public function updateTodo(Request $request, MaterialV2Item $materialV2Item): MaterialV2ItemResource
    {
        $this->authorizeItem($request, $materialV2Item);
        abort_unless($materialV2Item->isTodo(), 422, 'Der Eintrag ist kein To-do.');

        $validated = $request->validate([
            'todo_priority' => ['required_without:completed', Rule::in(MaterialV2Item::TODO_PRIORITIES)],
            'completed' => ['required_without:todo_priority', 'boolean'],
        ]);

        if (array_key_exists('todo_priority', $validated)) {
            $materialV2Item->todo_priority = $validated['todo_priority'];
        }

        if (array_key_exists('completed', $validated)) {
            $materialV2Item->setTodoCompleted((bool) $validated['completed']);
        }

        $materialV2Item->saveQuietly();

        return new MaterialV2ItemResource($materialV2Item->load(['attachments', 'automaticTagSuggestions', 'cluster']));
    }

    public function updateAppointmentCompletion(Request $request, MaterialV2Item $materialV2Item): JsonResponse
    {
        $this->authorizeItem($request, $materialV2Item);
        abort_unless($materialV2Item->reminder_date !== null && $materialV2Item->todo_priority === null, 422, 'Der Eintrag ist kein Termin.');

        $validated = $request->validate(['completed' => ['required', 'boolean']]);
        $query = MaterialV2Item::query()->whereKey($materialV2Item->getKey());

        if ($validated['completed']) {
            $query->whereNull('appointment_completed_at')->update(['appointment_completed_at' => now()]);
        } else {
            $query->whereNotNull('appointment_completed_at')->update(['appointment_completed_at' => null]);
        }

        return response()->json(status: 204);
    }

    public function destroy(Request $request, MaterialV2Item $materialV2Item): JsonResponse
    {
        $this->authorizeItem($request, $materialV2Item);

        DB::transaction(function () use ($materialV2Item): void {
            $materialV2Item->attachments()->delete();
            $materialV2Item->delete();
        });

        return response()->json(status: 204);
    }

    public function storeAttachments(
        MaterialV2AttachmentStoreRequest $request,
        MaterialV2Item $materialV2Item,
        MaterialV2StorageService $storageService,
    ): MaterialV2ItemResource {
        $this->authorizeItem($request, $materialV2Item);
        $files = $request->file('attachments', []);
        $files = is_array($files) ? $files : [$files];

        if ($materialV2Item->attachments()->count() + count($files) > 10) {
            throw ValidationException::withMessages([
                'attachments' => 'Pro Material sind höchstens 10 Anlagen möglich.',
            ]);
        }

        DB::transaction(function () use ($materialV2Item, $files, $storageService): void {
            $storageService->store($materialV2Item, $files);
            $materialV2Item->update([
                'processing_status' => MaterialV2Item::STATUS_PENDING,
                'processing_error' => null,
            ]);
        });

        $this->dispatchProcessing($materialV2Item);

        return new MaterialV2ItemResource(
            $materialV2Item->load(['attachments', 'automaticTagSuggestions', 'cluster']),
        );
    }

    public function destroyAttachment(Request $request, MaterialV2Attachment $materialV2Attachment): JsonResponse
    {
        $this->authorizeAttachment($request, $materialV2Attachment);

        $item = $materialV2Attachment->item;
        DB::transaction(function () use ($materialV2Attachment, $item): void {
            $materialV2Attachment->automaticTagSuggestions()->delete();
            $materialV2Attachment->delete();
            $item->update([
                'processing_status' => MaterialV2Item::STATUS_PENDING,
                'processing_error' => null,
            ]);
        });

        $this->dispatchProcessing($item);

        return response()->json(status: 204);
    }

    public function retryProcessing(Request $request, MaterialV2Item $materialV2Item): JsonResponse
    {
        $this->authorizeItem($request, $materialV2Item);

        $materialV2Item->attachments()
            ->where('extraction_status', MaterialV2Attachment::STATUS_FAILED)
            ->update([
                'extraction_status' => MaterialV2Attachment::STATUS_PENDING,
                'extraction_error' => null,
            ]);

        $materialV2Item->update([
            'processing_status' => MaterialV2Item::STATUS_PENDING,
            'processing_error' => null,
        ]);

        $this->dispatchProcessing($materialV2Item, true);

        return response()->json(['message' => 'Die Verarbeitung wurde neu gestartet.'], 202);
    }

    public function recalculateAutomaticTags(
        Request $request,
        MaterialV2Item $materialV2Item,
    ): JsonResponse {
        $this->authorizeItem($request, $materialV2Item);

        $materialV2Item->update([
            'processing_status' => MaterialV2Item::STATUS_PENDING,
            'processing_error' => null,
        ]);
        $this->dispatchProcessing($materialV2Item, true);

        return response()->json(['message' => 'Die automatische Tag-Erkennung wurde gestartet.'], 202);
    }

    public function destroyAutomaticTag(
        MaterialV2AutomaticTagRequest $request,
        MaterialV2Item $materialV2Item,
        MaterialV2KeywordService $keywordService,
    ): MaterialV2ItemResource {
        $this->authorizeItem($request, $materialV2Item);
        $keywordService->dismissAutomaticTag(
            $materialV2Item,
            (string) $request->validated('tag_name'),
        );

        return new MaterialV2ItemResource(
            $materialV2Item->refresh()->load(['attachments', 'automaticTagSuggestions', 'cluster']),
        );
    }

    public function convertAutomaticTag(
        MaterialV2AutomaticTagRequest $request,
        MaterialV2Item $materialV2Item,
        MaterialV2KeywordService $keywordService,
    ): MaterialV2ItemResource {
        $this->authorizeItem($request, $materialV2Item);
        $keywordService->convertAutomaticTagToManual(
            $materialV2Item,
            (string) $request->validated('tag_name'),
        );

        return new MaterialV2ItemResource(
            $materialV2Item->refresh()->load(['attachments', 'automaticTagSuggestions', 'cluster']),
        );
    }

    public function previewAttachment(
        Request $request,
        MaterialV2Attachment $materialV2Attachment,
        MaterialAttachmentPreviewService $previewService,
    ): Response {
        $this->authorizeItemRead($request, $this->attachmentItem($materialV2Attachment));

        return $previewService->preview(
            $materialV2Attachment,
            "/api/admin/materials-v2/attachments/{$materialV2Attachment->id}/download",
            [$materialV2Attachment->storageDiskName()],
        );
    }

    public function downloadAttachment(Request $request, MaterialV2Attachment $materialV2Attachment): StreamedResponse
    {
        $this->authorizeItemRead($request, $this->attachmentItem($materialV2Attachment));

        return $this->attachmentResponse($materialV2Attachment, 'attachment');
    }

    private function attachmentResponse(MaterialV2Attachment $attachment, string $disposition): StreamedResponse
    {
        $disk = Storage::disk($attachment->storageDiskName());
        if (! $disk->exists($attachment->path)) {
            abort(404, 'Die Datei wurde nicht gefunden.');
        }

        $mimeType = Str::lower(trim((string) $attachment->mime_type)) ?: 'application/octet-stream';
        $safeInlineMimeTypes = [
            'application/pdf',
            'image/gif',
            'image/jpeg',
            'image/png',
            'image/webp',
            'text/plain',
        ];
        $safeDisposition = $disposition === 'inline' && in_array($mimeType, $safeInlineMimeTypes, true)
            ? 'inline'
            : 'attachment';
        $fallbackName = Str::of($attachment->original_name)
            ->ascii()
            ->replaceMatches('/[^A-Za-z0-9._ -]+/', '_')
            ->trim()
            ->toString() ?: 'attachment';

        $headers = [
            'Content-Type' => $mimeType,
            'Content-Length' => $disk->size($attachment->path),
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $safeDisposition,
                $attachment->original_name,
                $fallbackName,
            ),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ];

        $stream = $disk->readStream($attachment->path);
        if (! is_resource($stream)) {
            abort(404, 'Die Datei wurde nicht gefunden.');
        }

        return response()->stream(
            static function () use ($stream): void {
                try {
                    while (! feof($stream)) {
                        $chunk = fread($stream, 8192);
                        if ($chunk === false) {
                            throw new RuntimeException('Die Datei konnte nicht vollständig gelesen werden.');
                        }

                        echo $chunk;
                    }
                } finally {
                    fclose($stream);
                }
            },
            200,
            $headers,
        );
    }

    private function authorizeItem(Request $request, MaterialV2Item $item): void
    {
        $user = $request->user();

        abort_unless(
            $user
            && (int) $item->user_id === (int) $user->id
            && (int) $item->school_id === (int) $user->school_id,
            403,
            'Sie haben keine Berechtigung für dieses Material.',
        );
    }

    private function authorizeAttachment(Request $request, MaterialV2Attachment $attachment): void
    {
        $this->authorizeItem($request, $this->attachmentItem($attachment));
    }

    private function authorizeItemRead(Request $request, MaterialV2Item $item): void
    {
        abort_unless(
            MaterialV2ReadScope::includingHopperAccounts($request->user())->allows($item),
            403,
            'Sie haben keine Berechtigung für dieses Material.',
        );
    }

    private function attachmentItem(MaterialV2Attachment $attachment): MaterialV2Item
    {
        $attachment->loadMissing('item');
        abort_unless($attachment->item !== null, 404);

        return $attachment->item;
    }

    /**
     * @param  array{
     *     name:?string,
     *     cluster:?MaterialV2Cluster,
     *     suggestion:?MaterialV2Cluster
     * }  $clusterResolution
     */
    private function clusterConflictResponse(array $clusterResolution): JsonResponse
    {
        return response()->json([
            'message' => 'Ein ähnlicher Cluster ist bereits vorhanden.',
            'cluster_suggestion' => [
                'entered' => $clusterResolution['name'],
                'existing' => $clusterResolution['suggestion']?->name,
            ],
        ], 409);
    }

    /**
     * @param  array{category:?string,suggestion:?string}  $categoryResolution
     */
    private function categoryConflictResponse(array $categoryResolution): JsonResponse
    {
        return response()->json([
            'message' => 'Eine ähnliche Kategorie ist bereits vorhanden.',
            'category_suggestion' => [
                'entered' => $categoryResolution['category'],
                'existing' => $categoryResolution['suggestion'],
            ],
        ], 409);
    }

    /**
     * @param  array<int, mixed>  $keywords
     * @return array<int, string>
     */
    private function normalizeKeywords(array $keywords): array
    {
        return collect($keywords)
            ->map(fn (mixed $keyword): string => Str::squish((string) $keyword))
            ->filter()
            ->unique(fn (string $keyword): string => Str::lower($keyword))
            ->take(20)
            ->values()
            ->all();
    }

    private function nullableString(mixed $value): ?string
    {
        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }

    private function validateClusterAssignment(
        mixed $clusterName,
        ?string $category,
        MaterialV2CategoryService $categoryService,
    ): void {
        if (! filled($clusterName) || $categoryService->isClusterableCategory($category)) {
            return;
        }

        throw ValidationException::withMessages([
            'cluster_name' => 'Cluster können Termine, Screenshots, Links, Videos, Dateien und Notizen enthalten.',
        ]);
    }

    private function validateCategoryChange(
        MaterialV2Item $item,
        ?string $category,
        MaterialV2CategoryService $categories,
    ): void {
        if ($category === $categories->systemCategory($item)) {
            return;
        }

        $message = match (true) {
            filled($item->link_url) && ! $categories->usesLinkUrl($category) => 'Ein Material mit URL kann nur zu Links oder Videos verschoben werden.',
            filled($item->reminder_date) && ! $categories->isReminderCategory($category) => 'Ein Material mit Termindatum muss in der Kategorie Termine bleiben.',
            $item->isTodo() && ! $categories->isReminderCategory($category) => 'Ein To-do muss im Bereich Termine bleiben.',
            $categories->isNoteCategory($category) && $item->attachments()->exists() => 'Notizen können keine Anlagen enthalten.',
            $categories->isFileCategory($category) && ! $item->attachments()->exists() => 'Für die Kategorie Dateien ist mindestens eine Anlage erforderlich.',
            $categories->isScreenshotCategory($category) && (
                $item->attachments()->count() !== 1
                || ! $item->attachments()->whereIn('mime_type', ['image/gif', 'image/jpeg', 'image/png', 'image/webp'])->exists()
            ) => 'Für die Kategorie Screenshots ist genau eine Bildanlage erforderlich.',
            default => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages(['category' => $message, 'system_category' => $message]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function validateReminder(array $validated, bool $isReminder, bool $isTodo): void
    {
        if ($isTodo) {
            if (! $isReminder) {
                throw ValidationException::withMessages([
                    'reminder_kind' => 'To-dos können nur im Bereich Termine erstellt werden.',
                ]);
            }

            $dateErrors = array_filter([
                'reminder_date' => filled($validated['reminder_date'] ?? null) ? 'Ein To-do hat kein Datum.' : null,
                'reminder_time' => filled($validated['reminder_time'] ?? null) ? 'Ein To-do hat keine Uhrzeit.' : null,
            ]);
            if ($dateErrors !== []) {
                throw ValidationException::withMessages($dateErrors);
            }

            return;
        }

        if (filled($validated['todo_priority'] ?? null)) {
            throw ValidationException::withMessages([
                'todo_priority' => 'Nur To-dos haben eine Priorität.',
            ]);
        }

        if (! $isReminder || filled($validated['reminder_date'] ?? null)) {
            return;
        }

        throw ValidationException::withMessages([
            'reminder_date' => 'Bitte wähle ein Datum für den Termin.',
        ]);
    }

    private function dispatchProcessing(MaterialV2Item $item, bool $force = false): void
    {
        ProcessMaterialV2Item::dispatch($item->id, $force)->afterCommit();
    }
}
