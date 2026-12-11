<?php

return [
    // Screen layouts. Zones are percentages of the screen: x, y, w, h. Zone 0 is the main zone.
    'layouts' => [
        'full'        => ['name' => 'Full screen',            'zones' => [[0,0,100,100]]],
        'two_cols'    => ['name' => 'Two columns',            'zones' => [[0,0,50,100],[50,0,50,100]]],
        'two_rows'    => ['name' => 'Two rows',               'zones' => [[0,0,100,50],[0,50,100,50]]],
        'main_side'   => ['name' => 'Main and right sidebar', 'zones' => [[0,0,75,100],[75,0,25,100]]],
        'main_bottom' => ['name' => 'Main and bottom bar',    'zones' => [[0,0,100,80],[0,80,100,20]]],
        'main_top'    => ['name' => 'Top bar and main',       'zones' => [[0,15,100,85],[0,0,100,15]]],
        'three_cols'  => ['name' => 'Three columns',          'zones' => [[0,0,34,100],[34,0,33,100],[67,0,33,100]]],
        'grid_2x2'    => ['name' => 'Grid, four zones',       'zones' => [[0,0,50,50],[50,0,50,50],[0,50,50,50],[50,50,50,50]]],
        'main_side_bar' => ['name' => 'Main, sidebar and bottom bar', 'zones' => [[0,0,75,85],[75,0,25,85],[0,85,100,15]]],
    ],

    'pair_code_ttl_minutes' => 15,
    'poll_seconds' => 30,
    'pair_poll_seconds' => 4,
    // Disk for uploaded media: "media" (local, default) or "s3" (Cloudflare R2, direct-to-storage uploads).
    'storage_disk' => env('MEDIA_DISK', 'media'),
    // Browser uploads straight to the bucket with presigned URLs. On by default when the media disk is s3.
    'direct_upload' => filter_var(env('SIGNAGE_DIRECT_UPLOAD', env('MEDIA_DISK', 'media') === 's3'), FILTER_VALIDATE_BOOLEAN),
    'upload_url_ttl_minutes' => 60,        // presigned PUT (and the signed token) lifetime
    'download_url_ttl_minutes' => 30,      // presigned GET for dashboard downloads, previews and device media
    'sha256_max_bytes' => 512 * 1024 * 1024, // direct mode: larger objects get sha256 = null (size is still verified)
    'zip_check_max_bytes' => 100 * 1024 * 1024, // direct mode: zips above this are rejected (index.html check needs the archive)
    // Optional: redirect /player/download to an externally hosted APK (Vercel has no persistent disk).
    'player_apk_url' => env('PLAYER_APK_URL'),
    // Allow /register only while there is no user (first owner), or never. Default: open (local behaviour).
    'registration' => env('SIGNAGE_REGISTRATION', 'open'), // open | first_user | closed
    'max_upload_kb' => 2097152, // 2 GB
    'allowed_extensions' => [
        'video' => ['mp4', 'avi'], 'audio' => ['mp3', 'wav'], 'image' => ['jpg', 'jpeg', 'png', 'gif'], 'web' => ['zip'],
    ],
];
