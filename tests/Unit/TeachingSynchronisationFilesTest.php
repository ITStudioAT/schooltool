<?php

use App\Services\OvhProductionStorage;
use App\Services\TeachingSokratesPdf;
use App\Services\TeachingSynchronisationFiles;
use Aws\Result;
use Aws\S3\S3ClientInterface;
use GuzzleHttp\Psr7\Utils;

test('teaching file paths reject traversal absolute paths and Windows separators', function (string $path) {
    expect(fn () => TeachingSynchronisationFiles::assertPath($path))->toThrow(RuntimeException::class);
})->with(['../secret', '/etc/passwd', 'teaching/../secret', 'C:/secret', 'teaching\\secret', 'teaching//secret']);

test('plain import statuses survive file capture and rewriting', function (): void {
    $service = new TeachingSynchronisationFiles;
    $tables = ['import116_runs' => [['id' => 1, 'status' => 'finished']]];

    expect($service->capture($tables, ['default' => 'local', 'disks' => []]))->toBe([])
        ->and($service->rewrite($tables, [], 1)['tables'])->toBe($tables);
});

test('teaching S3 reads use conditional requests and rewrite documents into private local storage', function () {
    $client = Mockery::mock(S3ClientInterface::class);
    $head = new Result(['ETag' => '"v1"', 'ContentLength' => 3, 'VersionId' => 'v1']);
    $client->shouldReceive('headObject')->twice()->with(['Bucket' => 'fixture', 'Key' => 'teaching/file.pdf'])->andReturn($head);
    $client->shouldReceive('getObject')->once()->with(['Bucket' => 'fixture', 'Key' => 'teaching/file.pdf', 'IfMatch' => '"v1"'])
        ->andReturn(new Result(['Body' => Utils::streamFor('PDF')]));
    $service = new TeachingSynchronisationFiles($client);
    $tables = [
        'teaching_curriculum_documents' => [['id' => 1, 'file_path' => 'teaching/file.pdf', 'storage_disk' => 's3']],
        'teaching_course_works' => [['id' => 2, 'status' => json_encode(['evaluation_pdfs' => [
            ['file_path' => 'teaching/file.pdf', 'storage_disk' => 's3'],
        ]], JSON_THROW_ON_ERROR)]],
    ];
    $config = ['default' => 'local', 'disks' => ['s3' => ['driver' => 's3', 'region' => 'eu-central-1',
        'bucket' => 'fixture', 'key' => 'fixture', 'secret' => 'fixture']]];
    $files = $service->capture($tables, $config, true);
    $rewritten = $service->rewrite($tables, $files, 1);
    expect($rewritten['tables']['teaching_curriculum_documents'][0]['storage_disk'])->toBe('local')
        ->and($rewritten['files'][0]['path'])->toStartWith('teaching/synchronisation/1/')
        ->and(base64_decode($rewritten['files'][0]['content']))->toBe('PDF');
    $status = json_decode($rewritten['tables']['teaching_course_works'][0]['status'], true, flags: JSON_THROW_ON_ERROR);
    expect($status['evaluation_pdfs'][0]['storage_disk'])->toBe('local')
        ->and($status['evaluation_pdfs'][0]['file_path'])->toBe($rewritten['files'][0]['path']);
    expect(fn () => $service->capture($tables, $config))->toThrow(RuntimeException::class, 'S3');
});

test('changed S3 objects abort rather than producing a mixed snapshot', function () {
    $client = Mockery::mock(S3ClientInterface::class);
    $client->shouldReceive('headObject')->andReturn(new Result(['ETag' => '"v1"', 'ContentLength' => 3]), new Result(['ETag' => '"v2"', 'ContentLength' => 3]));
    $client->shouldReceive('getObject')->andReturn(new Result(['Body' => Utils::streamFor('PDF')]));
    $service = new TeachingSynchronisationFiles($client);
    expect(fn () => $service->capture(['teaching_curriculum_documents' => [['file_path' => 'teaching/file.pdf', 'storage_disk' => 's3']]],
        ['default' => 'local', 'disks' => ['s3' => ['driver' => 's3', 'region' => 'eu-central-1', 'bucket' => 'fixture', 'key' => 'fixture', 'secret' => 'fixture']]], true))
        ->toThrow(RuntimeException::class, 'geändert');
});

test('live export reads the OVH bucket without R2 endpoint or credentials in its configuration', function (): void {
    $client = Mockery::mock(S3ClientInterface::class);
    $key = 'teaching/curriculum_unit_files/3/fixture.pdf';
    $arguments = ['Bucket' => OvhProductionStorage::BUCKET, 'Key' => $key];
    $head = new Result(['ETag' => '"v1"', 'ContentLength' => 3]);
    $client->shouldReceive('headObject')->twice()->with($arguments)->andReturn($head);
    $client->shouldReceive('getObject')->once()->with($arguments + ['IfMatch' => '"v1"'])
        ->andReturn(new Result(['Body' => Utils::streamFor('PDF')]));
    $service = new TeachingSynchronisationFiles($client);
    $tables = ['teaching_curriculum_documents' => [['file_path' => $key, 'storage_disk' => 's3']]];
    $config = ['default' => 'local', 'disks' => ['s3' => ['driver' => OvhProductionStorage::DRIVER]]];

    $files = $service->capture($tables, $config, true, includeContents: false);

    expect($files['s3:'.$key])->toMatchArray(['sha256' => hash('sha256', 'PDF'), 'size' => 3])
        ->not->toHaveKey('content');
});

test('import source downloads retain their authorized year directory after remapping', function () {
    $service = new TeachingSynchronisationFiles;
    $path = 'app/private/1/import116-sources/10/source.xlsx';
    $file = ['disk' => 'local', 'path' => $path, 'size' => 4, 'sha256' => hash('sha256', 'XLSX'), 'content' => base64_encode('XLSX')];
    $result = $service->rewrite(['import116_runs' => [['id' => 1, 'schoolyear_id' => 30, 'source_path' => $path]]], [$file], 1);
    expect($result['tables']['import116_runs'][0]['source_path'])->toStartWith('app/private/1/import116-sources/30/')
        ->and($result['files'][0]['path'])->toStartWith('1/import116-sources/30/');
});

test('file tampering and conflicting disk paths block the transfer', function () {
    $service = new TeachingSynchronisationFiles;
    $file = ['disk' => 's3', 'path' => 'teaching/file.pdf', 'size' => 3, 'sha256' => hash('sha256', 'PDF'), 'content' => base64_encode('BAD')];
    expect(fn () => $service->rewrite([], [$file], 1))->toThrow(RuntimeException::class, 'Dateiprüfsumme');
});

test('a preview can check file destinations using metadata while the transfer requires bytes', function (): void {
    $service = new TeachingSynchronisationFiles;
    $path = 'teaching/worksheet.pdf';
    $metadata = ['disk' => 's3', 'path' => $path, 'size' => 3, 'sha256' => hash('sha256', 'PDF')];
    $tables = ['teaching_curriculum_documents' => [['file_path' => $path, 'storage_disk' => 's3']]];
    $preview = $service->rewrite($tables, [$metadata], 1, allowMetadataOnly: true);
    $apply = $service->rewrite($tables, [$metadata + ['content' => base64_encode('PDF')]], 1);

    expect($preview['tables'])->toBe($apply['tables'])
        ->and($preview['files'][0]['path'])->toBe($apply['files'][0]['path'])
        ->and(fn () => $service->rewrite($tables, [$metadata], 1))->toThrow(RuntimeException::class, 'Dateiprüfsumme');
});

test('a live Sokrates original is stored under the remapped local student and entry', function (): void {
    $client = Mockery::mock(S3ClientInterface::class);
    $path = TeachingSokratesPdf::directory(1, 21, 31).'/8ca9a1f2-4cfd-48be-80bd-b98125d34841.pdf';
    $arguments = ['Bucket' => OvhProductionStorage::BUCKET, 'Key' => $path];
    $client->shouldReceive('headObject')->twice()->with($arguments)->andReturn(new Result(['ETag' => '"v1"', 'ContentLength' => 3]));
    $client->shouldReceive('getObject')->once()->with($arguments + ['IfMatch' => '"v1"'])
        ->andReturn(new Result(['Body' => Utils::streamFor('PDF')]));
    $sync = new TeachingSynchronisationFiles($client);
    $tables = ['teaching_course_student_entries' => [['id' => 31, 'user_id' => 21, 'sokrates_pdf_path' => $path, 'sokrates_pdf_disk' => 'ovh_submissions']]];
    $files = $sync->capture($tables, ['default' => 'local', 'disks' => ['ovh_submissions' => ['driver' => OvhProductionStorage::DRIVER]]], true);
    $tables['teaching_course_student_entries'][0]['user_id'] = 22;
    $result = $sync->rewrite($tables, $files, 1);
    $entry = $result['tables']['teaching_course_student_entries'][0];
    expect($entry['sokrates_pdf_disk'])->toBe('local')
        ->and($entry['sokrates_pdf_path'])->toStartWith(TeachingSokratesPdf::directory(1, 22, 31).'/')
        ->and($result['files'][0]['path'])->toBe($entry['sokrates_pdf_path'])
        ->and(base64_decode($result['files'][0]['content']))->toBe('PDF');
});
