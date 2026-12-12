<?php

namespace App\Http\Controllers;

use App\Services\Update\PlayerFetcher;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Serves the Android player APK (storage/app/player/signage-player.apk) and the page that explains how to install it. */
class PlayerAppController extends Controller
{
    private function apkPath(): string
    {
        return storage_path('app/player/signage-player.apk');
    }

    public function fetch(PlayerFetcher $fetcher)
    {
        $r = $fetcher->fetch();

        return redirect()->route('player.show')->with($r['ok'] ? 'status' : 'error', $r['ok'] ? 'Player '.$r['version'].' downloaded.' : $r['error']);
    }

    public function show(Request $request)
    {
        $path = $this->apkPath();
        $meta = null;
        if (is_file($path)) {
            $metaFile = storage_path('app/player/version.json');
            $info = is_file($metaFile) ? (json_decode(file_get_contents($metaFile), true) ?: []) : [];
            $meta = [
                'version' => $info['version'] ?? 'unknown',
                'size' => filesize($path),
                'sha256' => hash_file('sha256', $path),
                'built_at' => \Illuminate\Support\Carbon::createFromTimestamp(filemtime($path)),
            ];
        }

        return view('player.show', [
            'apk' => $meta,
            'downloadUrl' => route('player.download'),
            'serverUrl' => $request->getSchemeAndHttpHost(),
            'isLocal' => in_array($request->getHost(), ['127.0.0.1', 'localhost', '::1'], true),
        ]);
    }

    /** Public on purpose: a TV box browser or the Downloader app cannot sign in. The APK holds no secrets. */
    public function download(): BinaryFileResponse
    {
        abort_unless(is_file($this->apkPath()), 404, 'The player APK has not been built yet.');

        return response()->download($this->apkPath(), 'signage-player.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'no-cache',
        ]);
    }
}
