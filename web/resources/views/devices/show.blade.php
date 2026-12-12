@extends('layouts.app')
@section('title', $device->name)
@section('content')
@php
  $manage = auth()->user()->hasPermission('devices.manage');
  $fs = fn($b) => \Illuminate\Support\Number::fileSize((int)$b, 1);
  $tz = auth()->user()->timezone;
  $fdt = fn($d) => $d ? $d->timezone($tz)->format('Y-m-d H:i:s') : '';
  $tabs = ['device' => 'Device', 'tasks' => 'Tasks', 'manage' => 'Manage'];
@endphp
<div class="crumbs"><a href="{{ route('devices.index') }}">Devices</a> / {{ $device->name }}</div>
<div class="page-head"><h1>{{ $device->name }}</h1>
  <div>@include('partials.badge', ['state' => $device->isOnline() ? 'online' : 'offline'])</div></div>
@include('partials.tabs', ['tabs' => $tabs, 'current' => $tab])

@if($tab === 'device')
<section class="panel">
  <dl class="kv">
    <dt>State</dt><dd>{{ $device->state ? ucfirst($device->state) : 'Unknown' }}</dd>
    <dt>Now playing</dt><dd>{{ $device->now_playing ?: 'Nothing' }}</dd>
    <dt>Broadcast</dt><dd>@if($broadcast)<a href="{{ route('broadcasts.show', $broadcast) }}">{{ $broadcast->name }}</a>@else <span class="muted">Not in a broadcast</span>@endif</dd>
    <dt>Download</dt><dd class="num">{{ $device->download_percent !== null ? $device->download_percent.'%' : 'Idle' }}</dd>
    <dt>Free storage</dt><dd class="num">{{ $device->storage_free_bytes !== null ? $fs($device->storage_free_bytes) : 'Unknown' }}</dd>
    <dt>Last seen</dt><dd>{{ $device->last_seen_at ? $fdt($device->last_seen_at).' ('.$device->last_seen_at->diffForHumans().')' : 'Never' }}</dd>
    <dt>Activated</dt><dd>{{ $fdt($device->activated_at) }}</dd>
    <dt>IP address</dt><dd class="num">{{ $device->ip ?: 'Unknown' }}</dd>
    <dt>Player version</dt><dd>{{ $device->app_version ?: 'Unknown' }}</dd>
    <dt>Android version</dt><dd>{{ $device->android_version ?: 'Unknown' }}</dd>
    <dt>Content version</dt><dd class="num">{{ $device->applied_version ?: 'None' }}</dd>
  </dl>
</section>

@elseif($tab === 'tasks')
<section class="panel flush">
  <div class="panel-head"><h2>Tasks</h2></div>
  @if($tasks->isEmpty())@include('partials.empty', ['text' => 'No tasks for this device yet.'])@else
  <div class="table-wrap"><table>
    <thead><tr><th>Time</th><th>Broadcast</th><th>Action</th><th>Status</th><th>Message</th></tr></thead>
    <tbody>@foreach($tasks as $t)
      <tr><td class="nowrap">{{ $fdt($t->created_at) }}</td><td>{{ $t->broadcast_name ?: ($t->broadcast->name ?? '') }}</td><td>{{ ucfirst($t->action) }}</td><td>@include('partials.badge', ['state' => $t->status])</td><td>{{ $t->message }}</td></tr>
    @endforeach</tbody></table></div>@endif
</section>
<section class="panel flush">
  <div class="panel-head"><h2>Commands</h2></div>
  @if($commands->isEmpty())@include('partials.empty', ['text' => 'No commands sent yet.'])@else
  <div class="table-wrap"><table>
    <thead><tr><th>Time</th><th>Command</th><th>Status</th><th>Result</th><th></th></tr></thead>
    <tbody>@foreach($commands as $c)
      <tr><td class="nowrap">{{ $fdt($c->created_at) }}</td><td>{{ $commandTypes[$c->type] ?? $c->type }}</td><td>@include('partials.badge', ['state' => $c->status])</td><td>{{ \Illuminate\Support\Str::limit($c->result, 120) }}</td>
        <td class="actions-col">@if(in_array($c->type, ['screenshot','log']) && $c->status === 'successful')<a class="btn secondary small" href="{{ route('devices.commands.file', [$device, $c]) }}"><x-icon name="download"/>Download</a>@endif</td></tr>
    @endforeach</tbody></table></div>@endif
</section>

@else
<div class="grid cols-2">
<section class="panel">
  <h2>Name and settings</h2>
  <form method="POST" action="{{ route('devices.update', $device) }}">
    @csrf @method('PUT')
    <fieldset style="border:0;padding:0" @disabled(!$manage)>
    <div class="field"><label for="dv-name">Name</label><input id="dv-name" type="text" name="name" value="{{ old('name', $device->name) }}" required maxlength="120"></div>
    @include('partials.device-settings', ['settings' => $device->settings ?? $defaults, 'prefix' => 'dv'])
    </fieldset>
    @if($manage)<div class="form-actions"><button class="btn" type="submit"><x-icon name="save"/>Save</button></div>@endif
  </form>
</section>
@if($manage)
<div>
<section class="panel">
  <h2>Send a command</h2>
  <p class="muted">The device runs the command the next time it checks in.</p>
  <div class="actions">
  @foreach($commandTypes as $type => $label)
    <form method="POST" action="{{ route('devices.command', $device) }}" @if(in_array($type, ['restart','reset_broadcast','clear_cache'])) data-confirm="{{ $label }} on this device?" @endif>
      @csrf <input type="hidden" name="type" value="{{ $type }}"><button type="submit" class="btn secondary"><x-icon :name="$type === 'restart' ? 'power' : ($type === 'screenshot' ? 'download' : 'refresh')"/>{{ $label }}</button></form>
  @endforeach
  </div>
</section>
<section class="panel">
  <h2>Deactivate</h2>
  <p class="muted">Removes the device from your account and from its broadcast. The screen shows a new code afterwards.</p>
  @include('partials.delete-form', ['action' => route('devices.destroy', $device), 'label' => 'Deactivate device', 'confirm' => 'Deactivate '.$device->name.'?', 'class' => 'btn warning'])
</section>
</div>
@endif
</div>
@endif
@endsection
