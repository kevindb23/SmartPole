<?php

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

        'media' => [
            'driver' => 'local',
            'root' => storage_path('app/private/media'),
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],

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
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // S3-compatible object storage for media: Cloudflare R2 or a Vercel Marketplace store. Select it with MEDIA_DISK=s3.
        // Each setting reads the R2_* name first, then the standard names a Marketplace integration injects.
        's3' => [
            'driver' => 's3',
            'key' => env('R2_KEY', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('R2_SECRET', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('R2_REGION', env('AWS_REGION', 'auto')),
            'bucket' => env('R2_BUCKET', env('AWS_BUCKET', env('BUCKET_NAME'))),
            'endpoint' => env('R2_ENDPOINT', env('AWS_ENDPOINT_URL_S3', env('AWS_ENDPOINT'))),
            // Path style works for R2 and most S3-compatible stores; set MEDIA_PATH_STYLE=false if the store needs virtual-hosted URLs.
            'use_path_style_endpoint' => filter_var(env('MEDIA_PATH_STYLE', env('R2_PATH_STYLE', true)), FILTER_VALIDATE_BOOLEAN),
            // The SDK's default CRC32 request checksums are rejected by R2 and some other stores.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'throw' => true,
            'report' => false,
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
