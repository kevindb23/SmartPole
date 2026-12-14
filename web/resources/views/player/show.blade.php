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
@if($isLocal)<p class="alert">A real device cannot reach <code>{{ request()->getHost() }}</code>. Open this page through the computer's network address.</p>@endif
@endsection
