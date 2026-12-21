<?php

use App\Http\Resources\Admin\Materials\MaterialCardResource;
use App\Jobs\SynchronizeMaterialLinkedContent;
use App\Models\Licence;
use App\Models\MaterialCard;
use App\Models\MaterialCardAttachment;
use App\Models\MaterialCardClassification;
use App\Models\MaterialInboxImport;
use App\Models\MaterialShareRule;
use App\Models\MaterialShareTarget;
use App\Models\MaterialSubject;
use App\Models\MaterialTopic;
use App\Models\MaterialTopicInboxImport;
use App\Models\MaterialUnit;
use App\Models\MaterialUnitInboxImport;
use App\Models\MaterialV2Item;
use App\Models\MaterialWorkspace;
use App\Models\School;
use App\Models\SchoolLicence;
use App\Models\SchoolTool;
use App\Models\SchoolUserLicence;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\Materials\MaterialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\SkippedTestError;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function materialShareTablesAvailable(): bool
{
    return Schema::hasTable('material_share_rules')
        && Schema::hasTable('material_share_targets');
}

beforeEach(function () {
    collect([
        'super_admin',
        'admin',
        'teaching_admin',
        'materials_admin',
        'materials_moderator',
        'teacher',
        'user',
    ])->each(fn (string $role) => Role::firstOrCreate([
        'name' => $role,
        'guard_name' => 'web',
    ]));

    $this->school = School::factory()->create();
    $this->schoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'materials_visible_admin' => true,
        'materials_visible_user' => true,
    ]);

    $makeUser = function (string $email, string $role): User {
        $user = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'email' => $email,
        ]);
        $user->assignRole($role);

        return $user;
    };

    $this->superAdmin = $makeUser('super-admin@materials.test', 'super_admin');
    $this->admin = $makeUser('admin@materials.test', 'admin');
    $this->teachingAdmin = $makeUser('teaching-admin@materials.test', 'teaching_admin');
    $this->materialsAdmin = $makeUser('materials-admin@materials.test', 'materials_admin');
    $this->materialsModerator = $makeUser('materials-moderator@materials.test', 'materials_moderator');
    $this->teacherRoleUser = $makeUser('teacher@materials.test', 'teacher');
    $this->teacher = $this->materialsModerator;
    $this->regularUser = $makeUser('user@materials.test', 'user');

    collect([
        $this->superAdmin,
        $this->admin,
        $this->materialsAdmin,
        $this->materialsModerator,
    ])->each(function (User $user): void {
        MaterialWorkspace::query()->create([
            'user_id' => (int) $user->id,
            'name' => 'Workspace',
            'is_default' => true,
        ]);
    });

    $materialsLicence = Licence::firstOrCreate(
        ['name' => 'Materialientool'],
        ['long_name' => 'Materialientool']
    );

    SchoolLicence::create([
        'school_id' => $this->school->id,
        'licence_id' => $materialsLicence->id,
        'valid_until' => now()->addYear(),
    ]);
});

function createLinkedImportedCard(User $targetUser, School $school, Schoolyear $schoolyear, string $permission): MaterialCard
{
    if (! materialShareTablesAvailable()) {
        throw new SkippedTestError('Material sharing tables are not available in this reset state.');
    }

    $sourceUser = User::factory()->create([
        'school_id' => $school->id,
        'schoolyear_id' => $schoolyear->id,
        'email' => 'source-'.uniqid().'@materials.test',
    ]);

    $sourceCard = MaterialCard::factory()->create([
        'school_id' => $school->id,
        'user_id' => $sourceUser->id,
        'title' => 'Geteiltes Original',
        'status' => MaterialCard::STATUS_INBOX,
        'keywords' => [],
    ]);

    $targetCard = MaterialCard::factory()->create([
        'school_id' => $school->id,
        'user_id' => $targetUser->id,
        'title' => 'Verlinkte Kopie',
        'status' => MaterialCard::STATUS_INBOX,
        'keywords' => [],
    ]);

    $rule = MaterialShareRule::query()->create([
        'school_id' => $school->id,
        'created_by_user_id' => $sourceUser->id,
        'scope_type' => MaterialShareRule::SCOPE_MATERIAL,
        'scope_id' => $sourceCard->id,
        'is_active' => true,
    ]);

    MaterialShareTarget::query()->create([
        'material_share_rule_id' => $rule->id,
        'target_type' => MaterialShareTarget::TARGET_USER,
        'user_id' => $targetUser->id,
        'permission' => $permission,
    ]);

    $importData = [
        'target_user_id' => (int) $targetUser->id,
        'target_material_card_id' => (int) $targetCard->id,
        'source_rule_id' => (int) $rule->id,
        'source_school_id' => (int) $school->id,
        'source_material_id' => (int) $sourceCard->id,
        'imported_at' => now(),
    ];
    if (Schema::hasColumn('material_inbox_imports', 'import_mode')) {
        $importData['import_mode'] = MaterialInboxImport::MODE_LINK;
    }

    MaterialInboxImport::query()->create($importData);

    return $targetCard->fresh();
}

test('requires authentication', function () {
    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(401);
});

test('allows admin role', function () {
    $this->actingAs($this->admin, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200)
        ->assertJsonFragment([
            'module' => 'materials',
            'school_id' => $this->admin->school_id,
        ]);
});

test('denies teaching_admin role', function () {
    $this->actingAs($this->teachingAdmin, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(403);
});

test('allows materials_admin role', function () {
    $this->actingAs($this->materialsAdmin, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200)
        ->assertJsonFragment([
            'module' => 'materials',
            'school_id' => $this->materialsAdmin->school_id,
        ]);
});

test('allows materials_moderator role', function () {
    $this->actingAs($this->materialsModerator, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200)
        ->assertJsonFragment([
            'module' => 'materials',
            'school_id' => $this->materialsModerator->school_id,
        ]);
});

test('denies teacher role', function () {
    $this->actingAs($this->teacherRoleUser, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(403);
});

test('allows super_admin role via middleware trait handling', function () {
    $this->actingAs($this->superAdmin, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200)
        ->assertJsonFragment([
            'module' => 'materials',
            'school_id' => $this->superAdmin->school_id,
        ]);
});

test('denies regular user role', function () {
    $this->actingAs($this->regularUser, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(403);
});

test('config returns status options', function () {
    $this->actingAs($this->materialsModerator, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200)
        ->assertJsonStructure([
            'module',
            'school_id',
            'status_values' => [
                ['value', 'label', 'color'],
            ],
        ]);
});

test('config exposes status management only for admin', function () {
    $this->actingAs($this->materialsModerator, 'sanctum');
    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200)
        ->assertJsonPath('can_manage_status_values', false);

    $this->actingAs($this->admin, 'sanctum');
    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200)
        ->assertJsonPath('can_manage_status_values', true);
});

test('config exposes file settings and file setting management only for admin', function () {
    $this->actingAs($this->materialsModerator, 'sanctum');
    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200)
        ->assertJsonPath('can_manage_file_settings', false)
        ->assertJsonPath('file_settings.max_upload_size_kb', 20480);

    $this->actingAs($this->admin, 'sanctum');
    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200)
        ->assertJsonPath('can_manage_file_settings', true)
        ->assertJsonPath('file_settings.max_upload_size_kb', 20480);
});

test('config exposes storage capacity from the active Materialientool admin licence', function () {
    $licence = Licence::query()->firstWhere('name', 'Materialientool');
    expect($licence)->not->toBeNull();

    $licence->update([
        'licence_schema_version' => 2,
        'school_licence_enabled' => true,
        'admin_licence_enabled' => true,
        'admin_role_names' => ['admin'],
        'admin_included_storage_gb' => 20,
        'admin_extra_storage_step_gb' => 100,
        'admin_extra_storage_step_price' => '5',
    ]);

    $schoolLicence = SchoolLicence::query()
        ->where('school_id', $this->school->id)
        ->where('licence_id', $licence->id)
        ->first();

    expect($schoolLicence)->not->toBeNull();

    $schoolLicence->update([
        'user_licence_assignments' => [
            (string) $this->admin->id => [
                'admin' => [
                    'valid_until' => now()->addMonth()->toDateString(),
                    'is_activated' => true,
                    'extra_storage_units' => 0,
                ],
            ],
        ],
    ]);

    SchoolUserLicence::query()->create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'user_id' => $this->admin->id,
        'assignment_type' => 'admin',
        'valid_from' => now()->subMonth()->toDateString(),
        'valid_until' => now()->addMonth()->toDateString(),
        'base_price_per_year' => '5.00',
        'charged_price' => '5.00',
    ]);

    $this->actingAs($this->admin, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200)
        ->assertJsonPath('storage_capacity_bytes', 21474836480);
});

test('config exposes user pagination settings for materials overview', function () {
    $this->actingAs($this->materialsModerator, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200)
        ->assertJsonPath('can_manage_user_settings', true)
        ->assertJsonPath('user_settings.materials_pagination_number', (int) config('schooltool.pagination'));
});

test('config returns null workspace when user has none', function () {
    $noWorkspaceUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'materials-no-workspace@materials.test',
    ]);
    $noWorkspaceUser->assignRole('materials_moderator');

    $this->actingAs($noWorkspaceUser, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200)
        ->assertJsonPath('workspace', null)
        ->assertJsonPath('has_workspace', false);
});

test('config returns default material type options from schooltool config', function () {
    Config::set('schooltool.materials_default_types', ['Arbeitsblatt', 'Test']);

    $this->actingAs($this->materialsModerator, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200)
        ->assertJsonPath('default_type_values.0.value', 'Arbeitsblatt')
        ->assertJsonPath('default_type_values.0.label', 'Arbeitsblatt')
        ->assertJsonPath('default_type_values.1.value', 'Test')
        ->assertJsonPath('default_type_values.1.label', 'Test');
});

test('teacher can create and rename subject topic and unit in own taxonomy', function () {
    $this->actingAs($this->teacher, 'sanctum');

    $subjectResponse = $this->postJson('/api/admin/materials-v2/settings/subjects', [
        'data' => [
            'name' => 'Mathematik',
        ],
    ])->assertStatus(200);

    $subjectId = (int) $subjectResponse->json('data.id');

    $topicResponse = $this->postJson('/api/admin/materials-v2/settings/topics', [
        'data' => [
            'subject_id' => $subjectId,
            'name' => 'Algebra',
        ],
    ])->assertStatus(200);

    $topicId = (int) $topicResponse->json('data.id');

    $unitResponse = $this->postJson('/api/admin/materials-v2/settings/units', [
        'data' => [
            'topic_id' => $topicId,
            'name' => 'Lineare Gleichungen',
        ],
    ])->assertStatus(200);

    $unitId = (int) $unitResponse->json('data.id');

    $this->putJson('/api/admin/materials-v2/settings/subjects/'.$subjectId, [
        'data' => [
            'name' => 'Mathe',
        ],
    ])->assertStatus(200)
        ->assertJsonPath('data.name', 'Mathe');

    $this->putJson('/api/admin/materials-v2/settings/topics/'.$topicId, [
        'data' => [
            'name' => 'Gleichungen',
        ],
    ])->assertStatus(200)
        ->assertJsonPath('data.name', 'Gleichungen');

    $this->putJson('/api/admin/materials-v2/settings/units/'.$unitId, [
        'data' => [
            'name' => 'Lineare Systeme',
        ],
    ])->assertStatus(200)
        ->assertJsonPath('data.name', 'Lineare Systeme');

    $this->assertDatabaseHas('material_subjects', [
        'id' => $subjectId,
        'user_id' => $this->teacher->id,
        'name' => 'Mathe',
    ]);
    $this->assertDatabaseHas('material_topics', [
        'id' => $topicId,
        'subject_id' => $subjectId,
        'name' => 'Gleichungen',
    ]);
    $this->assertDatabaseHas('material_units', [
        'id' => $unitId,
        'topic_id' => $topicId,
        'name' => 'Lineare Systeme',
    ]);
});

test('teacher can insert a subject before the selected subject in own taxonomy', function () {
    $this->actingAs($this->teacher, 'sanctum');

    $mathematikResponse = $this->postJson('/api/admin/materials-v2/settings/subjects', [
        'data' => [
            'name' => 'Mathematik',
        ],
    ])->assertStatus(200);
    $mathematikId = (int) $mathematikResponse->json('data.id');

    $biologieResponse = $this->postJson('/api/admin/materials-v2/settings/subjects', [
        'data' => [
            'name' => 'Biologie',
        ],
    ])->assertStatus(200);
    $biologieId = (int) $biologieResponse->json('data.id');

    $physikResponse = $this->postJson('/api/admin/materials-v2/settings/subjects', [
        'data' => [
            'name' => 'Physik',
            'before_subject_id' => $biologieId,
        ],
    ])->assertStatus(200)
        ->assertJsonPath('data.name', 'Physik');

    $physikId = (int) $physikResponse->json('data.id');

    $orderedSubjectIds = MaterialSubject::query()
        ->where('user_id', (int) $this->teacher->id)
        ->orderBy('sort_order')
        ->orderBy('id')
        ->pluck('id')
        ->map(fn ($id) => (int) $id)
        ->all();

    expect($orderedSubjectIds)->toBe([
        $mathematikId,
        $physikId,
        $biologieId,
    ]);
});

test('teacher can create duplicate unit names when allow_duplicate is true', function () {
    $this->actingAs($this->teacher, 'sanctum');

    $subjectResponse = $this->postJson('/api/admin/materials-v2/settings/subjects', [
        'data' => ['name' => 'Mathematik'],
    ])->assertStatus(200);
    $subjectId = (int) $subjectResponse->json('data.id');

    $topicResponse = $this->postJson('/api/admin/materials-v2/settings/topics', [
        'data' => [
            'subject_id' => $subjectId,
            'name' => 'Algebra',
        ],
    ])->assertStatus(200);
    $topicId = (int) $topicResponse->json('data.id');

    $firstUnitResponse = $this->postJson('/api/admin/materials-v2/settings/units', [
        'data' => [
            'topic_id' => $topicId,
            'name' => 'Lineare Gleichungen',
            'allow_duplicate' => true,
        ],
    ])->assertStatus(200);
    $firstUnitId = (int) $firstUnitResponse->json('data.id');
    expect($firstUnitId)->toBeGreaterThan(0);

    $secondUnitResponse = $this->postJson('/api/admin/materials-v2/settings/units', [
        'data' => [
            'topic_id' => $topicId,
            'name' => 'Lineare Gleichungen',
            'allow_duplicate' => true,
        ],
    ])->assertStatus(200);
    $secondUnitId = (int) $secondUnitResponse->json('data.id');
    expect($secondUnitId)->toBeGreaterThan(0);
    expect($secondUnitId)->not->toBe($firstUnitId);

    $duplicateCount = MaterialUnit::query()
        ->where('topic_id', $topicId)
        ->where('name', 'Lineare Gleichungen')
        ->count();
    expect($duplicateCount)->toBe(2);
});

test('teacher can post topic with allow_duplicate and reuses existing topic name', function () {
    $this->actingAs($this->teacher, 'sanctum');

    $subjectResponse = $this->postJson('/api/admin/materials-v2/settings/subjects', [
        'data' => ['name' => 'Mathematik'],
    ])->assertStatus(200);
    $subjectId = (int) $subjectResponse->json('data.id');

    $firstTopicResponse = $this->postJson('/api/admin/materials-v2/settings/topics', [
        'data' => [
            'subject_id' => $subjectId,
            'name' => 'Algebra',
            'allow_duplicate' => true,
        ],
    ])->assertStatus(200);
    $firstTopicId = (int) $firstTopicResponse->json('data.id');
    expect($firstTopicId)->toBeGreaterThan(0);

    $secondTopicResponse = $this->postJson('/api/admin/materials-v2/settings/topics', [
        'data' => [
            'subject_id' => $subjectId,
            'name' => 'Algebra',
            'allow_duplicate' => true,
        ],
    ])->assertStatus(200);
    $secondTopicId = (int) $secondTopicResponse->json('data.id');
    expect($secondTopicId)->toBeGreaterThan(0);
    expect($secondTopicId)->toBe($firstTopicId);

    $duplicateCount = MaterialTopic::query()
        ->where('subject_id', $subjectId)
        ->where('name', 'Algebra')
        ->count();
    expect($duplicateCount)->toBe(1);
});

test('teacher cannot rename subject from another user taxonomy', function () {
    $otherTeacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'other-teacher@materials.test',
    ]);
    $otherTeacher->assignRole('materials_moderator');

    $foreignSubject = MaterialSubject::query()->create([
        'user_id' => $otherTeacher->id,
        'name' => 'Biologie',
    ]);

    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson('/api/admin/materials-v2/settings/subjects/'.$foreignSubject->id, [
        'data' => [
            'name' => 'Bio',
        ],
    ])->assertStatus(403);
});

test('teacher can delete unused subject topic and unit', function () {
    $this->actingAs($this->teacher, 'sanctum');

    $subjectResponse = $this->postJson('/api/admin/materials-v2/settings/subjects', [
        'data' => ['name' => 'Informatik'],
    ])->assertStatus(200);
    $subjectId = (int) $subjectResponse->json('data.id');

    $topicResponse = $this->postJson('/api/admin/materials-v2/settings/topics', [
        'data' => [
            'subject_id' => $subjectId,
            'name' => 'Programmierung',
        ],
    ])->assertStatus(200);
    $topicId = (int) $topicResponse->json('data.id');

    $unitResponse = $this->postJson('/api/admin/materials-v2/settings/units', [
        'data' => [
            'topic_id' => $topicId,
            'name' => 'Variablen',
        ],
    ])->assertStatus(200);
    $unitId = (int) $unitResponse->json('data.id');

    $this->deleteJson('/api/admin/materials-v2/settings/units/'.$unitId)
        ->assertStatus(204);
    $this->assertSoftDeleted('material_units', ['id' => $unitId]);

    $this->deleteJson('/api/admin/materials-v2/settings/topics/'.$topicId)
        ->assertStatus(204);
    $this->assertSoftDeleted('material_topics', ['id' => $topicId]);

    $this->deleteJson('/api/admin/materials-v2/settings/subjects/'.$subjectId)
        ->assertStatus(204);
    $this->assertSoftDeleted('material_subjects', ['id' => $subjectId]);
});

test('teacher cannot delete subject when only subject level is used in materials', function () {
    $subject = MaterialSubject::query()->create([
        'user_id' => $this->teacher->id,
        'name' => 'Physik',
    ]);

    $card = MaterialCard::query()->create([
        'school_id' => $this->teacher->school_id,
        'user_id' => $this->teacher->id,
        'title' => 'Testkarte',
        'status' => 'inbox',
    ]);

    MaterialCardClassification::query()->create([
        'material_card_id' => $card->id,
        'subject_id' => $subject->id,
        'topic_id' => null,
        'unit_id' => null,
    ]);

    $this->actingAs($this->teacher, 'sanctum');
    $this->deleteJson('/api/admin/materials-v2/settings/subjects/'.$subject->id)
        ->assertStatus(422);

    $this->assertDatabaseHas('material_subjects', ['id' => $subject->id]);
});

test('teacher cannot delete topic when only topic level is used in materials', function () {
    $subject = MaterialSubject::query()->create([
        'user_id' => $this->teacher->id,
        'name' => 'Chemie',
    ]);
    $topic = $subject->topics()->create(['name' => 'Atombau']);
    $topic->units()->create(['name' => 'Elektronen']);

    $card = MaterialCard::query()->create([
        'school_id' => $this->teacher->school_id,
        'user_id' => $this->teacher->id,
        'title' => 'Testkarte',
        'status' => 'inbox',
    ]);

    MaterialCardClassification::query()->create([
        'material_card_id' => $card->id,
        'subject_id' => $subject->id,
        'topic_id' => $topic->id,
        'unit_id' => null,
    ]);

    $this->actingAs($this->teacher, 'sanctum');
    $this->deleteJson('/api/admin/materials-v2/settings/topics/'.$topic->id)
        ->assertStatus(422);

    $this->assertDatabaseHas('material_topics', ['id' => $topic->id]);
});

test('teacher cannot delete subject when a topic below is used', function () {
    $subject = MaterialSubject::query()->create([
        'user_id' => $this->teacher->id,
        'name' => 'Biologie',
    ]);
    $topic = $subject->topics()->create(['name' => 'Zelle']);

    $card = MaterialCard::query()->create([
        'school_id' => $this->teacher->school_id,
        'user_id' => $this->teacher->id,
        'title' => 'Testkarte',
        'status' => 'inbox',
    ]);

    MaterialCardClassification::query()->create([
        'material_card_id' => $card->id,
        'subject_id' => $subject->id,
        'topic_id' => $topic->id,
        'unit_id' => null,
    ]);

    $this->actingAs($this->teacher, 'sanctum');
    $this->deleteJson('/api/admin/materials-v2/settings/subjects/'.$subject->id)
        ->assertStatus(422);

    $this->assertDatabaseHas('material_subjects', ['id' => $subject->id]);
});

test('teacher cannot delete topic when a unit below is used', function () {
    $subject = MaterialSubject::query()->create([
        'user_id' => $this->teacher->id,
        'name' => 'Englisch',
    ]);
    $topic = $subject->topics()->create(['name' => 'Vocabulary']);
    $unit = $topic->units()->create(['name' => 'Daily Routines']);

    $card = MaterialCard::query()->create([
        'school_id' => $this->teacher->school_id,
        'user_id' => $this->teacher->id,
        'title' => 'Testkarte',
        'status' => 'inbox',
    ]);

    MaterialCardClassification::query()->create([
        'material_card_id' => $card->id,
        'subject_id' => $subject->id,
        'topic_id' => $topic->id,
        'unit_id' => $unit->id,
    ]);
    MaterialCardAttachment::query()->create([
        'material_card_id' => $card->id,
        'attachment_type' => MaterialCardAttachment::TYPE_FILE,
        'name' => 'variablen.pdf',
        'file_path' => 'materials/variablen.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 2048,
    ]);

    $this->actingAs($this->teacher, 'sanctum');
    $this->deleteJson('/api/admin/materials-v2/settings/topics/'.$topic->id)
        ->assertStatus(422);

    $this->assertDatabaseHas('material_topics', ['id' => $topic->id]);
});

test('teacher cannot delete unit when used by materials', function () {
    $subject = MaterialSubject::query()->create([
        'user_id' => $this->teacher->id,
        'name' => 'Deutsch',
    ]);
    $topic = $subject->topics()->create(['name' => 'Grammatik']);
    $unit = $topic->units()->create(['name' => 'Satzglieder']);

    $card = MaterialCard::query()->create([
        'school_id' => $this->teacher->school_id,
        'user_id' => $this->teacher->id,
        'title' => 'Testkarte',
        'status' => 'inbox',
    ]);

    MaterialCardClassification::query()->create([
        'material_card_id' => $card->id,
        'subject_id' => $subject->id,
        'topic_id' => $topic->id,
        'unit_id' => $unit->id,
    ]);
    MaterialCardAttachment::query()->create([
        'material_card_id' => $card->id,
        'attachment_type' => MaterialCardAttachment::TYPE_FILE,
        'name' => 'variablen.pdf',
        'file_path' => 'materials/variablen.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 2048,
    ]);

    $this->actingAs($this->teacher, 'sanctum');
    $this->deleteJson('/api/admin/materials-v2/settings/units/'.$unit->id)
        ->assertStatus(422);

    $this->assertDatabaseHas('material_units', ['id' => $unit->id]);
});

test('teacher can delete subject when only soft-deleted topic usage exists', function () {
    $subject = MaterialSubject::query()->create([
        'user_id' => $this->teacher->id,
        'name' => 'Geografie',
    ]);
    $topic = $subject->topics()->create(['name' => 'Klima']);

    $card = MaterialCard::query()->create([
        'school_id' => $this->teacher->school_id,
        'user_id' => $this->teacher->id,
        'title' => 'Gelöschte Karte',
        'status' => 'inbox',
    ]);

    MaterialCardClassification::query()->create([
        'material_card_id' => $card->id,
        'subject_id' => $subject->id,
        'topic_id' => $topic->id,
        'unit_id' => null,
    ]);

    $card->delete();

    $this->actingAs($this->teacher, 'sanctum');
    $this->deleteJson('/api/admin/materials-v2/settings/subjects/'.$subject->id)
        ->assertStatus(204);

    $this->assertSoftDeleted('material_subjects', ['id' => $subject->id]);
});

test('teacher can delete topic when only soft-deleted unit usage exists', function () {
    $subject = MaterialSubject::query()->create([
        'user_id' => $this->teacher->id,
        'name' => 'Kunst',
    ]);
    $topic = $subject->topics()->create(['name' => 'Malerei']);
    $unit = $topic->units()->create(['name' => 'Aquarell']);

    $card = MaterialCard::query()->create([
        'school_id' => $this->teacher->school_id,
        'user_id' => $this->teacher->id,
        'title' => 'Gelöschte Karte',
        'status' => 'inbox',
    ]);

    MaterialCardClassification::query()->create([
        'material_card_id' => $card->id,
        'subject_id' => $subject->id,
        'topic_id' => $topic->id,
        'unit_id' => $unit->id,
    ]);

    $card->delete();

    $this->actingAs($this->teacher, 'sanctum');
    $this->deleteJson('/api/admin/materials-v2/settings/topics/'.$topic->id)
        ->assertStatus(204);

    $this->assertSoftDeleted('material_topics', ['id' => $topic->id]);
});

test('teacher can delete unit when only soft-deleted unit usage exists', function () {
    $subject = MaterialSubject::query()->create([
        'user_id' => $this->teacher->id,
        'name' => 'Musik',
    ]);
    $topic = $subject->topics()->create(['name' => 'Rhythmus']);
    $unit = $topic->units()->create(['name' => 'Taktarten']);

    $card = MaterialCard::query()->create([
        'school_id' => $this->teacher->school_id,
        'user_id' => $this->teacher->id,
        'title' => 'Gelöschte Karte',
        'status' => 'inbox',
    ]);

    MaterialCardClassification::query()->create([
        'material_card_id' => $card->id,
        'subject_id' => $subject->id,
        'topic_id' => $topic->id,
        'unit_id' => $unit->id,
    ]);

    $card->delete();

    $this->actingAs($this->teacher, 'sanctum');
    $this->deleteJson('/api/admin/materials-v2/settings/units/'.$unit->id)
        ->assertStatus(204);

    $this->assertSoftDeleted('material_units', ['id' => $unit->id]);
});

test('config marks used taxonomy items as not deletable', function () {
    $subject = MaterialSubject::query()->create([
        'user_id' => $this->teacher->id,
        'name' => 'Lehrpläne',
    ]);
    $topic = $subject->topics()->create(['name' => 'Informatik']);
    $unit = $topic->units()->create(['name' => 'Tagesschule']);

    $card = MaterialCard::query()->create([
        'school_id' => $this->teacher->school_id,
        'user_id' => $this->teacher->id,
        'title' => 'Testkarte',
        'status' => 'inbox',
    ]);

    MaterialCardClassification::query()->create([
        'material_card_id' => $card->id,
        'subject_id' => $subject->id,
        'topic_id' => $topic->id,
        'unit_id' => $unit->id,
    ]);

    $this->actingAs($this->teacher, 'sanctum');

    $response = $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200);

    $tree = collect($response->json('classification_tree', []));
    $subjectNode = $tree->firstWhere('id', $subject->id);

    expect($subjectNode)->not->toBeNull()
        ->and((bool) ($subjectNode['can_delete'] ?? true))->toBeFalse();

    $topicNode = collect($subjectNode['topics'] ?? [])->firstWhere('id', $topic->id);
    expect($topicNode)->not->toBeNull()
        ->and((bool) ($topicNode['can_delete'] ?? true))->toBeFalse();

    $unitNode = collect($topicNode['units'] ?? [])->firstWhere('id', $unit->id);
    expect($unitNode)->not->toBeNull()
        ->and((bool) ($unitNode['can_delete'] ?? true))->toBeFalse();
});

test('config ignores soft-deleted cards when evaluating taxonomy usage', function () {
    $subject = MaterialSubject::query()->create([
        'user_id' => $this->teacher->id,
        'name' => 'Physik',
    ]);
    $topic = $subject->topics()->create(['name' => 'Optik']);
    $unit = $topic->units()->create(['name' => 'Linsen']);

    $card = MaterialCard::query()->create([
        'school_id' => $this->teacher->school_id,
        'user_id' => $this->teacher->id,
        'title' => 'Gelöschte Karte',
        'status' => 'inbox',
    ]);

    MaterialCardClassification::query()->create([
        'material_card_id' => $card->id,
        'subject_id' => $subject->id,
        'topic_id' => $topic->id,
        'unit_id' => $unit->id,
    ]);

    $card->delete();

    $this->actingAs($this->teacher, 'sanctum');

    $response = $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertStatus(200);

    $tree = collect($response->json('classification_tree', []));
    $subjectNode = $tree->firstWhere('id', $subject->id);
    expect($subjectNode)->not->toBeNull()
        ->and((bool) ($subjectNode['can_delete'] ?? false))->toBeTrue();

    $topicNode = collect($subjectNode['topics'] ?? [])->firstWhere('id', $topic->id);
    expect($topicNode)->not->toBeNull()
        ->and((bool) ($topicNode['can_delete'] ?? false))->toBeTrue();

    $unitNode = collect($topicNode['units'] ?? [])->firstWhere('id', $unit->id);
    expect($unitNode)->not->toBeNull()
        ->and((bool) ($unitNode['can_delete'] ?? false))->toBeTrue();
});

test('config keeps topic deletable without unit usage while subject follows lower-level usage', function () {
    $subject = MaterialSubject::query()->create([
        'user_id' => $this->teacher->id,
        'name' => 'Geschichte',
    ]);
    $topic = $subject->topics()->create(['name' => 'Mittelalter']);
    $unit = $topic->units()->create(['name' => 'Kreuzzüge']);

    $subjectLevelCard = MaterialCard::query()->create([
        'school_id' => $this->teacher->school_id,
        'user_id' => $this->teacher->id,
        'title' => 'Subjekt-Ebene',
        'status' => 'inbox',
    ]);
    MaterialCardClassification::query()->create([
        'material_card_id' => $subjectLevelCard->id,
        'subject_id' => $subject->id,
        'topic_id' => null,
        'unit_id' => null,
    ]);

    $topicLevelCard = MaterialCard::query()->create([
        'school_id' => $this->teacher->school_id,
        'user_id' => $this->teacher->id,
        'title' => 'Thema-Ebene',
        'status' => 'inbox',
    ]);
    MaterialCardClassification::query()->create([
        'material_card_id' => $topicLevelCard->id,
        'subject_id' => $subject->id,
        'topic_id' => $topic->id,
        'unit_id' => null,
    ]);

    $this->actingAs($this->teacher, 'sanctum');
    $response = $this->getJson('/api/admin/materials-v2/settings/config')->assertStatus(200);

    $tree = collect($response->json('classification_tree', []));
    $subjectNode = $tree->firstWhere('id', $subject->id);
    expect($subjectNode)->not->toBeNull()
        ->and((bool) ($subjectNode['can_delete'] ?? false))->toBeFalse(); // topic level is lower than subject

    $topicNode = collect($subjectNode['topics'] ?? [])->firstWhere('id', $topic->id);
    expect($topicNode)->not->toBeNull()
        ->and((bool) ($topicNode['can_delete'] ?? false))->toBeTrue();

    $unitNode = collect($topicNode['units'] ?? [])->firstWhere('id', $unit->id);
    expect($unitNode)->not->toBeNull()
        ->and((bool) ($unitNode['can_delete'] ?? false))->toBeTrue();
});

test('config keeps taxonomy payload query count bounded', function () {
    $workspace = MaterialWorkspace::query()
        ->where('user_id', (int) $this->teacher->id)
        ->firstOrFail();

    $subject = MaterialSubject::query()->create([
        'user_id' => $this->teacher->id,
        'workspace_id' => $workspace->id,
        'name' => 'Biologie',
        'sort_order' => 2,
    ]);
    $topic = $subject->topics()->create([
        'name' => 'Zellen',
        'sort_order' => 1,
    ]);
    $unit = $topic->units()->create([
        'name' => 'Mikroskopie',
        'sort_order' => 1,
    ]);

    $card = MaterialCard::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->teacher->id,
        'workspace_id' => $workspace->id,
        'title' => 'Zellen Material',
        'status' => 'inbox',
        'keywords' => [],
    ]);

    MaterialCardClassification::query()->create([
        'material_card_id' => $card->id,
        'subject_id' => $subject->id,
        'topic_id' => $topic->id,
        'unit_id' => $unit->id,
    ]);

    $this->actingAs($this->teacher, 'sanctum');

    DB::flushQueryLog();
    DB::enableQueryLog();

    $response = $this->getJson('/api/admin/materials-v2/settings/config')
        ->assertSuccessful();

    $queries = collect(DB::getQueryLog());
    $queryCount = $queries->count();
    $schemaQueries = $queries
        ->pluck('query')
        ->filter(fn (string $query): bool => str_contains(strtolower($query), 'information_schema'))
        ->values()
        ->all();
    DB::disableQueryLog();

    $tree = collect($response->json('classification_tree', []));
    $subjectNode = $tree->firstWhere('id', $subject->id);
    $topicNode = collect($subjectNode['topics'] ?? [])->firstWhere('id', $topic->id);
    $unitNode = collect($topicNode['units'] ?? [])->firstWhere('id', $unit->id);

    expect($subjectNode['name'] ?? null)->toBe('Biologie')
        ->and($topicNode['name'] ?? null)->toBe('Zellen')
        ->and($unitNode['name'] ?? null)->toBe('Mikroskopie')
        ->and($queryCount)->toBeLessThan(70)
        ->and($schemaQueries)->toBe([]);
});

test('subject and material card are assigned to active workspace', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $workspaceId = (int) MaterialWorkspace::query()
        ->where('user_id', (int) $this->teacher->id)
        ->where('is_default', true)
        ->value('id');

    if ($workspaceId <= 0) {
        $workspaceId = (int) $this->getJson('/api/admin/materials-v2/settings/config')->json('workspace.id');
    }

    $subjectResponse = $this->postJson('/api/admin/materials-v2/settings/subjects', [
        'data' => [
            'name' => 'Biologie',
        ],
    ])->assertStatus(200);

    $subjectId = (int) $subjectResponse->json('data.id');

    $card = app(MaterialService::class)->createCard($this->teacher, [
        'title' => 'Zellenlehre',
        'classifications' => [
            [
                'subject' => 'Biologie',
                'topic' => 'Zellen',
                'unit' => 'Mikroskopie',
            ],
        ],
    ]);

    $this->assertDatabaseHas('material_subjects', [
        'id' => $subjectId,
        'user_id' => (int) $this->teacher->id,
        'workspace_id' => $workspaceId,
    ]);

    $this->assertDatabaseHas('material_cards', [
        'id' => $card->id,
        'user_id' => (int) $this->teacher->id,
        'workspace_id' => $workspaceId,
    ]);
});

test('material card mutations reject active URL schemes', function () {
    $this->actingAs($this->teacher, 'sanctum');

    $card = MaterialCard::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->teacher->id,
        'title' => 'Existing card',
    ]);

    $this->putJson("/api/admin/materials-v2/settings/cards/{$card->id}", [
        'data' => [
            'title' => 'Existing card',
            'source_url' => 'vbscript:msgbox(1)',
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['data.source_url']);
});

test('material resources suppress unsafe legacy URLs', function () {
    $card = MaterialCard::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->teacher->id,
        'title' => 'Legacy unsafe URL',
        'source_url' => 'javascript:alert(1)',
    ]);
    $card->attachments()->create([
        'attachment_type' => MaterialCardAttachment::TYPE_LINK,
        'name' => 'Legacy link',
        'url' => 'data:text/html,<script>alert(1)</script>',
        'source_url' => 'vbscript:msgbox(1)',
    ]);

    $payload = (new MaterialCardResource($card->load('attachments')))
        ->response()
        ->getData(true)['data'];

    expect($payload['source_url'])->toBeNull()
        ->and($payload['attachments'][0]['url'])->toBeNull()
        ->and($payload['attachments'][0]['source_url'])->toBeNull();
});

test('teacher may manage own material types', function () {
    $this->actingAs($this->teacher, 'sanctum');

    $this->postJson('/api/admin/materials-v2/settings/types', [
        'data' => [
            'name' => 'Mein Eigener Typ',
        ],
    ])->assertStatus(200)
        ->assertJsonFragment([
            'value' => 'Mein Eigener Typ',
        ]);
});

test('material types are separated per user', function () {
    $this->actingAs($this->teacher, 'sanctum');

    $this->postJson('/api/admin/materials-v2/settings/types', [
        'data' => [
            'name' => 'Nur Lehrer A',
        ],
    ])->assertStatus(200);

    $otherTeacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'other-teacher-types@materials.test',
    ]);
    $otherTeacher->assignRole('materials_moderator');

    $this->actingAs($otherTeacher, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/types')->assertSuccessful()->assertJsonMissing(['value' => 'Nur Lehrer A']);
});

test('admin may manage school status values and teachers can use them', function () {
    $this->actingAs($this->admin, 'sanctum');

    $response = $this->postJson('/api/admin/materials-v2/settings/statuses', [
        'data' => [
            'label' => 'Zur Freigabe',
            'color' => '#123abc',
        ],
    ])->assertStatus(200)
        ->assertJsonPath('data.label', 'Zur Freigabe')
        ->assertJsonPath('data.color', '#123abc');

    $statusId = (int) $response->json('data.id');

    $this->putJson('/api/admin/materials-v2/settings/statuses/'.$statusId, [
        'data' => [
            'label' => 'Zur Freigabe intern',
            'color' => '#44aa66',
        ],
    ])->assertStatus(200)
        ->assertJsonPath('data.label', 'Zur Freigabe intern')
        ->assertJsonPath('data.color', '#44aa66');

    $this->actingAs($this->teacher, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')->assertSuccessful()->assertJsonFragment(['label' => 'Zur Freigabe intern']);
});

test('teacher cannot manage school status values', function () {
    $this->actingAs($this->teacher, 'sanctum');

    $this->postJson('/api/admin/materials-v2/settings/statuses', [
        'data' => [
            'label' => 'Freigegeben',
        ],
    ])->assertStatus(403);
});

test('admin can update school max upload size and upload is validated against it', function () {
    Storage::fake('local');

    $this->actingAs($this->admin, 'sanctum');

    $this->putJson('/api/admin/materials-v2/settings/file-settings', [
        'data' => [
            'max_upload_size_kb' => 100,
        ],
    ])->assertStatus(200)
        ->assertJsonPath('data.max_upload_size_kb', 100);

    $schoolTool = SchoolTool::query()->where('school_id', $this->school->id)->first();
    expect((int) ($schoolTool?->material_max_file_upload_size ?? 0))->toBe(100);

    $item = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->teacher->id,
    ]);

    $this->actingAs($this->teacher, 'sanctum');

    $this->post(
        '/api/admin/materials-v2/items/'.$item->id.'/attachments',
        ['attachments' => [UploadedFile::fake()->create('zu-gross.pdf', 120, 'application/pdf')]],
        ['Accept' => 'application/json']
    )->assertStatus(422);

    $this->post('/api/admin/materials-v2/items/'.$item->id.'/attachments', [
        'attachments' => [UploadedFile::fake()->create('ok.pdf', 90, 'application/pdf')],
    ])->assertStatus(200);
});

test('teacher cannot update school max upload size', function () {
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson('/api/admin/materials-v2/settings/file-settings', [
        'data' => [
            'max_upload_size_kb' => 100,
        ],
    ])->assertStatus(403);
});

test('teacher can update own materials pagination setting', function () {
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson('/api/admin/materials-v2/settings/user-settings', [
        'data' => [
            'materials_pagination_number' => 12,
        ],
    ])->assertStatus(200)
        ->assertJsonPath('data.materials_pagination_number', 12);

    expect((int) $this->teacher->fresh()->materials_pagination_number)->toBe(12);
});

test('index returns only own cards', function () {
    $otherTeacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'other-teacher@materials.test',
    ]);
    $otherTeacher->assignRole('teacher');

    MaterialCard::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->teacher->id,
        'title' => 'Eigene Karte',
        'status' => 'inbox',
        'keywords' => [],
    ]);
    MaterialCard::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $otherTeacher->id,
        'title' => 'Fremde Karte',
        'status' => 'inbox',
        'keywords' => [],
    ]);

    $this->actingAs($this->teacher, 'sanctum');

    $response = $this->getJson('/api/admin/materials-v2/settings/cards');

    $response->assertStatus(200);
    $titles = collect($response->json('data'))->pluck('title')->all();

    expect($titles)->toContain('Eigene Karte')
        ->and($titles)->not->toContain('Fremde Karte');
});

test('settings index returns compact card summaries', function () {
    $sourceText = str_repeat('Materialtext ', 50);
    $notes = str_repeat('Notiz ', 80);
    $card = MaterialCard::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->teacher->id,
        'title' => 'Kompakte Payload',
        'source_text' => $sourceText,
        'notes' => $notes,
        'keywords' => ['vollständig', 'nur-im-detail'],
    ]);
    MaterialCardAttachment::query()->create([
        'material_card_id' => $card->id,
        'attachment_type' => MaterialCardAttachment::TYPE_FILE,
        'name' => 'intern.pdf',
        'file_path' => 'materials/cards/private/intern.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 1234,
    ]);

    $this->actingAs($this->teacher, 'sanctum');

    $index = $this->getJson('/api/admin/materials-v2/settings/cards?search=Kompakte%20Payload')
        ->assertSuccessful()
        ->assertJsonPath('data.0.id', $card->id)
        ->assertJsonPath('data.0.details_loaded', false)
        ->assertJsonMissingPath('data.0.keywords')
        ->assertJsonMissingPath('data.0.attachments.0.file_path')
        ->assertJsonPath('data.0.attachments.0.download_url', null);

    expect(mb_strlen((string) $index->json('data.0.source_text')))->toBe(320)
        ->and(mb_strlen((string) $index->json('data.0.notes')))->toBe(320);
});

test('index can filter by subject topic and unit', function () {
    $this->actingAs($this->teacher, 'sanctum');

    app(MaterialService::class)->createCard($this->teacher, [
        'title' => 'Mathematik Brüche',
        'classifications' => [
            ['subject' => 'Mathematik', 'topic' => 'Algebra', 'unit' => 'Brüche'],
        ],
    ]);

    app(MaterialService::class)->createCard($this->teacher, [
        'title' => 'Mathematik Gleichungen',
        'classifications' => [
            ['subject' => 'Mathematik', 'topic' => 'Algebra', 'unit' => 'Gleichungen'],
        ],
    ]);

    app(MaterialService::class)->createCard($this->teacher, [
        'title' => 'Deutsch Grammatik',
        'classifications' => [
            ['subject' => 'Deutsch', 'topic' => 'Grammatik', 'unit' => 'Zeitformen'],
        ],
    ]);

    $subjectResponse = $this->getJson('/api/admin/materials-v2/settings/cards?'.http_build_query([
        'subject' => 'Mathematik',
    ]));
    $subjectResponse->assertStatus(200);
    $subjectTitles = collect($subjectResponse->json('data'))->pluck('title')->all();
    expect($subjectTitles)->toContain('Mathematik Brüche')
        ->and($subjectTitles)->toContain('Mathematik Gleichungen')
        ->and($subjectTitles)->not->toContain('Deutsch Grammatik');

    $topicResponse = $this->getJson('/api/admin/materials-v2/settings/cards?'.http_build_query([
        'subject' => 'Mathematik',
        'topic' => 'Algebra',
    ]));
    $topicResponse->assertStatus(200);
    $topicTitles = collect($topicResponse->json('data'))->pluck('title')->all();
    expect($topicTitles)->toContain('Mathematik Brüche')
        ->and($topicTitles)->toContain('Mathematik Gleichungen')
        ->and($topicTitles)->not->toContain('Deutsch Grammatik');

    $unitResponse = $this->getJson('/api/admin/materials-v2/settings/cards?'.http_build_query([
        'subject' => 'Mathematik',
        'topic' => 'Algebra',
        'unit' => 'Brüche',
    ]));
    $unitResponse->assertStatus(200);
    $unitTitles = collect($unitResponse->json('data'))->pluck('title')->all();
    expect($unitTitles)->toContain('Mathematik Brüche')
        ->and($unitTitles)->not->toContain('Mathematik Gleichungen')
        ->and($unitTitles)->not->toContain('Deutsch Grammatik');
});

test('index uses user specific materials pagination number', function () {
    $this->teacher->update([
        'materials_pagination_number' => 2,
    ]);

    foreach (range(1, 5) as $index) {
        MaterialCard::factory()->create([
            'school_id' => $this->school->id,
            'user_id' => $this->teacher->id,
            'title' => 'Eigene Karte '.$index,
            'status' => 'inbox',
            'keywords' => [],
        ]);
    }

    $this->actingAs($this->teacher, 'sanctum');

    $pageOne = $this->getJson('/api/admin/materials-v2/settings/cards?page=1');
    $pageOne->assertStatus(200)
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.last_page', 3);
    expect(count($pageOne->json('data')))->toBe(2);

    $pageThree = $this->getJson('/api/admin/materials-v2/settings/cards?page=3');
    $pageThree->assertStatus(200)
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.current_page', 3)
        ->assertJsonPath('meta.last_page', 3);
    expect(count($pageThree->json('data')))->toBe(1);
});

test('owner protection blocks update from another teacher', function () {
    $owner = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'owner@materials.test',
    ]);
    $owner->assignRole('teacher');

    $card = MaterialCard::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $owner->id,
        'title' => 'Private Karte',
        'status' => 'inbox',
        'keywords' => [],
    ]);

    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson('/api/admin/materials-v2/settings/cards/'.$card->id, [
        'data' => [
            'title' => 'Manipuliert',
            'status' => 'done',
        ],
    ])->assertStatus(403);
});

test('shared settings prohibit editing read-only linked material', function () {
    if (! Schema::hasTable('material_inbox_imports') || ! Schema::hasColumn('material_inbox_imports', 'import_mode')) {
        $this->markTestSkipped('Linked inbox import mode is not available.');
    }

    $card = createLinkedImportedCard(
        targetUser: $this->teacher,
        school: $this->school,
        schoolyear: $this->schoolyear,
        permission: MaterialShareTarget::PERMISSION_READ_ONLY,
    );
    $importBeforeUnlink = MaterialInboxImport::query()
        ->where('target_user_id', (int) $this->teacher->id)
        ->where('target_material_card_id', (int) $card->id)
        ->where('import_mode', MaterialInboxImport::MODE_LINK)
        ->latest('id')
        ->first();
    expect($importBeforeUnlink)->not->toBeNull();
    $ruleId = (int) ($importBeforeUnlink?->source_rule_id ?? 0);
    expect($ruleId)->toBeGreaterThan(0);

    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson('/api/admin/materials-v2/settings/cards/'.$card->id, [
        'data' => [
            'title' => 'Geändert',
            'status' => MaterialCard::STATUS_DONE,
        ],
    ])->assertStatus(403);
});

test('material reads do not synchronize linked card data or files', function () {
    if (! Schema::hasTable('material_inbox_imports') || ! Schema::hasColumn('material_inbox_imports', 'import_mode')) {
        $this->markTestSkipped('Linked inbox import mode is not available.');
    }

    Storage::fake('local');
    Storage::fake('public');
    Storage::fake('s3');

    $linkedCard = createLinkedImportedCard(
        targetUser: $this->teacher,
        school: $this->school,
        schoolyear: $this->schoolyear,
        permission: MaterialShareTarget::PERMISSION_READ_ONLY,
    );

    $linkImport = MaterialInboxImport::query()
        ->where('target_user_id', (int) $this->teacher->id)
        ->where('target_material_card_id', (int) $linkedCard->id)
        ->where('import_mode', MaterialInboxImport::MODE_LINK)
        ->latest('id')
        ->firstOrFail();
    $sourceCard = MaterialCard::query()->findOrFail((int) $linkImport->source_material_id);

    $sourcePath = 'materials/source/source-document.txt';
    $targetPath = 'materials/target/target-document.txt';
    Storage::disk('local')->put($sourcePath, 'source');
    Storage::disk('local')->put($targetPath, 'target');

    MaterialCardAttachment::query()->create([
        'material_card_id' => (int) $sourceCard->id,
        'attachment_type' => MaterialCardAttachment::TYPE_FILE,
        'name' => 'Source document.txt',
        'file_path' => $sourcePath,
        'mime_type' => 'text/plain',
        'size_bytes' => 6,
    ]);
    MaterialCardAttachment::query()->create([
        'material_card_id' => (int) $linkedCard->id,
        'attachment_type' => MaterialCardAttachment::TYPE_FILE,
        'name' => 'Target document.txt',
        'file_path' => $targetPath,
        'mime_type' => 'text/plain',
        'size_bytes' => 6,
    ]);
    Queue::fake();
    app(MaterialService::class)->updateCard(
        $sourceCard,
        [
            'title' => 'Updated source title',
            'source_url' => $sourceCard->source_url,
            'source_text' => $sourceCard->source_text,
            'type' => $sourceCard->type,
            'status' => $sourceCard->status,
            'notes' => $sourceCard->notes,
        ],
        $sourceCard->user()->firstOrFail(),
    );
    Queue::assertPushed(
        SynchronizeMaterialLinkedContent::class,
        fn (SynchronizeMaterialLinkedContent $job): bool => $job->targetUserId === (int) $this->teacher->id,
    );

    $this->actingAs($this->teacher, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/config')->assertSuccessful();
    $this->getJson('/api/admin/materials-v2/settings/cards')->assertSuccessful();

    expect($linkedCard->fresh()->title)->toBe('Verlinkte Kopie');
    $this->assertDatabaseHas('material_card_attachments', [
        'material_card_id' => (int) $linkedCard->id,
        'file_path' => $targetPath,
    ]);
    Storage::disk('local')->assertExists($targetPath);

    (new SynchronizeMaterialLinkedContent((int) $this->teacher->id))
        ->handle(app(MaterialService::class));

    expect($linkedCard->fresh()->title)->toBe('Updated source title');
    $this->assertDatabaseMissing('material_card_attachments', [
        'material_card_id' => (int) $linkedCard->id,
        'file_path' => $targetPath,
    ]);
    Storage::disk('local')->assertMissing($targetPath);

    $synchronizedAttachment = MaterialCardAttachment::query()
        ->where('material_card_id', (int) $linkedCard->id)
        ->where('name', 'Source document.txt')
        ->first();
    expect($synchronizedAttachment)->not->toBeNull();
    Storage::disk('local')->assertExists((string) $synchronizedAttachment?->file_path);
});

test('linked topic name is synchronized by the explicit synchronization job and not by reads', function () {
    if (
        ! Schema::hasTable('material_inbox_imports')
        || ! Schema::hasColumn('material_inbox_imports', 'import_mode')
        || ! Schema::hasTable('material_topic_inbox_imports')
    ) {
        $this->markTestSkipped('Linked topic inbox import tables are not available.');
    }

    $linkedCard = createLinkedImportedCard(
        targetUser: $this->teacher,
        school: $this->school,
        schoolyear: $this->schoolyear,
        permission: MaterialShareTarget::PERMISSION_READ_ONLY,
    );

    $linkImport = MaterialInboxImport::query()
        ->where('target_user_id', (int) $this->teacher->id)
        ->where('target_material_card_id', (int) $linkedCard->id)
        ->where('import_mode', MaterialInboxImport::MODE_LINK)
        ->latest('id')
        ->first();
    expect($linkImport)->not->toBeNull();

    $sourceCard = MaterialCard::query()->find((int) ($linkImport?->source_material_id ?? 0));
    expect($sourceCard)->not->toBeNull();

    $sourceSubject = MaterialSubject::query()->create([
        'user_id' => (int) ($sourceCard?->user_id ?? 0),
        'name' => 'Quelle Fach',
    ]);
    $sourceTopic = MaterialTopic::query()->create([
        'subject_id' => (int) $sourceSubject->id,
        'name' => 'Quelle Thema Alt',
    ]);
    MaterialCardClassification::query()->create([
        'material_card_id' => (int) ($sourceCard?->id ?? 0),
        'subject_id' => (int) $sourceSubject->id,
        'topic_id' => (int) $sourceTopic->id,
        'unit_id' => null,
    ]);

    $targetSubject = MaterialSubject::query()->create([
        'user_id' => (int) $this->teacher->id,
        'name' => 'Ziel Fach',
    ]);
    $targetTopic = MaterialTopic::query()->create([
        'subject_id' => (int) $targetSubject->id,
        'name' => 'Ziel Thema Alt',
    ]);
    MaterialCardClassification::query()->create([
        'material_card_id' => (int) $linkedCard->id,
        'subject_id' => (int) $targetSubject->id,
        'topic_id' => (int) $targetTopic->id,
        'unit_id' => null,
    ]);

    MaterialTopicInboxImport::query()->create([
        'target_user_id' => (int) $this->teacher->id,
        'target_topic_id' => (int) $targetTopic->id,
        'source_rule_id' => (int) ($linkImport?->source_rule_id ?? 0),
        'source_school_id' => (int) $this->school->id,
        'source_topic_id' => (int) $sourceTopic->id,
        'imported_at' => now(),
    ]);

    Queue::fake();
    app(MaterialService::class)->updateTopic(
        $sourceCard->user()->firstOrFail(),
        $sourceTopic,
        'Quelle Thema Neu',
    );
    Queue::assertPushed(
        SynchronizeMaterialLinkedContent::class,
        fn (SynchronizeMaterialLinkedContent $job): bool => $job->targetUserId === (int) $this->teacher->id,
    );

    $this->actingAs($this->teacher, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/cards')->assertSuccessful();
    $this->getJson('/api/admin/materials-v2/settings/config')->assertSuccessful();

    $this->assertDatabaseHas('material_topics', [
        'id' => (int) $targetTopic->id,
        'name' => 'Ziel Thema Alt',
    ]);

    (new SynchronizeMaterialLinkedContent((int) $this->teacher->id))
        ->handle(app(MaterialService::class));

    expect($targetTopic->fresh()->name)->toBe('Quelle Thema Neu');
});

test('linked unit name is synchronized by the explicit synchronization job and not by reads', function () {
    if (
        ! Schema::hasTable('material_inbox_imports')
        || ! Schema::hasColumn('material_inbox_imports', 'import_mode')
        || ! Schema::hasTable('material_unit_inbox_imports')
    ) {
        $this->markTestSkipped('Linked unit inbox import tables are not available.');
    }

    $linkedCard = createLinkedImportedCard(
        targetUser: $this->teacher,
        school: $this->school,
        schoolyear: $this->schoolyear,
        permission: MaterialShareTarget::PERMISSION_READ_ONLY,
    );

    $linkImport = MaterialInboxImport::query()
        ->where('target_user_id', (int) $this->teacher->id)
        ->where('target_material_card_id', (int) $linkedCard->id)
        ->where('import_mode', MaterialInboxImport::MODE_LINK)
        ->latest('id')
        ->first();
    expect($linkImport)->not->toBeNull();

    $sourceCard = MaterialCard::query()->find((int) ($linkImport?->source_material_id ?? 0));
    expect($sourceCard)->not->toBeNull();

    $sourceSubject = MaterialSubject::query()->create([
        'user_id' => (int) ($sourceCard?->user_id ?? 0),
        'name' => 'Quelle Fach',
    ]);
    $sourceTopic = MaterialTopic::query()->create([
        'subject_id' => (int) $sourceSubject->id,
        'name' => 'Quelle Thema',
    ]);
    $sourceUnit = MaterialUnit::query()->create([
        'topic_id' => (int) $sourceTopic->id,
        'name' => 'Quelle Einheit Alt',
    ]);
    MaterialCardClassification::query()->create([
        'material_card_id' => (int) ($sourceCard?->id ?? 0),
        'subject_id' => (int) $sourceSubject->id,
        'topic_id' => (int) $sourceTopic->id,
        'unit_id' => (int) $sourceUnit->id,
    ]);

    $targetSubject = MaterialSubject::query()->create([
        'user_id' => (int) $this->teacher->id,
        'name' => 'Ziel Fach',
    ]);
    $targetTopic = MaterialTopic::query()->create([
        'subject_id' => (int) $targetSubject->id,
        'name' => 'Ziel Thema',
    ]);
    $targetUnit = MaterialUnit::query()->create([
        'topic_id' => (int) $targetTopic->id,
        'name' => 'Ziel Einheit Alt',
    ]);
    MaterialCardClassification::query()->create([
        'material_card_id' => (int) $linkedCard->id,
        'subject_id' => (int) $targetSubject->id,
        'topic_id' => (int) $targetTopic->id,
        'unit_id' => (int) $targetUnit->id,
    ]);

    MaterialUnitInboxImport::query()->create([
        'target_user_id' => (int) $this->teacher->id,
        'target_unit_id' => (int) $targetUnit->id,
        'source_rule_id' => (int) ($linkImport?->source_rule_id ?? 0),
        'source_school_id' => (int) $this->school->id,
        'source_unit_id' => (int) $sourceUnit->id,
        'imported_at' => now(),
    ]);

    Queue::fake();
    app(MaterialService::class)->updateUnit(
        $sourceCard->user()->firstOrFail(),
        $sourceUnit,
        'Quelle Einheit Neu',
    );
    Queue::assertPushed(
        SynchronizeMaterialLinkedContent::class,
        fn (SynchronizeMaterialLinkedContent $job): bool => $job->targetUserId === (int) $this->teacher->id,
    );

    $this->actingAs($this->teacher, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/cards')->assertSuccessful();
    $this->getJson('/api/admin/materials-v2/settings/config')->assertSuccessful();

    $this->assertDatabaseHas('material_units', [
        'id' => (int) $targetUnit->id,
        'name' => 'Ziel Einheit Alt',
    ]);

    (new SynchronizeMaterialLinkedContent((int) $this->teacher->id))
        ->handle(app(MaterialService::class));

    expect($targetUnit->fresh()->name)->toBe('Quelle Einheit Neu');
});

test('shared settings keep editing writeable linked material', function () {
    if (! Schema::hasTable('material_inbox_imports') || ! Schema::hasColumn('material_inbox_imports', 'import_mode')) {
        $this->markTestSkipped('Linked inbox import mode is not available.');
    }

    $card = createLinkedImportedCard(
        targetUser: $this->teacher,
        school: $this->school,
        schoolyear: $this->schoolyear,
        permission: MaterialShareTarget::PERMISSION_READ_WRITE,
    );

    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson('/api/admin/materials-v2/settings/cards/'.$card->id, [
        'data' => [
            'title' => 'Geändert',
            'status' => MaterialCard::STATUS_DONE,
        ],
    ])->assertStatus(200)
        ->assertJsonPath('title', 'Geändert');

    $indexAfterUpdate = $this->getJson('/api/admin/materials-v2/settings/cards')
        ->assertStatus(200);

    $updatedCardRow = collect($indexAfterUpdate->json('data'))
        ->first(fn ($row) => (int) ($row['id'] ?? 0) === (int) $card->id);
    expect((string) ($updatedCardRow['title'] ?? ''))->toBe('Geändert');

    $import = MaterialInboxImport::query()
        ->where('target_material_card_id', (int) $card->id)
        ->latest('id')
        ->first();
    expect($import)->not->toBeNull();

    $sourceCard = MaterialCard::query()->find((int) ($import?->source_material_id ?? 0));
    expect($sourceCard)->not->toBeNull();
    expect((string) ($sourceCard?->title ?? ''))->toBe('Geändert');
});

test('linked material with lesen schreiben synchronizes source attachments explicitly on equal timestamps', function () {
    if (! Schema::hasTable('material_inbox_imports') || ! Schema::hasColumn('material_inbox_imports', 'import_mode')) {
        $this->markTestSkipped('Linked inbox import mode is not available.');
    }

    $card = createLinkedImportedCard(
        targetUser: $this->teacher,
        school: $this->school,
        schoolyear: $this->schoolyear,
        permission: MaterialShareTarget::PERMISSION_READ_WRITE,
    );

    $import = MaterialInboxImport::query()
        ->where('target_material_card_id', (int) $card->id)
        ->latest('id')
        ->first();
    expect($import)->not->toBeNull();

    $sourceCard = MaterialCard::query()->find((int) ($import?->source_material_id ?? 0));
    expect($sourceCard)->not->toBeNull();

    MaterialCardAttachment::query()->create([
        'material_card_id' => (int) ($sourceCard?->id ?? 0),
        'attachment_type' => MaterialCardAttachment::TYPE_LINK,
        'name' => 'Quelle',
        'url' => 'https://example.org/source',
    ]);

    MaterialCard::query()
        ->whereIn('id', [(int) ($sourceCard?->id ?? 0), (int) $card->id])
        ->update(['updated_at' => now()->startOfSecond()]);

    $this->actingAs($this->teacher, 'sanctum');

    $this->getJson('/api/admin/materials-v2/settings/cards')
        ->assertStatus(200)
        ->assertJsonCount(0, 'data.0.attachments');

    (new SynchronizeMaterialLinkedContent((int) $this->teacher->id))
        ->handle(app(MaterialService::class));

    $this->getJson('/api/admin/materials-v2/settings/cards')
        ->assertStatus(200)
        ->assertJsonPath('data.0.attachments.0.name', 'Quelle')
        ->assertJsonPath('data.0.attachments.0.url', 'https://example.org/source');
});
