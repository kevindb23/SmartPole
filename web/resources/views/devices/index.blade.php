@extends('layouts.app')
@section('title', 'Devices')
@section('content')
@php
  $manage = auth()->user()->hasPermission('devices.manage');
  $fs = fn($b) => \Illuminate\Support\Number::fileSize((int)$b, 1);
  $tabs = ['devices' => 'Devices', 'settings' => 'Settings'];
  $atLimit = $deviceCount >= $deviceLimit;
@endphp
<div class="page-head">
  <div><h1>Devices</h1><p class="muted num">{{ $deviceCount }} of {{ $deviceLimit }} devices activated.</p></div>
  @if($manage)<button type="button" class="btn" data-open="dlg-activate" @disabled($atLimit)><x-icon name="power"/>Activate device</button>@endif
</div>
@if($atLimit)<div class="alert warning">The device limit has been reached. Deactivate a device to add another.</div>@endif
@include('partials.tabs', ['tabs' => $tabs, 'current' => $tab])

@if($tab === 'devices')
<section class="panel flush" id="devices-panel" data-poll-url="{{ route('devices.poll') }}">
  @if($manage && !$devices->isEmpty())
  <div class="toolbar"><button type="submit" form="bulk-form" class="btn danger outline" id="bulk-delete" disabled><x-icon name="trash"/>Delete selected</button> <span class="muted" data-bulk-count aria-live="polite">None selected</span></div>
  <form id="bulk-form" method="POST" action="{{ route('devices.destroy-many') }}" data-confirm="Delete the selected devices? They are removed from their broadcasts and the players go back to showing a pairing code." data-confirm-list>@csrf @method('DELETE')</form>
  @endif
  @if($devices->isEmpty())
    @include('partials.empty', ['text' => 'No devices yet. Open the player app on a screen to get a 6-digit code, then choose Activate device.'])
  @else
  <div class="table-wrap"><table id="devices-table"@if($manage) data-bulk-table @endif>
    <thead><tr>@if($manage)<th class="check-col"><input type="checkbox" data-select-all aria-label="Select all"></th>@endif<th>Name</th><th>Status</th><th>State</th><th>Now playing</th><th class="num">Download</th><th class="num">Free storage</th><th>Broadcast</th><th>Last seen</th>@if($manage)<th class="actions-col"></th>@endif</tr></thead>
    <tbody>
    @foreach($devices as $d)
      @php($bc = $d->broadcast->first())
      <tr data-device-id="{{ $d->id }}">
        @if($manage)<td class="check-col"><input type="checkbox" name="ids[]" value="{{ $d->id }}" form="bulk-form" data-row-check data-name="{{ $d->name }}" aria-label="Select {{ $d->name }}"></td>@endif
        <td><a href="{{ route('devices.show', $d) }}">{{ $d->name }}</a></td>
        <td data-field="online">@include('partials.badge', ['state' => $d->isOnline() ? 'online' : 'offline'])</td>
        <td data-field="state">{{ $d->state ? ucfirst($d->state) : '' }}</td>
        <td data-field="now_playing">{{ $d->now_playing }}</td>
        <td class="num" data-field="download_percent">{{ $d->download_percent !== null ? $d->download_percent.'%' : '' }}</td>
        <td class="num" data-field="storage_free_bytes">{{ $d->storage_free_bytes !== null ? $fs($d->storage_free_bytes) : '' }}</td>
        <td>@if($bc)<a href="{{ route('broadcasts.show', $bc) }}">{{ $bc->name }}</a>@else<span class="muted">None</span>@endif</td>
        <td data-field="last_seen_human">{{ $d->last_seen_at?->diffForHumans() ?? 'Never' }}</td>
        @if($manage)<td class="actions-col"><form method="POST" action="{{ route('devices.destroy', $d) }}" class="inline" data-confirm="Delete device {{ $d->name }}? It is removed from its broadcast and the player goes back to showing a pairing code.">@csrf @method('DELETE')<button type="submit" class="btn danger small"><x-icon name="trash"/>Delete</button></form></td>@endif
      </tr>
    @endforeach
    </tbody></table></div>
  @endif
</section>

@else
<section class="panel narrow">
  <h2>Default settings for all devices</h2>
  <p class="muted">Applies these settings to every activated device.</p>
  <form method="POST" action="{{ route('devices.settings.all') }}" data-confirm="Apply these settings to all devices?">
    @csrf @method('PUT')
    <fieldset @disabled(!$manage)>@include('partials.device-settings', ['settings' => $defaults, 'prefix' => 'all'])</fieldset>
    @if($manage)<div class="form-actions"><button class="btn" type="submit"><x-icon name="check"/>Apply to all devices</button></div>@endif
  </form>
</section>
@endif

@if($manage)
<dialog id="dlg-activate" data-activate-url="{{ route('devices.activate') }}" data-check-url="{{ route('devices.activate.check') }}">
  <form id="activate-form" method="POST" action="{{ route('devices.activate') }}" novalidate>
    <div class="dlg-head"><h2>Activate device</h2></div>
    <div class="dlg-body">
      <p class="muted">Enter the 6-digit code shown on the screen of the device.</p>
      <div class="field"><label for="ac-duid">Code</label><input id="ac-duid" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="off" required></div>
      <div class="field"><label for="ac-name">Device name</label><input id="ac-name" type="text" maxlength="120" required></div>
      <div id="ac-status" class="status-line hidden" role="status" aria-live="polite"></div>
    </div>
    <div class="dlg-foot"><button type="button" class="btn secondary" id="ac-cancel"><x-icon name="x"/>Close</button><button type="submit" class="btn" id="ac-submit"><x-icon name="power"/>Activate</button></div>
  </form>
</dialog>
@endif
@endsection
@push('scripts')<script src="{{ \App\Support\Assets::url('js/devices.js') }}" defer></script>@endpush
