@extends('layouts.app')
@php($title = $kind === 'advertising' ? 'Advertising playlists' : 'Loopback playlists')
@section('title', $title)
@section('content')
@php($manage = auth()->user()->hasPermission('playlists.manage'))
<div class="page-head">
  <div><h1>{{ $title }}</h1>
    <p class="muted">@if($kind === 'advertising')Advertising tracks play at set intervals over the main content.@else Loopback tracks play one after another in a continuous loop.@endif</p></div>
  @if($manage)<button type="button" class="btn" data-open="dlg-new"><x-icon name="plus"/>New playlist</button>@endif
</div>

<section class="panel flush">
  @if($manage)
  <div class="toolbar"><button type="submit" form="bulk-form" class="btn danger outline" id="bulk-delete" disabled><x-icon name="trash"/>Delete selected</button></div>
  <form id="bulk-form" method="POST" action="{{ route('playlists.destroy-many') }}" data-confirm="Delete the selected playlists? They are removed from any broadcast that uses them.">@csrf @method('DELETE')</form>
  @endif
  @if($playlists->isEmpty())
    @include('partials.empty', ['text' => 'No playlists yet.'])
  @else
  <div class="table-wrap"><table data-bulk-table>
    <thead><tr>@if($manage)<th class="check-col"><input type="checkbox" data-select-all aria-label="Select all"></th>@endif<th>Name</th><th>Description</th><th class="num">Tracks</th><th class="num">Broadcasts</th></tr></thead>
    <tbody>
    @foreach($playlists as $p)
      <tr>
        @if($manage)<td class="check-col"><input type="checkbox" name="ids[]" value="{{ $p->id }}" form="bulk-form" data-row-check aria-label="Select {{ $p->name }}"></td>@endif
        <td><a href="{{ route('playlists.show', $p) }}">{{ $p->name }}</a></td>
        <td class="muted">{{ \Illuminate\Support\Str::limit($p->description, 80) }}</td>
        <td class="num">{{ $p->tracks_count }}</td>
        <td class="num">{{ $p->broadcasts_count }}</td>
      </tr>
    @endforeach
    </tbody></table></div>
  @endif
</section>

@if($manage)
<dialog id="dlg-new">
  <form method="POST" action="{{ route('playlists.store', $kind) }}">
    @csrf
    <div class="dlg-head"><h2>New {{ $kind }} playlist</h2></div>
    <div class="dlg-body">
      <div class="field"><label for="np-name">Name</label><input id="np-name" type="text" name="name" required maxlength="120"></div>
      <div class="field"><label for="np-desc">Description</label><textarea id="np-desc" name="description" maxlength="1000"></textarea></div>
    </div>
    <div class="dlg-foot"><button type="button" class="btn secondary" data-close><x-icon name="x"/>Cancel</button><button type="submit" class="btn"><x-icon name="plus"/>Create playlist</button></div>
  </form>
</dialog>
@endif
@endsection
