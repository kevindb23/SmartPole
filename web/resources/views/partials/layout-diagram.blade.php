{{-- vars: $rects (list of [x,y,w,h] percentages) --}}
<div class="diagram" aria-hidden="true">
  @foreach($rects as $i => $r)
    <i style="left:{{ $r[0] }}%;top:{{ $r[1] }}%;width:{{ $r[2] }}%;height:{{ $r[3] }}%">{{ $i + 1 }}</i>
  @endforeach
</div>
