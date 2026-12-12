@extends('layouts.app')
@section('title', 'Profile')
@section('content')
@php
  $fs = fn($b) => \Illuminate\Support\Number::fileSize((int)$b, 1);
  $tabs = ['general' => 'General', 'profile' => 'Profile'];
  if($user->isOwner()) $tabs['users'] = 'Users';
  if(!isset($tabs[$tab])) $tab = 'general';
@endphp
<div class="page-head"><h1>Profile</h1></div>
@include('partials.tabs', ['tabs' => $tabs, 'current' => $tab])

@if($tab === 'general')
<section class="panel narrow">
  <h2>Account</h2>
  <dl class="kv">
    <dt>Account owner</dt><dd>{{ $account->name }} ({{ $account->email }})</dd>
    <dt>Company</dt><dd>{{ $account->company ?: 'Not set' }}</dd>
    <dt>Files</dt><dd class="num">{{ $usage['files_count'] }} files, {{ $fs($usage['files_bytes']) }} of {{ $fs($account->quota_bytes) }}</dd>
    <dt>Devices</dt><dd class="num">{{ $usage['devices_count'] }} of {{ $account->device_limit }}</dd>
    <dt>Time zone</dt><dd>{{ $user->timezone }}</dd>
  </dl>
</section>

@elseif($tab === 'profile')
<div class="grid cols-2">
<section class="panel">
  <h2>Your details</h2>
  <form method="POST" action="{{ route('profile.update') }}">
    @csrf @method('PUT')
    <div class="field"><label for="p-name">Name</label><input id="p-name" type="text" name="name" value="{{ old('name', $user->name) }}" required></div>
    <div class="field"><label for="p-email">Email</label><input id="p-email" type="email" name="email" value="{{ old('email', $user->email) }}" required></div>
    <div class="field"><label for="p-company">Company</label><input id="p-company" type="text" name="company" value="{{ old('company', $user->company) }}"></div>
    <div class="field"><label for="p-tz">Time zone</label>
      <select id="p-tz" name="timezone">@foreach($timezones as $tz)<option value="{{ $tz }}" @selected(old('timezone', $user->timezone) === $tz)>{{ $tz }}</option>@endforeach</select></div>
    <div class="form-actions"><button class="btn" type="submit"><x-icon name="save"/>Save details</button></div>
  </form>
</section>
<section class="panel">
  <h2>Change password</h2>
  <form method="POST" action="{{ route('profile.password') }}">
    @csrf @method('PUT')
    <div class="field"><label for="cp">Current password</label><input id="cp" type="password" name="current_password" required autocomplete="current-password"></div>
    <div class="field"><label for="np">New password</label><input id="np" type="password" name="password" required autocomplete="new-password"></div>
    <div class="field"><label for="npc">Confirm new password</label><input id="npc" type="password" name="password_confirmation" required autocomplete="new-password"></div>
    <div class="form-actions"><button class="btn" type="submit"><x-icon name="key"/>Change password</button></div>
  </form>
</section>
</div>

@elseif($tab === 'users')
<section class="panel flush">
  <div class="panel-head"><h2>Virtual users</h2><button type="button" class="btn" data-open="dlg-user-new"><x-icon name="plus"/>Add user</button></div>
  @if($virtualUsers->isEmpty())
    @include('partials.empty', ['text' => 'No virtual users yet. Add a user to give a colleague limited access to this account.'])
  @else
  <div class="table-wrap"><table>
    <thead><tr><th>Name</th><th>Email</th><th>Permissions</th><th></th></tr></thead>
    <tbody>
    @foreach($virtualUsers as $vu)
      <tr>
        <td>{{ $vu->name }}</td><td>{{ $vu->email }}</td>
        <td>@forelse(($vu->permissions ?? []) as $pk)<span class="badge info">{{ $permissions[$pk] ?? $pk }}</span> @empty <span class="muted">View only</span>@endforelse</td>
        <td class="actions-col">
          <button type="button" class="btn secondary small" data-open="dlg-user-{{ $vu->id }}"><x-icon name="pencil"/>Edit</button>
          @include('partials.delete-form', ['action' => route('profile.users.destroy', $vu), 'confirm' => 'Delete user '.$vu->name.'?'])
        </td>
      </tr>
    @endforeach
    </tbody></table></div>
  @endif
</section>

<dialog id="dlg-user-new">
  <form method="POST" action="{{ route('profile.users.store') }}">
    @csrf
    <div class="dlg-head"><h2>Add user</h2></div>
    <div class="dlg-body">
      <div class="field"><label for="nu-name">Name</label><input id="nu-name" type="text" name="name" required></div>
      <div class="field"><label for="nu-email">Email</label><input id="nu-email" type="email" name="email" required></div>
      <div class="field"><label for="nu-pw">Password</label><input id="nu-pw" type="password" name="password" required autocomplete="new-password"></div>
      <fieldset><legend>Permissions</legend>
        @foreach($permissions as $key => $desc)<label class="check"><input type="checkbox" name="permissions[]" value="{{ $key }}"> {{ $desc }}</label>@endforeach
      </fieldset>
    </div>
    <div class="dlg-foot"><button type="button" class="btn secondary" data-close><x-icon name="x"/>Cancel</button><button type="submit" class="btn"><x-icon name="plus"/>Add user</button></div>
  </form>
</dialog>
@foreach($virtualUsers as $vu)
<dialog id="dlg-user-{{ $vu->id }}">
  <form method="POST" action="{{ route('profile.users.update', $vu) }}">
    @csrf @method('PUT')
    <div class="dlg-head"><h2>Edit {{ $vu->name }}</h2></div>
    <div class="dlg-body">
      <div class="field"><label for="eu-name-{{ $vu->id }}">Name</label><input id="eu-name-{{ $vu->id }}" type="text" name="name" value="{{ $vu->name }}" required></div>
      <div class="field"><label for="eu-email-{{ $vu->id }}">Email</label><input id="eu-email-{{ $vu->id }}" type="email" name="email" value="{{ $vu->email }}" required></div>
      <div class="field"><label for="eu-pw-{{ $vu->id }}">New password</label><input id="eu-pw-{{ $vu->id }}" type="password" name="password" autocomplete="new-password"><div class="hint">Leave empty to keep the current password.</div></div>
      <fieldset><legend>Permissions</legend>
        @foreach($permissions as $key => $desc)<label class="check"><input type="checkbox" name="permissions[]" value="{{ $key }}" @checked(in_array($key, $vu->permissions ?? [], true))> {{ $desc }}</label>@endforeach
      </fieldset>
    </div>
    <div class="dlg-foot"><button type="button" class="btn secondary" data-close><x-icon name="x"/>Cancel</button><button type="submit" class="btn"><x-icon name="save"/>Save</button></div>
  </form>
</dialog>
@endforeach
@endif
@endsection
