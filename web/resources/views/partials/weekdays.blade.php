{{-- vars: $name (default weekdays), $mask (int bitmask, default 127) --}}
@php
  $mask = $mask ?? 127; $name = $name ?? 'weekdays';
  $days = ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];
  $old = ($plain ?? false) ? null : old($name);
@endphp
<div class="weekdays" role="group" aria-label="Days of the week">
  @foreach($days as $i => $d)
    @php($on = is_array($old) ? in_array((string)$i, array_map('strval', $old), true) : (($mask >> $i) & 1))
    <label><input type="checkbox" name="{{ $name }}[]" value="{{ $i }}" @checked($on)><span>{{ $d }}</span></label>
  @endforeach
</div>
