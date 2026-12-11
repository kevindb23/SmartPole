{{-- vars: $item (model with date_from,date_to,time_from,time_to,weekdays) --}}
@php
  $fmtT = fn($t) => $t ? substr((string)$t, 0, 5) : '';
  $fmtD = fn($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('Y-m-d') : '';
  $o = fn($k, $v) => ($plain ?? false) ? $v : old($k, $v);
@endphp
<div class="form-row">
  <div class="field"><label>Start date<input type="date" name="date_from" value="{{ $o('date_from', $fmtD($item->date_from ?? null)) }}"></label></div>
  <div class="field"><label>End date<input type="date" name="date_to" value="{{ $o('date_to', $fmtD($item->date_to ?? null)) }}"></label></div>
  <div class="field"><label>Start time<input type="time" name="time_from" value="{{ $o('time_from', $fmtT($item->time_from ?? null)) }}"></label></div>
  <div class="field"><label>End time<input type="time" name="time_to" value="{{ $o('time_to', $fmtT($item->time_to ?? null)) }}"></label></div>
</div>
<div class="field"><label>Days</label>@include('partials.weekdays', ['mask' => $item->weekdays ?? 127, 'plain' => $plain ?? false])
  <div class="hint">Leave dates and times empty to play all the time.</div></div>
