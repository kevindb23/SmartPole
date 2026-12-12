@extends('layouts.app')
@section('title', 'Add tracks')
@section('content')
<div class="crumbs"><a href="{{ route('playlists.index', $playlist->kind) }}">{{ ucfirst($playlist->kind) }} playlists</a> / <a href="{{ route('playlists.show', [$playlist, 'tab' => 'content']) }}">{{ $playlist->name }}</a> / Add tracks</div>
<div class="page-head"><h1>Add tracks</h1></div>

<div id="stage" data-picker-url="{{ route('files.picker') }}"
     data-apps='@json($apps->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'type' => $a->type])->values())'>
  <section class="panel">
    <div class="field narrow"><label for="source">Source</label>
      <select id="source">
        <option value="cloud">Cloud drive</option>
        <option value="external">External source</option>
        <option value="widget">Widget</option>
      </select></div>

    <div id="src-cloud" data-source-panel>
      <p class="muted">Pick files you have already uploaded.</p>
      <button type="button" class="btn secondary" id="open-picker"><x-icon name="folder"/>Choose files</button>
    </div>

    <div id="src-external" data-source-panel class="hidden">
      <div class="form-row">
        <div class="field"><label for="ex-name">Name</label><input id="ex-name" type="text" maxlength="190"></div>
        <div class="field"><label for="ex-url">URL</label><input id="ex-url" type="url" placeholder="https://"></div>
        <div class="field"><label for="ex-type">Type</label>
          <select id="ex-type">@foreach($urlTypes as $ut)<option value="{{ $ut }}">{{ ucfirst($ut) }}</option>@endforeach</select></div>
        <div class="field"><label for="ex-dur">Length (seconds)</label><input id="ex-dur" type="number" min="1"><div class="hint">Required for picture, web and YouTube.</div></div>
      </div>
      <button type="button" class="btn secondary" id="ex-add"><x-icon name="plus"/>Add to list</button>
      <div class="err" id="ex-err" role="alert"></div>
    </div>

    <div id="src-widget" data-source-panel class="hidden">
      @if($apps->isEmpty())
        <p class="muted">You have no apps yet. <a href="{{ route('apps.index') }}">Create one</a> first.</p>
      @else
      <div class="form-row">
        <div class="field"><label for="wd-app">Widget</label>
          <select id="wd-app">@foreach($apps as $a)<option value="{{ $a->id }}">{{ $a->name }} ({{ $types[$a->type] ?? $a->type }})</option>@endforeach</select></div>
        <div class="field"><label for="wd-dur">Length (seconds)</label><input id="wd-dur" type="number" min="1" value="30"></div>
      </div>
      <button type="button" class="btn secondary" id="wd-add"><x-icon name="plus"/>Add to list</button>
      <div class="err" id="wd-err" role="alert"></div>
      @endif
    </div>
  </section>

  <form method="POST" action="{{ route('tracks.store', $playlist) }}" id="stage-form">
    @csrf
    <section class="panel flush">
      <div class="panel-head"><h2>Tracks to add</h2><span class="muted" id="stage-count">0 tracks</span></div>
      <div id="stage-empty" class="empty">Nothing added yet. Choose a source above.</div>
      <div class="table-wrap hidden" id="stage-wrap"><table>
        <thead><tr><th>Name</th><th>Source</th><th>Length (seconds)</th><th></th></tr></thead>
        <tbody id="stage-rows"></tbody></table></div>
    </section>
    <div class="err" id="stage-err" role="alert"></div>
    <div class="form-actions">
      <button type="submit" name="position" value="end" class="btn" data-commit disabled><x-icon name="plus"/>Add to end</button>
      <button type="submit" name="position" value="top" class="btn secondary" data-commit disabled><x-icon name="plus"/>Add to top</button>
      <a class="btn secondary" href="{{ route('playlists.show', [$playlist, 'tab' => 'content']) }}"><x-icon name="x"/>Cancel</a>
    </div>
  </form>
</div>

<dialog id="dlg-picker" class="wide">
  <div class="dlg-head"><h2>Cloud drive</h2></div>
  <div class="dlg-body">
    <nav class="crumbs" id="pk-crumbs" aria-label="Folder path"></nav>
    <div class="err" id="pk-err" role="alert"></div>
    <div class="table-wrap"><table>
      <thead><tr><th class="check-col"></th><th>Name</th><th>Type</th><th class="num">Size</th></tr></thead>
      <tbody id="pk-rows"></tbody></table></div>
    <p class="muted" id="pk-selcount"></p>
  </div>
  <div class="dlg-foot"><button type="button" class="btn secondary" id="pk-cancel"><x-icon name="x"/>Cancel</button><button type="button" class="btn" id="pk-select"><x-icon name="check"/>Select</button></div>
</dialog>
@endsection
@push('scripts')<script src="{{ \App\Support\Assets::url('js/tracks.js') }}" defer></script>@endpush
