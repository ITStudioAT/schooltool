<?php

use App\Services\OvhProductionStorage;

$useOvh = (bool) env('SCHOOLTOOL_S3_USE_OVH', false);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    'teaching_work_submissions' => env('SCHOOLTOOL_TEACHING_PORTAL_USE_OVH', false) ? 'ovh_submissions' : 'local',

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => $useOvh ? OvhProductionStorage::DRIVER : 's3',
            'key' => $useOvh ? null : env('AWS_ACCESS_KEY_ID'),
            'secret' => $useOvh ? null : env('AWS_SECRET_ACCESS_KEY'),
            'region' => $useOvh ? OvhProductionStorage::REGION : env('AWS_DEFAULT_REGION'),
            'bucket' => $useOvh ? OvhProductionStorage::BUCKET : env('AWS_BUCKET'),
            'url' => $useOvh ? null : env('AWS_URL'),
            'endpoint' => $useOvh ? OvhProductionStorage::ENDPOINT : env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => $useOvh || env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        'ovh_submissions' => [
            'driver' => OvhProductionStorage::DRIVER,
            'http' => ['connect_timeout' => 4, 'timeout' => 60],
            'retries' => 1,
            'throw' => false,
            'report' => false,
        ],

        'ovh_test' => [
            'driver' => 's3',
            'key' => env('OVH_TEST_S3_ACCESS_KEY_ID'),
            'secret' => env('OVH_TEST_S3_SECRET_ACCESS_KEY'),
            'region' => env('OVH_TEST_S3_REGION', 'eu-west-par'),
            'bucket' => env('OVH_TEST_S3_BUCKET'),
            'endpoint' => env('OVH_TEST_S3_ENDPOINT', 'https://s3.eu-west-par.io.cloud.ovh.net'),
            'use_path_style_endpoint' => true,
            'visibility' => 'private',
            'http' => ['connect_timeout' => 3, 'timeout' => 12],
            'retries' => 1,
            'throw' => true,
            'report' => false,
        ],

        'admin_security_audit' => [
            'driver' => 'local',
            'root' => storage_path('app/private/admin-security-audit'),
            'throw' => true,
        ],

        'admin_security_audit_s3' => [
            'driver' => 's3',
            'key' => env('SCHOOLTOOL_SECURITY_AUDIT_S3_KEY'),
            'secret' => env('SCHOOLTOOL_SECURITY_AUDIT_S3_SECRET'),
            'region' => env('SCHOOLTOOL_SECURITY_AUDIT_S3_REGION'),
            'bucket' => env('SCHOOLTOOL_SECURITY_AUDIT_S3_BUCKET'),
            'endpoint' => env('SCHOOLTOOL_SECURITY_AUDIT_S3_ENDPOINT'),
            'use_path_style_endpoint' => env('SCHOOLTOOL_SECURITY_AUDIT_S3_USE_PATH_STYLE_ENDPOINT', false),
            'http' => ['connect_timeout' => 3, 'timeout' => 6],
            'retries' => 1,
            'throw' => true,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
