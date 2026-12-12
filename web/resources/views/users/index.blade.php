@extends('layouts.app')
@section('title', 'Users')
@section('content')
@php($fs = fn($b) => \Illuminate\Support\Number::fileSize((int) $b, 1))
<div class="page-head">
  <div><h1>Users</h1><p class="muted">Everyone who can sign in to this installation: self-registered accounts, users you created, and team members added by account owners.</p></div>
  <a class="btn" href="{{ route('users.create') }}"><x-icon name="plus"/>Create user</a>
</div>

<section class="panel flush">
  <form method="GET" action="{{ route('users.index') }}" class="filters">
    <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="Search name, email, company" aria-label="Search">
    <select name="type" aria-label="Type">
      <option value="">All types</option>
      @foreach($types as $key => $label)<option value="{{ $key }}" @selected($filters['type'] === $key)>{{ $label }}</option>@endforeach
    </select>
    <select name="verified" aria-label="Email verified">
      <option value="">Verified or not</option>
      <option value="yes" @selected($filters['verified'] === 'yes')>Verified</option>
      <option value="no" @selected($filters['verified'] === 'no')>Not verified</option>
    </select>
    <select name="status" aria-label="Account status">
      <option value="">Active or suspended</option>
      <option value="active" @selected($filters['status'] === 'active')>Active</option>
      <option value="suspended" @selected($filters['status'] === 'suspended')>Suspended</option>
    </select>
    <button class="btn" type="submit"><x-icon name="search"/>Filter</button>
    @if(array_filter($filters))<a href="{{ route('users.index') }}">Clear</a>@endif
  </form>
  <div class="toolbar">
    <button type="submit" form="bulk-suspend" class="btn warning" data-bulk-button disabled><x-icon name="user-x"/>Suspend selected</button>
    <button type="submit" form="bulk-delete-form" class="btn danger outline" data-bulk-button disabled><x-icon name="trash"/>Delete selected</button>
    <span class="muted" data-bulk-count>None selected</span>
  </div>
  <form id="bulk-suspend" method="POST" action="{{ route('users.suspend-many') }}" data-confirm="Suspend the selected users? They are signed out and cannot sign in until you re-enable them." data-confirm-list>@csrf</form>
  <form id="bulk-delete-form" method="POST" action="{{ route('users.destroy-many') }}" data-confirm="Delete the selected users? Deleting an account owner permanently removes their devices, files and data. This cannot be undone." data-confirm-list>@csrf @method('DELETE')</form>

  @if($users->isEmpty())
    @include('partials.empty', ['text' => 'No users match these filters.'])
  @else
  <div class="table-wrap"><table class="compact" data-bulk-table>
    <thead><tr>
      <th class="check-col"><input type="checkbox" data-select-all aria-label="Select all"></th>
      <th>Name</th><th>Email</th><th>Type</th><th>Role</th><th>Account</th><th>Email verified</th><th>Status</th>
      <th class="num">Devices</th><th class="num">Storage</th><th>Registered</th><th>Last sign-in</th>
    </tr></thead>
    <tbody>
    @foreach($users as $u)
      <tr>
        <td class="check-col"><input type="checkbox" name="ids[]" value="{{ $u->id }}" form="bulk-suspend" data-row-check data-name="{{ $u->name }}" aria-label="Select {{ $u->name }}"></td>
        <td class="nowrap"><a href="{{ route('users.edit', $u->id) }}">{{ $u->name }}</a></td>
        <td>{{ $u->email }}</td>
        <td class="nowrap"><span class="@if($u->typeKey()==='admin') txt-info @elseif($u->typeKey()==='signup') txt-warn @elseif($u->typeKey()==='admin_created') txt-ok @else muted @endif">{{ $u->typeLabel() }}</span></td>
        <td>{{ ucfirst($u->role) }}</td>
        <td class="nowrap">@if($u->parent){{ $u->parent->name }}@else<span class="muted">Own account</span>@endif</td>
        <td class="nowrap">@if($u->hasVerifiedEmail())<span class="txt-ok">Verified</span>@else<span class="txt-warn">Not verified</span>@endif</td>
        <td>@if($u->disabled_at)<span class="txt-bad">Suspended</span>@else<span class="txt-ok">Active</span>@endif</td>
        <td class="num">@if($u->parent_id === null){{ $devices[$u->id] ?? 0 }}@else<span class="muted">-</span>@endif</td>
        <td class="num">@if($u->parent_id === null){{ $fs($storage[$u->id] ?? 0) }}@else<span class="muted">-</span>@endif</td>
        <td class="nowrap">{{ $u->created_at?->format('Y-m-d') }}</td>
        <td class="nowrap">{{ $u->last_login_at?->format('Y-m-d H:i') ?? 'Never' }}</td>
      </tr>
    @endforeach
    </tbody></table></div>
  <div class="pager">
    <span class="muted">Page {{ $users->currentPage() }} of {{ $users->lastPage() }}, {{ $users->total() }} users</span>
    @if($users->previousPageUrl())<a href="{{ $users->previousPageUrl() }}">Previous</a>@endif
    @if($users->nextPageUrl())<a href="{{ $users->nextPageUrl() }}">Next</a>@endif
  </div>
  @endif
</section>
@endsection
