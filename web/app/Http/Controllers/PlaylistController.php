<?php

namespace App\Http\Controllers;

use App\Models\Broadcast;
use App\Models\Playlist;
use App\Services\BroadcastDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlaylistController extends Controller
{
    public function __construct(private BroadcastDispatcher $dispatcher)
    {
    }

    public function index(Request $request, string $kind)
    {
        $playlists = Playlist::where('account_id', $request->user()->accountId())->where('kind', $kind)
            ->withCount('tracks')->orderBy('name')->get();

        $counts = DB::table('broadcast_zone_playlists')->whereIn('playlist_id', $playlists->pluck('id'))
            ->groupBy('playlist_id')->selectRaw('playlist_id, count(distinct broadcast_id) as c')->pluck('c', 'playlist_id');
        foreach ($playlists as $p) {
            $p->setAttribute('broadcasts_count', (int) ($counts[$p->id] ?? 0));
        }

        return view('playlists.index', ['kind' => $kind, 'playlists' => $playlists]);
    }

    public function store(Request $request, string $kind)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
        $playlist = Playlist::create([
            'account_id' => $request->user()->accountId(),
            'kind' => $kind,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
        ]);

        return redirect()->route('playlists.show', $playlist)->with('status', 'Playlist created.');
    }

    public function show(Request $request, int $playlist)
    {
        $playlist = $this->find($request, $playlist)->load(['tracks.file', 'tracks.app']);
        $tab = in_array($request->query('tab'), ['info', 'content', 'properties'], true) ? $request->query('tab') : 'info';

        return view('playlists.show', [
            'playlist' => $playlist,
            'tab' => $tab,
            'broadcasts' => $this->broadcastsUsing([$playlist->id]),
        ]);
    }

    public function update(Request $request, int $playlist)
    {
        $playlist = $this->find($request, $playlist);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
        DB::transaction(function () use ($playlist, $data, $request) {
            $playlist->update([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'mix_tracks' => $request->boolean('mix_tracks'),
            ]);
            $this->dispatcher->playlistChanged($playlist);
        });

        return redirect()->route('playlists.show', ['playlist' => $playlist, 'tab' => $request->input('tab', 'info')])->with('status', 'Playlist saved.');
    }

    public function destroy(Request $request, int $playlist)
    {
        $playlist = $this->find($request, $playlist);
        $this->deleteMany([$playlist->id], $request->user()->accountId());

        return redirect()->route('playlists.index', $playlist->kind)->with('status', 'Playlist deleted.');
    }

    public function destroyMany(Request $request)
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']]);
        $n = $this->deleteMany($data['ids'], $request->user()->accountId());

        return back()->with('status', $n.' playlist(s) deleted.');
    }

    public function push(Request $request, int $playlist)
    {
        $playlist = $this->find($request, $playlist);
        $broadcasts = $this->broadcastsUsing([$playlist->id])->where('status', 'playing');
        if ($broadcasts->isEmpty()) {
            return back()->with('error', 'This playlist is not used by any playing broadcast.');
        }
        DB::transaction(function () use ($playlist, $broadcasts) {
            $playlist->touchVersion();
            foreach ($broadcasts as $b) {
                $this->dispatcher->bumpIfPlaying($b);
            }
        });

        return back()->with('status', 'Update queued for '.$broadcasts->count().' playing broadcast(s).');
    }

    private function find(Request $request, int $id): Playlist
    {
        return Playlist::where('account_id', $request->user()->accountId())->findOrFail($id);
    }

    private function broadcastsUsing(array $playlistIds)
    {
        $ids = DB::table('broadcast_zone_playlists')->whereIn('playlist_id', $playlistIds)->pluck('broadcast_id')->unique();

        return Broadcast::whereIn('id', $ids)->orderBy('name')->get();
    }

    /** Remove playlists from broadcast zones (broadcasts stay), bump affected playing broadcasts. */
    private function deleteMany(array $ids, int $account): int
    {
        $playlists = Playlist::where('account_id', $account)->whereIn('id', $ids)->get();
        if ($playlists->isEmpty()) {
            return 0;
        }
        $pids = $playlists->pluck('id')->all();
        $bids = DB::table('broadcast_zone_playlists')->whereIn('playlist_id', $pids)->pluck('broadcast_id')->unique();
        DB::transaction(function () use ($pids, $bids) {
            DB::table('broadcast_zone_playlists')->whereIn('playlist_id', $pids)->delete();
            Playlist::whereIn('id', $pids)->delete();
            Broadcast::whereIn('id', $bids)->get()->each(fn ($b) => $this->dispatcher->bumpIfPlaying($b));
        });

        return $playlists->count();
    }
}
