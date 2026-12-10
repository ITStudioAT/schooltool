<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/scripts/release-policy.php';
require_once dirname(__DIR__, 2).'/scripts/release-composer.php';

function releasePolicyGit(string $directory, string ...$arguments): string
{
    $process = new Process(['git', '-c', 'user.name=Policy Test', '-c', 'user.email=policy@example.test', '-c', 'commit.gpgsign=false', '-c', 'core.autocrlf=false', '-c', 'core.hooksPath=.git/no-hooks', ...$arguments], $directory);
    $process->mustRun();

    return trim($process->getOutput());
}

function releasePolicyWrite(string $directory, string $path, string $contents): void
{
    (new Filesystem)->ensureDirectoryExists(dirname($directory.'/'.$path));
    file_put_contents($directory.'/'.$path, $contents);
}

function releasePolicyCommit(string $directory): string
{
    releasePolicyGit($directory, 'add', '--all');
    releasePolicyGit($directory, 'commit', '--allow-empty', '-m', 'Policy fixture');

    return releasePolicyGit($directory, 'rev-parse', 'HEAD');
}

beforeEach(function (): void {
    $this->policyDirectory = sys_get_temp_dir().'/schooltool-release-policy-'.bin2hex(random_bytes(12));
    mkdir($this->policyDirectory);
    releasePolicyGit($this->policyDirectory, 'init', '--initial-branch=main');
    $this->policyConfig = "<?php\nreturn [\n    'version' => '3.48.7',\n    'preview' => ['instance' => false],\n];\n";
    releasePolicyWrite($this->policyDirectory, 'config/schooltool.php', $this->policyConfig);
    releasePolicyWrite($this->policyDirectory, 'README.md', 'Documentation');
    $this->policyBase = releasePolicyCommit($this->policyDirectory);
});

afterEach(function (): void {
    $directory = realpath($this->policyDirectory);
    expect($directory)->toBeString();
    expect(dirname($directory))->toBe(realpath(sys_get_temp_dir()));
    expect(basename($directory))->toMatch('/\Aschooltool-release-policy-[0-9a-f]{24}\z/');

    if (PHP_OS_FAMILY === 'Windows') {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && ! $file->isLink()) {
                chmod($file->getPathname(), 0666);
            }
        }
    }

    expect((new Filesystem)->deleteDirectory($directory))->toBeTrue();
});

it('audits both exact committed locks and fails closed before deployment', function (string $fixture): void {
    $lock = '{"packages":[{"name":"example/fixture","version":"2.0.0"}],"packages-dev":[]}';
    $npmManifest = '{"name":"example","version":"1.0.0","devDependencies":{"fixture":"^7.0.0"}}';
    $npmLock = '{"lockfileVersion":3,"packages":{"":{"name":"example","version":"1.0.0","devDependencies":{"fixture":"^7.0.0"}},"node_modules/fixture":{"version":"7.1.0"}}}';
    releasePolicyWrite($this->policyDirectory, 'composer.lock', $lock);
    releasePolicyWrite($this->policyDirectory, 'composer.json', '{"name":"schooltool/fixture","config":{"policy":{"advisories":{"audit":{"ignore":["fixture-advisory"]}}}}}');
    releasePolicyWrite($this->policyDirectory, 'package.json', $npmManifest);
    releasePolicyWrite($this->policyDirectory, 'package-lock.json', $fixture === 'npm lock stale' ? str_replace('^7.0.0', '^8.0.0', $npmLock) : $npmLock);
    $commit = releasePolicyCommit($this->policyDirectory);
    releasePolicyWrite($this->policyDirectory, 'composer.lock', '{"packages":[],"packages-dev":[]}');
    releasePolicyWrite($this->policyDirectory, 'package-lock.json', '{}');

    $fakeComposer = <<<'PHP'
        <?php
        $stagedLock = json_decode(file_get_contents('composer.lock'), true);
        $manifest = json_decode(file_get_contents('composer.json'), true);
        if (($stagedLock['packages'][0]['version'] ?? null) !== '2.0.0'
            || !in_array('--no-plugins', $argv, true) || !in_array('--no-scripts', $argv, true)) {
            exit(9);
        }
        $fixture = FIXTURE_RESULT;
        if (in_array('validate', $argv, true)) {
            exit(($manifest['name'] ?? null) === 'schooltool/fixture' && in_array('--strict', $argv, true) && $fixture !== 'composer lock stale' ? 0 : 9);
        }
        if (isset($manifest['config']) || !in_array('audit', $argv, true) || !in_array('--locked', $argv, true)) {
            exit(9);
        }
        if ($fixture === 'composer unavailable') {
            exit(1);
        }
        echo $fixture === 'composer finding'
            ? '{"advisories":{"example/fixture":[{"advisoryId":"fixture-advisory"}]},"abandoned":[]}'
            : '{"advisories":[],"abandoned":[]}';
        PHP;
    $fakeNpm = <<<'PHP'
        <?php
        $stagedLock = json_decode(file_get_contents('package-lock.json'), true);
        if (($stagedLock['packages']['node_modules/fixture']['version'] ?? null) !== '7.1.0'
            || !in_array('audit', $argv, true) || !in_array('--audit-level=high', $argv, true)
            || !in_array('--include=dev', $argv, true) || !in_array('--ignore-scripts', $argv, true)) {
            exit(9);
        }
        $fixture = FIXTURE_RESULT;
        if ($fixture === 'npm unavailable') {
            exit(1);
        }
        $high = (int) ($fixture === 'npm high');
        $critical = (int) ($fixture === 'npm critical');
        echo json_encode(['vulnerabilities' => [], 'metadata' => ['vulnerabilities' => ['high' => $high, 'critical' => $critical]]]);
        PHP;
    releasePolicyWrite($this->policyDirectory, 'composer-audit-fixture.php', str_replace('FIXTURE_RESULT', var_export($fixture, true), $fakeComposer));
    releasePolicyWrite($this->policyDirectory, 'npm-audit-fixture.php', str_replace('FIXTURE_RESULT', var_export($fixture, true), $fakeNpm));

    $audit = fn (): array => SchooltoolReleasePolicy::auditDependencies(
        $this->policyDirectory,
        $commit,
        [PHP_BINARY, $this->policyDirectory.'/composer-audit-fixture.php'],
        [PHP_BINARY, $this->policyDirectory.'/npm-audit-fixture.php'],
    );
    if ($fixture === 'clean') {
        expect($audit())->toBe([
            'commit' => $commit,
            'audit' => 'composer-and-npm-locked',
            'lock_sha256' => hash('sha256', $lock),
            'npm_lock_sha256' => hash('sha256', $npmLock),
        ]);
    } else {
        $expected = match ($fixture) {
            'composer lock stale' => 'failed strict validation',
            'composer finding', 'composer unavailable' => 'Composer dependency audit did not pass',
            'npm lock stale' => 'lock file for the exact release are inconsistent',
            default => 'npm dependency audit did not pass',
        };
        expect($audit)->toThrow(RuntimeException::class, $expected);
    }
})->with(['clean', 'composer lock stale', 'composer finding', 'composer unavailable', 'npm lock stale', 'npm high', 'npm critical', 'npm unavailable']);

it('keeps the CI Composer pin aligned with the release tool', function (): void {
    $workflow = file_get_contents(dirname(__DIR__, 2).'/.github/workflows/ci.yml');

    expect($workflow)
        ->toContain("SCHOOLTOOL_RELEASE_COMPOSER_VERSION: '".SchooltoolReleaseComposer::VERSION."'")
        ->not->toMatch('/tools: composer:[0-9]/');
});

it('classifies version notes and generated documentation together', function (): void {
    releasePolicyWrite($this->policyDirectory, 'config/schooltool.php', str_replace('3.48.7', '3.49.0', $this->policyConfig));
    releasePolicyWrite($this->policyDirectory, 'UPDATES.md', "## 3.49.0\nRelease notes");
    releasePolicyWrite($this->policyDirectory, 'public/documentation/assets/js/main.abc123.js', 'console.log("documentation");');
    $head = releasePolicyCommit($this->policyDirectory);

    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $this->policyBase, $head))
        ->toMatchArray(['lane' => 'documentation', 'base' => $this->policyBase, 'head' => $head]);
});

it('allows narrowly scoped documentation', function (string $path): void {
    releasePolicyWrite($this->policyDirectory, $path, 'Updated documentation');
    $head = releasePolicyCommit($this->policyDirectory);

    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $this->policyBase, $head)['lane'])->toBe('documentation');
})->with(['README.md', 'UPDATES.md', 'public/documentation/guide/index.html', 'public/documentation/assets/css/styles.abc.css', 'public/documentation/img/logo.png']);

it('requires full checks for code executable documentation and unknown paths', function (string $path): void {
    releasePolicyWrite($this->policyDirectory, $path, 'changed');
    $head = releasePolicyCommit($this->policyDirectory);

    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $this->policyBase, $head)['lane'])->toBe('full');
})->with([
    'app/Service.php', 'tests/Unit/ExampleTest.php', 'composer.lock', 'package-lock.json',
    'resources/views/app.blade.php', 'public/build/assets/main.js', '.github/workflows/ci.yml', '.ai/rules/scripts.md',
    'resources/js/tool.php', 'resources/js/.hidden/tool.js', 'resources/js-evil/main.js', 'resources/routes/web.php',
    'vite.config.js', 'vitest.config.js', 'tests/ui/vitest.preload.mjs', 'tests/ui/unit/example.test.ts',
    'scripts/release-policy.php', 'deployment/unknown.json', 'documentation/index.html', 'public/documentation-evil/index.html',
    'public/documentation/payload.php', 'public/documentation/payload.phtml', 'public/documentation/payload.php.jpg',
    'public/documentation/.htaccess', 'public/documentation/.hidden/index.html', 'public/documentation/web.config',
    'public/documentation/unsafe.shtml', 'public/documentation/unsafe.cgi',
]);

it('selects frontend checks for browser source and optional release notes', function (string $path): void {
    releasePolicyWrite($this->policyDirectory, $path, 'frontend fixture');
    releasePolicyWrite($this->policyDirectory, 'UPDATES.md', 'Release notes');
    releasePolicyWrite($this->policyDirectory, 'config/schooltool.php', str_replace('3.48.7', '3.49.0', $this->policyConfig));
    $head = releasePolicyCommit($this->policyDirectory);

    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $this->policyBase, $head))
        ->toMatchArray(['lane' => 'frontend', 'base' => $this->policyBase, 'head' => $head]);
})->with(['resources/js/pages/Home.vue', 'resources/js/main.js', 'resources/js/types.ts', 'resources/js/locales/de.json', 'resources/routes/admin.js', 'resources/css/app.css', 'resources/sass/app.scss']);

it('requires full checks when a frontend change accompanies backend or dependency changes', function (string $path): void {
    releasePolicyWrite($this->policyDirectory, 'resources/js/pages/Home.vue', 'frontend fixture');
    releasePolicyWrite($this->policyDirectory, $path, 'non-frontend fixture');
    $head = releasePolicyCommit($this->policyDirectory);

    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $this->policyBase, $head)['lane'])->toBe('full');
})->with(['app/Service.php', 'routes/web.php', 'composer.lock', 'package-lock.json', 'scripts/git_helpers.ps1']);

it('keeps frontend deletions and unsafe Git modes on the full lane', function (string $operation): void {
    $path = 'resources/js/main.js';
    releasePolicyWrite($this->policyDirectory, $path, 'frontend fixture');
    $base = releasePolicyCommit($this->policyDirectory);

    if ($operation === 'delete') {
        unlink($this->policyDirectory.'/'.$path);
        $head = releasePolicyCommit($this->policyDirectory);
    } else {
        $blob = releasePolicyGit($this->policyDirectory, 'rev-parse', $base.':'.$path);
        releasePolicyGit($this->policyDirectory, 'update-index', '--cacheinfo', $operation.','.$blob.','.$path);
        releasePolicyGit($this->policyDirectory, 'commit', '-m', 'Unsafe frontend mode');
        $head = releasePolicyGit($this->policyDirectory, 'rev-parse', 'HEAD');
    }

    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $base, $head)['lane'])->toBe('full');
})->with(['delete', '100755', '120000']);

it('rejects config edits beyond the version literal', function (string $replacement): void {
    $after = str_replace("'version' => '3.48.7'", $replacement, $this->policyConfig);
    releasePolicyWrite($this->policyDirectory, 'config/schooltool.php', $after);
    $head = releasePolicyCommit($this->policyDirectory);

    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $this->policyBase, $head)['lane'])->toBe('full');
})->with([
    "'version' => env('VERSION', '3.49.0')", "'version' => '3.49.0-rc1'", "'version' => '03.49.0'",
    "'version' => '3.49.0', 'unsafe' => true", "'version' => '3.49.0' /* changed comment */",
]);

it('does not mistake nested duplicate commented or interpolated versions for the application version', function (string $before): void {
    releasePolicyWrite($this->policyDirectory, 'config/schooltool.php', $before);
    $base = releasePolicyCommit($this->policyDirectory);
    releasePolicyWrite($this->policyDirectory, 'config/schooltool.php', str_replace('3.48.7', '3.49.0', $before));
    $head = releasePolicyCommit($this->policyDirectory);

    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $base, $head)['lane'])->toBe('full');
})->with([
    "<?php return ['preview' => ['version' => '3.48.7']];",
    "<?php return ['version' => '3.48.7', 'version' => '3.48.7'];",
    "<?php return [/* 'version' => '3.48.7', */ 'other' => true];",
    '<?php return ["version" => "3.48.7$dynamic"];',
]);

it('requires full checks for deleted or renamed documentation', function (bool $rename): void {
    if ($rename) {
        rename($this->policyDirectory.'/README.md', $this->policyDirectory.'/UPDATES-OLD.md');
    } else {
        unlink($this->policyDirectory.'/README.md');
    }

    $head = releasePolicyCommit($this->policyDirectory);
    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $this->policyBase, $head)['lane'])->toBe('full');
})->with([false, true]);

it('rejects executable modes and symlinks from git objects on every operating system', function (string $mode): void {
    $blob = releasePolicyGit($this->policyDirectory, 'rev-parse', $this->policyBase.':README.md');
    releasePolicyGit($this->policyDirectory, 'update-index', '--cacheinfo', $mode.','.$blob.',README.md');
    releasePolicyGit($this->policyDirectory, 'commit', '-m', 'Unsafe Git mode');
    $head = releasePolicyGit($this->policyDirectory, 'rev-parse', 'HEAD');

    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $this->policyBase, $head)['lane'])->toBe('full');
})->with(['100755', '120000']);

it('requires full checks for empty or artifact-only changes', function (bool $artifacts): void {
    if ($artifacts) {
        foreach (['frontend-build.tar.gz', 'frontend-build.sha256', 'source-commit', 'source-manifest.sha256'] as $name) {
            releasePolicyWrite($this->policyDirectory, 'deployment/'.$name, 'artifact fixture');
        }
    }

    $head = releasePolicyCommit($this->policyDirectory);
    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $this->policyBase, $head)['lane'])->toBe('full');
})->with([false, true]);

it('excludes exactly the four release artifacts from a documentation source delta', function (): void {
    foreach (['frontend-build.tar.gz', 'frontend-build.sha256', 'source-commit', 'source-manifest.sha256'] as $name) {
        releasePolicyWrite($this->policyDirectory, 'deployment/'.$name, 'artifact fixture');
    }
    releasePolicyWrite($this->policyDirectory, 'README.md', 'Documentation source');
    $head = releasePolicyCommit($this->policyDirectory);

    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $this->policyBase, $head)['lane'])->toBe('documentation');
});

it('classifies immutable commits independently of dirty staged files', function (): void {
    releasePolicyWrite($this->policyDirectory, 'README.md', 'Committed documentation');
    $head = releasePolicyCommit($this->policyDirectory);
    releasePolicyWrite($this->policyDirectory, 'app/Unsafe.php', '<?php exit;');
    releasePolicyGit($this->policyDirectory, 'add', '--all');

    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $this->policyBase, $head)['lane'])->toBe('documentation');
});

it('rejects missing abbreviated symbolic or non-commit revisions', function (string $revision): void {
    $base = $revision === 'tree' ? releasePolicyGit($this->policyDirectory, 'rev-parse', 'HEAD^{tree}') : $revision;

    expect(fn () => SchooltoolReleasePolicy::classify($this->policyDirectory, $base, $this->policyBase))->toThrow(RuntimeException::class);
})->with(['', 'HEAD', '--help', 'abcdef0', str_repeat('f', 40), 'tree']);

it('rejects a base which is not an ancestor', function (): void {
    releasePolicyWrite($this->policyDirectory, 'README.md', 'Newer documentation');
    $newer = releasePolicyCommit($this->policyDirectory);

    expect(fn () => SchooltoolReleasePolicy::classify($this->policyDirectory, $newer, $this->policyBase))->toThrow(RuntimeException::class);
});

it('ignores replacement objects which could hide application changes', function (): void {
    releasePolicyWrite($this->policyDirectory, 'app/Code.php', '<?php exit;');
    $head = releasePolicyCommit($this->policyDirectory);
    releasePolicyGit($this->policyDirectory, 'replace', $head, $this->policyBase);

    expect(SchooltoolReleasePolicy::classify($this->policyDirectory, $this->policyBase, $head)['lane'])->toBe('full');
});

it('exposes machine-readable CLI results and fail-closed errors', function (): void {
    releasePolicyWrite($this->policyDirectory, 'README.md', 'Updated documentation');
    $head = releasePolicyCommit($this->policyDirectory);
    $script = dirname(__DIR__, 2).'/scripts/release-policy.php';
    $process = new Process([PHP_BINARY, $script, 'classify', '--base', $this->policyBase, '--head', $head], $this->policyDirectory);
    $process->mustRun();
    expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['lane'])->toBe('documentation');

    $invalid = new Process([PHP_BINARY, $script, 'classify', '--base', 'HEAD', '--head', $head], $this->policyDirectory);
    $invalid->run();
    expect($invalid->getExitCode())->toBe(1)
        ->and(json_decode($invalid->getOutput(), true, flags: JSON_THROW_ON_ERROR)['lane'])->toBe('full');
});

/** @param array<string, string> $overrides */
function releasePolicyArtifacts(string $directory, string $source, array $overrides = [], ?Closure $mutate = null): string
{
    $temporary = $directory.'/.git/fixture-'.bin2hex(random_bytes(6)).'.tar';
    $archive = new PharData($temporary);

    foreach (array_replace([
        'manifest.json' => '{"main":{"file":"assets/main.js"}}',
        'environment-versions.json' => '{"node":"v24.0.0"}',
        'deployment-source.txt' => $source."\n",
        'assets/main.js' => 'console.log("application");',
    ], $overrides) as $name => $contents) {
        $archive->addFromString($name, $contents);
    }

    unset($archive);
    $tar = file_get_contents($temporary);
    unlink($temporary);
    $gzip = gzencode($mutate === null ? $tar : $mutate($tar));
    releasePolicyWrite($directory, 'deployment/frontend-build.tar.gz', $gzip);
    releasePolicyWrite($directory, 'deployment/frontend-build.sha256', hash('sha256', $gzip)."  frontend-build.tar.gz\n");
    releasePolicyWrite($directory, 'deployment/source-commit', $source."\n");
    releasePolicyWrite($directory, 'deployment/source-manifest.sha256', 'Manifest separately checked by release validation');

    return releasePolicyCommit($directory);
}

function releasePolicyTarHeader(string $tar, int $offset, string $replacement, int $length): string
{
    $tar = substr_replace($tar, str_pad($replacement, $length, "\0"), $offset, $length);
    $header = substr_replace(substr($tar, 0, 512), str_repeat(' ', 8), 148, 8);
    $checksum = sprintf('%06o', array_sum(unpack('C*', $header)))."\0 ";

    return substr_replace($tar, $checksum, 148, 8);
}

it('proves frontend equivalence while allowing only each bound source marker to differ', function (): void {
    $base = releasePolicyArtifacts($this->policyDirectory, $this->policyBase);
    releasePolicyWrite($this->policyDirectory, 'README.md', 'Documentation changed');
    $source = releasePolicyCommit($this->policyDirectory);
    $head = releasePolicyArtifacts($this->policyDirectory, $source);

    expect(SchooltoolReleasePolicy::verifyFrontendEquivalence($this->policyDirectory, $base, $head))
        ->toBe(['equivalent' => true, 'base' => $base, 'head' => $head]);

    $command = new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/release-policy.php', 'assets', '--base', $base, '--head', $head], $this->policyDirectory);
    $command->mustRun();
    expect(json_decode($command->getOutput(), true, flags: JSON_THROW_ON_ERROR)['equivalent'])->toBeTrue();
});

it('smokes the exact release runtime in isolation and rejects broken candidates', function (string $failure, ?string $error): void {
    $root = dirname(__DIR__, 2);
    $directory = $this->policyDirectory;
    $composer = json_decode(file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $composer['extra']['laravel']['dont-discover'] = ['*'];
    releasePolicyWrite($directory, 'composer.json', json_encode($composer, JSON_THROW_ON_ERROR));
    releasePolicyWrite($directory, 'composer.lock', file_get_contents($root.'/composer.lock'));
    releasePolicyWrite($directory, 'vendor/autoload.php', '<?php return require '.var_export($root.'/vendor/autoload.php', true).';');
    releasePolicyWrite($directory, '.gitignore', "vendor/\n");
    releasePolicyWrite($directory, 'artisan', '<?php');
    releasePolicyWrite($directory, 'public/index.php', '<?php');
    foreach (['database', 'routes', 'scripts', 'resources', 'lang'] as $path) {
        releasePolicyWrite($directory, $path.'/.gitkeep', '');
    }
    releasePolicyWrite($directory, 'bootstrap/app.php', <<<'PHP'
<?php
return Illuminate\Foundation\Application::configure(basePath: dirname(__DIR__))
    ->withRouting(health: '/up')
    ->withProviders([App\Providers\SmokeProbe::class])
    ->withExceptions(static function (): void {})
    ->create();
PHP);
    releasePolicyWrite($directory, 'config/database.php', "<?php return ['default' => env('DB_CONNECTION'), 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => env('DB_DATABASE')]]];");
    $probe = match ($failure) {
        'syntax' => 'this is invalid php;',
        'bootstrap' => 'throw new \\RuntimeException("BROKEN_CANDIDATE");',
        'external database' => '$this->app["db"]->connection("mysql")->getPdo();',
        'external HTTP' => '\\Illuminate\\Support\\Facades\\Http::get("https://example.invalid");',
        default => 'if (env("SMOKE_PARENT_SECRET") !== null || env("DB_DATABASE") !== ":memory:" || ! str_contains(__FILE__, "schooltool-smoke-")) { throw new \\RuntimeException("SMOKE_ISOLATION_FAILED"); }',
    };
    releasePolicyWrite($directory, 'app/Providers/SmokeProbe.php', '<?php namespace App\\Providers; class SmokeProbe extends \\Illuminate\\Support\\ServiceProvider { public function boot(): void { '.$probe.' } }');
    $source = releasePolicyCommit($directory);
    $overrides = $failure === 'missing asset' ? ['manifest.json' => '{"main":{"file":"assets/absent.js"}}'] : [];
    $release = releasePolicyArtifacts($directory, $source, $overrides);
    file_put_contents($directory.'/app/Providers/SmokeProbe.php', '<?php throw new RuntimeException("LOCAL_CHECKOUT_EXECUTED");');
    $process = new Process([PHP_BINARY, $root.'/scripts/release-policy.php', 'smoke', '--base', $release, '--head', $release], $directory, ['SMOKE_PARENT_SECRET' => 'must-not-reach-child'], timeout: 60);
    $process->run();
    if ($error !== null) {
        expect($process->isSuccessful())->toBeFalse()
            ->and($process->getOutput())->toContain($error)->not->toContain('LOCAL_CHECKOUT_EXECUTED');
    } else {
        expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput())
            ->and(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toMatchArray(['commit' => $release, 'runtime' => 'bootstrap-and-health']);
    }
})->with([
    'healthy exact candidate' => ['none', null],
    'syntax error' => ['syntax', 'Release smoke check failed'],
    'runtime exception' => ['bootstrap', 'BROKEN_CANDIDATE'],
    'external database' => ['external database', 'Isolated runtime smoke failed'],
    'external HTTP' => ['external HTTP', 'Isolated runtime smoke failed'],
    'missing frontend entry' => ['missing asset', 'missing frontend asset'],
]);

it('requires full checks for changed frontend payloads and runtime metadata', function (string $path): void {
    $base = releasePolicyArtifacts($this->policyDirectory, $this->policyBase);
    releasePolicyWrite($this->policyDirectory, 'README.md', 'Documentation changed');
    $source = releasePolicyCommit($this->policyDirectory);
    $head = releasePolicyArtifacts($this->policyDirectory, $source, [$path => 'changed']);

    expect(fn () => SchooltoolReleasePolicy::verifyFrontendEquivalence($this->policyDirectory, $base, $head))
        ->toThrow(RuntimeException::class);
})->with(['assets/main.js', 'environment-versions.json', 'manifest.json', 'assets/injected.js', 'deployment-source.txt']);

it('rejects unsafe malformed and ambiguous frontend tar entries without extracting anything', function (string $kind): void {
    $base = releasePolicyArtifacts($this->policyDirectory, $this->policyBase);
    releasePolicyWrite($this->policyDirectory, 'README.md', 'Documentation changed');
    $source = releasePolicyCommit($this->policyDirectory);
    $mutate = static function (string $tar) use ($kind): string {
        return match ($kind) {
            'traversal' => releasePolicyTarHeader($tar, 0, '../escape', 100),
            'absolute' => releasePolicyTarHeader($tar, 0, '/escape', 100),
            'backslash' => releasePolicyTarHeader($tar, 0, '..\\escape', 100),
            'symlink' => releasePolicyTarHeader($tar, 156, '2', 1),
            'hardlink' => releasePolicyTarHeader($tar, 156, '1', 1),
            'pax' => releasePolicyTarHeader($tar, 156, 'x', 1),
            'duplicate' => substr($tar, 0, 512 + (int) ceil(octdec(trim(substr($tar, 124, 12), "\0 ")) / 512) * 512).$tar,
            'checksum' => substr_replace($tar, '!', 0, 1),
            'missing terminator' => substr($tar, 0, -1024),
            'trailing payload' => $tar.str_repeat('!', 512),
        };
    };
    $head = releasePolicyArtifacts($this->policyDirectory, $source, mutate: $mutate);

    expect(fn () => SchooltoolReleasePolicy::verifyFrontendEquivalence($this->policyDirectory, $base, $head))
        ->toThrow(RuntimeException::class)
        ->and(file_exists(dirname($this->policyDirectory).'/escape'))->toBeFalse();
})->with(['traversal', 'absolute', 'backslash', 'symlink', 'hardlink', 'pax', 'duplicate', 'checksum', 'missing terminator', 'trailing payload']);

it('rejects artifacts with incorrect parent source binding or checksum', function (string $kind): void {
    $base = releasePolicyArtifacts($this->policyDirectory, $this->policyBase);
    releasePolicyWrite($this->policyDirectory, 'README.md', 'Documentation changed');
    $source = releasePolicyCommit($this->policyDirectory);
    $head = releasePolicyArtifacts($this->policyDirectory, $kind === 'source' ? $this->policyBase : $source);

    if ($kind === 'checksum') {
        releasePolicyWrite($this->policyDirectory, 'deployment/frontend-build.sha256', str_repeat('0', 64)."  frontend-build.tar.gz\n");
        releasePolicyGit($this->policyDirectory, 'add', '--all');
        releasePolicyGit($this->policyDirectory, 'commit', '--amend', '--no-edit');
        $head = releasePolicyGit($this->policyDirectory, 'rev-parse', 'HEAD');
    }

    expect(fn () => SchooltoolReleasePolicy::verifyFrontendEquivalence($this->policyDirectory, $base, $head))
        ->toThrow(RuntimeException::class);
})->with(['source', 'checksum']);

it('rejects concatenated gzip members and trailing compressed data', function (bool $secondMember): void {
    $base = releasePolicyArtifacts($this->policyDirectory, $this->policyBase);
    releasePolicyWrite($this->policyDirectory, 'README.md', 'Documentation changed');
    $source = releasePolicyCommit($this->policyDirectory);
    releasePolicyArtifacts($this->policyDirectory, $source);
    $archive = file_get_contents($this->policyDirectory.'/deployment/frontend-build.tar.gz');
    $archive .= $secondMember ? $archive : 'trailing';
    releasePolicyWrite($this->policyDirectory, 'deployment/frontend-build.tar.gz', $archive);
    releasePolicyWrite($this->policyDirectory, 'deployment/frontend-build.sha256', hash('sha256', $archive)."  frontend-build.tar.gz\n");
    releasePolicyGit($this->policyDirectory, 'add', '--all');
    releasePolicyGit($this->policyDirectory, 'commit', '--amend', '--no-edit');
    $head = releasePolicyGit($this->policyDirectory, 'rev-parse', 'HEAD');

    expect(fn () => SchooltoolReleasePolicy::verifyFrontendEquivalence($this->policyDirectory, $base, $head))
        ->toThrow(RuntimeException::class, 'Trailing data or concatenated');
})->with([false, true]);
