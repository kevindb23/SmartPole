@extends('layouts.app')
@section('title', 'Apps')
@section('content')
@php($manage = auth()->user()->hasPermission('playlists.manage'))
<div class="page-head">
  <div><h1>Apps</h1><p class="muted">Apps are widgets such as clocks, weather and scrolling text that you add to playlists as tracks.</p></div>
  @if($manage)<button type="button" class="btn" data-open="dlg-app"><x-icon name="plus"/>New app</button>@endif
</div>
<section class="panel flush">
  @if($apps->isEmpty())
    @include('partials.empty', ['text' => 'No apps yet.'])
  @else
  <div class="table-wrap"><table>
    <thead><tr><th>Name</th><th>Type</th><th class="num">Used in tracks</th><th></th></tr></thead>
    <tbody>
    @foreach($apps as $a)
      <tr>
        <td><a href="{{ route('apps.show', $a) }}">{{ $a->name }}</a></td>
        <td>{{ $types[$a->type] ?? $a->type }}</td>
        <td class="num">{{ $a->tracks_count }}</td>
        <td class="actions-col">
          <a class="btn secondary small" href="{{ route('apps.show', $a) }}"><x-icon name="pencil"/>{{ $manage ? 'Edit' : 'View' }}</a>
          @if($manage)@include('partials.delete-form', ['action' => route('apps.destroy', $a), 'confirm' => 'Delete this app?'.($a->tracks_count ? ' It is used in '.$a->tracks_count.' track(s), which will be removed.' : '')])@endif
        </td>
      </tr>
    @endforeach
    </tbody></table></div>
  @endif
</section>
@if($manage)
<dialog id="dlg-app" class="wide">
  <form method="POST" action="{{ route('apps.store') }}" data-app-form>
    @csrf
    <div class="dlg-head"><h2>New app</h2></div>
    <div class="dlg-body">
      @php($firstType = old('type', array_key_first($types)))
      <div class="form-row">
        <div class="field"><label for="na-name">Name</label><input id="na-name" type="text" name="name" value="{{ old('name') }}" required maxlength="120"></div>
        <div class="field"><label for="na-type">Type</label><select id="na-type" name="type" data-type-select>@foreach($types as $k => $v)<option value="{{ $k }}" @selected($firstType === $k)>{{ $v }}</option>@endforeach</select></div>
      </div>
      @include('partials.app-config', ['types' => $types, 'selected' => $firstType, 'config' => [], 'prefix' => 'na'])
    </div>
    <div class="dlg-foot"><button type="button" class="btn secondary" data-close><x-icon name="x"/>Cancel</button><button type="submit" class="btn"><x-icon name="plus"/>Create app</button></div>
  </form>
</dialog>
@endif
@endsection
@push('scripts')<script src="{{ \App\Support\Assets::url('js/apps.js') }}" defer></script>@endpush
