@extends('layouts.app')
@section('title', $broadcast->name)
@php
  $trail = [['Broadcasts', route('broadcasts.index')], [$broadcast->name, null]];
@endphp
@section('content')
@php
  $manage = auth()->user()->hasPermission('broadcasts.manage');
  $tz = auth()->user()->timezone;
  $fdt = fn($d) => $d ? $d->timezone($tz)->format('Y-m-d H:i:s') : '';
  $tabs = ['status' => 'Status', 'content' => 'Content', 'properties' => 'Properties', 'devices' => 'Devices', 'history' => 'History'];
  $assigned = collect($assignedIds);
  $mine = $devices->whereIn('id', $assigned->all());
  $onlineCount = $mine->filter(fn($d) => $d->isOnline())->count();
  $playing = $broadcast->status === 'playing';
@endphp
<div class="page-head"><h1>{{ $broadcast->name }} <x-badge :status="$broadcast->status"/></h1></div>
@include('partials.tabs', ['tabs' => $tabs, 'current' => $tab])

@if($tab === 'status')
<div class="grid cols-4" style="margin-bottom:16px">
  <div class="stat"><div class="label">Status</div><div class="value">{{ ucfirst($broadcast->status) }}</div><div class="sub num">Version {{ $broadcast->version }}</div></div>
  <div class="stat"><div class="label">Devices</div><div class="value">{{ $mine->count() }}</div><div class="sub">assigned</div></div>
  <div class="stat"><div class="label">Online</div><div class="value">{{ $onlineCount }}</div><div class="sub">{{ $mine->count() - $onlineCount }} offline</div></div>
  <div class="stat"><div class="label">Playing now</div><div class="value">{{ $mine->filter(fn($d) => $d->isOnline() && $d->state === 'playing')->count() }}</div><div class="sub">devices reporting playing</div></div>
</div>
@if($manage)
<section class="panel">
  <h2>Controls</h2>
  <div class="actions">
    <form method="POST" action="{{ route('broadcasts.play', $broadcast) }}">@csrf<button class="btn" type="submit" @disabled($playing)><x-icon name="play"/>Play</button></form>
    <form method="POST" action="{{ route('broadcasts.stop', $broadcast) }}">@csrf<button class="btn secondary" type="submit" @disabled(!$playing)><x-icon name="stop"/>Stop</button></form>
    <form method="POST" action="{{ route('broadcasts.push', $broadcast) }}">@csrf<button class="btn secondary" type="submit" @disabled(!$playing)><x-icon name="refresh"/>Update on devices</button></form>
  </div>
  @if($mine->isEmpty())<p class="alert warning" style="margin-top:16px">No devices are assigned. Add devices on the Devices tab.</p>@endif
</section>
@endif
<section class="panel flush">
  <div class="panel-head"><h2>Devices</h2></div>
  @if($mine->isEmpty())@include('partials.empty', ['text' => 'No devices assigned.'])@else
  <div class="table-wrap"><table>
    <thead><tr><th>Name</th><th>Status</th><th>State</th><th>Now playing</th><th class="num">Content version</th></tr></thead>
    <tbody>@foreach($mine as $d)
      <tr><td><a href="{{ route('devices.show', $d) }}">{{ $d->name }}</a></td><td><x-badge :status="$d->isOnline() ? 'online' : 'offline'"/></td><td>{{ ucfirst((string)$d->state) }}</td><td>{{ $d->now_playing }}</td>
        <td class="num">{{ $d->applied_version }}@if($playing && (string)$d->applied_version !== (string)$broadcast->version) <x-badge status="Pending"/>@endif</td></tr>
    @endforeach</tbody></table></div>@endif
</section>

@elseif($tab === 'content')
@include('broadcasts._layout-editor')
@include('broadcasts._media-editor')
<section class="panel">
  <h2>Preset layouts</h2>
  <form method="POST" id="layout-form" action="{{ route('broadcasts.layout', $broadcast) }}">
    @csrf @method('PUT')
    <fieldset style="border:0;padding:0" @disabled(!$manage)>
    <div class="layouts">
      @foreach($layouts as $key => $l)
        <label class="layout-opt"><input type="radio" name="layout" value="{{ $key }}" @checked($broadcast->layout === $key)>
          @include('partials.layout-diagram', ['rects' => $l['zones']])<span class="cap">{{ $l['name'] }}</span></label>
      @endforeach
    </div>
    </fieldset>
    @if($manage)<div class="form-actions"><button class="btn" type="submit"><x-icon name="save"/>Save layout</button></div>@endif
  </form>
</section>

<section class="panel">
  <h2>Playlists in each zone</h2>
  
  <form method="POST" action="{{ route('broadcasts.zones', $broadcast) }}" id="zones-form">
    @csrf @method('PUT')
    <input type="hidden" name="zone_count" value="{{ count($zones) }}">
    @foreach($zones as $zi => $z)
    <div class="zone-box">
      <div style="display:flex;gap:16px;align-items:flex-start;flex-wrap:wrap">
        <div style="width:120px">@include('partials.layout-diagram', ['rects' => collect($zones)->pluck('rect')->all()])</div>
        <h3 style="margin:0">Zone {{ $zi + 1 }}@if($zi === 0) (main)@endif</h3>
      </div>
      <div class="zone-grid" style="margin-top:16px">
        @foreach(['loopback' => ['Loopback playlists', 'zones', $loopbackPlaylists], 'advertising' => ['Advertising playlists', 'zones', $advertisingPlaylists]] as $kind => [$heading, $field, $options])
        <div data-picker data-field="{{ $field }}[{{ $zi }}][]">
          <label>{{ $heading }}</label>
          <ul class="picked" data-picked>
            @foreach($z[$kind] as $p)
              <li data-id="{{ $p->id }}"><span>{{ $p->name }}</span>@if($manage)<button type="button" class="btn danger small" data-remove><x-icon name="trash"/>Remove</button>@endif<input type="hidden" name="{{ $field }}[{{ $zi }}][]" value="{{ $p->id }}"></li>
            @endforeach
          </ul>
          @if($manage)
          <div class="pick-add">
            <select data-select aria-label="Add {{ strtolower($heading) }} to zone {{ $zi + 1 }}"><option value="">Choose a playlist</option>
              @foreach($options as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select>
            <button type="button" class="btn secondary" data-add><x-icon name="plus"/>Add</button>
          </div>
          @endif
        </div>
        @endforeach
      </div>
    </div>
    @endforeach
    @if($manage)<div class="form-actions"><button class="btn" type="submit"><x-icon name="save"/>Save zones</button></div>@endif
  </form>
</section>

@elseif($tab === 'properties')
<section class="panel">
  <h2>Properties</h2>
  <form method="POST" action="{{ route('broadcasts.update', $broadcast) }}">
    @csrf @method('PUT')
    <fieldset style="border:0;padding:0" @disabled(!$manage)>
    <div class="form-row">
      <div class="field"><label for="b-name">Name</label><input id="b-name" type="text" name="name" value="{{ old('name', $broadcast->name) }}" required maxlength="120"></div>
      <div class="field"><label for="b-tz">Time zone</label><select id="b-tz" name="timezone">@foreach($timezones as $t)<option value="{{ $t }}" @selected(old('timezone', $broadcast->timezone ?: $tz) === $t)>{{ $t }}</option>@endforeach</select></div>
    </div>
    <div class="field"><label for="b-desc">Description</label><textarea id="b-desc" name="description" maxlength="1000">{{ old('description', $broadcast->description) }}</textarea></div>
    <h3>Schedule</h3>
    @include('partials.schedule', ['item' => $broadcast])
    </fieldset>
    @if($manage)<div class="form-actions"><button class="btn" type="submit"><x-icon name="save"/>Save</button></div>@endif
  </form>
</section>
@if($manage)
<section class="panel">
  <h2>Delete broadcast</h2>
  <p class="muted">@if($playing)This broadcast is playing. Devices are told to stop first.@else Removes the broadcast. Playlists and devices are kept.@endif</p>
  @include('partials.delete-form', ['action' => route('broadcasts.destroy', $broadcast), 'label' => 'Delete broadcast', 'confirm' => 'Delete this broadcast?'.($playing ? ' It is playing and will be stopped on its devices.' : ''), 'class' => 'btn danger'])
</section>
@endif

@elseif($tab === 'devices')
<section class="panel flush">
  <form method="POST" action="{{ route('broadcasts.devices', $broadcast) }}">
    @csrf @method('PUT')
    <input type="hidden" name="device_ids_present" value="1">
    @if($devices->isEmpty())@include('partials.empty', ['text' => 'No activated devices. Activate a device first.'])@else
    <div class="table-wrap"><table data-bulk-table>
      <thead><tr><th class="check-col">@if($manage)<input type="checkbox" data-select-all aria-label="Select all available devices">@endif</th><th>Name</th><th>Status</th><th>Availability</th></tr></thead>
      <tbody>@foreach($devices as $d)
        @php($busy = in_array($d->id, $busyIds))
        <tr>
          <td class="check-col"><input type="checkbox" name="device_ids[]" value="{{ $d->id }}" id="dev-{{ $d->id }}" data-row-check @checked($assigned->contains($d->id)) @disabled($busy || !$manage)></td>
          <td><label for="dev-{{ $d->id }}" style="font-weight:400;margin:0">{{ $d->name }}</label></td>
          <td><x-badge :status="$d->isOnline() ? 'online' : 'offline'"/></td>
          <td>@if($busy)<x-badge status="In another broadcast"/>@elseif($assigned->contains($d->id))In this broadcast@else Available @endif</td>
        </tr>
      @endforeach</tbody></table></div>@endif
    @if($manage && $devices->isNotEmpty())<div class="sticky-bar"><button class="btn" type="submit"><x-icon name="save"/>Save devices</button></div>@endif
  </form>
</section>

@else
<section class="panel flush">
  <div class="panel-head"><h2>Task history</h2></div>
  @if($tasks->isEmpty())@include('partials.empty', ['text' => 'No tasks yet. Tasks are created when you play, stop or update this broadcast.'])@else
  <div class="table-wrap"><table>
    <thead><tr><th>Time</th><th>Device</th><th>Action</th><th>Status</th><th class="num">Version</th><th>Message</th></tr></thead>
    <tbody>@foreach($tasks as $t)
      <tr><td class="nowrap">{{ $fdt($t->created_at) }}</td><td>{{ $t->device->name ?? 'Removed device' }}</td><td>{{ ucfirst($t->action) }}</td><td><x-badge :status="$t->status"/></td><td class="num">{{ $t->version }}</td><td>{{ $t->message }}</td></tr>
    @endforeach</tbody></table></div>@endif
</section>
@endif
@endsection
@push('scripts')<script src="{{ \App\Support\Assets::url('js/broadcasts.js') }}" defer></script>
@if($tab === 'content')<script src="{{ \App\Support\Assets::url('js/layout-math.js') }}" defer></script><script src="{{ \App\Support\Assets::url('js/layout-editor.js') }}" defer></script><script src="{{ \App\Support\Assets::url('js/clip-math.js') }}" defer></script><script src="{{ \App\Support\Assets::url('js/media-editor.js') }}" defer></script>@endif
@endpush
