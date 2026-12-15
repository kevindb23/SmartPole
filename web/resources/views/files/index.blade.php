@extends('layouts.app')
@section('title', 'Files')
@php
  $trail = [['Files', $breadcrumbs->isEmpty() ? null : route('files.index')]];
  foreach ($breadcrumbs as $i => $c) { $trail[] = [$c->name, $i === count($breadcrumbs) - 1 ? null : route('files.index', ['folder' => $c->id])]; }
@endphp
@section('content')
@php
  $fs = fn($b) => \Illuminate\Support\Number::fileSize((int)$b, 1);
  $manage = auth()->user()->hasPermission('files.manage');
  $used = $usage['used'] ?? 0; $quota = max(1, $usage['quota'] ?? 1);
  $pct = min(100, round($used / $quota * 100));
  $exts = collect($allowed)->flatten()->values()->all();
  $fid = $folder?->id;
  $dur = fn($s) => $s ? sprintf('%d:%02d', intdiv((int)$s, 60), ((int)$s) % 60) : '';
@endphp
<div class="page-head">
  <div>
    <h1>Files</h1>
  </div>
  <div class="page-head-side">
    <button type="button" class="btn secondary" data-open="dlg-queue" aria-haspopup="dialog"><x-icon name="list"/>Encoding queue</button>
    <div class="quota">
      <div class="num">{{ $fs($used) }} of {{ $fs($quota) }} used</div>
      <div class="bar {{ $pct >= 90 ? 'bad' : ($pct >= 75 ? 'warn' : '') }}" role="progressbar" aria-valuenow="{{ $pct }}" aria-valuemin="0" aria-valuemax="100" aria-label="Storage quota"><span style="width:{{ $pct }}%"></span></div>
    </div>
  </div>
</div>

<section class="panel flush" @if($encoding) data-reload-while-encoding @endif>
  <div class="toolbar">
    @if($manage)
      <button type="button" class="btn" data-open="dlg-upload"><x-icon name="upload"/>Upload files</button>
      <button type="button" class="btn secondary" data-open="dlg-folder"><x-icon name="folder-plus"/>New folder</button>
      <button type="submit" form="bulk-form" class="btn danger outline" id="bulk-delete" disabled><x-icon name="trash"/>Delete selected</button>
    @endif
    <span class="spacer"></span>
    <form method="GET" action="{{ route('files.index') }}" role="search" class="actions">
      @if($fid)<input type="hidden" name="folder" value="{{ $fid }}">@endif
      <label for="q" class="sr-only">Search files</label>
      <input id="q" type="search" name="q" value="{{ $q }}" placeholder="Search by name">
      <button type="submit" class="btn"><x-icon name="search"/>Search</button>
      @if($q)<a href="{{ route('files.index', $fid ? ['folder' => $fid] : []) }}">Clear</a>@endif
    </form>
  </div>

  <form id="bulk-form" method="POST" action="{{ route('files.destroy-many') }}" data-confirm="Delete the selected items? Folders are deleted with everything inside them, and files are removed from any playlists that use them.">
    @csrf @method('DELETE')
    @if($fid)<input type="hidden" name="folder" value="{{ $fid }}">@endif
  </form>

  @if($folders->isEmpty() && $files->isEmpty())
    @include('partials.empty', ['text' => $q ? 'No files match your search.' : 'This folder is empty.'])
  @else
  <div class="table-wrap"><table data-bulk-table>
    <thead><tr>
      @if($manage)<th class="check-col"><input type="checkbox" data-select-all aria-label="Select all"></th>@endif
      <th>Name</th><th>Type</th><th>Player copy</th><th class="num">Size</th><th class="num">Length</th><th class="num">In playlists</th><th class="num">Devices</th><th></th></tr></thead>
    <tbody>
    @foreach($folders as $f)
      <tr>
        @if($manage)<td class="check-col"><input type="checkbox" name="folder_ids[]" value="{{ $f->id }}" form="bulk-form" data-row-check aria-label="Select folder {{ $f->name }}"></td>@endif
        <td><div class="name-cell"><span class="thumb ph">Dir</span><a href="{{ route('files.index', ['folder' => $f->id]) }}">{{ $f->name }}</a></div></td>
        <td>Folder</td><td class="num muted">{{ $f->files_count }} files</td><td></td><td></td><td></td>
        <td class="actions-col">@if($manage)<button type="button" class="btn secondary small" data-rename data-kind="folder" data-action="{{ route('files.folders.update', $f) }}" data-name="{{ $f->name }}"><x-icon name="pencil"/>Rename</button>@endif</td>
      </tr>
    @endforeach
    @foreach($files as $file)
      <tr>
        @if($manage)<td class="check-col"><input type="checkbox" name="ids[]" value="{{ $file->id }}" form="bulk-form" data-row-check aria-label="Select {{ $file->name }}"></td>@endif
        <td><div class="name-cell">
          @if($file->kind === 'image')<img class="thumb" src="{{ route('files.preview', $file) }}" alt="" loading="lazy">@else<span class="thumb ph">{{ $file->extension }}</span>@endif
          <span>{{ $file->name }}</span></div></td>
        <td>{{ ucfirst($file->kind) }}</td>
        <td>
          @if($file->kind === 'video')
            @switch($file->playback_status)
              @case('ready')
                <x-badge status="successful" label="Ready" title="Encoded for players: MP4, H.264 Baseline or Main, 30 fps, AAC audio. Screens receive this copy."/>
                @break
              @case('failed')
                <x-badge status="failed" label="Failed" title="{{ $file->playback_error ?: 'Encoding failed. The original is kept.' }}"/>
                @break
              @case('processing')
                <x-badge status="pending" label="Encoding" title="Encoding for players in the background. Screens get the file when it is ready."/>
                @break
              @default
                <x-badge status="pending" label="Waiting" title="Queued for encoding. This needs the queue worker to be running (see the README)."/>
            @endswitch
            <div class="muted">{{ $file->playback_height ? 'Copy '.$file->playback_height.'p'.($file->playback_legacy_level ? ' (old boxes)' : '') : 'No copy yet' }}</div>
          @else
            <span class="muted">Not needed</span>
          @endif
        </td>
        <td class="num">{{ $fs($file->size) }}</td>
        <td class="num">{{ $dur($file->duration_sec) }}</td>
        <td class="num">{{ $file->playlists_used }}</td>
        <td class="num">{{ $file->devices_count }}</td>
        <td class="actions-col">
          <a class="btn secondary small" href="{{ route('files.download', $file) }}"><x-icon name="download"/>Download</a>
          @if($manage && $file->kind === 'video' && in_array($file->playback_status, [\App\Models\MediaFile::PENDING, \App\Models\MediaFile::FAILED], true))
            <form method="POST" action="{{ route('files.encode', $file) }}" style="display:inline;margin:0">@csrf<button type="submit" class="btn secondary small"><x-icon name="refresh"/>Encode</button></form>
          @endif
          @if($manage && $file->kind === 'video')<button type="button" class="btn secondary small" data-resolution data-action="{{ route('files.resolution', $file) }}" data-name="{{ $file->name }}" data-current="{{ $file->player_max_height ?: config('signage.video_default_height', 1080) }}" data-legacy="{{ $file->player_legacy_level ? 1 : 0 }}"><x-icon name="refresh"/>Resolution</button>@endif
          @if($manage)<button type="button" class="btn secondary small" data-rename data-kind="file" data-action="{{ route('files.update', $file) }}" data-name="{{ $file->name }}" data-folder="{{ $file->folder_id }}"><x-icon name="pencil"/>Rename or move</button>@endif
        </td>
      </tr>
    @endforeach
    </tbody></table></div>
  @endif
</section>

<dialog id="dlg-queue" class="wide" data-queue-url="{{ route('files.queue') }}">
  <div class="dlg-head"><h2>Encoding queue</h2></div>
  <div class="dlg-body">
    <p id="queue-summary" class="queue-summary" role="status" aria-live="polite">Loading the queue...</p>
    <p id="queue-warning" class="queue-warning hidden" role="alert"></p>
    <p class="queue-note">Videos are encoded for players in the background. Items stay Waiting if the queue worker is not running (see the README).</p>
    <div id="queue-empty" class="empty hidden">Nothing is waiting for encoding.</div>
    <div class="table-wrap hidden" id="queue-wrap"><table class="queue-list">
      <thead><tr><th>Name</th><th>Folder</th><th>Status</th><th>Detail</th><th></th></tr></thead>
      <tbody id="queue-rows"></tbody></table></div>
  </div>
  <div class="dlg-foot"><button type="button" class="btn secondary" data-close><x-icon name="x"/>Close</button></div>
</dialog>

@if($manage)
<dialog id="dlg-folder">
  <form method="POST" action="{{ route('files.folders.store') }}">
    @csrf
    <input type="hidden" name="parent_id" value="{{ $fid }}">
    <div class="dlg-head"><h2>New folder</h2></div>
    <div class="dlg-body"><div class="field"><label for="nf-name">Folder name</label><input id="nf-name" type="text" name="name" required maxlength="120"></div></div>
    <div class="dlg-foot"><button type="button" class="btn secondary" data-close><x-icon name="x"/>Cancel</button><button type="submit" class="btn"><x-icon name="plus"/>Create folder</button></div>
  </form>
</dialog>

<dialog id="dlg-rename">
  <form method="POST" action="" id="rename-form">
    @csrf @method('PUT')
    <div class="dlg-head"><h2 id="rename-title">Rename</h2></div>
    <div class="dlg-body">
      <div class="field"><label for="rn-name">Name</label><input id="rn-name" type="text" name="name" required maxlength="190"></div>
      <div class="field" id="rn-move"><label for="rn-folder">Folder</label>
        <select id="rn-folder" name="folder_id">
          <option value="">All files (top level)</option>
          @foreach($allFolders as $af)
            @php($afId = is_array($af) ? ($af['id'] ?? $af[0]) : $af->id)
            @php($afName = is_array($af) ? ($af['name'] ?? $af[1]) : $af->name)
            <option value="{{ $afId }}">{{ $afName }}</option>
          @endforeach
        </select></div>
    </div>
    <div class="dlg-foot"><button type="button" class="btn secondary" data-close><x-icon name="x"/>Cancel</button><button type="submit" class="btn"><x-icon name="save"/>Save</button></div>
  </form>
</dialog>

<dialog id="dlg-resolution">
  <form method="POST" action="" id="resolution-form">
    @csrf
    <div class="dlg-head"><h2>Resolution</h2></div>
    <div class="dlg-body">
      <p id="res-name" class="res-name"></p>
      <fieldset class="res-choices">
        <legend>Player copy resolution</legend>
        @foreach(\App\Models\MediaFile::RESOLUTIONS as $px => $label)
          <label class="res-choice"><input type="radio" name="resolution" value="{{ $px }}"> {{ $label }}</label>
        @endforeach
      </fieldset>
      <label class="res-choice"><input type="checkbox" name="legacy" value="1" id="res-legacy"> Old boxes (compatibility)</label>
      <p class="res-note">Old boxes uses H.264 level 2.1, the highest level the old Android 4.4 decoders accept. For sizes above 360p this is not the standard level, so it may stutter on weak boxes or be refused. Use it only for screens that show a frozen picture otherwise.</p>
      <p class="res-note">Saving encodes the video again in the background. Screens keep the current copy until the new one is ready.</p>
    </div>
    <div class="dlg-foot"><button type="button" class="btn secondary" data-close><x-icon name="x"/>Cancel</button><button type="submit" class="btn"><x-icon name="save"/>Save</button></div>
  </form>
</dialog>

<dialog id="dlg-upload" class="wide" data-upload-url="{{ route('files.upload') }}" data-folder-id="{{ $fid }}" data-exts='@json($exts)' data-max-bytes="2147483648">
  <div class="dlg-head"><h2>Upload files</h2></div>
  <div class="dlg-body">
    <p class="muted">Allowed: {{ implode(', ', $exts) }}. Maximum 2 GB per file. Nothing is sent until you press Upload.</p>
    <div class="actions" style="margin-bottom:16px">
      <input type="file" id="up-input" multiple class="sr-only" accept="{{ '.'.implode(',.', $exts) }}">
      <label for="up-input" class="btn secondary" style="margin:0;font-weight:400"><x-icon name="plus"/>Add files</label>
    </div>
    <div id="up-empty" class="empty">No files added yet.</div>
    <div class="table-wrap hidden" id="up-wrap"><table>
      <thead><tr><th>Name</th><th class="num">Size</th><th>Status</th><th></th></tr></thead>
      <tbody id="up-rows"></tbody></table></div>
  </div>
  <div class="dlg-foot"><button type="button" class="btn secondary" id="up-close"><x-icon name="x"/>Close</button><button type="button" class="btn" id="up-all" disabled><x-icon name="upload"/>Upload all</button></div>
</dialog>
@endif
@endsection
@push('scripts')<script src="{{ \App\Support\Assets::url('js/files.js') }}" defer></script>@endpush
