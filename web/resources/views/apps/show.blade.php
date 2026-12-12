@extends('layouts.app')
@section('title', $app->name)
@section('content')
@php($manage = auth()->user()->hasPermission('playlists.manage'))
<div class="crumbs"><a href="{{ route('apps.index') }}">Apps</a> / {{ $app->name }}</div>
<div class="page-head"><h1>{{ $app->name }}</h1>
  @if($manage)<div class="actions">
    <button type="button" class="btn secondary" data-open="dlg-pl"><x-icon name="plus"/>Create playlist with this app</button>
    @include('partials.delete-form', ['action' => route('apps.destroy', $app), 'label' => 'Delete app', 'confirm' => 'Delete this app? Tracks that use it are removed.'])
  </div>@endif</div>
<section class="panel">
  <form method="POST" action="{{ route('apps.update', $app) }}" data-app-form>
    @csrf @method('PUT')
    <div class="form-row">
      <div class="field"><label for="a-name">Name</label><input id="a-name" type="text" name="name" value="{{ old('name', $app->name) }}" required maxlength="120" @disabled(!$manage)></div>
      <div class="field"><label for="a-type">Type</label><select id="a-type" name="type" data-type-select @disabled(!$manage)>@foreach($types as $k => $v)<option value="{{ $k }}" @selected(old('type', $app->type) === $k)>{{ $v }}</option>@endforeach</select></div>
    </div>
    <fieldset style="border:0;padding:0" @disabled(!$manage)>
      @include('partials.app-config', ['types' => $types, 'selected' => old('type', $app->type), 'config' => $app->config ?? [], 'prefix' => 'a'])
    </fieldset>
    @if($manage)<div class="form-actions"><button class="btn" type="submit"><x-icon name="save"/>Save</button></div>@endif
  </form>
</section>
@if($manage)
<dialog id="dlg-pl">
  <form method="POST" action="{{ route('apps.playlist', $app) }}">
    @csrf
    <div class="dlg-head"><h2>Create playlist</h2></div>
    <div class="dlg-body">
      <p class="muted">Creates a loopback playlist containing this app.</p>
      <div class="field"><label for="ap-name">Playlist name</label><input id="ap-name" type="text" name="name" value="{{ $app->name }}" required maxlength="120"></div>
      <div class="field"><label for="ap-dur">Length (seconds)</label><input id="ap-dur" type="number" min="1" name="duration_sec" value="30"></div>
    </div>
    <div class="dlg-foot"><button type="button" class="btn secondary" data-close><x-icon name="x"/>Cancel</button><button type="submit" class="btn"><x-icon name="plus"/>Create playlist</button></div>
  </form>
</dialog>
@endif
@endsection
@push('scripts')<script src="{{ \App\Support\Assets::url('js/apps.js') }}" defer></script>@endpush
