@extends('layouts.app')
@section('title', 'System update')
@section('content')
@php
  $statusText = match ($result['status']) { 'update_available' => 'Update available', 'up_to_date' => 'Up to date', default => 'Could not check' };
  $statusClass = match ($result['status']) { 'update_available' => 'warn', 'up_to_date' => 'ok', default => 'bad' };
  $running = in_array($state['state'] ?? 'idle', ['starting', 'running'], true);
  $showProgress = ($state['state'] ?? 'idle') !== 'idle' || session('bypass');
@endphp
<div class="page-head">
  <h1>System update</h1>
  <form method="POST" action="{{ route('system-update.check') }}">@csrf<button class="btn secondary" type="submit"><x-icon name="refresh"/>Check now</button></form>
</div>

<section class="panel">
  <dl class="kv">
    <dt>Installed</dt><dd>{{ $result['installed'] }}</dd>
    <dt>Latest</dt><dd>{{ $result['latest'] ?? 'Unknown' }}@if($result['release']) <a class="inline-action" href="{{ $result['release']['url'] }}" rel="noopener noreferrer" target="_blank"><x-icon name="external-link"/>Release notes</a>@endif</dd>
    <dt>Status</dt><dd><span class="badge {{ $statusClass }}">{{ $statusText }}</span>@if($result['status'] === 'error') {{ \Illuminate\Support\Str::limit($result['message'], 90) }}@endif</dd>
  </dl>

  @if($result['status'] === 'update_available')
    @if($canRun)
      <form method="POST" action="{{ route('system-update.run') }}" data-confirm="Update to {{ $result['release']['tag'] }} now? The site is unavailable for a few minutes. The database is backed up first.">
        @csrf
        <input type="hidden" name="tag" value="{{ $result['release']['tag'] }}">
        <button class="btn" type="submit" @disabled($running)><x-icon name="refresh"/>Update to {{ $result['release']['tag'] }}</button>
      </form>
    @else
      <p class="muted">Run <code>php artisan signage:update</code> on the server.</p>
    @endif
  @endif
</section>

@if($showProgress)
<section class="panel" id="update-progress" data-status-url="{{ route('system-update.status') }}" data-secret="{{ session('bypass') }}" data-active="{{ $running || session('bypass') ? '1' : '0' }}">
  <p><strong id="update-state">{{ ucfirst(str_replace('_', ' ', $state['state'] ?? 'idle')) }}</strong> <span id="update-step" class="muted">{{ $state['step'] ?? '' }}</span></p>
  @if(!empty($state['error']))<p class="badge bad" id="update-error">{{ $state['error'] }}</p>@endif
  <pre class="log" id="update-log">{{ $log }}</pre>
</section>
@endif
@endsection
