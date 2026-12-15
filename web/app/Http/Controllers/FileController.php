<?php

namespace App\Http\Controllers;

use App\Models\Folder;
use App\Models\MediaFile;
use App\Models\PlaylistTrack;
use App\Jobs\EncodeVideo;
use App\Models\User;
use App\Services\BroadcastDispatcher;
use App\Services\FileStorage;
use App\Services\VideoEncoder;
use App\Support\EncodingWorker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FileController extends Controller
{
    public function __construct(private FileStorage $storage, private BroadcastDispatcher $dispatcher)
    {
    }

    public function index(Request $request)
    {
        $account = $request->user()->accountId();
        $q = trim((string) $request->query('q', ''));
        $folder = $request->query('folder') ? Folder::where('account_id', $account)->findOrFail((int) $request->query('folder')) : null;

        $folders = Folder::where('account_id', $account)->withCount('files')->orderBy('name');
        $files = MediaFile::where('account_id', $account)
            ->withCount('tracks as playlists_used')->orderBy('name');

        if ($q !== '') {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $files->where('name', 'like', $like);
            $folders->where('name', 'like', $like);
        } else {
            $folders->where('parent_id', $folder?->id);
            $files->where('folder_id', $folder?->id);
        }
        $files = $files->get();
        $this->attachDeviceCounts($files);
        $encoding = $files->contains(fn ($f) => in_array($f->playback_status, [MediaFile::PENDING, MediaFile::PROCESSING], true));

        return view('files.index', [
            'folder' => $folder,
            'breadcrumbs' => $this->breadcrumbs($folder),
            'folders' => $folders->get(),
            'files' => $files,
            'encoding' => $encoding,
            'q' => $q,
            'usage' => ['used' => $this->used($account), 'quota' => $this->quota($request->user())],
            'allowed' => config('signage.allowed_extensions'),
            'allFolders' => $this->flatFolders($account),
        ]);
    }

    public function picker(Request $request)
    {
        $account = $request->user()->accountId();
        $folder = $request->query('folder') ? Folder::where('account_id', $account)->findOrFail((int) $request->query('folder')) : null;

        return response()->json([
            'folder' => $folder ? ['id' => $folder->id, 'name' => $folder->name] : null,
            'breadcrumbs' => $this->breadcrumbs($folder)->map(fn ($f) => ['id' => $f->id, 'name' => $f->name])->values(),
            'folders' => Folder::where('account_id', $account)->where('parent_id', $folder?->id)->orderBy('name')->get(['id', 'name']),
            'files' => MediaFile::where('account_id', $account)->where('folder_id', $folder?->id)->orderBy('name')
                ->get(['id', 'name', 'kind', 'size', 'duration_sec']),
        ]);
    }

    public function upload(Request $request)
    {
        $user = $request->user();
        $account = $user->accountId();

        $fail = fn (string $field, string $msg) => response()->json(['message' => $msg, 'errors' => [$field => [$msg]]], 422);

        if (! $request->hasFile('file')) {
            return $fail('file', 'No file received (it may exceed the server upload limit).');
        }
        $file = $request->file('file');
        if (! $file->isValid()) {
            return $fail('file', 'The upload failed: '.$file->getErrorMessage());
        }
        $folderId = null;
        if ($request->filled('folder_id')) {
            $folderId = Folder::where('account_id', $account)->whereKey((int) $request->input('folder_id'))->value('id');
            if (! $folderId) {
                return $fail('folder_id', 'Folder not found.');
            }
        }
        if ($file->getSize() > (int) config('signage.max_upload_kb') * 1024) {
            return $fail('file', 'The file is larger than the maximum upload size.');
        }

        $info = $this->storage->inspect($file);
        if (is_string($info)) {
            return $fail('file', $info);
        }

        // Quota check and insert under one transaction/lock to limit races.
        $record = DB::transaction(function () use ($file, $user, $account, $folderId, $info) {
            if ($this->used($account) + $file->getSize() > $this->quota($user)) {
                return null;
            }

            return $this->storage->store($file, $account, $folderId, ...$info);
        });
        if (! $record) {
            return $fail('file', 'Not enough storage space left in your quota.');
        }
        if ($record->kind === 'video') {
            EncodeVideo::dispatch($record->id);
        }

        return response()->json($record->only(['id', 'uuid', 'name', 'kind', 'mime', 'size', 'duration_sec', 'folder_id']), 201);
    }

    public function storeFolder(Request $request)
    {
        $account = $request->user()->accountId();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'parent_id' => ['nullable', 'integer'],
        ]);
        $parent = null;
        if (! empty($data['parent_id'])) {
            $parent = Folder::where('account_id', $account)->findOrFail($data['parent_id']);
        }
        Folder::create(['account_id' => $account, 'parent_id' => $parent?->id, 'name' => $this->storage->cleanName($data['name'])]);

        return $this->back($parent?->id)->with('status', 'Folder created.');
    }

    public function updateFolder(Request $request, int $folder)
    {
        $account = $request->user()->accountId();
        $folder = Folder::where('account_id', $account)->findOrFail($folder);
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $folder->update(['name' => $this->storage->cleanName($data['name'])]);

        return $this->back($folder->parent_id)->with('status', 'Folder renamed.');
    }

    public function update(Request $request, int $file)
    {
        $account = $request->user()->accountId();
        $file = MediaFile::where('account_id', $account)->findOrFail($file);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:190'],
            'folder_id' => ['nullable', 'integer'],
        ]);
        if (array_key_exists('name', $data)) {
            $file->name = $this->storage->cleanName($data['name']);
        }
        if ($request->exists('folder_id')) {
            $fid = $request->input('folder_id');
            if ($fid === null || $fid === '' || $fid === '0' || $fid === 0) {
                $file->folder_id = null;
            } else {
                $file->folder_id = Folder::where('account_id', $account)->findOrFail((int) $fid)->id;
            }
        }
        $file->save();

        return $this->back($file->folder_id)->with('status', 'File updated.');
    }

    public function destroyMany(Request $request)
    {
        $account = $request->user()->accountId();
        $data = $request->validate([
            'ids' => ['nullable', 'array'], 'ids.*' => ['integer'],
            'folder_ids' => ['nullable', 'array'], 'folder_ids.*' => ['integer'],
        ]);
        $ids = $data['ids'] ?? [];
        $folderIds = $data['folder_ids'] ?? [];
        if (! $ids && ! $folderIds) {
            return back()->with('error', 'Nothing selected.');
        }

        // Folders: root selection plus all descendants (account scoped).
        $roots = Folder::where('account_id', $account)->whereIn('id', $folderIds)->get();
        $allFolderIds = $this->descendantIds($account, $roots->pluck('id')->all());
        $files = MediaFile::where('account_id', $account)
            ->where(fn ($q) => $q->whereIn('id', $ids)->orWhereIn('folder_id', $allFolderIds ?: [0]))->get();

        $returnTo = $roots->first()?->parent_id ?? ($files->first()?->folder_id);

        $playlistIds = [];
        $editedBroadcasts = $this->broadcastsEditingWith($account, $files->pluck('id')->all());
        DB::transaction(function () use ($files, $allFolderIds, &$playlistIds) {
            $fileIds = $files->pluck('id')->all();
            $playlistIds = PlaylistTrack::whereIn('file_id', $fileIds)->pluck('playlist_id')->unique()->all();
            PlaylistTrack::whereIn('file_id', $fileIds)->delete();
            MediaFile::whereIn('id', $fileIds)->delete();
            Folder::whereIn('id', $allFolderIds)->delete();
        });
        foreach ($files as $f) {
            $this->storage->delete($f);
        }
        foreach (\App\Models\Playlist::whereIn('id', $playlistIds)->get() as $p) {
            $this->dispatcher->playlistChanged($p);
        }
        // a deleted file used as box audio or as a joined clip: the manifest now leaves it out, so playing screens must refresh
        foreach ($editedBroadcasts as $b) {
            $this->dispatcher->bumpIfPlaying($b->fresh());
        }

        return redirect()->route('files.index', array_filter(['folder' => $request->input('current_folder', $returnTo)]))
            ->with('status', $files->count().' file(s) and '.count($allFolderIds).' folder(s) deleted.');
    }

    /** Broadcasts of the account whose edit list uses one of these files as box audio or in a clip. @return \Illuminate\Support\Collection */
    private function broadcastsEditingWith(int $account, array $fileIds)
    {
        $want = array_map('intval', $fileIds);

        return \App\Models\Broadcast::where('account_id', $account)->whereNotNull('media_edits')->get()->filter(function ($b) use ($want) {
            $found = [];
            $edits = (array) $b->media_edits;
            array_walk_recursive($edits, function ($v, $k) use (&$found) {
                if ($k === 'file_id' && $v !== null) {
                    $found[] = (int) $v;
                }
            });

            return (bool) array_intersect($found, $want);
        })->values();
    }

    /** Queue the player copy of a video again (after a failure, or for a video uploaded before encoding existed). */
    public function encode(Request $request, int $file)
    {
        $file = MediaFile::where('account_id', $request->user()->accountId())->findOrFail($file);
        if ($file->kind !== 'video') {
            return back()->with('error', 'Only videos are encoded.');
        }
        if ($file->playback_status === MediaFile::READY) {
            return back()->with('status', $file->name.' is already ready for players.');
        }
        $file->forceFill(['playback_status' => MediaFile::PENDING, 'playback_error' => null])->save();
        EncodeVideo::dispatch($file->id);

        return back()->with('status', 'Encoding queued for '.$file->name.'.');
    }

    /**
     * Choose the resolution of a video's player copy and encode it again in the background. Screens keep the copy they
     * have until the new one is ready (see MediaFile::usableForPlayers).
     */
    public function resolution(Request $request, int $file)
    {
        $file = MediaFile::where('account_id', $request->user()->accountId())->findOrFail($file);
        if ($file->kind !== 'video') {
            return back()->with('error', 'Only videos have a resolution.');
        }
        $height = (int) $request->input('resolution');
        if (! array_key_exists($height, MediaFile::RESOLUTIONS)) {
            return back()->with('error', 'Choose one of the listed resolutions.');
        }
        if ($file->playback_status === MediaFile::PROCESSING) {
            return back()->with('error', $file->name.' is being encoded now. Try again when it is ready.');
        }
        $legacy = $request->boolean('legacy');
        $label = MediaFile::RESOLUTIONS[$height].($legacy ? ' (old boxes)' : '');
        // Only "already set" when the copy on disk really has that height and mode, not just when the choice was saved.
        if ($file->playback_status === MediaFile::READY && (int) $file->player_max_height === $height
            && (int) $file->playback_height === $height && (bool) $file->playback_legacy_level === $legacy) {
            return back()->with('status', $file->name.' is already set to '.$label.'.');
        }

        $file->forceFill([
            'player_max_height' => $height,
            'player_legacy_level' => $legacy,
            'playback_status' => MediaFile::PENDING,
            'playback_error' => null,
        ])->save();
        EncodeVideo::dispatch($file->id);

        return back()->with('status', 'Encoding '.$file->name.' at '.$label.'. Screens keep the current copy until the new one is ready.');
    }

    /**
     * The encoding queue for the Files page dialog: videos waiting, encoding or failed, plus the
     * ones that became ready in the last hour. Read-only, so every signed-in user may see it.
     */
    public function queue(Request $request, VideoEncoder $encoder)
    {
        $videos = MediaFile::where('account_id', $request->user()->accountId())
            ->where('kind', 'video')
            ->with('folder:id,name');

        $active = (clone $videos)
            ->whereIn('playback_status', [MediaFile::PROCESSING, MediaFile::PENDING, MediaFile::FAILED])
            ->orderByRaw("CASE playback_status WHEN 'processing' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END")
            ->orderBy('id')
            ->get();

        $recent = (clone $videos)
            ->where('playback_status', MediaFile::READY)
            ->where('updated_at', '>=', now()->subHour())
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get();

        // An encode that has not moved for longer than the encode lock (2 hours) belongs to a worker that stopped.
        $staleBefore = now()->subSeconds(EncodingWorker::STUCK_SECONDS);
        $canManage = $request->user()->hasPermission('files.manage');

        $items = $active->concat($recent)->map(function (MediaFile $f) use ($staleBefore, $canManage) {
            $stuck = $f->playback_status === MediaFile::PROCESSING && $f->updated_at && $f->updated_at->lt($staleBefore);

            return [
                'id' => $f->id,
                'name' => $f->name,
                'folder' => $f->folder?->name ?? 'All files',
                'status' => $stuck ? 'stuck' : $f->playback_status,
                'error' => match (true) {
                    $f->playback_status === MediaFile::FAILED => $f->playback_error ?: 'Encoding failed. The original is kept.',
                    $stuck => 'Encoding stopped part way, probably because the queue worker stopped. Retry to encode it again.',
                    default => null,
                },
                // Retry is offered for failed and stuck videos, to people who may manage files.
                'encode_url' => ($canManage && ($stuck || $f->playback_status === MediaFile::FAILED))
                    ? route('files.encode', $f) : null,
                'updated_at' => $f->updated_at?->toIso8601String(),
            ];
        })->values();

        $processing = $active->where('playback_status', MediaFile::PROCESSING)
            ->filter(fn (MediaFile $f) => ! $f->updated_at || $f->updated_at->gte($staleBefore))->count();
        $pending = $active->where('playback_status', MediaFile::PENDING)->count();
        $lastSeen = EncodingWorker::lastSeen();

        return response()->json([
            'items' => $items,
            'counts' => [
                'processing' => $processing,
                'pending' => $pending,
                'failed' => $active->where('playback_status', MediaFile::FAILED)->count(),
            ],
            'worker' => [
                'running' => EncodingWorker::running($processing > 0, $lastSeen),
                'last_seen' => $lastSeen ? date('c', $lastSeen) : null,
            ],
            // FFmpeg is checked at most once a minute, because this endpoint is polled every 3 seconds.
            'encoder_error' => Cache::remember('signage.encoder-check', 60, fn () => ['error' => $encoder->unavailable()])['error'],
            'checked_at' => now()->toIso8601String(),
        ]);
    }

    public function download(Request $request, int $file)
    {
        $file = MediaFile::where('account_id', $request->user()->accountId())->findOrFail($file);
        $path = $this->storage->fullPath($file);
        abort_unless(is_file($path), 404);

        return response()->download($path, $this->downloadName($file), ['X-Content-Type-Options' => 'nosniff']);
    }

    public function preview(Request $request, int $file)
    {
        $file = MediaFile::where('account_id', $request->user()->accountId())->findOrFail($file);
        $path = $this->storage->fullPath($file);
        abort_unless(is_file($path), 404);

        // Only media types are shown inline, with the stored (verified) MIME type; zips are attachments.
        if ($file->kind === 'web') {
            return response()->download($path, $this->downloadName($file), ['X-Content-Type-Options' => 'nosniff']);
        }
        $response = response()->file($path, [
            'Content-Type' => $file->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=300',
        ]);

        return $response;
    }

    // ---- helpers ----

    private function back(?int $folderId)
    {
        return redirect()->route('files.index', array_filter(['folder' => $folderId]));
    }

    private function downloadName(MediaFile $file): string
    {
        $name = $file->name;
        if ($file->extension && ! str_ends_with(strtolower($name), '.'.$file->extension)) {
            $name .= '.'.$file->extension;
        }

        return $name;
    }

    private function used(int $account): int
    {
        return (int) MediaFile::where('account_id', $account)->sum('size');
    }

    private function quota(User $user): int
    {
        return (int) $user->account()->quota_bytes;
    }

    private function breadcrumbs(?Folder $folder)
    {
        $crumbs = collect();
        $guard = 0;
        while ($folder && $guard++ < 50) {
            $crumbs->prepend($folder);
            $folder = $folder->parent;
        }

        return $crumbs;
    }

    /** @return array<int> */
    private function descendantIds(int $account, array $rootIds): array
    {
        $all = $rootIds;
        $frontier = $rootIds;
        while ($frontier) {
            $frontier = Folder::where('account_id', $account)->whereIn('parent_id', $frontier)->pluck('id')->all();
            $frontier = array_diff($frontier, $all);
            $all = array_merge($all, $frontier);
        }

        return $all;
    }

    private function flatFolders(int $account): array
    {
        $rows = Folder::where('account_id', $account)->get(['id', 'parent_id', 'name'])->keyBy('id');
        $out = [];
        foreach ($rows as $f) {
            $parts = [$f->name];
            $p = $f->parent_id;
            $guard = 0;
            while ($p && isset($rows[$p]) && $guard++ < 50) {
                array_unshift($parts, $rows[$p]->name);
                $p = $rows[$p]->parent_id;
            }
            $out[] = ['id' => $f->id, 'name' => implode(' / ', $parts)];
        }
        usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $out;
    }

    /** Sets devices_count: distinct devices attached to broadcasts that use each file. */
    private function attachDeviceCounts($files): void
    {
        if ($files->isEmpty()) {
            $files = collect();
        }
        $rows = DB::table('playlist_tracks as t')
            ->join('broadcast_zone_playlists as z', 'z.playlist_id', '=', 't.playlist_id')
            ->join('broadcast_device as bd', 'bd.broadcast_id', '=', 'z.broadcast_id')
            ->whereIn('t.file_id', $files->pluck('id'))
            ->groupBy('t.file_id')
            ->selectRaw('t.file_id, count(distinct bd.device_id) as c')
            ->pluck('c', 'file_id');
        foreach ($files as $f) {
            $f->setAttribute('devices_count', (int) ($rows[$f->id] ?? 0));
        }
    }
}
