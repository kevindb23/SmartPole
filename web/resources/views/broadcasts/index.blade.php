@extends('layouts.app')
@section('title', 'Broadcasts')
@section('content')
@php
  $manage = auth()->user()->hasPermission('broadcasts.manage');
  $layouts = config('signage.layouts');
@endphp
<div class="page-head">
  <div><h1>Broadcasts</h1><p class="muted">A broadcast chooses a screen layout, the playlists in each zone, and the devices that play them.</p></div>
  @if($manage)<div class="actions">
    <form method="POST" action="{{ route('broadcasts.update-all') }}" data-confirm="Send the latest content to devices for every playing broadcast?">@csrf<button class="btn secondary" type="submit"><x-icon name="refresh"/>Update all on devices</button></form>
    <button type="button" class="btn" data-open="dlg-new"><x-icon name="plus"/>New broadcast</button></div>@endif
</div>
<section class="panel flush">
  @if($manage)
  <div class="toolbar"><button type="submit" form="bulk-form" class="btn danger outline" id="bulk-delete" disabled><x-icon name="trash"/>Delete selected</button></div>
  <form id="bulk-form" method="POST" action="{{ route('broadcasts.destroy-many') }}" data-confirm="Delete the selected broadcasts? Playing broadcasts are stopped on their devices first.">@csrf @method('DELETE')</form>
  @endif
  @if($broadcasts->isEmpty())
    @include('partials.empty', ['text' => 'No broadcasts yet.'])
  @else
  <div class="table-wrap"><table data-bulk-table>
    <thead><tr>@if($manage)<th class="check-col"><input type="checkbox" data-select-all aria-label="Select all"></th>@endif<th>Name</th><th>Status</th><th>Layout</th><th class="num">Devices</th><th class="num">Online</th><th class="num">Version</th></tr></thead>
    <tbody>
    @foreach($broadcasts as $b)
      <tr>
        @if($manage)<td class="check-col"><input type="checkbox" name="ids[]" value="{{ $b->id }}" form="bulk-form" data-row-check aria-label="Select {{ $b->name }}"></td>@endif
        <td><a href="{{ route('broadcasts.show', $b) }}">{{ $b->name }}</a></td>
        <td>@include('partials.badge', ['state' => $b->status])</td>
        <td>{{ $layouts[$b->layout]['name'] ?? $b->layout }}</td>
        <td class="num">{{ $b->devices_count }}</td>
        <td class="num">{{ $b->devices_online_count }}</td>
        <td class="num">{{ $b->version }}</td>
      </tr>
    @endforeach
    </tbody></table></div>
  @endif
</section>
@if($manage)
<dialog id="dlg-new">
  <form method="POST" action="{{ route('broadcasts.store') }}">
    @csrf
    <div class="dlg-head"><h2>New broadcast</h2></div>
    <div class="dlg-body">
      <div class="field"><label for="nb-name">Name</label><input id="nb-name" type="text" name="name" required maxlength="120"></div>
      <div class="field"><label for="nb-desc">Description</label><textarea id="nb-desc" name="description" maxlength="1000"></textarea></div>
      <fieldset><legend>Devices</legend>
        <label class="check"><input type="radio" name="devices" value="all" checked> Add all available devices (devices in another broadcast are skipped)</label>
        <label class="check"><input type="radio" name="devices" value="none"> Add devices later</label>
      </fieldset>
    </div>
    <div class="dlg-foot"><button type="button" class="btn secondary" data-close><x-icon name="x"/>Cancel</button><button type="submit" class="btn"><x-icon name="plus"/>Create broadcast</button></div>
  </form>
</dialog>
@endif
@endsection
