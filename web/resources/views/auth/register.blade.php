@extends('layouts.guest')
@section('title', 'Register')
@section('content')
<h1>Create an account</h1>
<form method="POST" action="{{ route('register.store') }}">
  @csrf
  <div class="field"><label for="name">Name</label><input id="name" type="text" name="name" value="{{ old('name') }}" required autofocus autocomplete="name"></div>
  <div class="field"><label for="email">Email</label><input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="username"></div>
  <div class="field"><label for="company">Company</label><input id="company" type="text" name="company" value="{{ old('company') }}" autocomplete="organization"></div>
  <div class="field"><label for="password">Password</label><input id="password" type="password" name="password" required autocomplete="new-password"><div class="hint">At least 8 characters.</div></div>
  <div class="field"><label for="password_confirmation">Confirm password</label><input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password"></div>
  <div class="form-actions"><button class="btn" type="submit"><x-icon name="user-check"/>Register</button></div>
</form>
<p style="margin-top:16px">Already registered? <a href="{{ route('login') }}">Sign in</a></p>
@endsection
