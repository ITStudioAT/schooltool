<?php

use App\Models\MaterialCard;
use App\Models\MaterialCardAttachment;
use App\Models\Schoolyear;
use App\Models\TeachingCurriculum;
use App\Models\TeachingCurriculumDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['local', 's3', 'public'] as $disk) {
        Storage::fake($disk);
    }

    $this->fixture = function (string $contents): array {
        $card = MaterialCard::factory()->create();
        $path = "materials/schools/{$card->school_id}/users/{$card->user_id}/cards/{$card->id}/file.txt";
        $attachment = MaterialCardAttachment::factory()->for($card, 'materialCard')->create([
            'attachment_type' => MaterialCardAttachment::TYPE_FILE,
            'file_path' => $path,
        ]);
        Storage::disk('s3')->put($path, $contents);

        return [
            'card' => $card,
            'attachment' => $attachment,
            'record' => [
                'id' => $card->id,
                'school_id' => (int) $card->school_id,
                'user_id' => (int) $card->user_id,
                'updated_at' => $card->getRawOriginal('updated_at'),
                'attachments' => [$attachment->only(['id', 'attachment_type', 'file_path']) + [
                    'updated_at' => $attachment->getRawOriginal('updated_at'),
                    'deleted_at' => null,
                ]],
                'hashes' => [$attachment->id => hash('sha256', $contents)],
            ],
        ];
    };

    $this->manifest = function (array $records): string {
        Storage::disk('local')->put('legacy-materials-test.json', json_encode([
            'format' => 'schooltool-legacy-materials-v1',
            'cards' => $records,
        ], JSON_THROW_ON_ERROR));

        return Storage::disk('local')->path('legacy-materials-test.json');
    };
});

it('archives only backed up unreferenced legacy originals and can resume', function () {
    $retired = ($this->fixture)('legacy original');
    $inUse = ($this->fixture)('curriculum original');
    $card = $inUse['card'];
    $schoolyear = Schoolyear::factory()->create(['school_id' => $card->school_id]);
    $curriculum = TeachingCurriculum::query()->create([
        'school_id' => $card->school_id,
        'user_id' => $card->user_id,
        'schoolyear_id' => $schoolyear->id,
        'title' => 'Lehrplan',
        'topics' => [],
    ]);
    $curriculum->documents()->create([
        'source_type' => 'material',
        'name' => 'Lehrplandatei',
        'material_card_id' => $card->id,
        'material_card_attachment_id' => $inUse['attachment']->id,
    ]);
    $v2Path = 'materials-v2/1/1/1/original.txt';
    Storage::disk('s3')->put($v2Path, 'current original');
    $manifest = ($this->manifest)([$retired['record'], $inUse['record']]);
    $source = $retired['attachment']->file_path;

    $this->artisan('materials:retire-legacy', ['manifest' => $manifest])
        ->expectsOutputToContain('1 Karten zur Bereinigung, 1 Dateikopien, 1 geschützte Karten.')
        ->assertSuccessful();
    Storage::disk('s3')->assertExists($source);
    expect($retired['card']->fresh()->trashed())->toBeFalse();

    $this->artisan('materials:retire-legacy', ['manifest' => $manifest, '--apply' => true])->assertSuccessful();
    $this->artisan('materials:retire-legacy', ['manifest' => $manifest, '--apply' => true])->assertSuccessful();

    expect(MaterialCard::withTrashed()->findOrFail($retired['card']->id)->trashed())->toBeTrue()
        ->and($inUse['card']->fresh()->trashed())->toBeFalse()
        ->and(TeachingCurriculumDocument::query()->where('material_card_id', $card->id)->exists())->toBeTrue()
        ->and(Storage::disk('local')->get("materials-retired/s3/{$source}"))->toBe('legacy original');
    Storage::disk('s3')->assertMissing($source);
    Storage::disk('s3')->assertExists([$v2Path, $inUse['attachment']->file_path]);
});

it('leaves the old files available when the actual bytes differ from the backup', function () {
    $entry = ($this->fixture)('verified original');
    $path = $entry['attachment']->file_path;
    Storage::disk('s3')->put($path, 'changed original');

    $this->artisan('materials:retire-legacy', [
        'manifest' => ($this->manifest)([$entry['record']]),
        '--apply' => true,
    ])->assertFailed();

    expect($entry['card']->fresh()->trashed())->toBeFalse()
        ->and(Storage::disk('s3')->get($path))->toBe('changed original');
});
