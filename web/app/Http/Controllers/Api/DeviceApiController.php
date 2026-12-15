<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\DeviceTask;
use App\Models\MediaFile;
use App\Services\DeviceRegistry;
use App\Services\FileStorage;
use App\Services\ManifestBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DeviceApiController extends Controller
{
    public const STATES = ['idle', 'waiting_to_play', 'downloading', 'ready_to_play', 'playing', 'error'];

    public function __construct(private DeviceRegistry $registry, private ManifestBuilder $manifests, private FileStorage $storage)
    {
    }

    public function register(Request $request)
    {
        $data = $request->validate([
            'app_version' => ['nullable', 'string', 'max:30'],
            'android_version' => ['nullable', 'string', 'max:30'],
        ]);
        [$device, $token] = $this->registry->register($data, $request->ip());

        return response()->json([
            'duid' => $device->duid,
            'token' => $token,
            'expires_at' => $device->duid_expires_at->toIso8601String(),
            'poll_seconds' => (int) config('signage.pair_poll_seconds'),
        ], 201, ['Cache-Control' => 'no-store']);
    }

    public function status(Request $request)
    {
        $device = $this->device($request);
        $device->last_seen_at = now();
        $device->ip = $request->ip();

        if (! $device->isActivated()) {
            if ($device->duid_expires_at && $device->duid_expires_at->isPast()) {
                $this->registry->rotate($device);
                $device->refresh();
            }
            $device->save();

            return response()->json([
                'activated' => false,
                'expired' => false,
                'duid' => $device->duid,
                'name' => null,
                'expires_at' => $device->duid_expires_at?->toIso8601String(),
                'poll_seconds' => (int) config('signage.pair_poll_seconds'),
            ]);
        }
        $device->save();

        return response()->json([
            'activated' => true,
            'expired' => false,
            'duid' => $device->duid,
            'name' => $device->name,
            'poll_seconds' => (int) config('signage.poll_seconds'),
        ]);
    }

    public function heartbeat(Request $request)
    {
        $device = $this->device($request);
        if (! $device->isActivated()) {
            return response()->json(['error' => 'not_activated', 'message' => 'Device is not activated.'], 409);
        }
        $d = $request->validate([
            'app_version' => ['nullable', 'string', 'max:30'],
            'android_version' => ['nullable', 'string', 'max:30'],
            'state' => ['nullable', 'in:'.implode(',', self::STATES)],
            'download_percent' => ['nullable', 'integer', 'between:0,100'],
            'now_playing' => ['nullable', 'string', 'max:255'],
            'storage_free_bytes' => ['nullable', 'integer', 'between:0,9007199254740991'],
            'applied_version' => ['nullable', 'integer', 'between:0,2147483647'],
            'ip' => ['nullable', 'ip'],
        ]);

        $update = ['last_seen_at' => now(), 'ip' => $d['ip'] ?? $request->ip()];
        foreach (['app_version', 'android_version', 'state', 'download_percent', 'now_playing', 'storage_free_bytes', 'applied_version'] as $k) {
            if (array_key_exists($k, $d)) {
                $update[$k] = $d[$k];
            }
        }
        $device->forceFill($update)->save();

        $manifest = $this->manifests->build($device);

        [$tasks, $commands] = DB::transaction(function () use ($device) {
            $tasks = DeviceTask::where('device_id', $device->id)->where('status', 'queued')->orderBy('id')->lockForUpdate()->get();
            DeviceTask::whereIn('id', $tasks->pluck('id'))->update(['status' => 'sent', 'updated_at' => now()]);
            $commands = DeviceCommand::where('device_id', $device->id)->where('status', 'new')->orderBy('id')->lockForUpdate()->get();
            DeviceCommand::whereIn('id', $commands->pluck('id'))->update(['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]);

            return [$tasks, $commands];
        });

        return response()->json([
            'manifest_version' => $manifest['version'],
            'revision' => $manifest['revision'],
            'poll_seconds' => (int) config('signage.poll_seconds'),
            'settings' => array_merge(Device::DEFAULT_SETTINGS, $device->settings ?? []),
            'tasks' => $tasks->map(fn ($t) => ['id' => $t->id, 'action' => $t->action, 'version' => $t->version])->values(),
            'commands' => $commands->map(fn ($c) => ['id' => $c->id, 'type' => $c->type, 'payload' => $c->payload])->values(),
        ]);
    }

    public function manifest(Request $request)
    {
        $device = $this->device($request);
        if (! $device->isActivated()) {
            return response()->json(['error' => 'not_activated', 'message' => 'Device is not activated.'], 409);
        }

        return response()->json($this->manifests->build($device), 200, ['Cache-Control' => 'no-store']);
    }

    public function media(Request $request, string $uuid)
    {
        $device = $this->device($request);
        if (! $device->isActivated() || ! preg_match('/^[0-9a-f-]{36}$/i', $uuid)) {
            abort(404);
        }
        if (! in_array($uuid, $this->manifests->allowedUuids($device), true)) {
            abort(404);
        }
        $file = MediaFile::where('uuid', $uuid)->where('account_id', $device->account_id)->first();
        $path = $file ? $this->storage->servedFullPath($file) : null;
        abort_unless($path && is_file($path), 404);

        // Symfony answers an open-ended range starting at/after EOF ("bytes=N-", N >= size) with a full 200.
        // RFC 9110 and our client contract want 416 so the player discards its .part file.
        $size = filesize($path);
        if (preg_match('/^bytes=(\d+)-(\d*)$/i', (string) $request->headers->get('Range'), $m)
            && $request->isMethod('GET') && (int) $m[1] >= $size && ($m[2] === '' || (int) $m[2] >= (int) $m[1])) {
            return response('', 416, ['Content-Range' => 'bytes */'.$size, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        }

        // BinaryFileResponse handles Range / If-Range / 206 / 416.
        $response = response()->file($path, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Accept-Ranges' => 'bytes',
        ]);
        $response->setEtag($file->servedSha256());
        $response->setAutoLastModified();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function ackCommand(Request $request, int $id)
    {
        $device = $this->device($request);
        $command = DeviceCommand::where('device_id', $device->id)->findOrFail($id);
        $data = $request->validate([
            'status' => ['required', 'in:successful,failed'],
            'result' => ['nullable', 'string', 'max:2000'],
            'file' => ['nullable', 'file', 'max:10240'],
        ]);
        if (! in_array($command->status, ['new', 'sent'], true)) {
            return response()->json(['ok' => true, 'already' => $command->status]);
        }

        if ($request->hasFile('file') && in_array($command->type, ['screenshot', 'log'], true)) {
            $file = $request->file('file');
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
            if (! in_array($mime, ['image/png', 'image/jpeg', 'text/plain'], true)) {
                return response()->json(['message' => 'Unsupported file type.', 'errors' => ['file' => ['Unsupported file type.']]], 422);
            }
            Storage::disk('local')->putFileAs('device-files/'.$device->id, $file, (string) $command->id);
            // A JPEG screenshot is also the device's latest snapshot, so "Snapshot now" updates the Remote page.
            if ($command->type === 'screenshot' && $mime === 'image/jpeg') {
                $this->storeSnapshot($device, file_get_contents($file->getRealPath()));
            }
        }

        $command->update([
            'status' => $data['status'],
            'result' => $data['result'] ?? null,
            'finished_at' => now(),
            'sent_at' => $command->sent_at ?? now(),
        ]);

        return response()->json(['ok' => true]);
    }

    /** Periodic snapshot of the player's own view (no screen-capture permission needed). JPEG only, small. */
    public function snapshot(Request $request)
    {
        $device = $this->device($request);
        if (! $device->isActivated()) {
            return response()->json(['error' => 'not_activated', 'message' => 'Device is not activated.'], 409);
        }
        $request->validate(['file' => ['required', 'file', 'max:512']]);
        $file = $request->file('file');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        if ($mime !== 'image/jpeg') {
            return response()->json(['message' => 'Snapshot must be a JPEG.', 'errors' => ['file' => ['Snapshot must be a JPEG.']]], 422);
        }
        $this->storeSnapshot($device, file_get_contents($file->getRealPath()));

        return response()->json(['ok' => true], 200, ['Cache-Control' => 'no-store']);
    }

    private function storeSnapshot(Device $device, string $jpeg): void
    {
        Storage::disk('local')->put('device-snapshots/'.$device->id.'.jpg', $jpeg);
        $device->forceFill(['snapshot_at' => now()])->save();
    }

    public function ackTask(Request $request, int $id)
    {
        $device = $this->device($request);
        $task = DeviceTask::where('device_id', $device->id)->findOrFail($id);
        $data = $request->validate([
            'status' => ['required', 'in:successful,failed'],
            'message' => ['nullable', 'string', 'max:250'],
        ]);
        if (in_array($task->status, ['queued', 'sent'], true)) {
            $task->update(['status' => $data['status'], 'message' => $data['message'] ?? null, 'finished_at' => now()]);
        }

        return response()->json(['ok' => true]);
    }

    private function device(Request $request): Device
    {
        return $request->attributes->get('device');
    }
}
