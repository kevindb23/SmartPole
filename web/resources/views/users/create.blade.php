@extends('layouts.app')
@section('title', 'Create user')
@php
  $trail = [['Users', route('users.index')], ['Create user', null]];
@endphp
@section('content')
<div class="page-head"><div><h1>Create user</h1><p class="muted">Users you create are verified at once. Staff users work inside your own account with the permissions you choose.</p></div></div>
<section class="panel narrow">
  <form method="POST" action="{{ route('users.store') }}">
    @csrf
    <div class="field"><label for="name">Name</label><input id="name" type="text" name="name" value="{{ old('name') }}" required maxlength="120"></div>
    <div class="field"><label for="email">Email</label><input id="email" type="email" name="email" value="{{ old('email') }}" required></div>
    <div class="field"><label for="kind">Type</label>
      <select id="kind" name="kind">
        <option value="member" @selected(old('kind', 'member') === 'member')>Staff user of my account (admin-created)</option>
        <option value="admin" @selected(old('kind') === 'admin')>Administrator (own separate account, full access and the Users module)</option>
      </select></div>
    <div id="member-perms">@include('users._perms', ['selectedPreset' => 'viewer', 'selectedPerms' => []])</div>
    <div class="field"><label for="password">Initial password</label>
      <div style="display:flex;gap:8px"><input id="password" type="text" name="password" autocomplete="new-password" minlength="8" style="flex:1"><button type="button" class="btn secondary" id="gen-pw"><x-icon name="key"/>Generate</button></div>
      <div class="hint">Leave empty and the server generates one and shows it once after you save. Passwords are stored hashed and never logged.</div></div>
    <div class="form-actions"><button class="btn" type="submit"><x-icon name="plus"/>Create user</button> <a class="btn secondary" href="{{ route('users.index') }}"><x-icon name="x"/>Cancel</a></div>
  </form>
</section>
<script>
(function () {
  var kind = document.getElementById('kind'), box = document.getElementById('member-perms');
  function sync() { box.hidden = kind.value !== 'member'; }
  kind.addEventListener('change', sync); sync();
  document.getElementById('gen-pw').addEventListener('click', function () {
    var a = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789', n = 16, out = '';
    var buf = new Uint32Array(n); crypto.getRandomValues(buf);
    for (var i = 0; i < n; i++) { out += a[buf[i] % a.length]; }
    document.getElementById('password').value = out;
  });
})();
</script>
@endsection
