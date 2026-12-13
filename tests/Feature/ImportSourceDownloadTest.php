<?php

use App\Models\Import116Run;
use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolLicence;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\StudentTimetableRecognitionImport;
use App\Models\TimetableImport;
use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->school = School::factory()->create();
    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
    ]);

    SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'students_timetables_visible_admin' => true,
    ]);

    $licence = Licence::query()->create([
        'name' => 'StudentsTimetables',
        'long_name' => 'Tool zum Verwalten von Schülerstundenplänen',
        'price_per_year' => 200,
    ]);

    SchoolLicence::query()->create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addMonth()->toDateString(),
    ]);

    Role::firstOrCreate([
        'name' => 'admin',
        'guard_name' => 'web',
    ]);

    $this->admin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->admin->assignRole('admin');
});

afterEach(function () {
    File::deleteDirectory(storage_path("app/private/{$this->school->id}"));
});

it('downloads the stored timetable source file for the personal schoolyear', function () {
    $relativePath = "app/private/{$this->school->id}/timetable-imports/{$this->schoolyear->id}/stundenplan.txt";
    File::ensureDirectoryExists(dirname(storage_path($relativePath)));
    File::put(storage_path($relativePath), "TT\t2026-09-01\n");

    $import = TimetableImport::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->admin->id,
        'original_filename' => 'Stundenplan März.txt',
        'stored_filename' => 'stundenplan.txt',
        'file_path' => $relativePath,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/admin/students-timetables/imports')
        ->assertSuccessful()
        ->assertJsonPath('data.0.source_available', true);

    $response = $this->actingAs($this->admin, 'sanctum')
        ->get("/api/admin/students-timetables/imports/{$import->id}/download");

    $response->assertSuccessful()->assertDownload('stundenplan-marz.txt');
    expect($response->baseResponse->getFile()->getContent())->toBe("TT\t2026-09-01\n");
});

it('downloads a recognition workbook as text cells and preserves the source as an archive', function () {
    $relativePath = "app/private/{$this->school->id}/recognition-imports/{$this->schoolyear->id}/anrechnungen.csv";
    File::ensureDirectoryExists(dirname(storage_path($relativePath)));
    $csv = "Schüler;Fach;Referenz\nAnna;\"Musik; Praxis\";0001\n";
    File::put(storage_path($relativePath), $csv);

    $import = StudentTimetableRecognitionImport::query()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->admin->id,
        'original_filename' => 'Anrechnungen 8A.csv',
        'stored_filename' => 'anrechnungen.csv',
        'file_path' => $relativePath,
        'file_size' => File::size(storage_path($relativePath)),
        'total_rows' => 1,
        'imported_rows' => 1,
        'skipped_rows' => 0,
        'import_status' => 'completed',
        'imported_at' => now(),
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/admin/students-timetables/recognitions-csv')
        ->assertSuccessful()
        ->assertJsonPath('data.0.source_available', true);

    $response = $this->actingAs($this->admin, 'sanctum')
        ->get("/api/admin/students-timetables/recognitions-csv/{$import->id}/download");

    $response->assertSuccessful()->assertDownload('anrechnungen-8a.xlsx');
    $xlsxPath = $response->baseResponse->getFile()->getPathname();
    $book = IOFactory::createReader('Xlsx')->load($xlsxPath);
    $sheet = $book->getActiveSheet();
    $reference = $sheet->getCell('C2');
    expect((string) $sheet->getCell('B2')->getValue())->toBe('Musik; Praxis')
        ->and((string) $reference->getValue())->toBe('0001')
        ->and(in_array($reference->getDataType(), ['s', 'inlineStr'], true))->toBeTrue();
    $book->disconnectWorksheets();

    $archive = $this->get("/api/admin/students-timetables/recognitions-csv/{$import->id}/download?original=1")
        ->assertSuccessful()->assertDownload('anrechnungen-8a.zip');
    $zip = new ZipArchive;
    expect($zip->open($archive->baseResponse->getFile()->getPathname()))->toBeTrue()
        ->and($zip->getFromName('anrechnungen-8a.csv'))->toBe($csv);
    $zip->close();
    ob_start();
    try {
        $response->baseResponse->sendContent();
        $archive->baseResponse->sendContent();
    } finally {
        ob_end_clean();
    }
    expect(is_file($xlsxPath))->toBeFalse()
        ->and(File::get(storage_path($relativePath)))->toBe($csv);
});

it('downloads archived Sokrates sources and marks legacy runs as unavailable', function () {
    $archiveName = '01ARZ3NDEKTSV4RRFFQ69G5FAV--sokrates-116.xlsx';
    $relativePath = "app/private/{$this->school->id}/import116-sources/{$this->schoolyear->id}/{$archiveName}";
    File::ensureDirectoryExists(dirname(storage_path($relativePath)));
    File::put(storage_path($relativePath), 'xlsx-source');

    $legacyRun = Import116Run::query()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->admin->id,
        'source_path' => '116.xlsx',
        'status' => 'completed',
        'started_at' => now()->subMinutes(2),
        'finished_at' => now()->subMinute(),
    ]);
    $archivedRun = Import116Run::query()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->admin->id,
        'source_path' => $relativePath,
        'status' => 'completed',
        'started_at' => now()->subMinute(),
        'finished_at' => now(),
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/admin/students-timetables/import116/runs')
        ->assertSuccessful()
        ->assertJsonPath('data.0.source_name', 'sokrates-116.xlsx')
        ->assertJsonPath('data.0.source_available', true)
        ->assertJsonPath('data.1.id', $legacyRun->id)
        ->assertJsonPath('data.1.source_available', false);

    confirmSensitiveAdminAction($this, $this->admin, ProfileSecurityConfirmation::IMPORT116_SOURCE_DOWNLOAD, $archivedRun->id);
    $response = $this
        ->get("/api/admin/students-timetables/import116/runs/{$archivedRun->id}/download");

    $response->assertSuccessful()->assertDownload('sokrates-116.xlsx');
    expect($response->baseResponse->getFile()->getContent())->toBe('xlsx-source');

    $this->actingAs($this->admin, 'sanctum')
        ->get("/api/admin/students-timetables/import116/runs/{$legacyRun->id}/download")
        ->assertNotFound();
});

it('does not serve a source path outside the import directory', function () {
    $relativePath = "app/private/{$this->school->id}/outside-imports/secret.txt";
    File::ensureDirectoryExists(dirname(storage_path($relativePath)));
    File::put(storage_path($relativePath), 'not an import source');

    $import = TimetableImport::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->admin->id,
        'file_path' => $relativePath,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->get("/api/admin/students-timetables/imports/{$import->id}/download")
        ->assertNotFound();
});
