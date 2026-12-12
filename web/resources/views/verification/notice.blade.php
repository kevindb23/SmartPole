@extends('layouts.guest')
@section('title', 'Verify your email')
@section('content')
<h1>Verify your email</h1>
<p>We sent a 6 digit code and a link to <strong>{{ $masked }}</strong>. Enter the code below, or open the link in the email. The code is valid for {{ $codeMinutes }} minutes.</p>
<form method="POST" action="{{ route('verification.submit') }}">
  @csrf
  <div class="field"><label for="code">Verification code</label>
    <input id="code" type="text" name="code" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="one-time-code" required autofocus>
  </div>
  <div class="form-actions"><button class="btn" type="submit"><x-icon name="check"/>Verify</button></div>
</form>
<form method="POST" action="{{ route('verification.resend') }}" style="margin-top:16px">
  @csrf
  <button class="btn secondary" type="submit" @if($wait > 0) disabled @endif><x-icon name="refresh"/>Resend email</button>
  @if($wait > 0)<span class="muted"> You can ask again in {{ $wait }} seconds.</span>@endif
</form>
<p class="muted" style="margin-top:16px">Nothing in your inbox? Check the spam or junk folder. Sending to the wrong address? Sign out and register again.</p>
<form method="POST" action="{{ route('logout') }}">@csrf<button class="btn secondary small" type="submit"><x-icon name="logout"/>Sign out</button></form>
@endsection
