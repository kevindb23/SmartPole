@extends('layouts.app')
@section('title', 'Dashboard')
@section('content')
@php
  $fs = fn($b) => \Illuminate\Support\Number::fileSize((int)$b, 1);
  $pct = ($counts['disk_total'] ?? 0) > 0 ? min(100, round($counts['disk_used'] / $counts['disk_total'] * 100)) : 0;
@endphp
<div class="page-head"><h1>Dashboard</h1></div>
<div class="grid cols-4" style="margin-bottom:16px">
  <div class="stat"><div class="label">Devices</div><div class="value">{{ $counts['devices_total'] }}</div><div class="sub">{{ $counts['devices_online'] }} online, {{ $counts['devices_playing'] }} playing</div></div>
  <div class="stat"><div class="label">Broadcasts</div><div class="value">{{ $counts['broadcasts_total'] }}</div><div class="sub">{{ $counts['broadcasts_playing'] }} playing</div></div>
  <div class="stat"><div class="label">Needing attention</div><div class="value">{{ $counts['broadcasts_attention'] }}</div><div class="sub">Playing with offline devices, errors, or no devices</div></div>
  <div class="stat"><div class="label">Storage used</div><div class="value">{{ $pct }}%</div>
    <div class="bar {{ $pct >= 90 ? 'bad' : ($pct >= 75 ? 'warn' : '') }}" role="progressbar" aria-valuenow="{{ $pct }}" aria-valuemin="0" aria-valuemax="100" aria-label="Storage used"><span style="width:{{ $pct }}%"></span></div>
    <div class="sub">{{ $fs($counts['disk_used']) }} of {{ $fs($counts['disk_total']) }}, {{ $fs($counts['disk_free']) }} free</div></div>
</div>
<section class="panel flush">
  <div class="panel-head"><h2>Playing broadcasts</h2><a href="{{ route('broadcasts.index') }}">All broadcasts</a></div>
  @if($activeBroadcasts->isEmpty())
    @include('partials.empty', ['text' => 'No broadcast is playing right now.'])
  @else
  <div class="table-wrap"><table>
    <thead><tr><th>Broadcast</th><th>Status</th><th class="num">Devices</th><th class="num">Online</th></tr></thead>
    <tbody>
    @foreach($activeBroadcasts as $b)
      <tr>
        <td><a href="{{ route('broadcasts.show', $b) }}">{{ $b->name }}</a></td>
        <td>@include('partials.badge', ['state' => 'playing'])</td>
        <td class="num">{{ $b->devices_count }}</td>
        <td class="num">{{ $b->devices_online_count }}
          @if($b->devices_count === 0) <span class="badge warn">No devices</span>
          @elseif($b->devices_online_count < $b->devices_count) <span class="badge bad">{{ $b->devices_count - $b->devices_online_count }} offline</span>@endif</td>
      </tr>
    @endforeach
    </tbody></table></div>
  @endif
</section>
@endsection
