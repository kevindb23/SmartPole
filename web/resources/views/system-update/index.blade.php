@extends('layouts.app')
@section('title', 'System update')
@section('content')
@php
  $statusText = match ($result['status']) { 'update_available' => 'Update available', 'up_to_date' => 'Up to date', default => 'Could not check' };
  $broken = ! empty($result['broken']);
  $available = $result['status'] === 'update_available' && ! $broken;
  $tag = $available ? $result['release']['tag'] : ($status['target'] ?? '');
  $showBroken = $broken && $result['status'] === 'update_available';
  $showProgress = $available || $active || $failed || $showBroken;
  $pct = (int) $status['percent'];
@endphp
<div class="page-head">
  <h1>System update</h1>
  <form method="POST" action="{{ route('system-update.check') }}">@csrf<button class="btn secondary" type="submit"><x-icon name="refresh"/>Check now</button></form>
</div>

<section class="panel">
  <dl class="kv">
    <dt>Installed</dt><dd>{{ $result['installed'] }}</dd>
    <dt>Latest</dt><dd>{{ $result['latest'] ?? 'Unknown' }}@if($result['release']) <a class="inline-action" href="{{ $result['release']['url'] }}" rel="noopener noreferrer" target="_blank"><x-icon name="external-link"/>Release notes</a>@endif</dd>
    <dt>Status</dt><dd><x-badge :status="$statusText"/>@if($result['status'] === 'error') {{ \Illuminate\Support\Str::limit($result['message'], 90) }}@endif</dd>
  </dl>

  @if($showProgress)
  <div id="update-area" data-status-url="{{ route('system-update.status') }}" data-fallback-url="{{ url('update-status.json') }}" data-run-url="{{ route('system-update.run') }}" data-active="{{ $active ? '1' : '0' }}" data-state="{{ $status['state'] }}" data-target="{{ $tag }}">
    @if($showBroken)
    <p class="upd-fail" id="update-broken">This release is broken: {{ $result['release']['tag'] }} contains the version file "{{ $result['tag_version'] }}", so updating to it would not change the installed version. Update is disabled until a fixed release is published.</p>
    @endif
    <div id="update-start" @if($active || ! $available) hidden @endif>
      <form id="update-form" method="POST" action="{{ route('system-update.run') }}" data-confirm="Update to {{ $tag }} now? This will back up the database, update the app and restart it. The site may be unavailable for a minute.">
        @csrf
        <input type="hidden" name="tag" value="{{ $tag }}">
        <button class="btn" type="submit" @disabled(! $canRun || ! $available)><x-icon name="refresh"/>Update to {{ $tag }}</button>
      </form>
      @if(! $canRun)<p class="muted update-note">{{ $cannotRunReason }}@unless(str_contains((string) $cannotRunReason, 'signage:update')) Run php artisan signage:update on the server instead.@endunless</p>@endif
    </div>

    <div id="update-progress" class="upd" @if(! $active) hidden @endif>
      <div class="upd-line">
        <span class="spinner" aria-hidden="true"></span><span class="spin-text">Working</span>
        <span id="update-text">{{ $status['message'] ?: 'Starting the update...' }}</span>
        <span id="update-pct" class="upd-pct">{{ $pct }}%</span>
      </div>
      <div class="bar upd-bar" role="progressbar" aria-label="Update progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $pct }}"><span id="update-fill" style="width: {{ $pct }}%"></span></div>
    </div>

    <p id="update-ok" class="upd-ok" hidden>Updated to {{ $tag }}. <button type="button" class="btn small" id="update-reload"><x-icon name="refresh"/>Reload page</button></p>
    <div id="update-fail" class="upd-fail" @if(! $failed) hidden @endif>
      <strong>The update failed<span id="update-failed-at">@if($status['failed_step']) at "<span id="update-failed-step">{{ $status['failed_step'] }}</span>"@endif</span>.</strong>
      <span id="update-error">{{ $status['error'] }}</span>
      <span id="update-rolled" @if($status['state'] !== 'rolled_back') hidden @endif> The app was rolled back to the previous version.</span>
    </div>

    <p class="update-tools"><button type="button" class="btn secondary small" id="update-log-toggle"><x-icon name="list"/>Show log</button></p>
    <pre class="log" id="update-log" @if(! ($active || $failed)) hidden @endif>{{ $log }}</pre>
  </div>
  @else
  <p class="muted update-note">You are on the latest version.@if($last) Last update: v{{ ltrim((string) $last['from'], 'v') }} to {{ $last['target'] }}, finished {{ \Illuminate\Support\Carbon::parse($last['finished_at'])->format('Y-m-d H:i') }}.@endif</p>
  @endif
  @if($showProgress && $last)<p class="muted update-note">Last update: v{{ ltrim((string) $last['from'], 'v') }} to {{ $last['target'] }}, finished {{ \Illuminate\Support\Carbon::parse($last['finished_at'])->format('Y-m-d H:i') }}.</p>@endif
</section>
@endsection
@push('scripts')<script src="{{ \App\Support\Assets::url('js/system-update.js') }}" defer></script>@endpush
