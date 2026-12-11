@extends('layouts.guest')
@section('title', 'Sign in')
@section('content')
<h1>Sign in</h1>
<form method="POST" action="{{ route('login.attempt') }}">
  @csrf
  <div class="field"><label for="email">Email</label><input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username"></div>
  <div class="field"><label for="password">Password</label><input id="password" type="password" name="password" required autocomplete="current-password"></div>
  <label class="check"><input type="checkbox" name="remember" value="1"> Keep me signed in</label>
  <div class="form-actions"><button class="btn" type="submit">Sign in</button></div>
</form>
@if($canRegister)<p style="margin-top:16px">No account? <a href="{{ route('register') }}">Register</a></p>@endif
@endsection
