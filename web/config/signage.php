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

    // Design screen sizes for the layout editor. 'custom' lets the user type width and height (160 to 7680 each).
    'screen_presets' => [
        '1920x1080' => ['label' => '1920 x 1080 landscape (Full HD)', 'w' => 1920, 'h' => 1080],
        '1080x1920' => ['label' => '1080 x 1920 portrait',            'w' => 1080, 'h' => 1920],
        '1280x720'  => ['label' => '1280 x 720 landscape (HD)',       'w' => 1280, 'h' => 720],
        '800x1280'  => ['label' => '800 x 1280 small tablet portrait', 'w' => 800,  'h' => 1280],
        '1280x800'  => ['label' => '1280 x 800 tablet landscape',     'w' => 1280, 'h' => 800],
        '480x800'   => ['label' => '480 x 800 small portrait',        'w' => 480,  'h' => 800],
    ],
    'screen_min' => 160,
    'screen_max' => 7680,
    'max_custom_zones' => 12,

    'pair_code_ttl_minutes' => 15,
    'poll_seconds' => 30,
    'pair_poll_seconds' => 4,
    'storage_disk' => 'media',
    'max_upload_kb' => 2097152, // 2 GB
    'allowed_extensions' => [
        'video' => ['mp4', 'avi'], 'audio' => ['mp3', 'm4a', 'wav'], 'image' => ['jpg', 'jpeg', 'png', 'gif'], 'web' => ['zip'],
    ],

    // Self-registered accounts ("signup") start with these limits. Administrators can change them per account in Users.
    'signup_device_limit' => (int) env('SIGNAGE_SIGNUP_DEVICE_LIMIT', 3),
    'signup_quota_bytes' => (int) env('SIGNAGE_SIGNUP_QUOTA_MB', 1024) * 1048576,

    // Permission presets for users an administrator creates in the Users module. 'all' means every key in User::PERMISSIONS.
    'role_presets' => [
        'viewer'   => ['label' => 'Viewer',   'permissions' => ['devices.view']],
        'operator' => ['label' => 'Operator', 'permissions' => ['devices.view', 'devices.manage', 'playlists.manage', 'files.manage']],
        'manager'  => ['label' => 'Manager',  'permissions' => 'all'],
    ],

    // Email verification for self-registration.
    'verification' => [
        'code_ttl_minutes' => 15,
        'link_ttl_minutes' => 60,
        'max_attempts' => 5,
        'resend_seconds' => 60,
        'resend_per_hour' => 5,
    ],

    // Installed version: the single source of truth is the VERSION file in the web folder.
    'version' => is_file(base_path('VERSION')) ? trim((string) file_get_contents(base_path('VERSION'))) : '0.0.0',

    // System Update module: where releases are published. The token is optional (private repos, rate limits) and is never logged.
    'update_repo' => env('SIGNAGE_UPDATE_REPO', 'kevindb23/SmartPole'),
    'update_token' => env('SIGNAGE_UPDATE_TOKEN'),

    // FFmpeg encodes uploaded videos into the safe player profile. Set the full path when ffmpeg is not on the PATH
    // (ffprobe is looked for beside it). Windows example: C:\ffmpeg\bin\ffmpeg.exe
    'ffmpeg' => env('SIGNAGE_FFMPEG', 'ffmpeg'),
    // Largest short side of a player copy, in pixels. The default 1080 keeps the original resolution of
    // videos up to 1080p. Set a lower value (for example 720) only for weak boxes: larger videos are then scaled down.
    'video_max_height' => (int) env('SIGNAGE_MAX_HEIGHT', 1080),
    'ffprobe' => env('SIGNAGE_FFPROBE'),

    // Optional path to a CA bundle (cacert.pem) for hosts where PHP has none configured.
    'ca_bundle' => env('SIGNAGE_CA_BUNDLE'),

    // Links are forced to https in production. Set SIGNAGE_FORCE_HTTPS=false for an install that is served over plain http.
    'force_https' => env('SIGNAGE_FORCE_HTTPS') === null ? null : filter_var(env('SIGNAGE_FORCE_HTTPS'), FILTER_VALIDATE_BOOLEAN),
];
