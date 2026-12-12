@php
  $map = ['playing'=>'ok','online'=>'ok','successful'=>'ok','stopped'=>'','offline'=>'bad','failed'=>'bad','error'=>'bad','queued'=>'warn','sent'=>'info','idle'=>'','downloading'=>'info'];
  $cls = $map[$state] ?? '';
  if ($state === 'online') { $cls .= ' live'; }
  if ($state === 'offline') { $cls .= ' dot-off'; }
@endphp
<span class="badge {{ $cls }}">{{ $label ?? ucfirst(str_replace('_',' ',$state)) }}</span>
