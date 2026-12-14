@extends('layouts.app')
@section('title', 'Player app')
@section('content')
@php($fs = fn($b) => \Illuminate\Support\Number::fileSize((int) $b, 1))
<div class="page-head"><h1>Player app</h1></div>

<section class="panel narrow">
@if(!$apk)
  <p>The player APK has not been downloaded yet.</p>
  @if(auth()->user()->isAdmin())
    <form method="POST" action="{{ route('player.fetch') }}">@csrf<button class="btn" type="submit"><x-icon name="download"/>Get player from GitHub</button></form>
  @endif
@else
  <dl class="kv">
    <dt>Version</dt><dd>{{ $apk['version'] }}</dd>
    <dt>Size</dt><dd>{{ $fs($apk['size']) }}</dd>
  </dl>
  <a class="btn" href="{{ $downloadUrl }}" download><x-icon name="download"/>Download</a>
  <ol class="steps">
    <li>Allow installs from unknown sources, then open the downloaded file.</li>
    <li>Start Signage Player and enter <code>{{ $serverUrl }}</code>.</li>
    <li>Enter the 6-digit code under <a href="{{ route('devices.index') }}">Devices</a>, Activate device.</li>
  </ol>
@endif
</section>
@if($apk && auth()->user()->isAdmin())
@php($adb = session('adb'))
@php($adbLog = session('adb_log'))
<section class="panel narrow" id="push-install">
  <h2>Install on a device</h2>
  <p class="muted">Pushes the player over adb. Hover over a label or button for details.</p>

  <form method="POST" action="{{ route('player.adb.check') }}">@csrf
    <button class="btn" type="submit" title="Finds adb on this computer and lists the devices it can see. USB devices must be plugged into this computer. Wireless devices must be reachable from it. On the device, turn on Developer options with USB debugging, or Wireless debugging."><x-icon name="refresh"/>Check adb and devices</button>
  </form>

  @if($adb && ! $adb['available'])
    <p class="err">{{ $adb['error'] }}</p>
  @elseif($adb)
    <p class="muted">{{ $adb['version'] }}</p>
    @if(! empty($adb['error']))<p class="err">{{ $adb['error'] }}</p>@endif
    <h3>USB</h3>
    @if(empty($adb['devices']))
      <p class="muted">No device found.</p>
    @else
      <form method="POST" action="{{ route('player.adb.install') }}">@csrf
        <input type="hidden" name="mode" value="usb">
        @foreach($adb['devices'] as $d)
          <label class="check" title="{{ $d['state'] === 'device' ? 'Ready. Serial '.$d['serial'] : ($d['state'] === 'unauthorized' ? 'Allow USB debugging on the device, then check again.' : 'Not ready ('.$d['state'].'). Replug the device, then check again.') }}">
            <input type="checkbox" name="serials[]" value="{{ $d['serial'] }}" @disabled($d['state'] !== 'device')>
            <span>{{ $d['model'] ?? $d['serial'] }}@if($d['state'] !== 'device') <span class="muted">({{ $d['state'] }})</span>@endif</span>
          </label>
        @endforeach
        <button class="btn" type="submit" title="Installs the player on the ticked devices. An installed player is updated in place."><x-icon name="upload"/>Install on selected</button>
      </form>
    @endif
  @endif

  <h3>Wireless</h3>
  <form method="POST" action="{{ route('player.adb.install') }}" autocomplete="off">@csrf
    <input type="hidden" name="mode" value="wireless">
    <div class="field"><label for="adb-host">Device IP address</label><input id="adb-host" type="text" name="host" required maxlength="253" placeholder="192.168.1.50"></div>
    <div class="field"><label for="adb-port" title="Android TV: 5555. Android 11 and later: the port shown under Wireless debugging.">Connect port</label><input id="adb-port" type="number" name="port" min="1" max="65535" value="5555" title="Android TV: 5555. Android 11 and later: the port shown under Wireless debugging."></div>
    <details>
      <summary title="Android 11 and later. The pairing code is used once and not saved.">Pair first</summary>
      <div class="field"><label for="adb-pair-port">Pairing port</label><input id="adb-pair-port" type="number" name="pair_port" min="1" max="65535"></div>
      <div class="field"><label for="adb-pair-code" title="Shown on the device when you tap Pair device with pairing code. Used once and not saved.">Pairing code</label><input id="adb-pair-code" type="text" name="pair_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code"></div>
    </details>
    <button class="btn" type="submit" title="Connects to the device, then installs the player on it."><x-icon name="send"/>Connect and install</button>
  </form>

  @if($adbLog)
    <h3>Result</h3>
    <ul class="steps">
      @foreach($adbLog as $r)
        <li>{{ $r['target'] }}: {{ $r['ok'] ? 'installed' : 'failed' }}. {{ $r['message'] }}</li>
      @endforeach
    </ul>
  @endif
</section>
@endif
@if($isLocal)<p class="alert">A real device cannot reach <code>{{ request()->getHost() }}</code>. Open this page through the computer's network address.</p>@endif
@endsection
