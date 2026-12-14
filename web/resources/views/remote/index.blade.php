@extends('layouts.app')
@section('title', 'Remote')
@section('content')
<div class="page-head">
  <div><h1>Remote</h1><p class="muted">Status, latest snapshot and quick commands for each screen. Snapshots show the player's own view only. Other apps and rebooting need device-owner rights.</p></div>
</div>

@if($devices->isEmpty())
  @include('partials.empty', ['text' => 'No screens yet. Activate a device on the Devices page first.'])
@else
<div class="remote-grid">
  @foreach($devices as $d)
  @php($bc = $d->current_broadcast)
  <article class="panel remote-card" data-device-id="{{ $d->id }}">
    <div class="remote-head">
      <h2 class="remote-name"><a href="{{ route('devices.show', $d) }}">{{ $d->name }}</a></h2>
      <x-badge :status="$d->isOnline() ? 'online' : 'offline'"/>
    </div>

    @if($d->snapshot_at)
      <img class="remote-snap" src="{{ route('remote.snapshot', $d) }}?v={{ $d->snapshot_at->timestamp }}" alt="Latest snapshot of {{ $d->name }}" loading="lazy" width="960" height="540">
      <p class="muted" data-field="snapshot_at">Snapshot {{ $d->snapshot_at->diffForHumans() }}</p>
    @else
      <div class="remote-snap-empty muted">No snapshot yet. The player sends one about every minute once it is running.</div>
    @endif

    <dl class="remote-meta">
      <dt>Last seen</dt><dd>{{ $d->last_seen_at?->diffForHumans() ?? 'Never' }}</dd>
      <dt>Playing</dt><dd>{{ $d->now_playing ?: 'Nothing' }}</dd>
      <dt>Playlist</dt><dd>@if($bc)<a href="{{ route('broadcasts.show', $bc) }}">{{ $bc->name }}</a>@else<span class="muted">None</span>@endif</dd>
      <dt>Player</dt><dd>{{ $d->app_version ? 'v'.$d->app_version : 'Unknown' }}</dd>
    </dl>

    @if($manage)
    <div class="remote-actions">
      @foreach(['refresh', 'screenshot'] as $type)
      <form method="POST" action="{{ route('remote.command', $d) }}" class="inline">@csrf
        <input type="hidden" name="type" value="{{ $type }}">
        <button type="submit" class="btn secondary small"><x-icon name="{{ $type === 'refresh' ? 'refresh' : 'download' }}"/>{{ $commandTypes[$type] }}</button>
      </form>
      @endforeach
      <form method="POST" action="{{ route('remote.command', $d) }}" class="inline" data-confirm="Restart the player app on {{ $d->name }}? It will be off the air for a few seconds.">@csrf
        <input type="hidden" name="type" value="restart">
        <button type="submit" class="btn secondary small"><x-icon name="power"/>{{ $commandTypes['restart'] }}</button>
      </form>
      <a class="btn secondary small" href="{{ $bc ? route('broadcasts.show', $bc) : route('devices.show', $d) }}"><x-icon name="list"/>Change playlist</a>
    </div>
    <form method="POST" action="{{ route('remote.command', $d) }}" class="remote-message">@csrf
      <input type="hidden" name="type" value="message">
      <label class="sr-only" for="msg-{{ $d->id }}">Message for {{ $d->name }}</label>
      <input id="msg-{{ $d->id }}" type="text" name="text" maxlength="200" placeholder="Message to show on this screen" required>
      <button type="submit" class="btn small"><x-icon name="send"/>{{ $commandTypes['message'] }}</button>
    </form>
    @endif
  </article>
  @endforeach
</div>
@endif
@endsection
