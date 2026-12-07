<?php

namespace App\Services;

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Middleware;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class OvhProductionStorage
{
    public const DRIVER = 'schooltool-ovh';

    public const BUCKET = 'schooltool-prod-eu-par';

    public const REGION = 'eu-west-par';

    public const ENDPOINT = 'https://s3.eu-west-par.io.cloud.ovh.net';

    /** @param resource $contents */
    public function restoreMissingSubmission(string $path, $contents, int $size): bool
    {
        try {
            $disk = Storage::disk(TeachingWorkSubmissions::OVH_DISK);
            if (! $disk instanceof AwsS3V3Adapter) {
                throw new RuntimeException('An OVH S3 adapter is required for a conditional restore.');
            }
            $disk->getClient()->putObject([
                'Bucket' => self::BUCKET,
                'Key' => $path,
                'Body' => $contents,
                'ContentLength' => $size,
                'IfNoneMatch' => '*',
                'ServerSideEncryption' => 'AES256',
            ]);

            return true;
        } catch (AwsException $exception) {
            if ($exception->getStatusCode() === 412 || $exception->getAwsErrorCode() === 'ConditionalRequestConflict') {
                return false;
            }
        } catch (Throwable) {
            // Do not leak signed request details to the restore job log.
        }

        throw new RuntimeException('Das fehlende OVH-Objekt konnte nicht sicher wiederhergestellt werden.');
    }

    public function disk(FilesystemManager $manager, array $settings): Cloud
    {
        $vault = storage_path('app/private/ovh-production-credentials.enc');
        if (! is_file($vault) || is_link($vault) || ! is_readable($vault)
            || (PHP_OS_FAMILY !== 'Windows' && (fileperms($vault) & 0077) !== 0)) {
            throw new RuntimeException('Der private OVH-Produktionszugang fehlt.');
        }

        try {
            $credentials = json_decode(Crypt::decryptString(file_get_contents($vault)), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new RuntimeException('Der private OVH-Produktionszugang konnte nicht geladen werden.');
        }

        if (($credentials['version'] ?? null) !== 1 || ($credentials['bucket'] ?? null) !== self::BUCKET
            || ($credentials['region'] ?? null) !== self::REGION || blank($credentials['key'] ?? null)
            || blank($credentials['secret'] ?? null)) {
            throw new RuntimeException('Der private OVH-Produktionszugang passt nicht zum Zielbucket.');
        }

        $disk = $manager->createS3Driver(array_replace($settings, [
            'driver' => 's3',
            'key' => $credentials['key'],
            'secret' => $credentials['secret'],
            'region' => self::REGION,
            'bucket' => self::BUCKET,
            'endpoint' => self::ENDPOINT,
            'use_path_style_endpoint' => true,
            'visibility' => 'private',
        ]));

        $disk->getClient()->getHandlerList()->prependInit(Middleware::mapCommand(static function (CommandInterface $command): CommandInterface {
            // PutObject uses private by default. Flysystem sends that ACL explicitly, which may require an ACL permission.
            if (in_array($command->getName(), ['PutObject', 'CreateMultipartUpload'], true) && ($command['ACL'] ?? null) === 'private') {
                unset($command['ACL']);
            }

            return $command;
        }));

        return $disk;
    }
}
