<?php

namespace App\Support;

/** Asset URLs with a version query string, so an upgrade is never served from a stale browser or proxy cache. */
class Assets
{
    public static function url(string $path): string
    {
        $file = public_path($path);
        $stamp = is_file($file) ? (string) filemtime($file) : '0';

        return asset($path).'?v='.rawurlencode((string) config('signage.version')).'-'.$stamp;
    }
}
