@extends('layouts.app')
@section('title', 'System update')
@section('content')
@php
  $fs = fn ($b) => \Illuminate\Support\Number::fileSize((int) $b, 1);
  $fdt = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('Y-m-d H:i') : '';
  $statusText = match ($result['status']) {
    'update_available' => 'Update available',
    'up_to_date' => 'Up to date',
    default => 'Could not check',
  };
  $statusClass = match ($result['status']) { 'update_available' => 'warn', 'up_to_date' => 'ok', default => 'bad' };
  $running = in_array($state['state'] ?? 'idle', ['starting', 'running'], true);
@endphp
<div class="page-head">
  <div><h1>System update</h1><p class="muted">Check GitHub for new releases of 1WAN Signage and install them.</p></div>
  <form method="POST" action="{{ route('system-update.check') }}">@csrf<button class="btn secondary" type="submit">Check now</button></form>
</div>

@if($result['rate_limited'])<div class="alert warning" role="status">Check now can be used once a minute. The saved result is shown.</div>@endif

<section class="panel">
  <dl class="kv">
    <dt>Status</dt><dd><span class="badge {{ $statusClass }}">{{ $statusText }}</span></dd>
    <dt>Installed version</dt><dd>{{ $result['installed'] }}</dd>
    <dt>Latest version</dt><dd>{{ $result['latest'] ?? 'Unknown' }}</dd>
    @if($result['status'] === 'error')
      <dt>Reason</dt><dd>{{ $result['message'] }}</dd>
    @endif
    @if($result['release'])
      <dt>Release</dt><dd>{{ $result['release']['name'] }}</dd>
      <dt>Published</dt><dd>{{ $fdt($result['release']['published_at']) }}</dd>
      <dt>Release page</dt><dd><a href="{{ $result['release']['url'] }}" rel="noopener noreferrer" target="_blank">{{ $result['release']['url'] }}</a></dd>
    @endif
    @if($result['checked_at'])<dt>Checked</dt><dd>{{ $fdt($result['checked_at']) }} (results are kept for 15 minutes)</dd>@endif
  </dl>
</section>

@if($result['release'])
<section class="panel">
  <h2>Release notes</h2>
  @if(trim($result['release']['body']) === '')<p class="muted">This release has no notes.</p>@else<div class="notes">{{ $result['release']['body'] }}</div>@endif
  @if($result['release']['assets'])
    <h3>Downloads</h3>
    <table class="compact"><thead><tr><th>File</th><th class="num">Size</th></tr></thead><tbody>
      @foreach($result['release']['assets'] as $a)
        <tr><td><a href="{{ $a['url'] }}" rel="noopener noreferrer" target="_blank">{{ $a['name'] }}</a></td><td class="num nowrap">{{ $fs($a['size']) }}</td></tr>
      @endforeach
    </tbody></table>
  @endif
</section>
@endif

<section class="panel">
  <h2>Install the update</h2>
  @if($result['status'] === 'update_available')
    @if($canRun)
      <form method="POST" action="{{ route('system-update.run') }}" id="update-form" data-confirm="Update to {{ $result['release']['tag'] }} now? The site goes into maintenance mode for a few minutes. The database is backed up first and the update is rolled back if a step fails.">
        @csrf
        <input type="hidden" name="tag" value="{{ $result['release']['tag'] }}">
        <p><label><input type="checkbox" name="backup" value="1" checked> Back up the database first (recommended)</label></p>
        <p><label><input type="checkbox" name="confirm" value="1"> I understand the site is unavailable while it updates</label></p>
        <button class="btn" type="submit" @disabled($running)>Run update to {{ $result['release']['tag'] }}</button>
      </form>
    @else
      <div class="alert warning" role="status">The update cannot be started from this page: {{ $cannotRunReason }} Run the commands below on the server instead.</div>
    @endif
  @elseif($result['status'] === 'up_to_date')
    <p>This installation is up to date.</p>
  @else
    <p class="muted">The update button appears once GitHub can be reached.</p>
  @endif

  <div id="update-progress" data-status-url="{{ route('system-update.status') }}" data-secret="{{ session('bypass') }}" data-active="{{ $running || session('bypass') ? '1' : '0' }}">
    <h3>Progress</h3>
    <p><strong id="update-state">{{ ucfirst(str_replace('_', ' ', $state['state'] ?? 'idle')) }}</strong> <span id="update-step" class="muted">{{ $state['step'] ?? '' }}</span></p>
    @if(!empty($state['error']))<p class="badge bad" id="update-error">{{ $state['error'] }}</p>@endif
    <pre class="log" id="update-log">{{ $log }}</pre>
  </div>
</section>

<section class="panel">
  <h2>Preflight checks</h2>
  <table class="compact"><thead><tr><th>Check</th><th>Result</th><th>Detail</th></tr></thead><tbody>
    @foreach($preflight as $c)
      <tr><td>{{ $c['name'] }}</td><td><span class="badge {{ $c['ok'] ? 'ok' : ($c['fatal'] ? 'bad' : 'warn') }}">{{ $c['ok'] ? 'OK' : ($c['fatal'] ? 'Failed' : 'Note') }}</span></td><td>{{ $c['detail'] }}</td></tr>
    @endforeach
  </tbody></table>
</section>

<section class="panel">
  <h2>Update by hand</h2>
  <p class="muted">Run these on the server as the user that owns the application folder. The same steps run from <code>php artisan signage:update</code> (options: <code>--check</code>, <code>--to=TAG</code>, <code>--force</code>, <code>--no-backup</code>).</p>
  <pre class="log" id="manual-commands">{{ implode("\n", $commands) }}</pre>
  <button class="btn secondary small" type="button" data-copy="#manual-commands">Copy commands</button>
</section>

<section class="panel flush">
  <div class="panel-head"><h2>Earlier releases</h2></div>
  @if(!$history)
    @include('partials.empty', ['text' => 'The release list could not be loaded.'])
  @else
  <table><thead><tr><th>Version</th><th>Name</th><th>Published</th><th></th></tr></thead><tbody>
    @foreach($history as $h)
      <tr>
        <td class="nowrap">{{ $h['tag'] }} @if($h['tag'] === 'v'.$result['installed'] || $h['tag'] === $result['installed'])<span class="badge ok">installed</span>@endif @if($h['prerelease'])<span class="badge warn">pre-release</span>@endif</td>
        <td>{{ $h['name'] }}</td><td class="nowrap">{{ $fdt($h['published_at']) }}</td>
        <td><a href="{{ $h['url'] }}" rel="noopener noreferrer" target="_blank">Release notes</a></td>
      </tr>
    @endforeach
  </tbody></table>
  @endif
</section>
@endsection
