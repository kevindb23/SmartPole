{{-- vars: $settings (array). Posts settings[key]. --}}
@php
  $s = array_merge(\App\Models\Device::DEFAULT_SETTINGS, $settings ?? []);
  $bools = ['start_on_boot' => 'Start the player when the device boots', 'auto_restart' => 'Restart the player automatically after a crash', 'legacy_player' => 'Use the legacy player (older devices)', 'restart_network_on_error' => 'Restart the network connection on errors', 'max_volume' => 'Force maximum volume'];
@endphp
@foreach($bools as $key => $label)
  <input type="hidden" name="settings[{{ $key }}]" value="0">
  <label class="check"><input type="checkbox" name="settings[{{ $key }}]" value="1" @checked(old('settings.'.$key, $s[$key]))> {{ $label }}</label>
@endforeach
<div class="field" style="max-width:200px;margin-top:8px"><label for="{{ $prefix ?? 's' }}-brightness">Brightness (%)</label>
  <input id="{{ $prefix ?? 's' }}-brightness" type="number" min="0" max="100" name="settings[brightness]" value="{{ old('settings.brightness', $s['brightness']) }}"></div>
