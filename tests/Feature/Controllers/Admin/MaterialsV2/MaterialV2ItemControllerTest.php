<?php

use App\Jobs\MaterialsV2\ProcessMaterialV2Item;
use App\Models\Licence;
use App\Models\MaterialV2Attachment;
use App\Models\MaterialV2Category;
use App\Models\MaterialV2Cluster;
use App\Models\MaterialV2Item;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\MaterialsV2\MaterialV2DocumentTextExtractor;
use App\Services\MaterialsV2\MaterialV2KeywordService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Spatie\Permission\Models\Role;

require_once dirname(__DIR__, 4).'/Support/VerifiedHopperAccounts.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::firstOrCreate(['name' => 'materials_admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'materials_moderator', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);

    $this->school = School::factory()->create();
    $this->schoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'materials_visible_admin' => true,
        'materials_visible_user' => true,
        'material_max_file_upload_size' => 20480,
    ]);

    $this->user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->user->assignRole('materials_admin');

    $this->otherUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->otherUser->assignRole('materials_admin');

    $licence = moduleLicenceForTests('Materialientool', [
        'name' => 'Materialientool',
        'long_name' => 'Materialientool',
        'is_selectable' => true,
    ]);
    $this->school->licences()->attach($licence->id, [
        'valid_until' => now()->addYear()->toDateString(),
    ]);
});

it('requires authentication', function () {
    $this->getJson('/api/admin/materials-v2/items')->assertUnauthorized();
    $this->postJson('/api/admin/materials-v2/categories', ['name' => 'Biologie'])->assertUnauthorized();
    $this->putJson('/api/admin/materials-v2/categories', [
        'original_name' => 'Biologie',
        'name' => 'Naturkunde',
    ])->assertUnauthorized();
    $this->deleteJson('/api/admin/materials-v2/categories', ['name' => 'Biologie'])->assertUnauthorized();
});

it('filters multiple areas together before paginating and keeps unassigned materials in the unfiltered view', function () {
    $owner = ['school_id' => $this->school->id, 'user_id' => $this->user->id, 'category' => null];
    $titles = ['Kurs A', 'Kurs B', 'Kurs C', 'Kurs D', 'Kurs E', 'Kurs F', 'Kurs G Wellenoptik'];
    foreach ($titles as $index => $title) {
        MaterialV2Item::factory()->create([
            ...$owner,
            'title' => $title,
            'category' => $index === 0 ? 'Termine' : null,
            'system_category' => $index === 0 ? null : 'Videos',
            'link_url' => $index === 6 ? 'https://materials.example/wellenoptik' : null,
        ]);
    }
    $unassigned = MaterialV2Item::factory()->create([...$owner, 'title' => 'Kurs ohne Bereich', 'system_category' => '']);
    MaterialV2Item::factory()->create([...$owner, 'title' => 'Kurs Notiz', 'system_category' => 'Notizen']);
    MaterialV2Item::factory()->create([...$owner, 'user_id' => $this->otherUser->id, 'title' => 'Kurs privat', 'system_category' => 'Videos']);
    $this->actingAs($this->user, 'web');
    $url = '/api/admin/materials-v2/items';
    $query = http_build_query([
        'system_categories' => ['Termine', 'Videos'],
        'source_school_id' => $this->school->id,
        'per_page' => 6,
    ]);

    $this->getJson("$url?$query")->assertOk()
        ->assertJsonPath('meta.total', 7)->assertJsonPath('data.*.title', array_slice($titles, 0, 6));
    $this->getJson("$url?$query&page=2")->assertOk()
        ->assertJsonPath('meta.total', 7)->assertJsonPath('data.*.title', ['Kurs G Wellenoptik']);
    foreach (['database', 'collection', 'null'] as $driver) {
        config()->set('scout.driver', $driver);
        $this->getJson("$url?$query&search=wellenoptik")->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.*.title', ['Kurs G Wellenoptik']);
    }
    $this->getJson($url)->assertOk()
        ->assertJsonPath('meta.total', 9)->assertJsonFragment(['id' => $unassigned->id]);
    $this->getJson("$url?system_categories[]=Clusters")
        ->assertUnprocessable()->assertJsonValidationErrors('system_categories.0');
});

it('projects legacy categories and empty linked schools with strict SQL grouping', function () {
    $linkedSchool = School::factory()->create();
    $linkedSchool->licences()->attach(Licence::query()->sole()->id, [
        'valid_until' => now()->addYear()->toDateString(),
    ]);
    $linked = User::factory()->create(['school_id' => $linkedSchool->id]);
    $linked->assignRole('materials_moderator');
    linkVerifiedHopperAccountsForTests($this->user, $linked);

    foreach (['Links' => 5, 'Notizen' => 4, 'Termine' => 1, 'Unterricht' => 5] as $category => $count) {
        MaterialV2Item::factory()->count($count)->create([
            'school_id' => $this->school->id,
            'user_id' => $this->user->id,
            'category' => $category,
            'system_category' => null,
        ]);
    }
    MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->otherUser->id,
        'category' => 'Unterricht',
    ]);

    $connection = DB::connection();
    $originalMode = $connection->getDriverName() === 'mysql' ? $connection->scalar('SELECT @@SESSION.sql_mode') : null;
    if ($originalMode !== null && ! str_contains($originalMode, 'ONLY_FULL_GROUP_BY')) {
        $connection->statement('SET SESSION sql_mode = ?', [ltrim($originalMode.',ONLY_FULL_GROUP_BY', ',')]);
    }

    try {
        $this->actingAs($this->user, 'web');
        $this->getJson('/api/admin/materials-v2/config')->assertOk()
            ->assertJsonPath('items_count', 15)
            ->assertJsonPath('source_schools.*.id', [$this->school->id, $linkedSchool->id])
            ->assertJsonFragment(['name' => 'Links', 'items_count' => 5])
            ->assertJsonFragment(['name' => 'Notizen', 'items_count' => 4])
            ->assertJsonFragment(['name' => 'Termine', 'items_count' => 1])
            ->assertJsonPath('custom_category_details', [['name' => 'Unterricht', 'items_count' => 5]]);
        $this->getJson('/api/admin/materials-v2/items')->assertOk()->assertJsonPath('meta.total', 15);
        $this->getJson('/api/admin/materials-v2/items?custom_category=Unterricht')->assertOk()
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('data.0.system_category', null)
            ->assertJsonPath('data.0.custom_category', 'Unterricht');
        $this->getJson("/api/admin/materials-v2/config?source_school_id={$linkedSchool->id}")->assertOk()
            ->assertJsonPath('items_count', 0)
            ->assertJsonPath('source_schools.*.id', [$this->school->id, $linkedSchool->id]);
    } finally {
        if ($originalMode !== null && ! str_contains($originalMode, 'ONLY_FULL_GROUP_BY')) {
            $connection->statement('SET SESSION sql_mode = ?', [$originalMode]);
        }
    }
});

it('shows directly linked personal materials in both accounts and revokes the read scope on unlink', function () {
    Storage::fake('local');
    Queue::fake();
    $linkedSchool = School::factory()->create(['long_name' => 'Hop Testschule']);
    $linkedSchool->licences()->attach(Licence::query()->sole()->id, [
        'valid_until' => now()->addYear()->toDateString(),
    ]);
    $linked = User::factory()->unverified()->create(['school_id' => $linkedSchool->id]);
    $linked->assignRole('materials_moderator');

    $this->user->syncRoles(['materials_moderator']);
    linkVerifiedHopperAccountsForTests($this->user, $linked);
    $this->actingAs($this->user, 'web');

    $cluster = MaterialV2Cluster::factory()->create([
        'school_id' => $linkedSchool->id,
        'user_id' => $linked->id,
    ]);
    [$ownItem, $linkedItem, $foreignItem, $mismatchedItem] = collect([
        [$this->user, $this->school->id, 'Eigener Quantenversuch'],
        [$linked, $linkedSchool->id, 'Verknüpfter Quantenversuch'],
        [$this->otherUser, $this->school->id, 'Fremder Quantenversuch'],
        [$linked, $this->school->id, 'Falsch zugeordneter Quantenversuch'],
    ])->map(fn (array $source) => MaterialV2Item::factory()->create([
        'user_id' => $source[0]->id,
        'school_id' => $source[1],
        'title' => $source[2],
        'link_url' => 'https://example.com/quantenversuch',
        'category' => $source[0]->is($linked) ? 'Versuchsplanung' : 'Notizen',
        'system_category' => $source[0]->is($linked) ? 'Termine' : null,
        'reminder_date' => $source[0]->is($linked) ? '2026-12-03' : null,
        'material_v2_cluster_id' => $source[0]->is($linked) ? $cluster->id : null,
    ]))->all();
    $attachment = MaterialV2Attachment::factory()->create(['material_v2_item_id' => $linkedItem->id]);
    Storage::disk('local')->put($attachment->path, 'Synthetischer Anhang');
    $configUrl = '/api/admin/materials-v2/config';
    $itemsUrl = '/api/admin/materials-v2/items';
    $linkedItemUrl = "$itemsUrl/{$linkedItem->id}";
    $attachmentUrl = "/api/admin/materials-v2/attachments/{$attachment->id}";

    $this->getJson($configUrl)->assertOk()
        ->assertJsonPath('source_schools.*.id', [$this->school->id, $linkedSchool->id])
        ->assertJsonPath('source_schools.1.name', 'Hop Testschule')
        ->assertJsonPath('category_details.0.items_count', 1)
        ->assertJsonPath('cluster_details.0.id', $cluster->id)
        ->assertJsonPath('cluster_details.0.items_count', 1);
    $this->getJson($itemsUrl)->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonFragment(['id' => $ownItem->id, 'can_edit' => true])
        ->assertJsonFragment(['id' => $linkedItem->id, 'can_edit' => false]);
    $this->getJson("$itemsUrl?category=Termine&reminder_from=2026-12-01&reminder_to=2026-12-04")
        ->assertOk()->assertJsonPath('data.*.id', [$linkedItem->id]);
    $this->getJson("$itemsUrl?cluster_id={$cluster->id}")->assertOk()
        ->assertJsonPath('data.*.id', [$linkedItem->id]);
    $this->getJson("$configUrl?source_school_id={$linkedSchool->id}")->assertOk()
        ->assertJsonPath('source_schools.*.id', [$this->school->id, $linkedSchool->id])
        ->assertJsonPath('items_count', 1)
        ->assertJsonPath('category_details.0.items_count', 1)
        ->assertJsonPath('category_details.5.items_count', 0);
    $this->getJson("$itemsUrl?source_school_id={$linkedSchool->id}&system_category=Termine&custom_category=Versuchsplanung")
        ->assertOk()->assertJsonPath('data.*.id', [$linkedItem->id]);
    $this->getJson("$itemsUrl?source_school_id={$this->school->id}")->assertOk()
        ->assertJsonPath('data.*.id', [$ownItem->id]);

    foreach (['database', 'collection', 'null'] as $driver) {
        config()->set('scout.driver', $driver);
        $this->getJson("$itemsUrl?search=Quantenversuch")
            ->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonFragment(['title' => $ownItem->title])
            ->assertJsonFragment(['title' => $linkedItem->title]);
        $this->getJson("$itemsUrl?source_school_id={$linkedSchool->id}&category=Termine&search=Quantenversuch")
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.*.id', [$linkedItem->id]);
    }

    $this->getJson($linkedItemUrl)->assertOk()
        ->assertJsonPath('data.school_id', $linkedSchool->id)
        ->assertJsonPath('data.system_category', 'Termine')
        ->assertJsonPath('data.custom_category', 'Versuchsplanung')
        ->assertJsonPath('data.cluster.id', $cluster->id);
    $this->get("$attachmentUrl/preview")->assertOk();
    $this->get("$attachmentUrl/download")->assertOk()->assertStreamedContent('Synthetischer Anhang');
    $this->getJson("$itemsUrl/{$foreignItem->id}")->assertForbidden();
    $this->getJson("$itemsUrl/{$mismatchedItem->id}")->assertForbidden();
    $this->putJson($linkedItemUrl, ['title' => 'Unzulässige Änderung', 'category' => 'Notizen', 'description' => 'Test'])
        ->assertForbidden();
    $this->deleteJson($linkedItemUrl)->assertForbidden();
    $this->deleteJson($attachmentUrl)->assertForbidden();

    $this->app['auth']->forgetGuards();
    $this->actingAs($linked, 'web');
    $this->getJson($itemsUrl)->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonFragment(['id' => $ownItem->id, 'can_edit' => false])
        ->assertJsonFragment(['id' => $linkedItem->id, 'can_edit' => true]);
    $this->postJson($itemsUrl, [
        'title' => 'Eigenes Video nach Hop',
        'system_category' => 'Videos',
        'link_url' => 'https://example.com/video',
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
    ])->assertCreated()->assertJsonPath('data.school_id', $linkedSchool->id);
    $this->assertDatabaseHas('material_v2_items', [
        'title' => 'Eigenes Video nach Hop',
        'user_id' => $linked->id,
        'school_id' => $linkedSchool->id,
    ]);

    $this->deleteJson('/api/admin/hopper_accounts', ['target_user_id' => $this->user->id])->assertOk()
        ->assertJsonPath('data', []);
    expect($this->user->fresh()->hopper_account_ids)->toBe([])
        ->and($linked->fresh()->hopper_account_ids)->toBe([]);
    $this->app['auth']->forgetGuards();
    $this->actingAs($this->user->fresh(), 'web');
    $this->getJson($itemsUrl)->assertOk()->assertJsonPath('data.*.id', [$ownItem->id]);
    $this->getJson("$itemsUrl?cluster_id={$cluster->id}")->assertUnprocessable();
    $this->getJson($linkedItemUrl)->assertForbidden();
    $this->get("$attachmentUrl/preview")->assertForbidden();
    $this->get("$attachmentUrl/download")->assertForbidden();
});

it('excludes accounts without a direct usable hop and materials licence', function (string $boundary) {
    $school = School::factory()->create();
    if ($boundary !== 'unlicensed') {
        $school->licences()->attach(Licence::query()->sole()->id, [
            'valid_until' => now()->addYear()->toDateString(),
        ]);
    }
    $target = User::factory()->create([
        'school_id' => $school->id,
        'email' => $this->user->email,
        'first_name' => $this->user->first_name,
        'last_name' => $this->user->last_name,
    ]);
    $role = match ($boundary) {
        'unavailable' => 'user',
        'api-only' => 'admin',
        'privileged-role' => 'materials_admin',
        default => 'materials_moderator',
    };
    $target->assignRole(Role::findOrCreate($role, 'web'));
    if ($boundary === 'unverified-link') {
        $this->user->forceFill(['hopper_account_ids' => [$target->id]])->save();
        $target->forceFill(['hopper_account_ids' => [$this->user->id]])->save();
    } elseif (! in_array($boundary, ['unlinked', 'transitive', 'nonreciprocal'], true)) {
        linkVerifiedHopperAccountsForTests($this->user, $target);
    }

    match ($boundary) {
        'unconfirmed-target' => $target->forceFill(['confirmed_at' => null])->save(),
        default => null,
    };

    if ($boundary === 'two-factor') {
        $target->forceFill(['two_factor_secret' => 'test-secret', 'two_factor_confirmed_at' => now()])->save();
    }
    if ($boundary === 'legacy-two-factor') {
        $target->forceFill(['is_2fa' => true])->save();
    }
    if ($boundary === 'inactive') {
        $target->forceFill(['is_active' => false])->save();
    }
    if ($boundary === 'transitive') {
        $this->otherUser->forceFill(['hopper_account_ids' => [$target->id]])->save();
    }
    if (in_array($boundary, ['transitive', 'nonreciprocal'], true)) {
        $this->user->forceFill([
            'hopper_account_ids' => [$boundary === 'transitive' ? $this->otherUser->id : $target->id],
        ])->save();
    }
    $item = MaterialV2Item::factory()->create([
        'school_id' => $school->id,
        'user_id' => $target->id,
        'category' => 'Nur im Zielkonto',
    ]);

    $this->actingAs($this->user, 'web');
    $this->getJson('/api/admin/materials-v2/config')->assertOk()
        ->assertJsonPath('source_schools.*.id', [$this->school->id])
        ->assertJsonMissing(['name' => 'Nur im Zielkonto']);
    $this->getJson('/api/admin/materials-v2/items')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/admin/materials-v2/items?source_school_id={$school->id}")
        ->assertUnprocessable()->assertJsonValidationErrors('source_school_id');
    $this->getJson("/api/admin/materials-v2/config?source_school_id={$school->id}")
        ->assertUnprocessable()->assertJsonValidationErrors('source_school_id');
    $this->getJson("/api/admin/materials-v2/items/{$item->id}")->assertForbidden();
})->with([
    'unlinked', 'transitive', 'nonreciprocal', 'unverified-link',
    'unconfirmed-target', 'two-factor', 'legacy-two-factor', 'privileged-role', 'inactive', 'unavailable', 'api-only', 'unlicensed',
]);

it('offers an eligible linked school even when it has no materials', function () {
    $school = School::factory()->create();
    $school->licences()->attach(Licence::query()->sole()->id, ['valid_until' => now()->addYear()->toDateString()]);
    $account = User::factory()->create(['school_id' => $school->id]);
    $account->assignRole('materials_moderator');
    linkVerifiedHopperAccountsForTests($this->user, $account);

    $this->actingAs($this->user, 'web');
    $this->getJson("/api/admin/materials-v2/config?source_school_id={$school->id}")
        ->assertOk()->assertJsonPath('source_schools.*.id', [$this->school->id, $school->id])
        ->assertJsonPath('items_count', 0);
    $this->getJson("/api/admin/materials-v2/items?source_school_id={$school->id}")
        ->assertOk()->assertJsonPath('meta.total', 0);
});

it('creates a persistent user category without a material', function () {
    $this->actingAs($this->user, 'sanctum');

    $response = $this->postJson('/api/admin/materials-v2/categories', [
        'name' => '  Biologie  ',
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.name', 'Biologie');

    $category = MaterialV2Category::query()->sole();

    expect($category->school_id)->toBe($this->school->id)
        ->and($category->user_id)->toBe($this->user->id)
        ->and($category->normalized_name)->toBe('biologie');

    $this->getJson('/api/admin/materials-v2/config')
        ->assertSuccessful()
        ->assertJsonPath('categories.0', 'Termine')
        ->assertJsonPath('category_details.0.name', 'Termine')
        ->assertJsonPath('category_details.0.items_count', 0)
        ->assertJsonPath('category_details.1.name', 'Screenshots')
        ->assertJsonPath('category_details.1.items_count', 0)
        ->assertJsonPath('category_details.2.name', 'Links')
        ->assertJsonPath('category_details.2.items_count', 0)
        ->assertJsonPath('category_details.3.name', 'Videos')
        ->assertJsonPath('category_details.3.items_count', 0)
        ->assertJsonPath('category_details.4.name', 'Dateien')
        ->assertJsonPath('category_details.4.items_count', 0)
        ->assertJsonPath('category_details.5.name', 'Notizen')
        ->assertJsonPath('category_details.5.items_count', 0)
        ->assertJsonPath('category_details.6.name', 'Biologie')
        ->assertJsonPath('category_details.6.items_count', 0);

    $this->actingAs($this->otherUser, 'sanctum')
        ->getJson('/api/admin/materials-v2/config')
        ->assertSuccessful()
        ->assertJsonPath('categories', ['Termine', 'Screenshots', 'Links', 'Videos', 'Dateien', 'Notizen']);

    $this->putJson('/api/admin/materials-v2/categories', [
        'original_name' => 'Biologie',
        'name' => 'Naturkunde',
    ])->assertNotFound();
});

it('counts category items and only deletes an empty category', function () {
    $this->actingAs($this->user, 'sanctum');

    $this->postJson('/api/admin/materials-v2/categories', ['name' => 'Biologie'])
        ->assertCreated();
    $this->postJson('/api/admin/materials-v2/categories', ['name' => 'Mathematik'])
        ->assertCreated();

    MaterialV2Item::factory()->count(2)->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'category' => 'Biologie',
    ]);
    MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->otherUser->id,
        'category' => 'Biologie',
    ]);

    $this->getJson('/api/admin/materials-v2/config')
        ->assertSuccessful()
        ->assertJsonPath('category_details.0.name', 'Termine')
        ->assertJsonPath('category_details.0.items_count', 0)
        ->assertJsonPath('category_details.1.name', 'Screenshots')
        ->assertJsonPath('category_details.1.items_count', 0)
        ->assertJsonPath('category_details.2.name', 'Links')
        ->assertJsonPath('category_details.2.items_count', 0)
        ->assertJsonPath('category_details.3.name', 'Videos')
        ->assertJsonPath('category_details.3.items_count', 0)
        ->assertJsonPath('category_details.4.name', 'Dateien')
        ->assertJsonPath('category_details.4.items_count', 0)
        ->assertJsonPath('category_details.5.name', 'Notizen')
        ->assertJsonPath('category_details.5.items_count', 0)
        ->assertJsonPath('category_details.6.name', 'Biologie')
        ->assertJsonPath('category_details.6.items_count', 2)
        ->assertJsonPath('category_details.7.name', 'Mathematik')
        ->assertJsonPath('category_details.7.items_count', 0);

    $this->deleteJson('/api/admin/materials-v2/categories', ['name' => 'Biologie'])
        ->assertConflict();

    $this->assertDatabaseHas('material_v2_categories', [
        'user_id' => $this->user->id,
        'normalized_name' => 'biologie',
    ]);

    $this->deleteJson('/api/admin/materials-v2/categories', ['name' => 'Mathematik'])
        ->assertNoContent();

    $this->assertDatabaseMissing('material_v2_categories', [
        'user_id' => $this->user->id,
        'normalized_name' => 'mathematik',
    ]);
});

it('warns instead of creating the same category with different casing', function () {
    $this->actingAs($this->user, 'sanctum');

    MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => 'Lernvideo',
        'category' => 'Video',
    ]);

    $this->postJson('/api/admin/materials-v2/categories', ['name' => 'video'])
        ->assertConflict()
        ->assertJsonPath('category_conflict.entered', 'video')
        ->assertJsonPath('category_conflict.existing', 'Video');

    expect(MaterialV2Category::query()->count())->toBe(0);

    $this->getJson('/api/admin/materials-v2/config')
        ->assertSuccessful()
        ->assertJsonPath('categories', ['Termine', 'Screenshots', 'Links', 'Videos', 'Dateien', 'Notizen', 'Video']);
});

it('prefers the original material spelling over a legacy manual duplicate', function () {
    $this->actingAs($this->user, 'sanctum');

    MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => 'Lernvideo',
        'category' => 'Video',
    ]);
    MaterialV2Category::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'name' => 'video',
        'normalized_name' => 'video',
    ]);

    $this->getJson('/api/admin/materials-v2/config')
        ->assertSuccessful()
        ->assertJsonPath('categories', ['Termine', 'Screenshots', 'Links', 'Videos', 'Dateien', 'Notizen', 'Video']);
});

it('renames a category and updates its materials', function () {
    $this->actingAs($this->user, 'sanctum');

    $this->postJson('/api/admin/materials-v2/categories', ['name' => 'Video'])
        ->assertCreated();
    $item = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => 'Lernvideo',
        'category' => 'Video',
    ]);

    $this->putJson('/api/admin/materials-v2/categories', [
        'original_name' => 'Video',
        'name' => 'Medien',
    ])
        ->assertSuccessful()
        ->assertJsonPath('data.name', 'Medien');

    expect($item->refresh()->category)->toBe('Medien')
        ->and(MaterialV2Category::query()->sole()->name)->toBe('Medien')
        ->and(MaterialV2Category::query()->sole()->normalized_name)->toBe('medien');

    $this->getJson('/api/admin/materials-v2/config')
        ->assertSuccessful()
        ->assertJsonPath('categories', ['Termine', 'Screenshots', 'Links', 'Videos', 'Dateien', 'Notizen', 'Medien']);
});

it('warns instead of renaming a category to an existing category', function () {
    $this->actingAs($this->user, 'sanctum');

    $this->postJson('/api/admin/materials-v2/categories', ['name' => 'Video'])
        ->assertCreated();
    $this->postJson('/api/admin/materials-v2/categories', ['name' => 'Medien'])
        ->assertCreated();

    $this->putJson('/api/admin/materials-v2/categories', [
        'original_name' => 'Video',
        'name' => 'medien',
    ])
        ->assertConflict()
        ->assertJsonPath('category_conflict.existing', 'Medien');

    expect(MaterialV2Category::query()->orderBy('name')->pluck('name')->all())
        ->toBe(['Medien', 'Video']);
});

it('validates manually created category names', function () {
    $this->actingAs($this->user, 'sanctum')
        ->postJson('/api/admin/materials-v2/categories', ['name' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');

    $this->putJson('/api/admin/materials-v2/categories', [
        'original_name' => '',
        'name' => '',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['original_name', 'name']);
});

it('creates a standalone material with optional attachments', function () {
    Queue::fake();
    Storage::fake('local');
    $this->actingAs($this->user, 'sanctum');

    $response = $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Photosynthese Arbeitsblatt',
        'category' => 'Biologie',
        'description' => 'Übungen zur Lichtreaktion',
        'user_keywords' => ['Biologie', 'Übung'],
        'attachments' => [
            UploadedFile::fake()->createWithContent('photosynthese.txt', 'Chlorophyll Lichtreaktion Glucose'),
        ],
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.title', 'Photosynthese Arbeitsblatt')
        ->assertJsonPath('data.category', 'Biologie')
        ->assertJsonPath('data.user_keywords.0', 'Biologie')
        ->assertJsonCount(1, 'data.attachments');

    $item = MaterialV2Item::query()->firstOrFail();
    $attachment = MaterialV2Attachment::query()->firstOrFail();

    expect($item->user_id)->toBe($this->user->id)
        ->and($item->category)->toBe('Biologie')
        ->and($item->processing_status)->toBe(MaterialV2Item::STATUS_PENDING)
        ->and($attachment->material_v2_item_id)->toBe($item->id);

    Storage::disk('local')->assertExists($attachment->path);
    $this->assertDatabaseCount('material_cards', 0);
    Queue::assertPushed(ProcessMaterialV2Item::class, fn (ProcessMaterialV2Item $job): bool => $job->itemId === $item->id);
});

it('creates a file material with required protected uploads', function () {
    Queue::fake();
    Storage::fake('local');
    $this->actingAs($this->user, 'sanctum');

    $documentPath = tempnam(sys_get_temp_dir(), 'materials-v2-upload-');
    expect($documentPath)->toBeString();
    try {
        $document = new PhpWord;
        $document->addSection()->addText('Bruchrechnen und Dezimalzahlen');
        IOFactory::createWriter($document, 'Word2007')->save($documentPath);
        $documentContents = file_get_contents($documentPath);
        expect($documentContents)->toBeString();
    } finally {
        unlink($documentPath);
    }

    $response = $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Unterrichtsunterlagen',
        'category' => 'dateien',
        'cluster_name' => 'Unterrichtsplanung',
        'description' => 'Arbeitsblatt und Notizen',
        'user_keywords' => ['Unterricht'],
        'attachments' => [
            UploadedFile::fake()->createWithContent('arbeitsblatt.docx', $documentContents),
            UploadedFile::fake()->createWithContent('notizen.md', '# Unterrichtsplanung'),
        ],
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.category', 'Dateien')
        ->assertJsonPath('data.cluster.name', 'Unterrichtsplanung')
        ->assertJsonPath('data.processing_status', MaterialV2Item::STATUS_PENDING)
        ->assertJsonPath('data.user_keywords.0', 'Unterricht')
        ->assertJsonCount(2, 'data.attachments');

    $item = MaterialV2Item::query()->sole();
    $attachments = MaterialV2Attachment::query()->orderBy('id')->get();

    expect($attachments)->toHaveCount(2)
        ->and($attachments->pluck('original_name')->all())->toBe(['arbeitsblatt.docx', 'notizen.md'])
        ->and($attachments->every(
            fn (MaterialV2Attachment $attachment): bool => str_starts_with(
                $attachment->path,
                "materials-v2/{$this->school->id}/{$this->user->id}/{$item->id}/",
            ),
        ))->toBeTrue();

    foreach ($attachments as $attachment) {
        Storage::disk('local')->assertExists($attachment->path);
    }

    Queue::assertPushed(
        ProcessMaterialV2Item::class,
        fn (ProcessMaterialV2Item $job): bool => $job->itemId === $item->id,
    );
});

it('rolls back a file material when an Office document is incomplete', function () {
    Queue::fake();
    Storage::fake('local');
    $this->actingAs($this->user, 'sanctum');

    $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Unterrichtsunterlagen',
        'category' => 'Dateien',
        'attachments' => [
            UploadedFile::fake()->createWithContent('notizen.txt', 'Bruchrechnen und Dezimalzahlen'),
            UploadedFile::fake()->createWithContent('entwurf.docx', 'Unvollständiger Export'),
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('attachments');

    $this->assertDatabaseCount('material_v2_items', 0);
    $this->assertDatabaseCount('material_v2_attachments', 0);
    expect(Storage::disk('local')->allFiles())->toBeEmpty();
    Queue::assertNothingPushed();
});

it('requires an allowed file for file materials', function () {
    Queue::fake();
    Storage::fake('local');
    $this->actingAs($this->user, 'sanctum');

    $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Leere Dateisammlung',
        'category' => 'Dateien',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('attachments');

    $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Unsichere Dateisammlung',
        'category' => 'Dateien',
        'attachments' => [
            UploadedFile::fake()->createWithContent('programm.exe', 'MZ executable'),
        ],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('attachments.0');

    $this->assertDatabaseCount('material_v2_items', 0);
    $this->assertDatabaseCount('material_v2_attachments', 0);
    Storage::disk('local')->assertDirectoryEmpty('/');
    Queue::assertNothingPushed();
});

it('provides protected default categories', function () {
    $this->actingAs($this->user, 'sanctum');

    $this->getJson('/api/admin/materials-v2/config')
        ->assertSuccessful()
        ->assertJsonPath('categories', ['Termine', 'Screenshots', 'Links', 'Videos', 'Dateien', 'Notizen'])
        ->assertJsonPath('category_details.0.name', 'Termine')
        ->assertJsonPath('category_details.0.items_count', 0)
        ->assertJsonPath('category_details.1.name', 'Screenshots')
        ->assertJsonPath('category_details.1.items_count', 0)
        ->assertJsonPath('category_details.2.name', 'Links')
        ->assertJsonPath('category_details.2.items_count', 0)
        ->assertJsonPath('category_details.3.name', 'Videos')
        ->assertJsonPath('category_details.3.items_count', 0)
        ->assertJsonPath('category_details.4.name', 'Dateien')
        ->assertJsonPath('category_details.4.items_count', 0)
        ->assertJsonPath('category_details.5.name', 'Notizen')
        ->assertJsonPath('category_details.5.items_count', 0);

    $this->postJson('/api/admin/materials-v2/categories', ['name' => 'termine'])
        ->assertConflict()
        ->assertJsonPath('category_conflict.existing', 'Termine');

    $this->putJson('/api/admin/materials-v2/categories', [
        'original_name' => 'Termine',
        'name' => 'Fristen',
    ])->assertConflict();

    $this->deleteJson('/api/admin/materials-v2/categories', [
        'name' => 'Termine',
    ])->assertConflict();

    $this->postJson('/api/admin/materials-v2/categories', ['name' => 'screenshots'])
        ->assertConflict()
        ->assertJsonPath('category_conflict.existing', 'Screenshots');

    $this->putJson('/api/admin/materials-v2/categories', [
        'original_name' => 'Screenshots',
        'name' => 'Bilder',
    ])->assertConflict();

    $this->deleteJson('/api/admin/materials-v2/categories', [
        'name' => 'Screenshots',
    ])->assertConflict();

    $this->postJson('/api/admin/materials-v2/categories', ['name' => 'links'])
        ->assertConflict()
        ->assertJsonPath('category_conflict.existing', 'Links');

    $this->putJson('/api/admin/materials-v2/categories', [
        'original_name' => 'Links',
        'name' => 'Webseiten',
    ])->assertConflict();

    $this->deleteJson('/api/admin/materials-v2/categories', [
        'name' => 'Links',
    ])->assertConflict();

    $this->postJson('/api/admin/materials-v2/categories', ['name' => 'notizen'])
        ->assertConflict()
        ->assertJsonPath('category_conflict.existing', 'Notizen');

    $this->putJson('/api/admin/materials-v2/categories', [
        'original_name' => 'Notizen',
        'name' => 'Merkzettel',
    ])->assertConflict();

    $this->deleteJson('/api/admin/materials-v2/categories', [
        'name' => 'Notizen',
    ])->assertConflict();
});

it('creates and updates reminders without tag processing', function () {
    Queue::fake();
    $this->actingAs($this->user, 'sanctum');

    $response = $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Elternabend',
        'category' => 'termine',
        'description' => 'Im Festsaal',
        'reminder_date' => '2026-09-15',
        'reminder_time' => '18:30',
        'reminder_end_time' => '19:30',
        'user_keywords' => ['Nicht speichern'],
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.category', 'Termine')
        ->assertJsonPath('data.reminder_date', '2026-09-15')
        ->assertJsonPath('data.reminder_time', '18:30')
        ->assertJsonPath('data.reminder_end_time', '19:30')
        ->assertJsonPath('data.user_keywords', [])
        ->assertJsonPath('data.processing_status', MaterialV2Item::STATUS_READY);

    $item = MaterialV2Item::query()->sole();

    expect($item->reminder_date?->toDateString())->toBe('2026-09-15')
        ->and($item->reminder_time)->toBe('18:30:00')
        ->and($item->user_keywords)->toBe([]);

    Queue::assertNothingPushed();

    $this->putJson("/api/admin/materials-v2/items/{$item->id}", [
        'title' => 'Elternabend',
        'reminder_end_time' => '18:15',
    ])->assertUnprocessable()->assertJsonValidationErrors('reminder_end_time');

    $this->putJson("/api/admin/materials-v2/items/{$item->id}", [
        'title' => 'Elternabend verschoben',
        'category' => 'Termine',
        'description' => null,
        'reminder_date' => '2026-09-16',
        'reminder_time' => null,
        'reminder_end_time' => null,
        'user_keywords' => ['Kollegium'],
    ])
        ->assertSuccessful()
        ->assertJsonPath('data.reminder_date', '2026-09-16')
        ->assertJsonPath('data.reminder_time', null)
        ->assertJsonPath('data.reminder_end_time', null)
        ->assertJsonPath('data.user_keywords', ['Kollegium']);

    $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Ganztägiger Termin',
        'system_category' => 'Termine',
        'reminder_date' => '2026-09-17',
    ])->assertCreated()
        ->assertJsonPath('data.reminder_date', '2026-09-17')
        ->assertJsonPath('data.reminder_time', null)
        ->assertJsonPath('data.todo_priority', null);

    Queue::assertNothingPushed();
});

it('requires a date for reminder entries', function () {
    Queue::fake();

    $this->actingAs($this->user, 'sanctum')
        ->postJson('/api/admin/materials-v2/items', [
            'title' => 'Termin ohne Datum',
            'category' => 'Termine',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reminder_date');

    $this->assertDatabaseCount('material_v2_items', 0);
    Queue::assertNothingPushed();
});

it('filters reminders to the requested calendar date range', function () {
    $this->actingAs($this->user, 'sanctum');

    $visibleReminder = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => 'Elternabend',
        'category' => 'Termine',
        'reminder_date' => '2026-09-15',
    ]);
    MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => 'Außerhalb',
        'category' => 'Termine',
        'reminder_date' => '2026-10-01',
    ]);

    $this->getJson(
        '/api/admin/materials-v2/items?category=Termine&reminder_from=2026-09-01&reminder_to=2026-09-30',
    )
        ->assertSuccessful()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $visibleReminder->id)
        ->assertJsonPath('meta.total', 1);
});

it('validates the reminder calendar date range', function () {
    $this->actingAs($this->user, 'sanctum')
        ->getJson(
            '/api/admin/materials-v2/items?category=Termine&reminder_from=2026-09-30&reminder_to=2026-09-01',
        )
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reminder_to');
});

it('keeps the standard reminders list chronological even when titles sort differently', function () {
    $this->travelTo(now()->setDate(2026, 9, 15)->startOfDay());
    $this->actingAs($this->user, 'sanctum');

    [$next, $later, $recent, $older] = collect([
        ['Zuerst', '2026-09-16'],
        ['Danach', '2026-09-20'],
        ['Kürzlich', '2026-09-14'],
        ['Älter', '2026-09-10'],
    ])->map(fn (array $reminder) => MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => $reminder[0],
        'system_category' => 'Termine',
        'reminder_date' => $reminder[1],
    ]))->all();

    $this->getJson('/api/admin/materials-v2/items?system_category=Termine')
        ->assertSuccessful()
        ->assertJsonPath('data.*.id', [$next->id, $later->id, $recent->id, $older->id]);
});

it('returns the nearest reminder before or after a calendar date', function () {
    $this->actingAs($this->user, 'sanctum');

    foreach (['2026-09-10', '2026-09-15', '2026-09-20'] as $reminderDate) {
        MaterialV2Item::factory()->create([
            'school_id' => $this->school->id,
            'user_id' => $this->user->id,
            'title' => "Termin {$reminderDate}",
            'category' => 'Termine',
            'reminder_date' => $reminderDate,
        ]);
    }

    $this->getJson(
        '/api/admin/materials-v2/items?category=Termine&reminder_from=2026-09-16&reminder_order=asc&per_page=6',
    )
        ->assertSuccessful()
        ->assertJsonPath('data.0.reminder_date', '2026-09-20');

    $this->getJson(
        '/api/admin/materials-v2/items?category=Termine&reminder_to=2026-09-14&reminder_order=desc&per_page=6',
    )
        ->assertSuccessful()
        ->assertJsonPath('data.0.reminder_date', '2026-09-10');
});

it('stores undated to-dos, keeps their status and priority on reload, and leaves saved tags intact', function () {
    Queue::fake();
    $this->actingAs($this->user, 'sanctum');
    $url = '/api/admin/materials-v2/items';
    $input = ['title' => 'Unterlagen prüfen', 'system_category' => 'Termine', 'reminder_kind' => 'todo'];

    $id = $this->postJson($url, $input)->assertCreated()
        ->assertJsonPath('data.reminder_date', null)
        ->assertJsonPath('data.reminder_time', null)
        ->assertJsonPath('data.todo_priority', 'normal')
        ->assertJsonPath('data.todo_completed_at', null)
        ->json('data.id');
    $item = MaterialV2Item::query()->findOrFail($id);
    $item->updateQuietly(['user_keywords' => ['Bestehendes Stichwort']]);
    $itemUrl = "$url/$id";

    $this->patchJson("$itemUrl/todo", ['todo_priority' => 'high', 'completed' => true])->assertOk()
        ->assertJsonPath('data.todo_priority', 'high');
    expect($item->fresh()->todo_completed_at)->not->toBeNull();
    $this->getJson("$url?system_category=Termine&reminder_kind=todo")->assertOk()
        ->assertJsonPath('data.0.todo_completed_at', $item->fresh()->todo_completed_at->toIso8601String());

    $this->patchJson("$itemUrl/todo", ['completed' => false])->assertOk();
    $this->putJson($itemUrl, ['title' => 'Kopien prüfen', 'system_category' => 'Termine'])->assertOk();
    $this->getJson($itemUrl)->assertOk()
        ->assertJsonPath('data.title', 'Kopien prüfen')
        ->assertJsonPath('data.todo_priority', 'high')
        ->assertJsonPath('data.todo_completed_at', null)
        ->assertJsonPath('data.user_keywords', ['Bestehendes Stichwort']);
    $this->getJson("$url?system_category=Termine&reminder_from=2026-09-01&reminder_to=2026-09-30")
        ->assertOk()->assertJsonCount(0, 'data');
    $this->postJson($url, $input + ['reminder_date' => '2026-09-15'])->assertUnprocessable()
        ->assertJsonValidationErrors('reminder_date');
    $this->postJson($url, $input + ['reminder_time' => '09:30'])->assertUnprocessable()
        ->assertJsonValidationErrors('reminder_time');
    $this->patchJson("$itemUrl/todo", ['todo_priority' => 'urgent'])->assertUnprocessable()
        ->assertJsonValidationErrors('todo_priority');

    $otherSchoolTodo = MaterialV2Item::factory()->create([
        'school_id' => School::factory(),
        'user_id' => $this->user->id,
        'system_category' => 'Termine',
        'todo_priority' => 'normal',
    ]);
    $this->patchJson("$url/{$otherSchoolTodo->id}/todo", ['completed' => true])->assertForbidden();
    $this->getJson("$url?system_category=Termine&reminder_kind=todo")->assertOk()
        ->assertJsonPath('data.*.id', [$id]);

    $this->actingAs($this->otherUser, 'sanctum');
    $this->patchJson("$itemUrl/todo", ['completed' => true])->assertForbidden();
    $this->getJson("$url?system_category=Termine&reminder_kind=todo")->assertOk()
        ->assertJsonCount(0, 'data');
    Queue::assertNothingPushed();
});

it('separates to-dos and appointments and orders both before pagination in school time', function () {
    $this->travelTo(Carbon::parse('2026-09-14T22:30:00Z'));
    $this->actingAs($this->user, 'sanctum');
    $owner = [
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'system_category' => 'Termine',
        'category' => 'Probe',
    ];

    [$allDay, $timed, $future, $pastToday, $yesterday] = collect([
        ['2026-09-15', null],
        ['2026-09-15', '01:00'],
        ['2026-09-16', null],
        ['2026-09-15', '00:15'],
        ['2026-09-14', null],
    ])->map(fn (array $appointment) => MaterialV2Item::factory()->create($owner + [
        'title' => 'Probe Termin',
        'reminder_date' => $appointment[0],
        'reminder_time' => $appointment[1],
    ])->id)->all();
    [$normal, $done, $high, $legacy, $veryHigh] = collect([
        ['normal', null], ['high', now()], ['high', null], ['low', null], ['very_high', null],
    ])->map(fn (array $todo) => MaterialV2Item::factory()->create($owner + [
        'title' => 'Probe To-do',
        'todo_priority' => $todo[0],
        'todo_completed_at' => $todo[1],
    ])->id)->all();

    $url = '/api/admin/materials-v2/items?system_category=Termine';
    foreach (['database', 'collection', 'null'] as $driver) {
        config()->set('scout.driver', $driver);
        $search = '&search=Probe';
        $this->getJson("$url&reminder_kind=appointment$search")->assertOk()
            ->assertJsonPath('data.*.id', [$allDay, $timed, $future, $pastToday, $yesterday]);
        $this->getJson("$url&reminder_kind=todo$search")->assertOk()
            ->assertJsonPath('data.*.id', [$veryHigh, $high, $legacy, $normal, $done])
            ->assertJsonPath('data.2.todo_priority', 'normal');
    }

    $this->getJson("$url&reminder_kind=appointment")->assertOk()
        ->assertJsonPath('data.*.id', [$allDay, $timed, $future, $pastToday, $yesterday]);
    $this->getJson("$url&reminder_kind=todo")->assertOk()
        ->assertJsonPath('data.*.id', [$veryHigh, $high, $legacy, $normal, $done]);
    $this->patchJson("/api/admin/materials-v2/items/$legacy/todo", ['todo_priority' => 'low'])
        ->assertUnprocessable()->assertJsonValidationErrors('todo_priority');
    $this->putJson("/api/admin/materials-v2/items/$legacy", ['title' => 'Älteres To-do', 'completed' => true])
        ->assertOk()->assertJsonPath('data.todo_priority', 'normal');
    expect(MaterialV2Item::query()->findOrFail($legacy)->todo_priority)->toBe('low');

    $this->patchJson("/api/admin/materials-v2/items/$allDay/todo", ['completed' => true])->assertUnprocessable();
});

it('persists the calendar timetable preference for the signed-in user', function () {
    $config = '/api/admin/materials-v2/config';
    $preference = '/api/admin/materials-v2/timetable-preference';

    $this->actingAs($this->user, 'sanctum');
    $this->getJson($config)->assertOk()->assertJsonPath('show_timetable', false);
    $this->putJson($preference, ['show_timetable' => true])->assertOk()->assertJsonPath('show_timetable', true);
    $this->getJson($config)->assertOk()->assertJsonPath('show_timetable', true)->assertJsonPath('show_month_timetable', false);
    $this->putJson($preference, ['view' => 'month', 'show_timetable' => true])->assertSuccessful();
    $this->actingAs($this->otherUser, 'sanctum')->getJson($config)->assertOk()->assertJsonPath('show_timetable', false);
    $this->actingAs($this->user, 'sanctum')->putJson($preference, ['show_timetable' => false])
        ->assertOk()->assertJsonPath('show_timetable', false);
    $this->getJson($config)->assertOk()->assertJsonPath('show_timetable', false)->assertJsonPath('show_month_timetable', true);
});

it('marks appointments complete and makes them available in the archive and all-appointments views', function () {
    $this->actingAs($this->user, 'sanctum');
    $appointment = MaterialV2Item::factory()->create([
        'user_id' => $this->user->id,
        'school_id' => $this->school->id,
        'system_category' => 'Termine',
        'category' => 'Durchsicht',
        'title' => 'Durchsicht der Unterlagen',
        'reminder_date' => '2026-09-15',
    ]);

    $url = '/api/admin/materials-v2/items';
    $completionUrl = "$url/{$appointment->id}/appointment-completion";
    $this->patchJson($completionUrl, ['completed' => true])->assertNoContent();
    $completedAt = $appointment->refresh()->appointment_completed_at;
    expect($completedAt)->not->toBeNull();
    $this->patchJson($completionUrl, ['completed' => true])->assertNoContent();
    expect($appointment->refresh()->appointment_completed_at->equalTo($completedAt))->toBeTrue();

    $this->getJson("$url?system_category=Termine&reminder_from=2026-09-14&reminder_to=2026-09-20")
        ->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("$url?system_category=Termine&reminder_kind=all_appointments")
        ->assertOk()->assertJsonPath('data.*.id', [$appointment->id]);
    $this->getJson("$url?system_category=Termine&reminder_kind=completed_appointment")
        ->assertOk()->assertJsonPath('data.*.id', [$appointment->id]);
    foreach (['database', 'collection', 'null'] as $driver) {
        config()->set('scout.driver', $driver);
        $this->getJson("$url?reminder_kind=appointment&search=Durchsicht")->assertOk()->assertJsonCount(0, 'data');
        foreach (['all_appointments', 'completed_appointment'] as $kind) {
            $this->getJson("$url?reminder_kind=$kind&search=Durchsicht")
                ->assertOk()->assertJsonPath('data.*.id', [$appointment->id]);
        }
    }

    $this->actingAs($this->otherUser, 'sanctum');
    $this->patchJson($completionUrl, ['completed' => false])->assertForbidden();
    $this->getJson("$url?reminder_kind=completed_appointment")->assertOk()->assertJsonCount(0, 'data');

    $this->actingAs($this->user, 'sanctum');
    $this->patchJson($completionUrl, ['completed' => false])->assertNoContent();
    $this->getJson("$url?reminder_kind=appointment")->assertOk()
        ->assertJsonPath('data.0.id', $appointment->id)
        ->assertJsonPath('data.0.appointment_completed_at', null);
});

it('saves priority through the detail editor without changing completion or converting appointments', function () {
    Queue::fake();
    $this->travelTo(now()->startOfSecond());
    $this->actingAs($this->user, 'sanctum');
    $owner = ['school_id' => $this->school->id, 'user_id' => $this->user->id, 'system_category' => 'Termine'];
    $todo = MaterialV2Item::factory()->create($owner + [
        'category' => 'Organisation',
        'todo_priority' => 'high',
        'todo_completed_at' => now()->startOfSecond(),
    ]);
    $appointment = MaterialV2Item::factory()->create($owner + ['reminder_date' => '2026-09-17']);
    $url = '/api/admin/materials-v2/items';
    $input = ['title' => 'Material prüfen', 'system_category' => 'Termine', 'todo_priority' => 'normal'];

    $this->putJson("$url/{$todo->id}", $input)->assertOk()
        ->assertJsonPath('data.todo_priority', 'normal')
        ->assertJsonPath('data.custom_category', 'Organisation')
        ->assertJsonPath('data.todo_completed_at', $todo->todo_completed_at->toIso8601String());
    $this->getJson("$url/{$todo->id}")->assertOk()
        ->assertJsonPath('data.todo_priority', 'normal')
        ->assertJsonPath('data.reminder_date', null);

    $this->putJson("$url/{$todo->id}", [...$input, 'todo_priority' => 'unknown'])->assertUnprocessable()
        ->assertJsonValidationErrors('todo_priority');
    $this->putJson("$url/{$appointment->id}", $input)->assertUnprocessable()
        ->assertJsonValidationErrors('todo_priority');
    $this->putJson("$url/{$appointment->id}", ['title' => 'Termin', 'completed' => true])->assertUnprocessable()
        ->assertJsonValidationErrors('completed');
    $this->putJson("$url/{$todo->id}", [...$input, 'completed' => false, 'todo_priority' => 'very_high'])->assertOk()
        ->assertJsonPath('data.title', 'Material prüfen')
        ->assertJsonPath('data.todo_priority', 'very_high')
        ->assertJsonPath('data.todo_completed_at', null);
    $this->putJson("$url/{$todo->id}", ['title' => 'Material erneut geprüft', 'completed' => true])->assertOk()
        ->assertJsonPath('data.todo_priority', 'very_high')
        ->assertJsonPath('data.todo_completed_at', now()->toIso8601String());
    expect($appointment->fresh()->todo_priority)->toBeNull();
    Queue::assertNothingPushed();
});

it('creates a screenshot from exactly one image without tag processing', function () {
    Queue::fake();
    Storage::fake('local');
    $this->actingAs($this->user, 'sanctum');

    $response = $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Screenshot',
        'category' => 'screenshots',
        'attachments' => [
            UploadedFile::fake()->image('clipboard.png', 1200, 800),
        ],
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.category', 'Screenshots')
        ->assertJsonPath('data.processing_status', MaterialV2Item::STATUS_READY)
        ->assertJsonPath('data.user_keywords', [])
        ->assertJsonCount(1, 'data.attachments');

    $item = MaterialV2Item::query()->sole();
    $attachment = MaterialV2Attachment::query()->sole();

    expect($item->processed_at)->not->toBeNull()
        ->and($attachment->mime_type)->toBe('image/png');

    Storage::disk('local')->assertExists($attachment->path);
    Queue::assertNothingPushed();
});

it('requires one real image for screenshots', function () {
    Queue::fake();
    $this->actingAs($this->user, 'sanctum');

    $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Screenshot ohne Bild',
        'category' => 'Screenshots',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('attachments');

    $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Screenshot mit Textdatei',
        'category' => 'Screenshots',
        'attachments' => [
            UploadedFile::fake()->create('kein-bild.png', 10, 'text/plain'),
        ],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('attachments.0');

    $this->assertDatabaseCount('material_v2_items', 0);
    Queue::assertNothingPushed();
});

it('creates and updates links without tag processing', function () {
    Queue::fake();
    $this->actingAs($this->user, 'sanctum');

    $response = $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Laravel',
        'category' => 'links',
        'link_url' => 'https://laravel.com/docs/13.x',
        'user_keywords' => ['Nicht speichern'],
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.category', 'Links')
        ->assertJsonPath('data.link_url', 'https://laravel.com/docs/13.x')
        ->assertJsonPath('data.processing_status', MaterialV2Item::STATUS_READY)
        ->assertJsonPath('data.user_keywords', []);

    $item = MaterialV2Item::query()->sole();

    expect($item->link_url)->toBe('https://laravel.com/docs/13.x')
        ->and($item->processed_at)->not->toBeNull()
        ->and($item->user_keywords)->toBe([]);

    $this->putJson("/api/admin/materials-v2/items/{$item->id}", [
        'title' => 'Laravel Dokumentation',
        'category' => 'Links',
        'description' => 'Framework-Dokumentation',
        'link_url' => 'https://laravel.com/docs',
        'user_keywords' => ['Framework'],
    ])
        ->assertSuccessful()
        ->assertJsonPath('data.link_url', 'https://laravel.com/docs')
        ->assertJsonPath('data.user_keywords', ['Framework']);

    Queue::assertNothingPushed();
});

it('requires an http or https URL for links', function () {
    Queue::fake();
    $this->actingAs($this->user, 'sanctum');

    $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Link ohne Adresse',
        'category' => 'Links',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('link_url');

    $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Unsicherer Link',
        'category' => 'Links',
        'link_url' => 'javascript:alert(1)',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('link_url');

    $this->assertDatabaseCount('material_v2_items', 0);
    Queue::assertNothingPushed();
});

it('moves a saved link to videos without replacing its content and updates the category filters', function () {
    Queue::fake();
    $item = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'category' => 'Links',
        'description' => 'Vorhandene Beschreibung',
        'link_url' => 'https://example.com',
        'user_keywords' => ['Vorhandenes Suchwort'],
        'generated_keywords' => ['Automatisches Suchwort'],
    ]);
    $attachment = MaterialV2Attachment::factory()->create(['material_v2_item_id' => $item->id]);
    $itemUrl = "/api/admin/materials-v2/items/{$item->id}";
    $this->actingAs($this->user, 'web');

    $this->putJson($itemUrl, ['title' => $item->title, 'system_category' => 'Videos'])
        ->assertOk()
        ->assertJsonPath('data.id', $item->id)
        ->assertJsonPath('data.category', 'Videos')
        ->assertJsonPath('data.link_url', $item->link_url)
        ->assertJsonPath('data.description', $item->description)
        ->assertJsonPath('data.user_keywords', $item->user_keywords)
        ->assertJsonPath('data.generated_keywords', $item->generated_keywords)
        ->assertJsonPath('data.attachments.0.id', $attachment->id)
        ->assertJsonPath('data.processed_at', $item->processed_at->toIso8601String());
    $this->putJson($itemUrl, ['title' => $item->title, 'system_category' => 'Videos', 'duration_seconds' => 245])
        ->assertOk()->assertJsonPath('data.duration_seconds', 245);

    $this->getJson('/api/admin/materials-v2/config')->assertOk()
        ->assertJsonPath('category_details.2.items_count', 0)
        ->assertJsonPath('category_details.3.items_count', 1);
    $this->getJson('/api/admin/materials-v2/items?category=Links')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/admin/materials-v2/items?system_category=Videos')->assertOk()
        ->assertJsonPath('data.*.id', [$item->id]);
    $this->putJson($itemUrl, ['title' => $item->title, 'category' => 'Notizen', 'link_url' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('category');
    $this->getJson($itemUrl)->assertOk()->assertJsonPath('data.link_url', $item->link_url);
    $this->putJson($itemUrl, ['title' => $item->title, 'category' => 'Links'])
        ->assertOk()->assertJsonPath('data.duration_seconds', 245);
    $this->putJson($itemUrl, ['title' => $item->title, 'system_category' => 'Videos'])
        ->assertOk()->assertJsonPath('data.duration_seconds', 245);
    Queue::assertNothingPushed();
});

it('requires a safe web URL for new videos while preserving existing video category data', function () {
    Queue::fake();
    $legacy = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'category' => 'Videos',
    ]);
    $this->actingAs($this->user, 'web');

    $this->postJson('/api/admin/materials-v2/items', ['title' => 'Video', 'system_category' => 'Videos'])
        ->assertUnprocessable()->assertJsonValidationErrors('link_url');
    $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Video',
        'system_category' => 'Videos',
        'link_url' => 'https://example.com/video',
        'attachments' => [UploadedFile::fake()->create('film.mp4', 10, 'video/mp4')],
    ])->assertUnprocessable()->assertJsonValidationErrors('attachments.0');
    $this->putJson("/api/admin/materials-v2/items/{$legacy->id}", [
        'title' => $legacy->title,
        'system_category' => null,
        'custom_category' => 'Videos',
    ])->assertOk()
        ->assertJsonPath('data.system_category', null)
        ->assertJsonPath('data.custom_category', 'Videos')
        ->assertJsonPath('data.link_url', null)
        ->assertJsonPath('data.duration_seconds', null)
        ->assertJsonPath('data.user_keywords', $legacy->user_keywords);
    $this->getJson('/api/admin/materials-v2/items?system_category=Videos')->assertOk()
        ->assertJsonCount(0, 'data');
    $this->getJson('/api/admin/materials-v2/items?custom_category=Videos')->assertOk()
        ->assertJsonPath('data.*.id', [$legacy->id]);
    Queue::assertNothingPushed();
});

it('validates, stores and intentionally clears manual video durations', function () {
    $this->actingAs($this->user, 'web');
    $itemsUrl = '/api/admin/materials-v2/items';
    $video = ['title' => 'Lernvideo', 'system_category' => 'Videos', 'link_url' => 'https://example.com/video'];
    foreach ([0, '4:05', MaterialV2Item::MAX_VIDEO_DURATION_SECONDS + 1] as $invalidDuration) {
        $this->postJson($itemsUrl, $video + ['duration_seconds' => $invalidDuration])
            ->assertUnprocessable()->assertJsonValidationErrors('duration_seconds');
    }
    $this->postJson($itemsUrl, array_replace($video, ['system_category' => 'Links', 'duration_seconds' => 65]))
        ->assertUnprocessable()->assertJsonValidationErrors('duration_seconds');

    $response = $this->postJson($itemsUrl, $video + ['duration_seconds' => 3605])
        ->assertCreated()->assertJsonPath('data.duration_seconds', 3605);
    $url = "$itemsUrl/".$response->json('data.id');
    $this->getJson($url)->assertOk()->assertJsonPath('data.duration_seconds', 3605);
    $this->putJson($url, ['title' => $video['title'], 'duration_seconds' => null])
        ->assertOk()->assertJsonPath('data.duration_seconds', null);
    $this->getJson($url)->assertOk()->assertJsonPath('data.duration_seconds', null);
});

it('stores both material assignments and edits manual keywords independently of existing content', function () {
    Queue::fake();
    $this->actingAs($this->user, 'web');
    $itemsUrl = '/api/admin/materials-v2/items';
    $this->postJson('/api/admin/materials-v2/categories', ['name' => 'Unterricht'])->assertCreated();
    $id = $this->postJson($itemsUrl, [
        'title' => 'Optik',
        'system_category' => 'Links',
        'custom_category' => 'Unterricht',
        'link_url' => 'https://example.com/optik',
        'description' => 'Kurzes Unterrichtsmaterial',
    ])->assertCreated()
        ->assertJsonPath('data.system_category', 'Links')
        ->assertJsonPath('data.custom_category', 'Unterricht')
        ->json('data.id');
    $attachment = MaterialV2Attachment::factory()->create(['material_v2_item_id' => $id]);
    MaterialV2Item::findOrFail($id)->update(['generated_keywords' => ['Licht']]);

    $this->putJson("$itemsUrl/$id", ['title' => 'Optik', 'system_category' => 'Videos', 'duration_seconds' => 245])
        ->assertOk()->assertJsonPath('data.custom_category', 'Unterricht');
    $this->getJson("$itemsUrl?system_category=Videos")->assertOk()->assertJsonPath('data.*.id', [$id]);
    $this->getJson("$itemsUrl?custom_category=Unterricht")->assertOk()->assertJsonPath('data.*.id', [$id]);
    $this->getJson("$itemsUrl?system_category=Links&custom_category=Unterricht")->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/admin/materials-v2/config')->assertOk()
        ->assertJsonPath('items_count', 1)
        ->assertJsonPath('system_category_details.3.items_count', 1)
        ->assertJsonPath('custom_category_details.0.items_count', 1);

    $this->putJson("$itemsUrl/$id", ['title' => 'Optik', 'user_keywords' => ['Reflexionswinkel', 'Wellenlehre']])
        ->assertOk()->assertJsonPath('data.user_keywords', ['Reflexionswinkel', 'Wellenlehre']);
    $this->getJson("$itemsUrl/$id")->assertOk()
        ->assertJsonPath('data.id', $id)
        ->assertJsonPath('data.system_category', 'Videos')
        ->assertJsonPath('data.custom_category', 'Unterricht')
        ->assertJsonPath('data.link_url', 'https://example.com/optik')
        ->assertJsonPath('data.description', 'Kurzes Unterrichtsmaterial')
        ->assertJsonPath('data.duration_seconds', 245)
        ->assertJsonPath('data.user_keywords', ['Reflexionswinkel', 'Wellenlehre'])
        ->assertJsonPath('data.generated_keywords', ['Licht'])
        ->assertJsonPath('data.attachments.0.id', $attachment->id);

    foreach (['database', 'collection', 'null'] as $driver) {
        config()->set('scout.driver', $driver);
        $this->getJson("$itemsUrl?system_category=Videos&custom_category=Unterricht&search=Reflexionswinkel")
            ->assertOk()->assertJsonPath('data.*.id', [$id]);
    }

    $this->putJson("$itemsUrl/$id", ['title' => 'Optik', 'custom_category' => null])
        ->assertOk()->assertJsonPath('data.system_category', 'Videos')->assertJsonPath('data.custom_category', null);
    Queue::assertNothingPushed();
});

it('keeps unclear legacy assignments unassigned and infers an unambiguous dated reminder', function () {
    $attributes = ['school_id' => $this->school->id, 'user_id' => $this->user->id, 'category' => 'Unterricht'];
    $ambiguous = MaterialV2Item::factory()->create($attributes + ['link_url' => 'https://example.com/material']);
    $reminder = MaterialV2Item::factory()->create($attributes + ['reminder_date' => '2026-12-01']);
    $this->actingAs($this->user, 'web');
    $itemsUrl = '/api/admin/materials-v2/items';

    $this->getJson("$itemsUrl/{$ambiguous->id}")->assertOk()
        ->assertJsonPath('data.system_category', null)->assertJsonPath('data.custom_category', 'Unterricht');
    $this->putJson("$itemsUrl/{$ambiguous->id}", ['title' => $ambiguous->title, 'user_keywords' => ['Optik']])
        ->assertOk()->assertJsonPath('data.system_category', null)
        ->assertJsonPath('data.link_url', 'https://example.com/material');
    $this->getJson("$itemsUrl?system_category=Termine&custom_category=Unterricht")->assertOk()
        ->assertJsonPath('data.*.id', [$reminder->id]);
    $this->getJson("$itemsUrl/{$reminder->id}")->assertOk()
        ->assertJsonPath('data.system_category', 'Termine')->assertJsonPath('data.custom_category', 'Unterricht');
});

it('creates and updates notes without tag processing', function () {
    Queue::fake();
    $this->actingAs($this->user, 'sanctum');

    $response = $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Notiz',
        'category' => 'notizen',
        'description' => 'Arbeitsblätter für Montag kopieren.',
        'user_keywords' => ['Nicht speichern'],
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.category', 'Notizen')
        ->assertJsonPath('data.description', 'Arbeitsblätter für Montag kopieren.')
        ->assertJsonPath('data.reminder_date', null)
        ->assertJsonPath('data.reminder_time', null)
        ->assertJsonPath('data.link_url', null)
        ->assertJsonPath('data.user_keywords', [])
        ->assertJsonPath('data.processing_status', MaterialV2Item::STATUS_READY);

    $item = MaterialV2Item::query()->sole();

    expect($item->processed_at)->not->toBeNull()
        ->and($item->user_keywords)->toBe([]);

    Queue::assertNothingPushed();

    $this->putJson("/api/admin/materials-v2/items/{$item->id}", [
        'title' => 'Notiz für Montag',
        'category' => 'Notizen',
        'description' => 'Arbeitsblätter und Elternbriefe kopieren.',
        'user_keywords' => ['Montag'],
    ])
        ->assertSuccessful()
        ->assertJsonPath('data.title', 'Notiz für Montag')
        ->assertJsonPath('data.description', 'Arbeitsblätter und Elternbriefe kopieren.')
        ->assertJsonPath('data.user_keywords', ['Montag'])
        ->assertJsonPath('data.processing_status', MaterialV2Item::STATUS_READY);

    Queue::assertNothingPushed();
});

it('requires note text and rejects note attachments', function () {
    Queue::fake();
    $this->actingAs($this->user, 'sanctum');

    $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Leere Notiz',
        'category' => 'Notizen',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('description');

    $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Notiz mit Anlage',
        'category' => 'Notizen',
        'description' => 'Nur Text ist erlaubt.',
        'attachments' => [
            UploadedFile::fake()->create('notiz.txt', 1, 'text/plain'),
        ],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('attachments');

    $this->assertDatabaseCount('material_v2_items', 0);
    Queue::assertNothingPushed();
});

it('returns only the current users existing categories', function () {
    MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'category' => 'Biologie',
    ]);
    MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'category' => 'Mathematik',
    ]);
    MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->otherUser->id,
        'category' => 'Chemie',
    ]);

    $this->actingAs($this->user, 'sanctum')
        ->getJson('/api/admin/materials-v2/config')
        ->assertSuccessful()
        ->assertJsonPath('categories', ['Termine', 'Screenshots', 'Links', 'Videos', 'Dateien', 'Notizen', 'Biologie', 'Mathematik']);
});

it('asks before creating a category similar to an existing category', function () {
    Queue::fake();
    MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'category' => 'Biologie',
    ]);
    $this->actingAs($this->user, 'sanctum');

    $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Zellen',
        'category' => 'Biolgie',
    ])
        ->assertConflict()
        ->assertJsonPath('category_suggestion.entered', 'Biolgie')
        ->assertJsonPath('category_suggestion.existing', 'Biologie');

    $this->assertDatabaseMissing('material_v2_items', [
        'title' => 'Zellen',
    ]);

    $this->postJson('/api/admin/materials-v2/items', [
        'title' => 'Zellen',
        'category' => 'Biolgie',
        'force_new_category' => true,
    ])
        ->assertCreated()
        ->assertJsonPath('data.category', 'Biolgie');
});

it('reuses the spelling of an exact existing category', function () {
    Queue::fake();
    MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'category' => 'Biologie',
    ]);

    $this->actingAs($this->user, 'sanctum')
        ->postJson('/api/admin/materials-v2/items', [
            'title' => 'Zellen',
            'category' => '  biologie  ',
        ])
        ->assertCreated()
        ->assertJsonPath('data.category', 'Biologie');
});

it('checks similar categories when editing a material', function () {
    Queue::fake();
    MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'category' => 'Mathematik',
    ]);
    $item = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => 'Brüche',
        'category' => null,
    ]);

    $this->actingAs($this->user, 'sanctum')
        ->putJson("/api/admin/materials-v2/items/{$item->id}", [
            'title' => 'Brüche',
            'category' => 'Matematik',
            'user_keywords' => [],
        ])
        ->assertConflict()
        ->assertJsonPath('category_suggestion.existing', 'Mathematik');

    expect($item->refresh()->category)->toBeNull();
});

it('finds materials by category', function () {
    $this->actingAs($this->user, 'sanctum');
    $item = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => 'Grundlagen',
        'category' => 'Physik',
        'description' => null,
        'user_keywords' => [],
        'generated_keywords' => [],
        'search_text' => null,
    ]);

    $this->getJson('/api/admin/materials-v2/items?search=Physik')
        ->assertSuccessful()
        ->assertJsonPath('data.0.id', $item->id)
        ->assertJsonPath('data.0.category', 'Physik');
});

it('combines text search with an exact category filter', function () {
    $this->actingAs($this->user, 'sanctum');

    $biologyItem = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => 'Arbeitsblatt Zellen',
        'category' => 'Biologie',
        'link_url' => 'https://materials.example/biology-cells',
    ]);
    MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => 'Arbeitsblatt Brüche',
        'category' => 'Mathematik',
        'link_url' => 'https://materials.example/mathematics-fractions',
    ]);

    $this->getJson('/api/admin/materials-v2/items?search=biology-cells&category=Biologie')
        ->assertSuccessful()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $biologyItem->id)
        ->assertJsonPath('meta.total', 1);
});

it('returns Scout database results through the materials API', function () {
    $this->actingAs($this->user, 'sanctum');

    $bestMatch = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => 'Photosynthese Arbeitsblatt',
        'description' => 'Biologie Übungen',
        'link_url' => 'https://materials.example/photosynthesis',
        'search_text' => 'chlorophyll lichtreaktion pflanzen arbeitsblatt',
    ]);
    MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => 'Geschichte der Antike',
        'link_url' => 'https://materials.example/antiquity',
        'search_text' => 'rom griechenland',
    ]);

    $this->getJson('/api/admin/materials-v2/items?search=photosynthesis')
        ->assertSuccessful()
        ->assertJsonPath('data.0.id', $bestMatch->id)
        ->assertJsonPath('meta.total', 1);
});

it('sorts material titles before pagination in a group and in filtered search results', function () {
    $this->actingAs($this->user, 'sanctum');
    $cluster = MaterialV2Cluster::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'name' => 'BigTech',
    ]);
    $createVideo = fn (string $title, array $attributes = []) => MaterialV2Item::factory()->create(array_replace([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => $title,
        'system_category' => 'Videos',
        'category' => 'BigTech',
        'material_v2_cluster_id' => $cluster->id,
    ], $attributes));

    $partTwo = $createVideo('Die gefährlichsten Firmen der Welt - Big Tech: Milliarden, Manipulation, Macht - Teil 2');
    $olderDuplicate = $createVideo('Ordnung');
    $last = $createVideo('Zugriff');
    $partOne = $createVideo('Die gefährlichsten Firmen der Welt - Big Tech: Der Aufstieg der Datenkraken - Teil 1');
    $first = $createVideo('Äther');
    $second = $createVideo('Betrieb');
    $fifth = $createVideo('Netze');
    $newerDuplicate = $createVideo('Ordnung');
    $createVideo('Ausgelassen', ['category' => 'Anderes Thema', 'material_v2_cluster_id' => null]);

    $assertPages = function (string $filters) use ($first, $second, $partOne, $partTwo, $fifth, $newerDuplicate, $olderDuplicate, $last): void {
        $itemsUrl = "/api/admin/materials-v2/items?per_page=6&{$filters}";

        $this->getJson($itemsUrl)->assertSuccessful()
            ->assertJsonPath('meta.total', 8)
            ->assertJsonPath('data.*.id', [$first->id, $second->id, $partOne->id, $partTwo->id, $fifth->id, $newerDuplicate->id]);
        $this->getJson("{$itemsUrl}&page=2")->assertSuccessful()
            ->assertJsonPath('meta.total', 8)
            ->assertJsonPath('data.*.id', [$olderDuplicate->id, $last->id]);
    };

    $assertPages("cluster_id={$cluster->id}");
    foreach (['database', 'collection', 'null'] as $driver) {
        config()->set('scout.driver', $driver);

        $assertPages("search=BigTech&system_category=Videos&custom_category=BigTech&source_school_id={$this->school->id}");
    }
});

it('finds matches beyond the recent candidates in the alphabetical fallback search', function () {
    config()->set('scout.driver', 'null');
    $this->actingAs($this->user, 'sanctum');

    $ownedItems = MaterialV2Item::factory()->state([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'category' => null,
        'description' => null,
        'user_keywords' => [],
        'search_text' => null,
    ]);
    $olderMatch = $ownedItems->create(['title' => 'Älterer Quantenversuch', 'created_at' => now()->subDay()]);
    $ownedItems->count(500)->create(['title' => 'Datei']);
    $newerMatch = $ownedItems->create(['title' => 'Zweiter Quantenversuch']);

    $this->getJson('/api/admin/materials-v2/items?search=Quantenversuch')
        ->assertSuccessful()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.*.id', [$olderMatch->id, $newerMatch->id]);
});

it('never exposes another users materials', function () {
    $foreignItem = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->otherUser->id,
    ]);
    $this->actingAs($this->user, 'sanctum');

    $this->getJson("/api/admin/materials-v2/items/{$foreignItem->id}")
        ->assertForbidden();

    $this->getJson('/api/admin/materials-v2/items')
        ->assertSuccessful()
        ->assertJsonCount(0, 'data');
});

it('downloads only owned attachments from the configured disk', function (string $diskName, string $fileName, string $content) {
    Storage::fake($diskName);
    $item = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
    ]);
    Storage::disk($diskName)->put('materials-v2/test/lesson.txt', $content);
    $attachment = MaterialV2Attachment::factory()->create([
        'material_v2_item_id' => $item->id,
        'disk' => $diskName,
        'path' => 'materials-v2/test/lesson.txt',
        'original_name' => $fileName,
        'mime_type' => 'text/plain',
    ]);

    $response = $this->actingAs($this->user, 'sanctum')
        ->get("/api/admin/materials-v2/attachments/{$attachment->id}/download")
        ->assertSuccessful()
        ->assertHeader('content-type', 'text/plain; charset=UTF-8')
        ->assertHeader('content-length', (string) strlen($content))
        ->assertHeader('x-content-type-options', 'nosniff')
        ->assertDownload(Str::ascii($fileName))
        ->assertStreamedContent($content);

    if ($fileName !== Str::ascii($fileName)) {
        expect($response->headers->get('content-disposition'))->toContain("filename*=utf-8''".rawurlencode($fileName));
    }

    $this->actingAs($this->otherUser, 'sanctum')
        ->getJson("/api/admin/materials-v2/attachments/{$attachment->id}/download")
        ->assertForbidden();
})->with([
    'local file' => ['local', 'lesson.txt', 'Lesson content'],
    'multiple chunks and unicode filename' => ['s3', 'Übungen – Biologie.txt', str_repeat("Lesson\0\xFF\r\n", 10000)],
    'empty file' => ['local', 'empty.txt', ''],
]);

it('sanitizes unsafe html attachment previews in the browser', function () {
    Storage::fake('local');
    $item = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
    ]);
    Storage::disk('local')->put('materials-v2/test/lesson.html', '<script>alert("unsafe")</script>');
    $attachment = MaterialV2Attachment::factory()->create([
        'material_v2_item_id' => $item->id,
        'disk' => 'local',
        'path' => 'materials-v2/test/lesson.html',
        'original_name' => 'lesson.html',
        'mime_type' => 'text/html',
    ]);

    $response = $this->actingAs($this->user, 'sanctum')
        ->get("/api/admin/materials-v2/attachments/{$attachment->id}/preview")
        ->assertSuccessful()
        ->assertHeader('content-type', 'text/html; charset=UTF-8')
        ->assertHeader('x-content-type-options', 'nosniff')
        ->assertHeader(
            'content-security-policy',
            "sandbox; default-src 'none'; img-src data: blob:; media-src data: blob:; style-src 'unsafe-inline'; font-src data:; frame-ancestors 'self'; base-uri 'none'; form-action 'none'",
        )
        ->assertDontSee('<script>', false)
        ->assertDontSee('alert("unsafe")', false);

    expect($response->headers->get('content-disposition'))->toBeNull();
});

it('renders owned word attachments as a browser preview', function () {
    Storage::fake('local');
    $item = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
    ]);
    $temporaryPath = tempnam(sys_get_temp_dir(), 'materials-v2-preview-');
    $documentPath = $temporaryPath.'.docx';
    @unlink($temporaryPath);

    $document = new PhpWord;
    $document->addSection()->addText('Materials 2 Browser Preview');
    IOFactory::createWriter($document, 'Word2007')->save($documentPath);

    Storage::disk('local')->put(
        'materials-v2/test/lesson.docx',
        file_get_contents($documentPath),
    );
    @unlink($documentPath);

    $attachment = MaterialV2Attachment::factory()->create([
        'material_v2_item_id' => $item->id,
        'disk' => 'local',
        'path' => 'materials-v2/test/lesson.docx',
        'original_name' => 'lesson.docx',
        'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ]);

    $this->actingAs($this->user, 'sanctum')
        ->get("/api/admin/materials-v2/attachments/{$attachment->id}/preview")
        ->assertSuccessful()
        ->assertHeader('content-type', 'text/html; charset=UTF-8')
        ->assertSee('Materials 2 Browser Preview');
});

it('keeps formatted word list items in one preview paragraph', function () {
    Storage::fake('local');
    $item = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
    ]);
    $temporaryPath = tempnam(sys_get_temp_dir(), 'materials-v2-list-preview-');
    expect($temporaryPath)->toBeString();
    $documentPath = $temporaryPath.'.docx';
    @unlink($temporaryPath);

    $document = new PhpWord;
    $section = $document->addSection();
    $listItem = $section->addListItemRun();
    $listItem->addText('Einstellung 4:', ['bold' => true]);
    $listItem->addText(' die ');
    $listItem->addText('Türklinke');
    $listItem->addText(' ');
    $listItem->addText('bewegt');
    $listItem->addText(' ');
    $listItem->addText('sich');
    $section->addText('Nachfolgender Absatz');
    IOFactory::createWriter($document, 'Word2007')->save($documentPath);

    Storage::disk('local')->put(
        'materials-v2/test/formatted-list.docx',
        file_get_contents($documentPath),
    );
    @unlink($documentPath);

    $attachment = MaterialV2Attachment::factory()->create([
        'material_v2_item_id' => $item->id,
        'disk' => 'local',
        'path' => 'materials-v2/test/formatted-list.docx',
        'original_name' => 'formatted-list.docx',
        'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ]);

    $response = $this->actingAs($this->user, 'sanctum')
        ->get("/api/admin/materials-v2/attachments/{$attachment->id}/preview")
        ->assertSuccessful();

    $previewDocument = new DOMDocument;
    $previewDocument->loadHTML((string) $response->getContent());
    $paragraphs = (new DOMXPath($previewDocument))
        ->query('//p[contains(normalize-space(.), "Einstellung 4:")]');

    expect($paragraphs)->not->toBeFalse()
        ->and($paragraphs->length)->toBe(1);

    $paragraphText = preg_replace(
        '/\s+/u',
        ' ',
        str_replace("\u{00A0}", ' ', (string) $paragraphs->item(0)?->textContent),
    );

    expect(trim((string) $paragraphText))->toBe('Einstellung 4: die Türklinke bewegt sich');
});

it('does not preview attachments owned by another user', function () {
    $foreignItem = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->otherUser->id,
    ]);
    $attachment = MaterialV2Attachment::factory()->create([
        'material_v2_item_id' => $foreignItem->id,
    ]);

    $this->actingAs($this->user, 'sanctum')
        ->get("/api/admin/materials-v2/attachments/{$attachment->id}/preview")
        ->assertForbidden();
});

it('reads document content and creates local search keywords', function () {
    Storage::fake('local');
    config()->set('ai.providers.openai.key', null);
    $item = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
        'title' => 'Biologie Lernblatt',
        'description' => null,
        'generated_keywords' => [],
        'search_text' => null,
        'processing_status' => MaterialV2Item::STATUS_PENDING,
    ]);
    Storage::disk('local')->put(
        'materials-v2/test/photosynthesis.txt',
        'Chlorophyll nutzt Lichtenergie. Chlorophyll ermöglicht die Photosynthese.',
    );
    MaterialV2Attachment::factory()->create([
        'material_v2_item_id' => $item->id,
        'disk' => 'local',
        'path' => 'materials-v2/test/photosynthesis.txt',
        'original_name' => 'photosynthesis.txt',
        'mime_type' => 'text/plain',
        'extracted_text' => null,
        'extraction_status' => MaterialV2Attachment::STATUS_PENDING,
        'extracted_at' => null,
    ]);

    (new ProcessMaterialV2Item($item->id))->handle(
        app(MaterialV2DocumentTextExtractor::class),
        app(MaterialV2KeywordService::class),
    );

    $item->refresh();

    expect($item->processing_status)->toBe(MaterialV2Item::STATUS_READY)
        ->and($item->generated_keywords)->toContain('Chlorophyll')
        ->and($item->search_text)->toContain('Photosynthese');
});

it('soft deletes materials without touching version one records', function () {
    Queue::fake();
    $item = MaterialV2Item::factory()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->user->id,
    ]);
    MaterialV2Attachment::factory()->create(['material_v2_item_id' => $item->id]);

    $this->actingAs($this->user, 'sanctum')
        ->deleteJson("/api/admin/materials-v2/items/{$item->id}")
        ->assertNoContent();

    $this->assertSoftDeleted($item);
    expect(MaterialV2Item::query()->find($item->id))->toBeNull()
        ->and(MaterialV2Item::withTrashed()->find($item->id))->not->toBeNull();
    $this->assertDatabaseCount('material_cards', 0);
});
