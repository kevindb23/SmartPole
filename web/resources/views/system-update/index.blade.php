@extends('layouts.app')
@section('title', 'System update')
@section('content')
@php
  $statusText = match ($result['status']) { 'update_available' => 'Update available', 'up_to_date' => 'Up to date', default => 'Could not check' };
  $broken = ! empty($result['broken']);
  $available = $result['status'] === 'update_available' && ! $broken;
  $tag = $available ? $result['release']['tag'] : ($status['target'] ?? '');
  $showBroken = $broken && $result['status'] === 'update_available';
  $showProgress = $available || $active || $failed || $showBroken || $previous;
  $cancelled = ! empty($status['cancelled']);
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
  <div id="update-area" data-status-url="{{ route('system-update.status') }}" data-fallback-url="{{ url('update-status.json') }}" data-run-url="{{ route('system-update.run') }}" data-cancel-url="{{ route('system-update.cancel') }}" data-rollback-url="{{ route('system-update.rollback') }}" data-active="{{ $active ? '1' : '0' }}" data-state="{{ $status['state'] }}" data-target="{{ $tag }}">
    @if($showBroken)
    <p class="upd-fail" id="update-broken">This release is broken: {{ $result['release']['tag'] }} contains the version file "{{ $result['tag_version'] }}", so updating to it would not change the installed version. Update is disabled until a fixed release is published.</p>
    @endif
    <div id="update-start" @if($active || ! $available) hidden @endif>
      <form id="update-form" method="POST" action="{{ route('system-update.run') }}" data-modal-title="Update to {{ $tag }}" data-modal-message="Update to {{ $tag }} now? This will back up the database, update the app and restart it. The site may be unavailable for a minute." data-modal-ok="Update now">
        @csrf
        <input type="hidden" name="tag" value="{{ $tag }}">
        <button class="btn" type="submit" @disabled(! $canRun || ! $available)><x-icon name="refresh"/>Update to {{ $tag }}</button>
      </form>
      @if(! $canRun)<p class="muted update-note">{{ $cannotRunReason }}@unless(str_contains((string) $cannotRunReason, 'signage:update')) Run php artisan signage:update on the server instead.@endunless</p>@endif
    </div>
    @unless($available || $active || $failed || $showBroken)<p class="muted update-note" id="update-latest">You are on the latest version.@if($last) Last update: v{{ ltrim((string) $last['from'], 'v') }} to {{ $last['target'] }}, finished {{ \Illuminate\Support\Carbon::parse($last['finished_at'])->format('Y-m-d H:i') }}.@endif</p>@endunless

    @if($previous)
    <div id="rollback-start" class="update-rollback" @if($active) hidden @endif>
      <form id="rollback-form" method="POST" action="{{ route('system-update.rollback') }}" data-modal-title="Roll back to {{ $previous['tag'] }}" data-modal-message="Roll back to {{ $previous['tag'] }} now? This will back up the database, put the site in maintenance mode and restore {{ $previous['tag'] }}.@if($previous['migrated']) The database is restored to how it was before the last update, so anything saved since then is lost.@else The last update did not change the database, so the data is kept.@endif The site may be unavailable for a minute." data-modal-ok="Roll back now" data-modal-danger="1">
        @csrf
        <button class="btn secondary" type="submit" @disabled(! $canRun)><x-icon name="arrow-left"/>Roll back to previous version</button>
      </form>
      <p class="muted update-note">Previous version: {{ $previous['tag'] }}@if($previous['backup']), with the database backup from before the last update @endif.</p>
    </div>
    @endif

    <div id="update-progress" class="upd" @if(! $active) hidden @endif>
      <div class="upd-line">
        <span class="spinner" aria-hidden="true"></span><span class="spin-text">Working</span>
        <span id="update-text">{{ $status['message'] ?: 'Starting the update...' }}</span>
        <span id="update-pct" class="upd-pct">{{ $pct }}%</span>
      </div>
      <div class="bar upd-bar" role="progressbar" aria-label="Update progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $pct }}"><span id="update-fill" style="width: {{ $pct }}%"></span></div>
      <p class="upd-backup muted" id="update-backup" @if(empty($status['backup'])) hidden @endif>Database backup: <span id="update-backup-path">{{ $status['backup'] }}</span></p>
      <p class="update-tools"><button type="button" class="btn secondary small" id="update-cancel" @disabled(! $status['can_cancel']) @if($status['mode'] === 'rollback') hidden @endif><x-icon name="x"/><span id="update-cancel-text">{{ $status['cancel_requested'] ? 'Cancelling...' : 'Cancel update' }}</span></button></p>
    </div>

    <p id="update-ok" class="upd-ok" hidden>Updated to {{ $tag }}. <button type="button" class="btn small" id="update-reload"><x-icon name="refresh"/>Reload page</button></p>
    <p id="update-cancelled" class="update-note" @if(! ($failed && $cancelled)) hidden @endif><span id="update-cancelled-text">{{ $status['message'] }}</span></p>
    <div id="update-fail" class="upd-fail" @if(! $failed || $cancelled) hidden @endif>
      <strong>The {{ $status['mode'] === 'rollback' ? 'rollback' : 'update' }} failed<span id="update-failed-at">@if($status['failed_step']) at "<span id="update-failed-step">{{ $status['failed_step'] }}</span>"@endif</span>.</strong>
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

<dialog id="upd-modal" aria-labelledby="upd-modal-title" aria-describedby="upd-modal-text">
  <div class="dlg-head"><h2 id="upd-modal-title">Confirm</h2></div>
  <div class="dlg-body"><p id="upd-modal-text"></p></div>
  <div class="dlg-foot">
    <button type="button" class="btn secondary" id="upd-modal-cancel"><x-icon name="x"/>Cancel</button>
    <button type="button" class="btn" id="upd-modal-ok"><x-icon name="check"/><span id="upd-modal-ok-text">Confirm</span></button>
  </div>
</dialog>
@endsection
@push('scripts')<script src="{{ \App\Support\Assets::url('js/system-update.js') }}" defer></script>@endpush
