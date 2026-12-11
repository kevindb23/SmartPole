{{-- vars: $tabs (key => label), $current, $params (route params array) --}}
<nav class="tabs" aria-label="Sections">
  @foreach($tabs as $key => $label)
    <a href="{{ request()->url() }}?tab={{ $key }}" @if($current === $key) aria-current="page" @endif>{{ $label }}</a>
  @endforeach
</nav>
