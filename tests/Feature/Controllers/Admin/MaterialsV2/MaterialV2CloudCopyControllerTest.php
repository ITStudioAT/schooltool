<?php

use App\Models\MaterialV2Attachment;
use App\Models\MaterialV2Category;
use App\Models\MaterialV2Cluster;
use App\Models\MaterialV2Item;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\MaterialsV2\MaterialV2CloudSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    SchoolTool::factory()->create(['school_id' => $school->id, 'materials_visible_admin' => true]);
    grantSchoolToolLicenceForTests($school, 'Materialientool');
    $this->actor = User::factory()->create(['school_id' => $school->id, 'schoolyear_id' => $year->id]);
    $this->actor->assignRole(Role::findOrCreate('super_admin', 'web'));
    $this->app['env'] = 'local';
    config(['cache.stores.file' => ['driver' => 'array']]);
    Cache::purge('file');
    Storage::fake('local');
    $this->source = $this->mock(MaterialV2CloudSource::class);
    $this->source->shouldReceive('available')->andReturn(true);
});

function cloudCopyFixture(): array
{
    $contents = 'Anhang für eine lokale Testkopie';
    $path = 'materials-v2/100/200/300/source.txt';
    $material = [
        'item' => ['id' => 300, 'school_id' => 100, 'user_id' => 200, 'title' => 'Photosynthese', 'category' => 'Biologie',
            'system_category' => 'Dateien', 'user_keywords' => '["Pflanzen"]', 'created_at' => '2026-07-25 16:00:00', 'processing_status' => 'ready'],
        'cluster' => ['id' => 600, 'name' => 'Natur', 'normalized_name' => 'natur'],
        'attachments' => [['id' => 400, 'disk' => 's3', 'path' => $path, 'size_bytes' => strlen($contents),
            'original_name' => 'Versuch.txt', 'mime_type' => 'text/plain', 'extraction_status' => 'ready', 'suggestions' => []]],
    ];

    return [
        'preview' => ['materials' => [['id' => 300, 'title' => 'Photosynthese', 'category' => 'Biologie', 'bytes' => strlen($contents),
            'attachments' => 1, 'fingerprint' => hash('sha256', json_encode($material, JSON_THROW_ON_ERROR))]]],
        'snapshot' => ['materials' => [$material], 'files' => ['s3:'.$path => ['content' => base64_encode($contents), 'sha256' => hash('sha256', $contents)]]],
        'contents' => $contents,
    ];
}

it('allows neither guests nor ordinary administrators nor a production session to use the import', function () {
    $this->source->shouldNotReceive('read');
    $url = '/api/admin/materials-v2/cloud-copy/preview';
    $this->postJson($url)->assertUnauthorized();
    $ordinary = User::factory()->create(['school_id' => $this->actor->school_id, 'schoolyear_id' => $this->actor->schoolyear_id]);
    $ordinary->assignRole(Role::findOrCreate('materials_admin', 'web'));
    $this->actingAs($ordinary)->postJson($url)->assertForbidden();
    $this->app['env'] = 'production';
    $this->actingAs($this->actor)->postJson($url)->assertForbidden();
    $this->postJson('/api/admin/materials-v2/cloud-copy/apply')->assertForbidden();
});

it('creates an independent local copy with categories and verified attachment bytes and consumes the preview', function () {
    $fixture = cloudCopyFixture();
    $original = MaterialV2Item::factory()->create(['school_id' => $this->actor->school_id, 'user_id' => $this->actor->id,
        'title' => 'Photosynthese', 'description' => 'Eigenes Original']);
    $this->source->shouldReceive('read')->once()->withArgs(fn (User $actor): bool => $actor->is($this->actor))->andReturn($fixture['preview']);
    $this->source->shouldReceive('read')->once()->withArgs(fn (User $actor, array $ids): bool => $actor->is($this->actor) && $ids === [300])->andReturn($fixture['snapshot']);
    $this->actingAs($this->actor);

    $token = $this->postJson('/api/admin/materials-v2/cloud-copy/preview')->assertOk()
        ->assertJsonPath('data.materials.0.same_title', true)->assertJsonMissingPath('data.materials.0.fingerprint')->json('data.token');
    $this->postJson('/api/admin/materials-v2/cloud-copy/apply', ['token' => $token, 'item_ids' => [999]])->assertUnprocessable();
    $this->postJson('/api/admin/materials-v2/cloud-copy/apply', ['token' => $token, 'item_ids' => [300]])->assertOk()
        ->assertJsonPath('data.materials', 1)->assertJsonPath('data.attachments', 1);
    $this->postJson('/api/admin/materials-v2/cloud-copy/apply', ['token' => $token, 'item_ids' => [300]])->assertUnprocessable();

    $copy = MaterialV2Item::query()->whereKeyNot($original->id)->sole();
    $file = $copy->attachments()->sole();
    expect($original->fresh()->description)->toBe('Eigenes Original')
        ->and($copy->user_id)->toBe($this->actor->id)->and($copy->category)->toBe('Biologie')
        ->and($copy->user_keywords)->toBe(['Pflanzen'])->and($copy->cluster->name)->toBe('Natur')
        ->and($file->disk)->toBe('local')->and(Storage::disk('local')->get($file->path))->toBe($fixture['contents']);
});

it('skips an identical local copy when the same material is selected in a fresh preview', function () {
    $fixture = cloudCopyFixture();
    $this->source->shouldReceive('read')->twice()->withArgs(fn (User $actor, ?array $ids = null): bool => $ids === null && $actor->is($this->actor))
        ->andReturn($fixture['preview']);
    $this->source->shouldReceive('read')->twice()->withArgs(fn (User $actor, array $ids): bool => $actor->is($this->actor) && $ids === [300])
        ->andReturn($fixture['snapshot']);
    $this->actingAs($this->actor);

    $firstToken = $this->postJson('/api/admin/materials-v2/cloud-copy/preview')->assertOk()->json('data.token');
    $this->postJson('/api/admin/materials-v2/cloud-copy/apply', ['token' => $firstToken, 'item_ids' => [300]])
        ->assertOk()->assertJsonPath('data.materials', 1);
    $firstCopy = MaterialV2Item::query()->sole();
    $secondToken = $this->postJson('/api/admin/materials-v2/cloud-copy/preview')->assertOk()->json('data.token');

    $this->postJson('/api/admin/materials-v2/cloud-copy/apply', ['token' => $secondToken, 'item_ids' => [300]])
        ->assertOk()->assertJsonPath('data.materials', 0)->assertJsonPath('data.attachments', 0);

    expect(MaterialV2Item::query()->sole()->id)->toBe($firstCopy->id)
        ->and(Storage::disk('local')->allFiles())->toBe([$firstCopy->attachments()->sole()->path]);
});

it('leaves neither records nor files when source metadata changes or the attachment is incomplete', function (bool $changed) {
    $fixture = cloudCopyFixture();
    if ($changed) {
        $fixture['snapshot']['materials'][0]['item']['title'] = 'Geändert';
    } else {
        $fixture['snapshot']['files']['s3:materials-v2/100/200/300/source.txt']['content'] = base64_encode('gekürzt');
    }

    $this->source->shouldReceive('read')->twice()->andReturn($fixture['preview'], $fixture['snapshot']);
    $this->actingAs($this->actor);
    $token = $this->postJson('/api/admin/materials-v2/cloud-copy/preview')->assertOk()->json('data.token');
    $this->postJson('/api/admin/materials-v2/cloud-copy/apply', ['token' => $token, 'item_ids' => [300]])->assertUnprocessable();

    expect(MaterialV2Item::count())->toBe(0)->and(MaterialV2Attachment::count())->toBe(0)
        ->and(MaterialV2Category::count())->toBe(0)->and(MaterialV2Cluster::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([true, false]);
