{{-- Screen size, preset or custom layout, focus box. Built by public/js/layout-editor.js from the JSON below. --}}
<section class="panel" id="layout-editor" data-save-url="{{ route('broadcasts.screen', $broadcast) }}" @if(! $manage) data-readonly="1" @endif>
  <h2>Screen and layout</h2>
  <script type="application/json" id="le-config">@json($editor)</script>

  <div class="le-bar">
    <div class="seg" role="group" aria-label="Layout type">
      <button type="button" class="seg-btn" data-le-mode="preset" aria-pressed="{{ $broadcast->layout_mode === 'custom' ? 'false' : 'true' }}">Preset layouts</button>
      <button type="button" class="seg-btn" data-le-mode="custom" aria-pressed="{{ $broadcast->layout_mode === 'custom' ? 'true' : 'false' }}">Custom layout</button>
    </div>
    <div class="seg" role="group" aria-label="Orientation" title="Portrait turns the player screen upright. The screen size switches to match.">
      <button type="button" class="seg-btn" data-le-orient="landscape" aria-pressed="{{ $broadcast->orientation === 'portrait' ? 'false' : 'true' }}">Landscape</button>
      <button type="button" class="seg-btn" data-le-orient="portrait" aria-pressed="{{ $broadcast->orientation === 'portrait' ? 'true' : 'false' }}">Portrait</button>
    </div>
    <div class="field"><label for="le-size">Screen size</label>
      <select id="le-size">@foreach($screenPresets as $k => $p)<option value="{{ $k }}" @selected($broadcast->screen_preset === $k)>{{ $p['label'] }}</option>@endforeach<option value="custom" @selected($broadcast->screen_preset === 'custom')>Custom size</option></select></div>
    <div class="field le-num"><label for="le-w">Width (px)</label><input id="le-w" type="number" min="{{ config('signage.screen_min') }}" max="{{ config('signage.screen_max') }}" value="{{ $broadcast->screen_width }}"></div>
    <div class="field le-num"><label for="le-h">Height (px)</label><input id="le-h" type="number" min="{{ config('signage.screen_min') }}" max="{{ config('signage.screen_max') }}" value="{{ $broadcast->screen_height }}"></div>
    <label class="le-check"><input type="checkbox" id="le-grid"> Grid</label>
    <label class="le-check"><input type="checkbox" id="le-snap" checked> Snap and guides</label>
    <label class="le-check"><input type="checkbox" id="le-align-toggle" title="Switch alignment on or off for every box"> Align content in all boxes</label>
  </div>

  <div class="le-main">
    <div class="le-stage">
      <div class="le-wrap"><div class="le-canvas" id="le-canvas" tabindex="0" aria-label="Screen canvas" title="Arrow keys move the selected box. Alt turns snapping off."></div></div>
      <p class="muted le-info" id="le-info" aria-live="polite"></p>
    </div>
    <aside class="le-side">
      <div class="le-group" id="le-palette">
        <h3>Add</h3>
        <div class="le-tile" id="le-template" draggable="true" title="Drag onto the screen">Box template</div>
        <button type="button" class="btn secondary small" id="le-add"><x-icon name="plus"/>Add box</button>
      </div>
      <div class="le-group">
        <h3>Preview playlists</h3>
        <p class="muted">Drag to preview only. Choose playlists in the table below.</p>
        <div class="le-chips" id="le-playlists"></div>
        <button type="button" class="btn secondary small" id="le-clear-pv"><x-icon name="x"/>Clear previews</button>
      </div>
      <div class="le-group" id="le-inspector" hidden>
        <h3>Selected box</h3>
        <p class="muted le-note" id="le-fixed-note" hidden></p>
        <div class="field"><label for="le-name">Name</label><input id="le-name" type="text" maxlength="40"></div>
        <div class="le-xywh">
          <div class="field"><label for="le-x">X</label><input id="le-x" type="number" step="0.1"></div>
          <div class="field"><label for="le-y">Y</label><input id="le-y" type="number" step="0.1"></div>
          <div class="field"><label for="le-bw">W</label><input id="le-bw" type="number" step="0.1"></div>
          <div class="field"><label for="le-bh">H</label><input id="le-bh" type="number" step="0.1"></div>
        </div>
        <div class="le-row">
          <div class="seg" role="group" aria-label="Units"><button type="button" class="seg-btn" data-le-unit="pct" aria-pressed="true">%</button><button type="button" class="seg-btn" data-le-unit="px" aria-pressed="false">px</button></div>
          <div class="field"><label for="le-fit">Fit</label><select id="le-fit"><option value="contain">Contain</option><option value="cover">Cover</option><option value="stretch">Stretch</option></select></div>
        </div>
        <div class="le-row">
          <div class="seg" role="group" aria-label="Rotate box" title="Turns this box's content. 90 and 270 show a landscape box turned on its side, for a portrait screen on the player.">
            <button type="button" class="seg-btn" data-le-rot="0" aria-pressed="true" title="No turn">0&deg;</button>
            <button type="button" class="seg-btn" data-le-rot="90" aria-pressed="false" title="Turn the content 90 degrees clockwise">90&deg;</button>
            <button type="button" class="seg-btn" data-le-rot="180" aria-pressed="false" title="Turn the content upside down">180&deg;</button>
            <button type="button" class="seg-btn" data-le-rot="270" aria-pressed="false" title="Turn the content 90 degrees anticlockwise">270&deg;</button>
          </div>
        </div>
        <div class="le-tools" role="group" aria-label="Align">
          <button type="button" class="btn secondary small" data-le-align="left"><x-icon name="arrow-left"/>Left</button>
          <button type="button" class="btn secondary small" data-le-align="hcenter"><x-icon name="list"/>Centre</button>
          <button type="button" class="btn secondary small" data-le-align="right"><x-icon name="arrow-right"/>Right</button>
          <button type="button" class="btn secondary small" data-le-align="top"><x-icon name="arrow-up"/>Top</button>
          <button type="button" class="btn secondary small" data-le-align="vmiddle"><x-icon name="list"/>Middle</button>
          <button type="button" class="btn secondary small" data-le-align="bottom"><x-icon name="arrow-down"/>Bottom</button>
          <button type="button" class="btn secondary small" data-le-align="center"><x-icon name="check"/>Center on screen</button>
        </div>
        <div class="le-tools">
          <button type="button" class="btn secondary small" id="le-front"><x-icon name="arrow-up"/>Forward</button>
          <button type="button" class="btn secondary small" id="le-back"><x-icon name="arrow-down"/>Backward</button>
          <button type="button" class="btn secondary small" id="le-dup"><x-icon name="copy"/>Duplicate</button>
          <button type="button" class="btn danger small" id="le-del"><x-icon name="trash"/>Delete</button>
        </div>
        <label class="le-check"><input type="checkbox" id="le-focus"> Focus this box</label>
        <label class="le-check"><input type="checkbox" id="le-az-on"> Align content in this box</label>
      </div>
    </aside>
  </div>

  <div id="le-align-panel" class="le-align" hidden>
    <h3>Manual alignment</h3>
    <div class="le-az-src">
      <label for="le-az-source" title="Editor only, not saved. Remembered for this browser session.">Preview source</label>
      <input type="search" id="le-az-filter" placeholder="Filter files" aria-label="Filter preview source files">
      <select id="le-az-source"></select>
      <img id="le-az-thumb" class="le-az-thumb" alt="" hidden>
    </div>
    <div class="le-az-row">
      <div class="le-az-stagewrap" id="le-az-stagewrap">
        <div class="le-az-turn" id="le-az-turn"><div class="le-az-stage" id="le-az-stage" tabindex="0" aria-label="Content under the window" title="Drag to pan. Wheel to zoom. Arrow keys nudge by 0.5%. Alt turns snapping off.">
          <div class="le-az-content" id="le-az-content">
            <video id="le-az-video" muted loop playsinline preload="auto" hidden></video>
            <img id="le-az-img" alt="" draggable="false" hidden>
            <div class="le-src sample" id="le-az-sample" hidden></div>
          </div>
          <div class="le-shade" data-s="t"></div><div class="le-shade" data-s="b"></div><div class="le-shade" data-s="l"></div><div class="le-shade" data-s="r"></div>
          <div class="le-win" id="le-az-win"></div>
          <div class="le-guides" id="le-az-guides"></div>
        </div></div>
        <div class="le-az-player" id="le-az-player">
          <button type="button" class="btn secondary small" id="le-az-play"><x-icon name="play"/>Play</button>
          <button type="button" class="btn secondary small" id="le-az-pause"><x-icon name="stop"/>Pause</button>
          <input type="range" id="le-az-scrub" min="0" max="1" step="0.01" value="0" aria-label="Scrub the preview video">
          <span class="muted" id="le-az-time">0:00 / 0:00</span>
        </div>
        <div class="le-az-err" id="le-az-err" hidden></div>
      </div>
      <div class="le-az-side">
        <div class="field"><label for="le-az-zoom">Zoom</label>
          <div class="le-az-zoomrow"><input id="le-az-zoom" type="range" min="1" max="8" step="0.01" value="1"><input id="le-az-zoomn" title="Zoom 1 to 8" type="number" min="1" max="8" step="0.05" value="1"></div></div>
        <div class="le-xywh le-az-two">
          <div class="field"><label for="le-az-cx">Centre X (%)</label><input id="le-az-cx" type="number" min="0" max="100" step="0.5"></div>
          <div class="field"><label for="le-az-cy">Centre Y (%)</label><input id="le-az-cy" type="number" min="0" max="100" step="0.5"></div>
        </div>
        <div class="le-tools">
          <button type="button" class="btn secondary small" id="le-az-center"><x-icon name="check"/>Centre</button>
          <button type="button" class="btn secondary small" id="le-az-fitw"><x-icon name="arrow-left"/>Fit width</button>
          <button type="button" class="btn secondary small" id="le-az-reset"><x-icon name="refresh"/>Reset</button>
        </div>
        <div id="le-ref-wrap">
          <p class="muted">Content size unknown: reference size.</p>
          <div class="field"><label for="le-ref-size">Reference size</label>
            <select id="le-ref-size"><option value="1920x1080">1920 x 1080</option><option value="1280x720">1280 x 720</option><option value="3840x2160">3840 x 2160</option><option value="custom">Custom</option></select></div>
          <div class="le-xywh le-az-two">
            <div class="field"><label for="le-ref-w">Width (px)</label><input id="le-ref-w" type="number" min="160" max="7680"></div>
            <div class="field"><label for="le-ref-h">Height (px)</label><input id="le-ref-h" type="number" min="160" max="7680"></div>
          </div>
        </div>
      </div>
    </div>
    <p class="muted le-info" id="le-az-info" aria-live="polite"></p>
  </div>

  <div id="le-table-wrap" class="le-table" hidden>
    <h3>Boxes and playlists</h3>
    <div class="table-wrap"><table>
      <thead><tr><th>Box</th><th>Size</th><th>Position</th><th>Playlists</th><th>Align</th><th>Focus</th><th class="actions-col"></th></tr></thead>
      <tbody id="le-rows"></tbody>
    </table></div>
  </div>

  <div class="le-actions">
    <div class="field le-focus-mode"><label for="le-focus-mode">Small screens</label>
      <select id="le-focus-mode"><option value="none">Show the whole screen</option><option value="fit">Fit the focus box</option><option value="center">Centre on the focus box</option></select></div>
    <button type="button" class="btn secondary" id="le-undo"><x-icon name="arrow-left"/>Undo</button>
    <button type="button" class="btn secondary" id="le-redo"><x-icon name="arrow-right"/>Redo</button>
    @if($manage)<button type="button" class="btn" id="le-save"><x-icon name="save"/>Save layout</button>@endif
    <span class="le-msg" id="le-msg" role="status"></span>
  </div>
</section>

<section class="panel" id="layout-preview">
  <h2>Preview</h2>
  <div class="le-bar">
    <div class="field"><label for="pv-size">Preview as</label>
      <select id="pv-size"><option value="480x800">480 x 800 small portrait</option><option value="800x1280">800 x 1280 small tablet portrait</option><option value="1280x800">1280 x 800 tablet</option><option value="1280x720">1280 x 720 HD</option><option value="1920x1080">1920 x 1080 Full HD</option><option value="custom">Custom size</option></select></div>
    <div class="field le-num"><label for="pv-w">Width (px)</label><input id="pv-w" type="number" min="160" max="7680" value="480"></div>
    <div class="field le-num"><label for="pv-h">Height (px)</label><input id="pv-h" type="number" min="160" max="7680" value="800"></div>
  </div>
  <div class="le-preview-row">
    <figure><div class="le-pv" id="pv-design"></div><figcaption class="muted">Design screen</figcaption></figure>
    <figure><div class="le-pv" id="pv-display"></div><figcaption class="muted" id="pv-caption">Display</figcaption></figure>
  </div>
</section>
