<?php

use App\Models\Import116;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function studentEmailTestZip(array $entries): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'student-email-zip-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($entries as $filename => $contents) {
        $zip->addFromString($filename, $contents);
    }
    $zip->close();
    $contents = file_get_contents($path);
    unlink($path);

    return UploadedFile::fake()->createWithContent('logins.zip', $contents);
}

function studentEmailTestSignedZip(string $privateKey, array $data, bool $tamper = false): UploadedFile
{
    $json = json_encode($data, JSON_THROW_ON_ERROR);

    return studentEmailTestZip([
        'student-emails.json' => $tamper ? $json.' ' : $json,
        'student-emails.sig' => bin2hex(sodium_crypto_sign_detached($json, $privateKey)),
    ]);
}

beforeEach(function () {
    foreach (['admin', 'teaching_admin'] as $role) {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    }
    $this->school = School::factory()->create();
    enableSchoolToolModuleForTests($this->school, 'teaching');
    grantSchoolToolLicenceForTests($this->school, 'Lehrertool');
    $this->schoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $this->admin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->admin->assignRole('admin');
    $keyPair = sodium_crypto_sign_keypair();
    $this->privateKey = sodium_crypto_sign_secretkey($keyPair);
    config(['schooltool.student_email_import_public_keys.'.$this->school->id => bin2hex(sodium_crypto_sign_publickey($keyPair))]);
    $this->manifest = [
        'purpose' => 'schooltool-student-email-import-v1',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'issued_at' => now()->timestamp,
    ];
    $this->url = '/api/admin/teaching/student-emails/import';
});

test('requires a one-use confirmation of the signed assignment by student code', function () {
    $placeholder = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'noemail.123@schooltool.noemail',
    ]);
    $missing = Import116::factory()->forSchool($this->school)->importedBy($this->admin)->create([
        'schoolyear_id' => $this->schoolyear->id,
        'class' => '1A', 'last_name' => 'Müller', 'first_name' => 'Anna',
        'email' => null, 'user_id' => $placeholder->id,
    ]);
    $existing = Import116::factory()->forSchool($this->school)->importedBy($this->admin)->create([
        'schoolyear_id' => $this->schoolyear->id,
        'class' => '1A', 'last_name' => 'Müller', 'first_name' => 'Anna',
        'email' => 'existing@example.test',
    ]);
    $data = $this->manifest + ['students' => [
        ['student_code' => $missing->student_code, 'email' => 'anna.mueller@cdgym.at'],
        ['student_code' => $existing->student_code, 'email' => 'other@cdgym.at'],
    ]];
    $upload = fn () => studentEmailTestSignedZip($this->privateKey, $data);
    $this->actingAs($this->admin, 'sanctum')->actingAs($this->admin, 'web')->withHeader('Origin', config('app.url'));
    $preview = $this->postJson($this->url, ['file' => $upload()])->assertOk()
        ->assertJsonPath('students.0.student_code', $missing->student_code)
        ->assertJsonPath('skipped_existing', 1)->assertJsonPath('updated', 0)->json('preview');
    expect($missing->fresh()->email)->toBeNull();
    $this->postJson($this->url, ['file' => $upload(), 'preview' => $preview])->assertStatus(428);

    confirmSensitiveAdminAction($this, $this->admin, ProfileSecurityConfirmation::STUDENT_EMAIL_IMPORT,
        $this->schoolyear->id, ['preview' => $preview]);
    $this->postJson($this->url, ['file' => $upload(), 'preview' => $preview])->assertOk()->assertJsonPath('updated', 1);
    $this->postJson($this->url, ['file' => $upload(), 'preview' => $preview])->assertStatus(428);
    expect($missing->fresh()->email)->toBe('anna.mueller@cdgym.at')
        ->and($placeholder->fresh()->email)->toBe('anna.mueller@cdgym.at')
        ->and($placeholder->fresh()->email_verified_at)->toBeNull()
        ->and($existing->fresh()->email)->toBe('existing@example.test');
    $this->assertDatabaseHas('admin_user_change_audits', ['event' => 'student_email_import', 'target_id' => $missing->id]);
});

test('rejects unsigned, altered, and wrong-year assignments', function () {
    $this->actingAs($this->admin, 'sanctum');
    $unsigned = studentEmailTestZip(['Logins_1A.htm' => '<table></table>']);
    $data = $this->manifest + ['students' => [['student_code' => '12345', 'email' => 'student@cdgym.at']]];
    $this->postJson($this->url, ['file' => $unsigned])->assertUnprocessable();
    $this->postJson($this->url, ['file' => studentEmailTestSignedZip($this->privateKey, $data, tamper: true)])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    $data['schoolyear_id']++;
    $this->postJson($this->url, ['file' => studentEmailTestSignedZip($this->privateKey, $data)])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
});

test('denies the teaching admin role access to the identity import', function () {
    $this->admin->syncRoles('teaching_admin');
    $this->actingAs($this->admin, 'sanctum')->postJson($this->url)->assertForbidden();
});
