<?php

namespace App\Http\Controllers;

use App\Models\Folder;
use App\Models\MediaFile;
use App\Models\PlaylistTrack;
use App\Models\User;
use App\Services\BroadcastDispatcher;
use App\Services\FileStorage;
use App\Services\MediaStore;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FileController extends Controller
{
    public function __construct(private FileStorage $storage, private BroadcastDispatcher $dispatcher, private MediaStore $store)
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
            $files->whereLike('name', $like); // case-insensitive on every driver (ILIKE on Postgres)
            $folders->whereLike('name', $like);
        } else {
            $folders->where('parent_id', $folder?->id);
            $files->where('folder_id', $folder?->id);
        }
        $files = $files->get();
        $this->attachDeviceCounts($files);

        return view('files.index', [
            'folder' => $folder,
            'breadcrumbs' => $this->breadcrumbs($folder),
            'folders' => $folders->get(),
            'files' => $files,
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

        // Direct mode: bytes go browser -> bucket (files.upload.init/complete). The multipart path needs a local disk
        // and would also hit the ~4.5 MB request limit on Vercel.
        if ($this->store->isDirect()) {
            return $fail('file', 'Direct upload is enabled: use the upload dialog (init and complete).');
        }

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

        return redirect()->route('files.index', array_filter(['folder' => $request->input('current_folder', $returnTo)]))
            ->with('status', $files->count().' file(s) and '.count($allFolderIds).' folder(s) deleted.');
    }

    public function download(Request $request, int $file)
    {
        $file = MediaFile::where('account_id', $request->user()->accountId())->findOrFail($file);
        if ($this->store->isDirect()) {
            return $this->redirectToObject($file, false);
        }
        $path = $this->storage->fullPath($file);
        abort_unless(is_file($path), 404);

        return response()->download($path, $this->downloadName($file), ['X-Content-Type-Options' => 'nosniff']);
    }

    public function preview(Request $request, int $file)
    {
        $file = MediaFile::where('account_id', $request->user()->accountId())->findOrFail($file);
        if ($this->store->isDirect()) {
            return $this->redirectToObject($file, $file->kind !== 'web');
        }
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

    // ---- direct-to-storage uploads (R2) ----

    /** Step 1: validate the plan, hand out a short-lived presigned PUT URL and a signed token. No DB row yet. */
    public function uploadInit(Request $request)
    {
        if (! $this->store->isDirect()) {
            return response()->json(['direct' => false]);
        }
        $user = $request->user();
        $account = $user->accountId();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'size' => ['required', 'integer', 'min:1'],
            'folder_id' => ['nullable', 'integer'],
            'content_type' => ['nullable', 'string', 'max:100'],
        ]);
        $ext = strtolower(pathinfo($data['name'], PATHINFO_EXTENSION));
        $kind = $this->storage->kindFor($ext);
        if (! $kind) {
            return $this->uploadFail('name', 'This file type is not allowed. Allowed: '.implode(', ', array_merge(...array_values(config('signage.allowed_extensions')))).'.');
        }
        if ($data['size'] > (int) config('signage.max_upload_kb') * 1024) {
            return $this->uploadFail('size', 'The file is larger than the maximum upload size.');
        }
        $folderId = null;
        if (! empty($data['folder_id'])) {
            $folderId = Folder::where('account_id', $account)->whereKey((int) $data['folder_id'])->value('id');
            if (! $folderId) {
                return $this->uploadFail('folder_id', 'Folder not found.');
            }
        }
        if ($this->used($account) + $data['size'] > $this->quota($user)) {
            return $this->uploadFail('size', 'Not enough storage space left in your quota.');
        }

        $uuid = (string) Str::uuid();
        $key = $this->store->key($account, $uuid);
        $ttl = now()->addMinutes((int) config('signage.upload_url_ttl_minutes'));
        $put = $this->store->presignPut($key, $this->storage->contentTypeFor($ext), (int) $data['size'], $ttl);
        $token = Crypt::encryptString(json_encode([
            'u' => $user->id, 'a' => $account, 'f' => $folderId, 'uuid' => $uuid, 'key' => $key,
            'name' => $this->storage->cleanName($data['name']), 'ext' => $ext, 'size' => (int) $data['size'],
            'exp' => $ttl->getTimestamp() + 300,
        ]));

        return response()->json([
            'direct' => true, 'upload_url' => $put['url'], 'headers' => $put['headers'],
            'token' => $token, 'expires_at' => $ttl->toIso8601String(),
        ]);
    }

    /** Step 2: the browser finished the PUT. Verify the object for real, then create the row. */
    public function uploadComplete(Request $request)
    {
        if (! $this->store->isDirect()) {
            return $this->uploadFail('token', 'Direct uploads are not enabled.');
        }
        $user = $request->user();
        $account = $user->accountId();
        $data = $request->validate(['token' => ['required', 'string'], 'duration_sec' => ['nullable', 'numeric', 'min:0']]);
        try {
            $p = json_decode(Crypt::decryptString($data['token']), true, 8, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return $this->uploadFail('token', 'The upload token is invalid.');
        }
        if (! is_array($p) || ($p['a'] ?? null) !== $account || ($p['u'] ?? null) !== $user->id
            || ! isset($p['key'], $p['uuid'], $p['ext'], $p['size'], $p['name'])
            || $p['key'] !== $this->store->key($account, (string) $p['uuid'])) {
            return $this->uploadFail('token', 'The upload token is invalid.');
        }
        if (($p['exp'] ?? 0) < now()->getTimestamp()) {
            $this->store->delete($p['key']);

            return $this->uploadFail('token', 'The upload took too long and expired. Please upload again.');
        }
        // Idempotent: a repeated complete for the same upload returns the same row.
        if ($existing = MediaFile::where('account_id', $account)->where('uuid', $p['uuid'])->first()) {
            return response()->json($existing->only(['id', 'uuid', 'name', 'kind', 'mime', 'size', 'duration_sec', 'folder_id']), 200);
        }

        $key = $p['key'];
        $reject = function (string $msg) use ($key) {
            $this->store->delete($key);

            return $this->uploadFail('file', $msg);
        };
        try {
            if (! $this->store->exists($key)) {
                return $this->uploadFail('file', 'The uploaded file was not found. Please upload again.');
            }
            $size = $this->store->size($key);
            if ($size !== (int) $p['size'] || $size <= 0 || $size > (int) config('signage.max_upload_kb') * 1024) {
                return $reject('The uploaded file size does not match.');
            }
            $ext = $p['ext'];
            $kind = $this->storage->kindFor($ext);
            if (! $kind) {
                return $reject('This file type is not allowed.');
            }
            $head = $this->store->readRange($key, 0, 65536);
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($head) ?: '';
            if (! $this->storage->mimeMatches($ext, $mime)) {
                return $reject('The file content does not match its extension.');
            }
            if ($kind === 'web') {
                if ($size > (int) config('signage.zip_check_max_bytes')) {
                    return $reject('Zip archives larger than '.(int) (config('signage.zip_check_max_bytes') / 1048576).' MB cannot be uploaded directly.');
                }
                $tmp = $this->store->toTempFile($key);
                $zip = new \ZipArchive();
                $ok = $tmp && $zip->open($tmp) === true;
                $hasIndex = $ok && $zip->locateName('index.html') !== false;
                if ($ok) {
                    $zip->close();
                }
                if ($tmp) {
                    @unlink($tmp);
                }
                if (! $ok) {
                    return $reject('The zip archive could not be read.');
                }
                if (! $hasIndex) {
                    return $reject('The zip must contain index.html at its root.');
                }
            }
            $sha = $this->store->sha256($key, $size);
            $duration = null;
            if (in_array($kind, ['video', 'audio'], true) && isset($data['duration_sec'])) {
                $d = (int) ceil((float) $data['duration_sec']);
                $duration = $d >= 1 && $d <= 86400 ? $d : null;
            }
            $folderId = $p['f'] ? Folder::where('account_id', $account)->whereKey((int) $p['f'])->value('id') : null;

            $record = DB::transaction(function () use ($user, $account, $p, $kind, $mime, $ext, $size, $sha, $duration, $folderId) {
                User::whereKey($account)->lockForUpdate()->first(); // serialise quota checks per account
                if ($this->used($account) + $size > $this->quota($user)) {
                    return null;
                }

                return MediaFile::create([
                    'uuid' => $p['uuid'], 'account_id' => $account, 'folder_id' => $folderId,
                    'name' => $p['name'], 'kind' => $kind, 'mime' => $mime, 'extension' => $ext,
                    'path' => $p['key'], 'size' => $size, 'sha256' => $sha, 'duration_sec' => $duration,
                ]);
            });
            if (! $record) {
                return $reject('Not enough storage space left in your quota.');
            }
        } catch (\Throwable $e) {
            report($e);

            return $reject('The uploaded file could not be verified.');
        }

        return response()->json($record->only(['id', 'uuid', 'name', 'kind', 'mime', 'size', 'duration_sec', 'folder_id']), 201);
    }

    private function uploadFail(string $field, string $msg)
    {
        return response()->json(['message' => $msg, 'errors' => [$field => [$msg]]], 422);
    }

    private function redirectToObject(MediaFile $file, bool $inline)
    {
        $url = $this->store->presignGet(
            $file->path, now()->addMinutes((int) config('signage.download_url_ttl_minutes')),
            $this->downloadName($file), $inline ? $file->mime : null, $inline,
        );

        return redirect()->away($url)->withHeaders(['Cache-Control' => 'private, no-store']);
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
