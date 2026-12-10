<?php

declare(strict_types=1);

final class SchooltoolReleaseComposer
{
    public const VERSION = '2.11.4';

    private const SHA256 = '564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de';

    public static function phar(): string
    {
        $directory = dirname(__DIR__).'/storage/framework';
        $path = $directory.'/composer-'.self::VERSION.'.phar';

        if (self::verified($path)) {
            return $path;
        }

        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('The cached release Composer failed checksum verification.');
        }

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create the release Composer cache.');
        }

        if (! function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL is required to fetch the pinned release Composer.');
        }

        $download = curl_init('https://getcomposer.org/download/'.self::VERSION.'/composer.phar');
        curl_setopt_array($download, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_FAILONERROR => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_MAXFILESIZE => 8 * 1024 * 1024,
        ]);
        $contents = curl_exec($download);
        if (! is_string($contents) || ! hash_equals(self::SHA256, hash('sha256', $contents))) {
            throw new RuntimeException('Could not download and verify the pinned release Composer.');
        }

        $temporary = $directory.'/composer-'.bin2hex(random_bytes(16)).'.tmp';
        try {
            if (file_put_contents($temporary, $contents, LOCK_EX) !== strlen($contents)) {
                throw new RuntimeException('Could not cache the verified release Composer.');
            }
            if (! self::verified($path) && ! @rename($temporary, $path) && ! self::verified($path)) {
                throw new RuntimeException('Could not activate the verified release Composer.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        if (! self::verified($path)) {
            throw new RuntimeException('The release Composer failed checksum verification.');
        }

        return $path;
    }

    private static function verified(string $path): bool
    {
        return is_file($path) && ! is_link($path) && hash_equals(self::SHA256, (string) hash_file('sha256', $path));
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $process = proc_open([PHP_BINARY, SchooltoolReleaseComposer::phar(), ...array_slice($argv, 1)], [STDIN, STDOUT, STDERR], $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start the pinned release Composer.');
        }
        exit(proc_close($process));
    } catch (Throwable $exception) {
        fwrite(STDERR, $exception->getMessage().PHP_EOL);
        exit(1);
    }
}
