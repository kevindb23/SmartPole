@extends('layouts.app')
@section('title', $target->name)
@section('content')
@php($fs = fn($b) => \Illuminate\Support\Number::fileSize((int) $b, 1))
@php($self = $target->id === $me->id)
<div class="page-head">
  <div><h1>{{ $target->name }}</h1><p class="muted"><a class="inline-action" href="{{ route('users.index') }}"><x-icon name="arrow-left"/>Back to Users</a></p></div>
</div>

@if($shownPassword)
<div class="alert warning" role="status">
  <strong>Initial password. It is shown only once, copy it now and pass it on securely:</strong>
  <div class="pw-once">{{ $shownPassword }}</div>
</div>
@endif

<div class="form-grid">
<section class="panel">
  <h2>Details</h2>
  <dl class="kv" style="margin-bottom:16px">
    <dt>Type</dt><dd>{{ $target->typeLabel() }}</dd>
    <dt>Account</dt><dd>{{ $target->parent ? $target->parent->name.' ('.$target->parent->email.')' : 'Own account' }}</dd>
    <dt>Email verified</dt><dd>@if($target->hasVerifiedEmail())<span class="txt-ok">Verified {{ $target->email_verified_at->format('Y-m-d H:i') }}</span>@else<span class="txt-warn">Not verified</span>@endif</dd>
    <dt>Status</dt><dd>@if($target->disabled_at)<span class="txt-bad">Suspended {{ $target->disabled_at->format('Y-m-d H:i') }}</span>@else<span class="txt-ok">Active</span>@endif</dd>
    <dt>Registered</dt><dd>{{ $target->created_at?->format('Y-m-d H:i') }}</dd>
    <dt>Last sign-in</dt><dd>{{ $target->last_login_at?->format('Y-m-d H:i') ?? 'Never' }}</dd>
    @if($target->parent_id === null)<dt>Usage</dt><dd class="num">{{ $devicesCount }} of {{ $target->device_limit }} devices, {{ $fs($storageBytes) }} of {{ $fs($target->quota_bytes) }}</dd>@endif
  </dl>
  <form method="POST" action="{{ route('users.update', $target->id) }}">
    @csrf @method('PUT')
    <div class="field"><label for="u-name">Name</label><input id="u-name" type="text" name="name" value="{{ old('name', $target->name) }}" required maxlength="120"></div>
    <div class="field"><label for="u-email">Email</label><input id="u-email" type="email" name="email" value="{{ old('email', $target->email) }}" required></div>
    <div class="field"><label for="u-company">Company</label><input id="u-company" type="text" name="company" value="{{ old('company', $target->company) }}" maxlength="120"></div>
    @if($target->parent_id === null)
    <div class="field"><label for="u-role">Role</label>
      <select id="u-role" name="role" @disabled($self)>
        <option value="admin" @selected(old('role', $target->role) === 'admin')>Administrator</option>
        <option value="owner" @selected(old('role', $target->role) === 'owner')>Account owner</option>
      </select>
      @if($self)<input type="hidden" name="role" value="{{ $target->role }}"><div class="hint">You cannot change your own role.</div>@endif
    </div>
    @else
      @include('users._perms', ['selectedPreset' => null, 'selectedPerms' => $selectedPerms])
    @endif
    <div class="field"><label for="u-pw">New password</label><input id="u-pw" type="password" name="password" autocomplete="new-password" minlength="8"><div class="hint">Leave empty to keep the current password.</div></div>
    <div class="form-actions"><button class="btn" type="submit"><x-icon name="save"/>Save</button></div>
  </form>
</section>

<div>
@if($target->parent_id === null)
<section class="panel" style="margin-bottom:24px">
  <h2>Limits</h2>
  <form method="POST" action="{{ route('users.limits', $target->id) }}">
    @csrf @method('PUT')
    <div class="field"><label for="l-dev">Device limit</label><input id="l-dev" type="number" name="device_limit" min="0" max="100000" value="{{ old('device_limit', $target->device_limit) }}" required></div>
    <div class="field"><label for="l-q">Storage quota (MB)</label><input id="l-q" type="number" name="quota_mb" min="0" max="10485760" value="{{ old('quota_mb', intdiv((int) $target->quota_bytes, 1048576)) }}" required></div>
    <div class="form-actions"><button class="btn" type="submit"><x-icon name="save"/>Save limits</button></div>
  </form>
</section>
@endif

<section class="panel">
  <h2>Actions</h2>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    @if(! $target->hasVerifiedEmail())
      <form method="POST" action="{{ route('users.verify', $target->id) }}">@csrf<button class="btn secondary" type="submit"><x-icon name="user-check"/>Mark email verified</button></form>
      <form method="POST" action="{{ route('users.resend', $target->id) }}">@csrf<button class="btn secondary" type="submit"><x-icon name="refresh"/>Resend verification email</button></form>
    @endif
    @if($target->disabled_at)
      <form method="POST" action="{{ route('users.enable', $target->id) }}">@csrf<button class="btn secondary" type="submit"><x-icon name="user-check"/>Re-enable</button></form>
    @elseif(! $self)
      <form method="POST" action="{{ route('users.suspend', $target->id) }}" data-confirm="Suspend {{ $target->name }}? They are signed out and cannot sign in until re-enabled.">@csrf<button class="btn warning" type="submit"><x-icon name="user-x"/>Suspend</button></form>
    @endif
    @if(! $self)
      <button type="button" class="btn danger outline" data-open="dlg-delete"><x-icon name="trash"/>Delete user</button>
    @endif
  </div>
  @if($self)<p class="muted" style="margin-top:12px">You cannot suspend or delete yourself.</p>@endif
</section>
</div>
</div>

@if(! $self)
<dialog id="dlg-delete">
  <form method="POST" action="{{ route('users.destroy', $target->id) }}">
    @csrf @method('DELETE')
    <div class="dlg-head"><h2>Delete {{ $target->name }}?</h2></div>
    <div class="dlg-body">
      <p>This permanently deletes <strong>{{ $target->name }}</strong> ({{ $target->email }}).
      @if($target->parent_id === null) All of their devices, files, playlists, broadcasts and team members are removed, and their stored files are deleted from the disk.@endif
      This cannot be undone.</p>
    </div>
    <div class="dlg-foot"><button type="button" class="btn secondary" data-close><x-icon name="x"/>Cancel</button><button type="submit" class="btn danger"><x-icon name="trash"/>Delete {{ $target->name }}</button></div>
  </form>
</dialog>
@endif
@endsection
