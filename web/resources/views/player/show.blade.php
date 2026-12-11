@extends('layouts.app')
@section('title', 'Player app')
@section('content')
@php($fs = fn($b) => \Illuminate\Support\Number::fileSize((int) $b, 1))
<div class="page-head">
  <div><h1>Player app</h1><p class="muted">Android app that turns a TV box, stick or tablet into a screen for this dashboard.</p></div>
  @if($apk)<a class="btn" href="{{ $downloadUrl }}" download>Download player (.apk)</a>@endif
</div>

@if(!$apk)
  <div class="alert warning">The player APK is not on this server yet. Build it (see signage/player-android/README.md) and copy it to <code>storage/app/player/signage-player.apk</code>.</div>
@else
<section class="panel narrow">
  <h2>Current build</h2>
  <dl class="kv">
    <dt>Version</dt><dd class="num">{{ $apk['version'] }}</dd>
    <dt>Size</dt><dd class="num">{{ $fs($apk['size']) }}</dd>
    <dt>Built</dt><dd>{{ $apk['built_at']->toDayDateTimeString() }}</dd>
    <dt>SHA-256</dt><dd><code style="word-break:break-all">{{ $apk['sha256'] }}</code></dd>
    <dt>Direct link</dt><dd><code style="word-break:break-all">{{ $downloadUrl }}</code></dd>
  </dl>
  <p class="muted">The link needs no sign-in, so a TV box can fetch it with a browser or the Downloader app.</p>
</section>
@endif

<section class="panel narrow">
  <h2>Install on a screen</h2>
  <ol>
    <li>Allow installs from unknown sources for the browser or file manager you use (Settings, Security).</li>
    <li>Download the APK on the device from the direct link above, or copy it with a USB drive, or run <code>adb install -r signage-player.apk</code>.</li>
    <li>Open <strong>Signage Player</strong>. On first run enter the server address: <code>{{ $serverUrl }}</code></li>
    <li>The screen shows a 6-digit code. Go to <a href="{{ route('devices.index') }}">Devices</a>, press <em>Activate device</em> and enter it.</li>
    <li>On Android 10 or newer, open the on-screen menu (Menu key, or long-press on a touch screen) and use <em>Allow start on boot</em> once so the player starts after a power cut.</li>
  </ol>
  @if($isLocal)
    <div class="alert warning">You are viewing this page through <code>{{ request()->getHost() }}</code>, which a real device cannot reach. Open the dashboard through this computer's LAN address (for example <code>http://192.168.1.20:8101</code>) and use that address in the player, and start the web server so it listens on the network, not only on 127.0.0.1.</div>
  @endif
  <p class="muted">The player talks plain HTTP on a trusted network. For anything beyond a LAN, serve the dashboard over HTTPS and enter the https address.</p>
</section>
@endsection
