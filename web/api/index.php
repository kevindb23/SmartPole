<?php

/**
 * Vercel entry point (vercel-php runtime, PHP 8.3).
 *
 * The deployment filesystem is read-only except /tmp, so every path Laravel writes to is pointed there
 * before the framework boots. Values already set in the Vercel dashboard win.
 */

$defaults = [
    'APP_CONFIG_CACHE' => '/tmp/bootstrap/cache/config.php',
    'APP_ROUTES_CACHE' => '/tmp/bootstrap/cache/routes-v7.php',
    'APP_EVENTS_CACHE' => '/tmp/bootstrap/cache/events.php',
    'APP_PACKAGES_CACHE' => '/tmp/bootstrap/cache/packages.php',
    'APP_SERVICES_CACHE' => '/tmp/bootstrap/cache/services.php',
    'VIEW_COMPILED_PATH' => '/tmp/storage/framework/views',
    'LOG_CHANNEL' => 'stderr',
    'SESSION_DRIVER' => 'database',
    'CACHE_STORE' => 'database',
    'QUEUE_CONNECTION' => 'sync',
];
foreach ($defaults as $key => $value) {
    if (getenv($key) === false && ! isset($_ENV[$key]) && ! isset($_SERVER[$key])) {
        putenv("$key=$value");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
}

foreach (['/tmp/bootstrap/cache', '/tmp/storage/framework/views', '/tmp/storage/framework/cache/data', '/tmp/storage/framework/sessions', '/tmp/storage/logs', '/tmp/storage/app'] as $dir) {
    if (! is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
}

// Same bootstrap as public/index.php, inlined on purpose: public/index.php is excluded from the deployment (see .vercelignore),
// otherwise Vercel would serve it as a static file (content type application/x-httpd-php, i.e. a download).
define('LARAVEL_START', microtime(true));

require __DIR__.'/../vendor/autoload.php';

/** @var \Illuminate\Foundation\Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(\Illuminate\Http\Request::capture());
