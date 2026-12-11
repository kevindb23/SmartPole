{{-- vars: $types (type => label), $selected (type), $config (array|null), $prefix (id prefix). One fieldset per type; only the selected one is enabled. --}}
@php($c = fn($k, $d = '') => old('config.'.$k, $config[$k] ?? $d))
@foreach($types as $type => $label)
  @php($on = $type === $selected)
  <fieldset data-config-type="{{ $type }}" @if(!$on) class="hidden" disabled @endif>
    <legend>{{ $label }} settings</legend>
    @switch($type)
      @case('scrolling_text')
        <div class="field"><label for="{{ $prefix }}-text">Text</label><textarea id="{{ $prefix }}-text" name="config[text]" maxlength="1000">{{ $c('text') }}</textarea></div>
        <div class="form-row">
          <div class="field"><label for="{{ $prefix }}-speed">Speed</label><select id="{{ $prefix }}-speed" name="config[speed]">@foreach(['slow'=>'Slow','normal'=>'Normal','fast'=>'Fast'] as $k=>$v)<option value="{{ $k }}" @selected($c('speed','normal') === $k)>{{ $v }}</option>@endforeach</select></div>
          <div class="field"><label for="{{ $prefix }}-fs">Font size (px)</label><input id="{{ $prefix }}-fs" type="number" min="8" max="400" name="config[font_size]" value="{{ $c('font_size', 48) }}"></div>
          <div class="field"><label for="{{ $prefix }}-tc">Text color</label><input id="{{ $prefix }}-tc" type="color" name="config[text_color]" value="{{ $c('text_color', '#ffffff') }}"></div>
          <div class="field"><label for="{{ $prefix }}-bc">Background</label><input id="{{ $prefix }}-bc" type="color" name="config[background_color]" value="{{ $c('background_color', '#000000') }}"></div>
        </div>
        @break
      @case('clock')
      @case('compact_clock')
        <div class="form-row">
          <div class="field"><label for="{{ $prefix }}-{{ $type }}-fmt">Format</label><select id="{{ $prefix }}-{{ $type }}-fmt" name="config[format]"><option value="24h" @selected($c('format','24h') === '24h')>24 hour</option><option value="12h" @selected($c('format','24h') === '12h')>12 hour</option></select></div>
          <div class="field"><label for="{{ $prefix }}-{{ $type }}-tz">Time zone</label><input id="{{ $prefix }}-{{ $type }}-tz" type="text" name="config[timezone]" value="{{ $c('timezone') }}" placeholder="Device time zone"></div>
          <div class="field"><label for="{{ $prefix }}-{{ $type }}-tc">Text color</label><input id="{{ $prefix }}-{{ $type }}-tc" type="color" name="config[text_color]" value="{{ $c('text_color', '#ffffff') }}"></div>
          <div class="field"><label for="{{ $prefix }}-{{ $type }}-bc">Background</label><input id="{{ $prefix }}-{{ $type }}-bc" type="color" name="config[background_color]" value="{{ $c('background_color', '#000000') }}"></div>
        </div>
        <input type="hidden" name="config[show_seconds]" value="0"><input type="hidden" name="config[show_date]" value="0">
        <label class="check"><input type="checkbox" name="config[show_seconds]" value="1" @checked($c('show_seconds', 0))> Show seconds</label>
        <label class="check"><input type="checkbox" name="config[show_date]" value="1" @checked($c('show_date', 1))> Show date</label>
        @break
      @case('weather')
      @case('compact_weather')
        <div class="form-row">
          <div class="field"><label for="{{ $prefix }}-{{ $type }}-city">City</label><input id="{{ $prefix }}-{{ $type }}-city" type="text" name="config[city]" value="{{ $c('city') }}" maxlength="120"></div>
          <div class="field"><label for="{{ $prefix }}-{{ $type }}-u">Units</label><select id="{{ $prefix }}-{{ $type }}-u" name="config[units]"><option value="metric" @selected($c('units','metric') === 'metric')>Celsius</option><option value="imperial" @selected($c('units','metric') === 'imperial')>Fahrenheit</option></select></div>
        </div>
        @break
      @case('digital_board')
        <div class="field"><label for="{{ $prefix }}-title">Title</label><input id="{{ $prefix }}-title" type="text" name="config[title]" value="{{ $c('title') }}" maxlength="190"></div>
        <div class="field"><label for="{{ $prefix }}-lines">Lines</label><textarea id="{{ $prefix }}-lines" name="config[lines]" maxlength="4000">{{ $c('lines') }}</textarea><div class="hint">One entry per line.</div></div>
        <div class="form-row">
          <div class="field"><label for="{{ $prefix }}-btc">Text color</label><input id="{{ $prefix }}-btc" type="color" name="config[text_color]" value="{{ $c('text_color', '#ffffff') }}"></div>
          <div class="field"><label for="{{ $prefix }}-bbc">Background</label><input id="{{ $prefix }}-bbc" type="color" name="config[background_color]" value="{{ $c('background_color', '#000000') }}"></div>
        </div>
        @break
    @endswitch
  </fieldset>
@endforeach
