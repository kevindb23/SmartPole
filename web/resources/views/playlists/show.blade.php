@extends('layouts.app')
@section('title', $playlist->name)
@php
  $trail = [[$playlist->kind === 'advertising' ? 'Advertising playlists' : 'Loopback playlists', route('playlists.index', $playlist->kind)], [$playlist->name, null]];
@endphp
@section('content')
@php
  $manage = auth()->user()->hasPermission('playlists.manage');
  $tabs = ['info' => 'Info', 'content' => 'Content', 'properties' => 'Properties'];
  $fs = fn($b) => \Illuminate\Support\Number::fileSize((int)$b, 1);
  $dur = fn($s) => $s ? sprintf('%d:%02d', intdiv((int)$s, 60), ((int)$s) % 60) : '';
  $isAd = $playlist->kind === 'advertising';
  $days = ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];
  $daysText = function ($m) use ($days) {
      if ($m === null || (int)$m === 127) return 'Every day';
      $o = []; foreach ($days as $i => $d) { if (((int)$m >> $i) & 1) $o[] = $d; } return $o ? implode(', ', $o) : 'No days';
  };
  $listRoute = route('playlists.index', $playlist->kind);
@endphp
<div class="page-head"><h1>{{ $playlist->name }}</h1>
  <div class="actions">@if($manage)
    <form method="POST" action="{{ route('playlists.push', $playlist) }}">@csrf<button type="submit" class="btn secondary"><x-icon name="refresh"/>Update playlist on devices</button></form>@endif</div></div>
@include('partials.tabs', ['tabs' => $tabs, 'current' => $tab])

@if($tab === 'info')
<div class="grid cols-2">
<section class="panel">
  <h2>Details</h2>
  <form method="POST" action="{{ route('playlists.update', $playlist) }}">
    @csrf @method('PUT')
    <input type="hidden" name="mix_tracks" value="{{ $playlist->mix_tracks ? 1 : 0 }}">
    <div class="field"><label for="pl-name">Name</label><input id="pl-name" type="text" name="name" value="{{ old('name', $playlist->name) }}" required maxlength="120" @disabled(!$manage)></div>
    <div class="field"><label for="pl-desc">Description</label><textarea id="pl-desc" name="description" maxlength="1000" @disabled(!$manage)>{{ old('description', $playlist->description) }}</textarea></div>
    @if($manage)<div class="form-actions"><button class="btn" type="submit"><x-icon name="save"/>Save</button></div>@endif
  </form>
</section>
<section class="panel">
  <h2>Summary</h2>
  <dl class="kv">
    <dt>Type</dt><dd>{{ ucfirst($playlist->kind) }}</dd>
    <dt>Tracks</dt><dd class="num">{{ $playlist->tracks->count() }}</dd>
    <dt>Version</dt><dd class="num">{{ $playlist->version }}</dd>
    <dt>Used in broadcasts</dt><dd>@forelse($broadcasts as $b)<a href="{{ route('broadcasts.show', $b) }}">{{ $b->name }}</a>@if(!$loop->last), @endif @empty <span class="muted">None</span>@endforelse</dd>
  </dl>
  @if($manage)
  <hr style="border:0;border-top:1px solid var(--line);margin:16px 0">
  @if($broadcasts->isNotEmpty())<p class="alert warning">This playlist is used by {{ $broadcasts->count() }} broadcast(s). Deleting it removes it from their zones.</p>@endif
  @include('partials.delete-form', ['action' => route('playlists.destroy', $playlist), 'label' => 'Delete playlist', 'confirm' => 'Delete this playlist and all its tracks?'.($broadcasts->isNotEmpty() ? ' It will be removed from '.$broadcasts->count().' broadcast(s).' : '')])
  @endif
</section>
</div>

@elseif($tab === 'content')
<section class="panel flush">
  <div class="toolbar">
    @if($manage)
      <a class="btn" href="{{ route('tracks.create', $playlist) }}"><x-icon name="plus"/>Add tracks</a>
      <button type="button" class="btn secondary" id="sort-toggle" @disabled($playlist->tracks->count() < 2)><x-icon name="list"/>Sort</button>
      <button type="submit" form="bulk-form" class="btn danger outline" id="bulk-delete" disabled><x-icon name="trash"/>Remove selected</button>
      <span class="spacer"></span>
      <span id="sort-hint" class="muted hidden">Use the arrows to move tracks, then save the order.</span>
      <button type="submit" form="reorder-form" class="btn hidden" id="sort-save"><x-icon name="save"/>Save order</button>
    @endif
  </div>
  @if($manage)
  <form id="bulk-form" method="POST" action="{{ route('tracks.destroy-many', $playlist) }}" data-confirm="Remove the selected tracks from this playlist?">@csrf @method('DELETE')</form>
  <form id="reorder-form" method="POST" action="{{ route('tracks.reorder', $playlist) }}">@csrf</form>
  @endif
  @if($playlist->tracks->isEmpty())
    @include('partials.empty', ['text' => 'This playlist has no tracks. Use Add tracks to choose files, links or widgets.'])
  @else
  <div class="table-wrap"><table data-bulk-table id="tracks-table">
    <thead><tr>@if($manage)<th class="check-col"><input type="checkbox" data-select-all aria-label="Select all"></th>@endif
      <th class="num">#</th><th>Name</th><th>Source</th><th class="num">Length</th>@if($isAd)<th class="num">Every (min)</th>@endif<th>Schedule</th><th></th></tr></thead>
    <tbody id="tracks-body">
    @foreach($playlist->tracks as $t)
      @php
        $src = $t->source === 'file' ? ($t->file ? ucfirst($t->file->kind).' file' : 'File (missing)') : ($t->source === 'widget' ? 'Widget: '.($t->app->name ?? 'missing') : 'Link: '.($t->url_type ?? ''));
        $len = $t->duration_sec ?: ($t->file->duration_sec ?? null);
        $hasSched = $t->date_from || $t->date_to || $t->time_from || $t->time_to || ($t->weekdays !== null && (int)$t->weekdays !== 127);
      @endphp
      <tr data-track-id="{{ $t->id }}">
        @if($manage)<td class="check-col"><input type="checkbox" name="ids[]" value="{{ $t->id }}" form="bulk-form" data-row-check aria-label="Select {{ $t->name }}"></td>@endif
        <td class="num pos">{{ $loop->iteration }}</td>
        <td>{{ $t->name }}</td>
        <td>{{ $src }}</td>
        <td class="num">{{ $dur($len) }}</td>
        @if($isAd)<td class="num">{{ $t->interval_min }}</td>@endif
        <td>@if($hasSched){{ $daysText($t->weekdays) }}@if($t->time_from || $t->time_to), {{ substr((string)$t->time_from,0,5) }}-{{ substr((string)$t->time_to,0,5) }}@endif @if($t->date_from || $t->date_to), {{ $t->date_from?->format('Y-m-d') }} to {{ $t->date_to?->format('Y-m-d') }}@endif @else <span class="muted">Always</span>@endif</td>
        <td class="actions-col">
          <span class="move-btns hidden"><button type="button" class="btn secondary small" data-move="up" aria-label="Move {{ $t->name }} up"><x-icon name="arrow-up"/>Up</button> <button type="button" class="btn secondary small" data-move="down" aria-label="Move {{ $t->name }} down"><x-icon name="arrow-down"/>Down</button></span>
          @if($manage)<button type="button" class="btn secondary small" data-open="dlg-track-{{ $t->id }}"><x-icon name="pencil"/>Properties</button>@endif
        </td>
      </tr>
    @endforeach
    </tbody></table></div>
  @endif
</section>

@if($manage)
@foreach($playlist->tracks as $t)
<dialog id="dlg-track-{{ $t->id }}" class="wide">
  <form method="POST" action="{{ route('tracks.update', [$playlist, $t]) }}">
    @csrf @method('PUT')
    <div class="dlg-head"><h2>Track properties</h2></div>
    <div class="dlg-body">
      <div class="form-row">
        <div class="field"><label for="tn-{{ $t->id }}">Name</label><input id="tn-{{ $t->id }}" type="text" name="name" value="{{ $t->name }}" required></div>
        <div class="field"><label for="td-{{ $t->id }}">Length (seconds)</label><input id="td-{{ $t->id }}" type="number" min="1" name="duration_sec" value="{{ $t->duration_sec }}">
          @if($t->file && $t->file->duration_sec)<div class="hint">Videos and audio use the file length.</div>@endif</div>
        @if($isAd)<div class="field"><label for="ti-{{ $t->id }}">Play every (minutes)</label><input id="ti-{{ $t->id }}" type="number" min="1" name="interval_min" value="{{ $t->interval_min }}"></div>@endif
      </div>
      <input type="hidden" name="resume_after_interrupt" value="0"><input type="hidden" name="mute_other_zones" value="0">
      <label class="check"><input type="checkbox" name="resume_after_interrupt" value="1" @checked($t->resume_after_interrupt)> Resume the interrupted track afterwards</label>
      <label class="check"><input type="checkbox" name="mute_other_zones" value="1" @checked($t->mute_other_zones)> Mute other zones while this track plays</label>
      <h3 style="margin-top:16px">Schedule</h3>
      @include('partials.schedule', ['item' => $t, 'plain' => true])
    </div>
    <div class="dlg-foot"><button type="button" class="btn secondary" data-close><x-icon name="x"/>Cancel</button><button type="submit" class="btn"><x-icon name="save"/>Save</button></div>
  </form>
</dialog>
@endforeach
@endif

@else
<section class="panel narrow">
  <h2>Playback</h2>
  <form method="POST" action="{{ route('playlists.update', $playlist) }}">
    @csrf @method('PUT')
    <input type="hidden" name="name" value="{{ $playlist->name }}"><input type="hidden" name="description" value="{{ $playlist->description }}">
    <fieldset @disabled(!$manage)><legend>Mix tracks</legend>
      <label class="check"><input type="radio" name="mix_tracks" value="1" @checked($playlist->mix_tracks)> Yes, play tracks in random order</label>
      <label class="check"><input type="radio" name="mix_tracks" value="0" @checked(!$playlist->mix_tracks)> No, play tracks in the listed order</label>
    </fieldset>
    @if($manage)<div class="form-actions"><button class="btn" type="submit"><x-icon name="save"/>Save</button></div>@endif
  </form>
</section>
@endif
@endsection
@push('scripts')<script src="{{ \App\Support\Assets::url('js/playlist.js') }}" defer></script>@endpush
