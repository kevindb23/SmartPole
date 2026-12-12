{{-- vars: $presets, $permissionLabels, $selectedPreset (nullable), $selectedPerms (array) --}}
<div class="field"><label for="preset">Role preset</label>
  <select id="preset" name="preset">
    <option value="">Custom only (use the boxes below)</option>
    @foreach($presets as $key => $p)
      <option value="{{ $key }}" @selected(old('preset', $selectedPreset ?? null) === $key)>{{ $p['label'] }} ({{ $p['permissions'] === 'all' ? 'all permissions' : implode(', ', $p['permissions']) }})</option>
    @endforeach
  </select>
  <div class="hint">The preset and the boxes are added together.</div>
</div>
<div class="field"><span class="label">Extra permissions</span>
  <div class="check-list">
  @foreach($permissionLabels as $key => $label)
    <label class="check"><input type="checkbox" name="permissions[]" value="{{ $key }}" @checked(in_array($key, old('permissions', $selectedPerms ?? []), true))> {{ $label }}</label>
  @endforeach
  </div>
</div>
