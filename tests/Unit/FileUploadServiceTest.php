<?php

use App\Services\FileUploadService;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

// Helper function to recursively clean directories without deleting existing environment files
function cleanupTempDirectory(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $files = array_diff(scandir($dir), ['.', '..']);

    foreach ($files as $file) {
        $path = $dir.DIRECTORY_SEPARATOR.$file;

        if (is_dir($path)) {
            cleanupTempDirectory($path);
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
}

function startChunkUpload(FileUploadService $service, string $path = '/uploadLogo'): string
{
    return $service->upload(Request::create($path, 'POST'));
}

function stagedUploadRequest(GenericUser $user, ?int $length, ?string $uploadId = null, string $bytes = ''): Request
{
    $request = Request::create(
        $uploadId === null ? '/stage' : "/stage?patch={$uploadId}",
        $uploadId === null ? 'POST' : 'PATCH',
        [],
        [],
        [],
        $length === null ? [] : ['HTTP_Upload-Length' => $length, 'HTTP_Upload-Name' => 'fixture.txt'],
        $bytes,
    );
    $request->setUserResolver(fn (): GenericUser => $user);

    return $request;
}

function assertStagingUploadStatus(Closure $operation, int $status): void
{
    try {
        $operation();
        test()->fail("Expected upload to return status {$status}.");
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe($status);
    }
}

beforeEach(function () {
    $this->service = new FileUploadService;

    // Clean up any leftover temp directories from previous test runs
    $tempPath = storage_path('app/private/temp');
    if (is_dir($tempPath)) {
        cleanupTempDirectory($tempPath);
    }
});

afterEach(function () {
    // Clean up temp directories after each test
    $tempPath = storage_path('app/private/temp');
    if (is_dir($tempPath)) {
        cleanupTempDirectory($tempPath);
    }

    // Clean up test upload directories
    $testPaths = [
        storage_path('app/test-uploads'),
        storage_path('app/test-logos'),
    ];

    foreach ($testPaths as $path) {
        if (is_dir($path)) {
            cleanupTempDirectory($path);
        }
    }
});

describe('upload', function () {
    it('creates unique upload id and temp directory', function () {
        $id = $this->service->upload();

        expect($id)->toBeString()
            ->and(Str::isUuid($id))->toBeTrue()
            ->and(is_dir(storage_path("app/private/temp/{$id}")))->toBeTrue();
    });

    it('creates temp directory with correct permissions', function () {
        $id = $this->service->upload();
        $dir = storage_path("app/private/temp/{$id}");

        expect(is_dir($dir))->toBeTrue();

        // Verify directory is writable
        $testFile = "{$dir}/test.txt";
        file_put_contents($testFile, 'test');
        expect(file_exists($testFile))->toBeTrue();
        unlink($testFile);
    });

    it('handles POST request with content', function () {
        $content = 'test file content';

        $request = Request::create('/uploadLogo', 'POST', [], [], [], [], $content);
        $this->app->instance('request', $request);

        $id = $this->service->upload();
        $partFile = storage_path("app/private/temp/{$id}/file.part");

        expect(file_exists($partFile))->toBeTrue()
            ->and(file_get_contents($partFile))->toBe($content);
    });

    it('handles POST request without content', function () {
        $request = Request::create('/uploadLogo', 'POST');
        $this->app->instance('request', $request);

        $id = $this->service->upload();
        $partFile = storage_path("app/private/temp/{$id}/file.part");

        expect($id)->toBeString()
            ->and(file_exists($partFile))->toBeFalse();
    });

    it('creates different ids for multiple uploads', function () {
        $id1 = $this->service->upload();
        $id2 = $this->service->upload();

        expect($id1)->not->toBe($id2)
            ->and(is_dir(storage_path("app/private/temp/{$id1}")))->toBeTrue()
            ->and(is_dir(storage_path("app/private/temp/{$id2}")))->toBeTrue();
    });
});

it('completes a valid staged upload in production with no configured scanner', function (?string $scanner): void {
    $this->app->instance('env', 'production');
    config(['schooltool.upload_scanner' => $scanner]);
    Process::fake();
    $user = new GenericUser(['id' => 11, 'school_id' => 1]);
    $content = 'Synthetic file contents';
    $id = $this->service->upload(stagedUploadRequest($user, strlen($content)));

    $name = $this->service->uploadNext(stagedUploadRequest($user, strlen($content), $id, $content), 'app/test-uploads');

    expect($name)->toBe('fixture.txt')
        ->and(file_get_contents(storage_path('app/test-uploads/fixture.txt')))->toBe($content);
    Process::assertNothingRan();
})->with([null, '', '  ']);

it('keeps a completed file private until its malware scan succeeds', function (): void {
    config(['schooltool.upload_scanner' => 'synthetic-scanner']);
    Process::fake(['*' => Process::result(exitCode: 1)]);
    $user = new GenericUser(['id' => 11, 'school_id' => 1]);
    $content = 'Synthetic file contents';
    $id = $this->service->upload(stagedUploadRequest($user, strlen($content)));

    expect(fn () => $this->service->uploadNext(stagedUploadRequest($user, strlen($content), $id, $content), 'app/test-uploads'))
        ->toThrow(ValidationException::class, 'Die Datei wurde bei der Schadsoftwareprüfung abgelehnt.');
    expect(file_exists(storage_path('app/test-uploads/fixture.txt')))->toBeFalse();
});

describe('authenticated staging budgets', function () {
    it('fails safely on low or unmeasurable space at the staging volume before reserving or appending', function () {
        $service = new class extends FileUploadService
        {
            public float|false $available = false;

            public array $checked = [];

            protected function stagingFreeBytes(string $directory): float|false
            {
                $this->checked[] = realpath($directory);

                return $this->available;
            }
        };
        $actor = new GenericUser(['id' => 1, 'school_id' => 10]);
        $other = new GenericUser(['id' => 2, 'school_id' => 11]);
        assertStagingUploadStatus(fn () => $service->upload(stagedUploadRequest($actor, 6)), 507);
        $service->available = 4096 + 9;
        $id = $service->upload(stagedUploadRequest($actor, 6));
        assertStagingUploadStatus(fn () => $service->upload(stagedUploadRequest($other, 4)), 507);
        $root = storage_path('app/private/temp');
        expect(File::directories($root))->toHaveCount(1)
            ->and(array_unique($service->checked))->toBe([realpath($root)]);

        $service->available = 4096 + 2;
        $next = fn (string $contents) => $service->uploadNext(stagedUploadRequest($actor, 6, $id, $contents), 'app/test-uploads');
        assertStagingUploadStatus(fn () => $next('sam'), 507);
        expect(is_file("$root/$id/file.part"))->toBeFalse()
            ->and(end($service->checked))->toBe(realpath("$root/$id"));
        $service->available = 4096 + 6;
        expect($next('sample'))->toBe('fixture.txt');
    });

    it('shares byte capacity across schools and session-independent staging requests', function () {
        config(['schooltool.chunk_uploads.staging_budget.global_bytes' => 10]);
        $a = new GenericUser(['id' => 1, 'school_id' => 10]);
        $b = new GenericUser(['id' => 2, 'school_id' => 11]);
        $anonymous = Request::create('/stage', 'POST', [], [], [], ['HTTP_Upload-Length' => 3]);
        $firstId = $this->service->upload(stagedUploadRequest($a, 6));
        $this->service->upload(stagedUploadRequest($b, 4));

        assertStagingUploadStatus(fn () => $this->service->upload($anonymous), 429);
        $this->service->uploadNext(stagedUploadRequest($a, 6, $firstId, 'sample'), 'app/test-uploads');

        expect($this->service->upload($anonymous))->toBeString();
        assertStagingUploadStatus(fn () => $this->service->upload(stagedUploadRequest($a, 4)), 429);
    });

    it('counts old resumable receipts in global capacity and reserves a continued receipt only once', function () {
        config([
            'schooltool.chunk_uploads.staging_budget.global_bytes' => 13,
            'schooltool.chunk_uploads.staging_budget.global_uploads' => 2,
        ]);
        $a = new GenericUser(['id' => 1, 'school_id' => 10]);
        $b = new GenericUser(['id' => 2, 'school_id' => 11]);
        $old = $this->service->upload(stagedUploadRequest($a, 6));
        $metadataPath = storage_path("app/private/temp/{$old}/upload.json");
        $metadata = json_decode(file_get_contents($metadataPath), true);
        unset($metadata['reservation']);
        file_put_contents($metadataPath, json_encode($metadata));
        assertStagingUploadStatus(fn () => $this->service->upload(stagedUploadRequest($b, 8)), 429);
        $second = $this->service->upload(stagedUploadRequest($b, 7));
        assertStagingUploadStatus(fn () => $this->service->upload(stagedUploadRequest($b, 1)), 429);

        expect($this->service->uploadNext(stagedUploadRequest($a, 6, $old, 'sam'), 'app/test-uploads')->getStatusCode())
            ->toBe(200)
            ->and(json_decode(file_get_contents($metadataPath), true)['reservation']['bytes'])->toBe(6);
        $this->service->uploadNext(stagedUploadRequest($b, 7, $second, 'content'), 'app/test-uploads');
        expect($this->service->upload(stagedUploadRequest($b, 7)))->toBeString();
    });

    it('reserves bytes per owner and school and releases staged capacity on completion', function () {
        config([
            'schooltool.chunk_uploads.staging_budget.owner_bytes' => 10,
            'schooltool.chunk_uploads.staging_budget.school_bytes' => 15,
        ]);
        $a = new GenericUser(['id' => 1, 'school_id' => 10]);
        $b = new GenericUser(['id' => 2, 'school_id' => 10]);
        $c = new GenericUser(['id' => 3, 'school_id' => 11]);
        $start = fn (GenericUser $actor, int $length): string => $this->service->upload(stagedUploadRequest($actor, $length));

        $firstId = $start($a, 6);
        assertStagingUploadStatus(fn () => $start($a, 5), 429);
        expect($start($b, 9))->toBeString();
        assertStagingUploadStatus(fn () => $start($b, 1), 429);
        expect($start($c, 10))->toBeString();
        expect(File::directories(storage_path('app/private/temp')))->toHaveCount(3);

        $moved = new GenericUser(['id' => 1, 'school_id' => 11]);
        assertStagingUploadStatus(
            fn () => $this->service->uploadNext(stagedUploadRequest($moved, 6, $firstId, 'sample'), 'app/test-uploads'),
            409,
        );
        expect($this->service->uploadNext(stagedUploadRequest($a, 6, $firstId, 'sample'), 'app/test-uploads'))
            ->toBe('fixture.txt');
        expect($start($b, 1))->toBeString();
    });

    it('limits concurrent receipt counts and releases expired reservations only when cleanup runs', function () {
        config([
            'schooltool.chunk_uploads.staging_budget.owner_uploads' => 2,
            'schooltool.chunk_uploads.staging_budget.school_uploads' => 3,
        ]);
        $a = new GenericUser(['id' => 1, 'school_id' => 10]);
        $b = new GenericUser(['id' => 2, 'school_id' => 10]);
        $start = fn (GenericUser $actor, ?int $length = null): string => $this->service->upload(stagedUploadRequest($actor, $length), maxBytes: 8);

        $firstId = $start($a);
        $receipt = json_decode(file_get_contents(storage_path("app/private/temp/{$firstId}/upload.json")), true);
        expect($receipt['reservation']['bytes'])->toBe(8);
        expect($start($a, 1))->toBeString();
        assertStagingUploadStatus(fn () => $start($a, 1), 429);
        expect($start($b, 1))->toBeString();
        assertStagingUploadStatus(fn () => $start($b, 1), 429);

        $this->travel(2)->hours();
        try {
            assertStagingUploadStatus(fn () => $start($b, 1), 429);
            expect($this->service->cleanupExpiredUploads(1))->toBe(3);
            expect($start($b, 1))->toBeString();
        } finally {
            $this->travelBack();
        }
    });

    it('creates no staged receipt when another reservation holds the shared budget lock', function () {
        $actor = new GenericUser(['id' => 1, 'school_id' => 10]);
        $lock = Cache::lock('chunk-upload:staging-budget', 30);
        expect($lock->get())->toBeTrue();
        try {
            assertStagingUploadStatus(fn () => $this->service->upload(stagedUploadRequest($actor, 5)), 423);
            expect(is_dir(storage_path('app/private/temp')) ? File::directories(storage_path('app/private/temp')) : [])
                ->toBeEmpty();
        } finally {
            $lock->release();
        }
        expect($this->service->upload(stagedUploadRequest($actor, 5)))->toBeString();
    });

    it('reserves an older authenticated receipt before writing any additional staged bytes', function () {
        config(['schooltool.chunk_uploads.staging_budget.owner_bytes' => 10]);
        $actor = new GenericUser(['id' => 1, 'school_id' => 10]);
        $old = $this->service->upload(stagedUploadRequest($actor, 6));
        $metadataPath = storage_path("app/private/temp/{$old}/upload.json");
        $metadata = json_decode(file_get_contents($metadataPath), true);
        unset($metadata['reservation']);
        file_put_contents($metadataPath, json_encode($metadata));
        $current = $this->service->upload(stagedUploadRequest($actor, 6));

        $continue = fn (string $id, string $bytes) => $this->service->uploadNext(
            stagedUploadRequest($actor, 6, $id, $bytes),
            'app/test-uploads',
        );
        assertStagingUploadStatus(fn () => $continue($old, 'sam'), 429);
        expect(is_file(storage_path("app/private/temp/{$old}/file.part")))->toBeFalse();
        $continue($current, 'sample');
        expect($continue($old, 'sam')->getStatusCode())->toBe(200)
            ->and(json_decode(file_get_contents($metadataPath), true)['reservation']['bytes'])->toBe(6);
    });
});

describe('uploadNext', function () {
    it('aborts with 422 when patch parameter is missing', function () {
        $request = Request::create('/uploadLogo', 'PATCH');

        $this->service->uploadNext($request, 'app/test-uploads');
    })->throws(ValidationException::class);

    it('rejects an upload id that was not initialized', function () {
        $id = Str::uuid()->toString();
        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], 'chunk data');
        $request->headers->set('Upload-Length', '100');

        $this->service->uploadNext($request, 'app/test-uploads');
    })->throws(HttpException::class);

    it('appends chunk data to part file', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $chunk1 = 'first chunk';
        $chunk2 = 'second chunk';

        $request1 = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $chunk1);
        $request1->headers->set('Upload-Length', '100'); // Set larger to prevent completion
        $this->service->uploadNext($request1, 'app/test-uploads');

        $request2 = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $chunk2);
        $request2->headers->set('Upload-Length', '100'); // Set larger to prevent completion
        $this->service->uploadNext($request2, 'app/test-uploads');

        $partFile = "{$dir}/file.part";
        expect(file_get_contents($partFile))->toBe($chunk1.$chunk2);
    });

    it('returns 204 NO_CONTENT when request body is empty', function () {
        $id = startChunkUpload($this->service);
        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], '');

        $response = $this->service->uploadNext($request, 'app/test-uploads');

        expect($response->getStatusCode())->toBe(204)
            ->and($response->getContent())->toBe('NO_CONTENT');
    });

    it('returns OK 200 when upload is not complete', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], 'partial data');
        $request->headers->set('Upload-Length', '1000');

        $response = $this->service->uploadNext($request, 'app/test-uploads');

        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toBe('OK');
    });

    it('moves file to destination when upload is complete', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $content = 'complete file content';

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $content);
        $request->headers->set('Upload-Length', (string) strlen($content));
        $request->headers->set('Upload-Name', 'test.txt');

        $result = $this->service->uploadNext($request, 'app/test-uploads', 'myfile');

        $destFile = storage_path('app/test-uploads/myfile.txt');
        expect(file_exists($destFile))->toBeTrue()
            ->and(file_get_contents($destFile))->toBe($content)
            ->and($result)->toBe('myfile.txt');
    });

    it('uses original filename when new_name is not provided', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $content = 'test content';

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $content);
        $request->headers->set('Upload-Length', (string) strlen($content));
        $request->headers->set('Upload-Name', 'original-name.jpg');

        $result = $this->service->uploadNext($request, 'app/test-uploads');

        $destFile = storage_path('app/test-uploads/original-name.jpg');
        expect(file_exists($destFile))->toBeTrue()
            ->and($result)->toBe('original-name.jpg');
    });

    it('preserves file extension from original upload', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $content = 'test content';

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $content);
        $request->headers->set('Upload-Length', (string) strlen($content));
        $request->headers->set('Upload-Name', 'document.pdf');

        $result = $this->service->uploadNext($request, 'app/test-uploads', 'myfile');

        expect($result)->toBe('myfile.pdf')
            ->and(file_exists(storage_path('app/test-uploads/myfile.pdf')))->toBeTrue();
    });

    it('handles files without extension', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $content = 'test content';

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $content);
        $request->headers->set('Upload-Length', (string) strlen($content));
        $request->headers->set('Upload-Name', 'noextension');

        $result = $this->service->uploadNext($request, 'app/test-uploads', 'myfile');

        expect($result)->toBe('myfile')
            ->and(file_exists(storage_path('app/test-uploads/myfile')))->toBeTrue();
    });

    it('creates destination directory if it does not exist', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $content = 'test content';
        $destPath = 'app/nested/test/uploads';

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $content);
        $request->headers->set('Upload-Length', (string) strlen($content));
        $request->headers->set('Upload-Name', 'test.txt');

        $result = $this->service->uploadNext($request, $destPath, 'file');

        $destFile = storage_path("{$destPath}/file.txt");
        expect(file_exists($destFile))->toBeTrue()
            ->and(is_dir(storage_path($destPath)))->toBeTrue();
    });

    it('cleans up temp directory after successful upload', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $content = 'test content';

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $content);
        $request->headers->set('Upload-Length', (string) strlen($content));
        $request->headers->set('Upload-Name', 'test.txt');

        $this->service->uploadNext($request, 'app/test-uploads', 'myfile');

        expect(file_exists("{$dir}/file.part"))->toBeFalse();
    });

    it('handles multiple chunks correctly', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $chunk1 = str_repeat('A', 100);
        $chunk2 = str_repeat('B', 100);
        $chunk3 = str_repeat('C', 100);
        $totalSize = 300;

        // First chunk
        $request1 = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $chunk1);
        $request1->headers->set('Upload-Length', (string) $totalSize);
        $request1->headers->set('Upload-Name', 'test.txt');
        $response1 = $this->service->uploadNext($request1, 'app/test-uploads', 'multipart');

        expect($response1->getStatusCode())->toBe(200);

        // Second chunk
        $request2 = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $chunk2);
        $request2->headers->set('Upload-Length', (string) $totalSize);
        $request2->headers->set('Upload-Name', 'test.txt');
        $response2 = $this->service->uploadNext($request2, 'app/test-uploads', 'multipart');

        expect($response2->getStatusCode())->toBe(200);

        // Final chunk
        $request3 = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $chunk3);
        $request3->headers->set('Upload-Length', (string) $totalSize);
        $request3->headers->set('Upload-Name', 'test.txt');
        $result = $this->service->uploadNext($request3, 'app/test-uploads', 'multipart');

        $destFile = storage_path('app/test-uploads/multipart.txt');
        expect(file_exists($destFile))->toBeTrue()
            ->and(file_get_contents($destFile))->toBe($chunk1.$chunk2.$chunk3)
            ->and($result)->toBe('multipart.txt');
    });

    it('handles upload path with leading and trailing slashes', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $content = 'test content';

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $content);
        $request->headers->set('Upload-Length', (string) strlen($content));
        $request->headers->set('Upload-Name', 'test.txt');

        $result = $this->service->uploadNext($request, '/app/test-uploads/', 'file');

        $destFile = storage_path('app/test-uploads/file.txt');
        expect(file_exists($destFile))->toBeTrue();
    });
});

describe('uploadNext with image resize', function () {
    it('resizes image with both width and height', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        // Create a simple test image (1x1 pixel PNG)
        $imageData = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $imageData);
        $request->headers->set('Upload-Length', (string) strlen($imageData));
        $request->headers->set('Upload-Name', 'test.png');

        $fit = ['width' => 100, 'height' => 100];
        $result = $this->service->uploadNext($request, 'app/test-uploads', 'resized', $fit);

        $destFile = storage_path('app/test-uploads/resized.png');
        expect(file_exists($destFile))->toBeTrue()
            ->and($result)->toBe('resized.png');

        // Verify it's still a valid image
        $imageSize = getimagesize($destFile);
        expect($imageSize)->not->toBeFalse();
    });

    it('resizes image with width only', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $imageData = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $imageData);
        $request->headers->set('Upload-Length', (string) strlen($imageData));
        $request->headers->set('Upload-Name', 'test.png');

        $fit = ['width' => 200];
        $result = $this->service->uploadNext($request, 'app/test-uploads', 'width-only', $fit);

        $destFile = storage_path('app/test-uploads/width-only.png');
        expect(file_exists($destFile))->toBeTrue();
    });

    it('resizes image with height only', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $imageData = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $imageData);
        $request->headers->set('Upload-Length', (string) strlen($imageData));
        $request->headers->set('Upload-Name', 'test.png');

        $fit = ['height' => 150];
        $result = $this->service->uploadNext($request, 'app/test-uploads', 'height-only', $fit);

        $destFile = storage_path('app/test-uploads/height-only.png');
        expect(file_exists($destFile))->toBeTrue();
    });

    it('does not resize when fit parameter is null', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $imageData = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $imageData);
        $request->headers->set('Upload-Length', (string) strlen($imageData));
        $request->headers->set('Upload-Name', 'test.png');

        $result = $this->service->uploadNext($request, 'app/test-uploads', 'no-resize', null);

        $destFile = storage_path('app/test-uploads/no-resize.png');
        expect(file_exists($destFile))->toBeTrue();
    });
});

describe('edge cases and error handling', function () {
    it('handles very large file uploads in chunks', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        // Simulate large file with multiple 1KB chunks
        $chunkSize = 1024;
        $numChunks = 10;
        $totalSize = $chunkSize * $numChunks;

        for ($i = 0; $i < $numChunks; $i++) {
            $chunk = str_repeat(chr(65 + ($i % 26)), $chunkSize);

            $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $chunk);
            $request->headers->set('Upload-Length', (string) $totalSize);
            $request->headers->set('Upload-Name', 'large.bin');

            if ($i < $numChunks - 1) {
                $response = $this->service->uploadNext($request, 'app/test-uploads', 'largefile');
                expect($response->getStatusCode())->toBe(200);
            } else {
                $result = $this->service->uploadNext($request, 'app/test-uploads', 'largefile');
                expect($result)->toBe('largefile.bin');
            }
        }

        $destFile = storage_path('app/test-uploads/largefile.bin');
        expect(file_exists($destFile))->toBeTrue()
            ->and(filesize($destFile))->toBe($totalSize);
    });

    it('handles special characters in filenames', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $content = 'test content';

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $content);
        $request->headers->set('Upload-Length', (string) strlen($content));
        $request->headers->set('Upload-Name', 'file-with-dashes_and_underscores.txt');

        $result = $this->service->uploadNext($request, 'app/test-uploads', 'special-chars_file');

        expect($result)->toBe('special-chars_file.txt')
            ->and(file_exists(storage_path('app/test-uploads/special-chars_file.txt')))->toBeTrue();
    });

    it('handles empty upload name header gracefully', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $content = 'test content';

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $content);
        $request->headers->set('Upload-Length', (string) strlen($content));
        // No Upload-Name header

        $result = $this->service->uploadNext($request, 'app/test-uploads', 'defaultname');

        expect($result)->toBe('defaultname.bin')
            ->and(file_exists(storage_path('app/test-uploads/defaultname.bin')))->toBeTrue();
    });

    it('handles concurrent uploads with different ids', function () {
        $id1 = startChunkUpload($this->service);
        $id2 = startChunkUpload($this->service);

        $dir1 = storage_path("app/private/temp/{$id1}");
        $dir2 = storage_path("app/private/temp/{$id2}");

        $content1 = 'file 1 content';
        $content2 = 'file 2 content';

        $request1 = Request::create("/uploadLogo?patch={$id1}", 'PATCH', [], [], [], [], $content1);
        $request1->headers->set('Upload-Length', (string) strlen($content1));
        $request1->headers->set('Upload-Name', 'file1.txt');

        $request2 = Request::create("/uploadLogo?patch={$id2}", 'PATCH', [], [], [], [], $content2);
        $request2->headers->set('Upload-Length', (string) strlen($content2));
        $request2->headers->set('Upload-Name', 'file2.txt');

        $result1 = $this->service->uploadNext($request1, 'app/test-uploads', 'first');
        $result2 = $this->service->uploadNext($request2, 'app/test-uploads', 'second');

        expect($result1)->toBe('first.txt')
            ->and($result2)->toBe('second.txt')
            ->and(file_get_contents(storage_path('app/test-uploads/first.txt')))->toBe($content1)
            ->and(file_get_contents(storage_path('app/test-uploads/second.txt')))->toBe($content2);
    });

    it('overwrites existing file with same name', function () {
        $id1 = startChunkUpload($this->service);
        $id2 = startChunkUpload($this->service);

        $dir1 = storage_path("app/private/temp/{$id1}");
        $dir2 = storage_path("app/private/temp/{$id2}");

        $content1 = 'first version';
        $content2 = 'second version';

        // First upload
        $request1 = Request::create("/uploadLogo?patch={$id1}", 'PATCH', [], [], [], [], $content1);
        $request1->headers->set('Upload-Length', (string) strlen($content1));
        $request1->headers->set('Upload-Name', 'test.txt');
        $this->service->uploadNext($request1, 'app/test-uploads', 'samename');

        // Second upload with same name
        $request2 = Request::create("/uploadLogo?patch={$id2}", 'PATCH', [], [], [], [], $content2);
        $request2->headers->set('Upload-Length', (string) strlen($content2));
        $request2->headers->set('Upload-Name', 'test.txt');
        $this->service->uploadNext($request2, 'app/test-uploads', 'samename');

        $destFile = storage_path('app/test-uploads/samename.txt');
        expect(file_get_contents($destFile))->toBe($content2);
    });

    it('handles zero-byte files', function () {
        $id = startChunkUpload($this->service);
        $dir = storage_path("app/private/temp/{$id}");

        $content = '';

        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $content);
        $request->headers->set('Upload-Length', '0');
        $request->headers->set('Upload-Name', 'empty.txt');

        $result = $this->service->uploadNext($request, 'app/test-uploads', 'emptyfile');

        // With empty content, it should return NO_CONTENT response
        expect($result->getStatusCode())->toBe(204);
    });
});

describe('upload security boundaries', function () {
    it('rejects traversal and malformed upload identifiers', function (string $uploadId) {
        $request = Request::create("/uploadLogo?patch={$uploadId}", 'PATCH', [], [], [], [], 'chunk');

        $this->service->uploadNext($request, 'app/test-uploads');
    })->with([
        'parent traversal' => '../../outside',
        'encoded separator' => '00000000-0000-4000-8000-000000000000%2f..',
        'non canonical uuid' => '00000000000040008000000000000000',
        'arbitrary token' => 'upload-token',
    ])->throws(ValidationException::class);

    it('rejects destination paths outside the storage root', function () {
        $id = startChunkUpload($this->service);
        $content = 'safe content';
        $request = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $content);
        $request->headers->set('Upload-Length', (string) strlen($content));
        $request->headers->set('Upload-Name', 'safe.txt');

        $this->service->uploadNext($request, '../outside', 'safe');
    })->throws(ValidationException::class);

    it('prevents another authenticated user from continuing an upload', function () {
        $owner = new GenericUser(['id' => 101]);
        $attacker = new GenericUser(['id' => 202]);
        $startRequest = Request::create('/secure-upload', 'POST');
        $startRequest->setUserResolver(fn (): GenericUser => $owner);
        $id = $this->service->upload($startRequest);

        $patchRequest = Request::create("/secure-upload?patch={$id}", 'PATCH', [], [], [], [], 'chunk');
        $patchRequest->headers->set('Upload-Length', '10');
        $patchRequest->setUserResolver(fn (): GenericUser => $attacker);

        try {
            $this->service->uploadNext($patchRequest, 'app/test-uploads');
        } catch (HttpException $exception) {
            expect($exception->getStatusCode())->toBe(403);

            return;
        }

        $this->fail('A different user was allowed to continue the upload.');
    });

    it('prevents continuation through a different endpoint', function () {
        $id = startChunkUpload($this->service, '/first-upload');
        $request = Request::create("/second-upload?patch={$id}", 'PATCH', [], [], [], [], 'chunk');
        $request->headers->set('Upload-Length', '10');

        try {
            $this->service->uploadNext($request, 'app/test-uploads');
        } catch (HttpException $exception) {
            expect($exception->getStatusCode())->toBe(403);

            return;
        }

        $this->fail('A different endpoint was allowed to continue the upload.');
    });

    it('enforces cumulative size independently of the upload length header', function () {
        $startRequest = Request::create('/uploadLogo', 'POST');
        $id = $this->service->upload($startRequest, maxBytes: 10);

        $firstChunk = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], '123456');
        $response = $this->service->uploadNext(
            $firstChunk,
            'app/test-uploads',
            maxBytes: 10,
        );
        expect($response->getStatusCode())->toBe(200);

        $secondChunk = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], '78901');
        $this->service->uploadNext(
            $secondChunk,
            'app/test-uploads',
            maxBytes: 10,
        );
    })->throws(ValidationException::class);

    it('rejects a file whose signature does not match its constrained extension', function () {
        $this->app->instance('env', 'production');
        config(['schooltool.upload_scanner' => null]);
        $startRequest = Request::create('/uploadLogo', 'POST');
        $startRequest->headers->set('Upload-Name', 'logo.png');
        $id = $this->service->upload($startRequest, 'school-logo');

        $content = 'not an image';
        $patchRequest = Request::create("/uploadLogo?patch={$id}", 'PATCH', [], [], [], [], $content);
        $patchRequest->headers->set('Upload-Length', (string) strlen($content));
        $patchRequest->headers->set('Upload-Name', 'logo.png');

        $this->service->uploadNext(
            $patchRequest,
            'app/test-logos',
            'logo',
            profile: 'school-logo',
        );
    })->throws(ValidationException::class);

    it('rejects a forged xlsx file that only has a zip prefix', function () {
        $startRequest = Request::create('/teaching-import', 'POST');
        $startRequest->headers->set('Upload-Name', '116.xlsx');
        $id = $this->service->upload($startRequest, 'teaching-import');

        $content = 'PK-not-an-ooxml-archive';
        $patchRequest = Request::create("/teaching-import?patch={$id}", 'PATCH', [], [], [], [], $content);
        $patchRequest->headers->set('Upload-Length', (string) strlen($content));
        $patchRequest->headers->set('Upload-Name', '116.xlsx');

        $this->service->uploadNext(
            $patchRequest,
            'app/test-uploads',
            '116',
            profile: 'teaching-import',
        );
    })->throws(ValidationException::class);

    it('accepts a safe CSV file for the teachers profile', function () {
        $content = "Kürzel;Familienname;Vorname;EMail\nMUE;Müller;Anna;anna.mueller@example.test\n";
        $startRequest = Request::create('/teachers-list-upload', 'POST');
        $startRequest->headers->set('Upload-Name', 'Lehrerliste.csv');
        $startRequest->headers->set('Upload-Length', (string) strlen($content));
        $id = $this->service->upload($startRequest, 'teachers');

        $patchRequest = Request::create("/teachers-list-upload?patch={$id}", 'PATCH', [], [], [], [], $content);
        $patchRequest->headers->set('Upload-Name', 'Lehrerliste.csv');
        $patchRequest->headers->set('Upload-Length', (string) strlen($content));
        $result = $this->service->uploadNext(
            $patchRequest,
            'app/test-uploads',
            'teachers_list',
            profile: 'teachers',
        );

        expect($result)->toBe('teachers_list.csv')
            ->and(file_get_contents(storage_path('app/test-uploads/teachers_list.csv')))->toBe($content);
    });

    it('accepts a normal multi-chunk upload within its bound profile and limit', function () {
        $startRequest = Request::create('/secure-upload', 'POST');
        $startRequest->headers->set('Upload-Name', 'notes.txt');
        $startRequest->headers->set('Upload-Length', '11');
        $id = $this->service->upload($startRequest, 'timetable-import', 20);

        $firstChunk = Request::create("/secure-upload?patch={$id}", 'PATCH', [], [], [], [], 'hello ');
        $firstChunk->headers->set('Upload-Name', 'notes.txt');
        $firstChunk->headers->set('Upload-Length', '11');
        $partialResponse = $this->service->uploadNext(
            $firstChunk,
            'app/test-uploads',
            'notes',
            profile: 'timetable-import',
            maxBytes: 20,
        );

        $secondChunk = Request::create("/secure-upload?patch={$id}", 'PATCH', [], [], [], [], 'world');
        $secondChunk->headers->set('Upload-Name', 'notes.txt');
        $secondChunk->headers->set('Upload-Length', '11');
        $result = $this->service->uploadNext(
            $secondChunk,
            'app/test-uploads',
            'notes',
            profile: 'timetable-import',
            maxBytes: 20,
        );

        expect($partialResponse->getStatusCode())->toBe(200)
            ->and($result)->toBe('notes.txt')
            ->and(file_get_contents(storage_path('app/test-uploads/notes.txt')))->toBe('hello world');
    });
});

describe('expired upload cleanup', function () {
    it('removes expired uploads and preserves active uploads', function () {
        $expiredId = startChunkUpload($this->service);
        $activeId = startChunkUpload($this->service);
        $expiredDirectory = storage_path("app/private/temp/{$expiredId}");
        $activeDirectory = storage_path("app/private/temp/{$activeId}");
        $metadataPath = "{$expiredDirectory}/upload.json";
        $metadata = json_decode((string) file_get_contents($metadataPath), true, flags: JSON_THROW_ON_ERROR);
        $metadata['last_activity_at'] = now()->subHours(25)->toIso8601String();
        file_put_contents(
            $metadataPath,
            json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );

        $deleted = $this->service->cleanupExpiredUploads(24);

        expect($deleted)->toBe(1)
            ->and(is_dir($expiredDirectory))->toBeFalse()
            ->and(is_dir($activeDirectory))->toBeTrue();
    });
});
