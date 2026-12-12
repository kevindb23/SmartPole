{{-- Screen size, preset or custom layout, focus box. Built by public/js/layout-editor.js from the JSON below. --}}
<section class="panel" id="layout-editor" data-save-url="{{ route('broadcasts.screen', $broadcast) }}" @if(! $manage) data-readonly="1" @endif>
  <h2>Screen and layout</h2>
  <p class="muted">Draw the screen at its real aspect ratio, place boxes where the content goes, and drag playlists onto the boxes. The focus box is the part of the screen a small display shows first.</p>
  <script type="application/json" id="le-config">@json($editor)</script>

  <div class="le-bar">
    <div class="seg" role="group" aria-label="Layout type">
      <button type="button" class="seg-btn" data-le-mode="preset" aria-pressed="{{ $broadcast->layout_mode === 'custom' ? 'false' : 'true' }}">Preset layouts</button>
      <button type="button" class="seg-btn" data-le-mode="custom" aria-pressed="{{ $broadcast->layout_mode === 'custom' ? 'true' : 'false' }}">Custom layout</button>
    </div>
    <div class="field"><label for="le-size">Screen size</label>
      <select id="le-size">@foreach($screenPresets as $k => $p)<option value="{{ $k }}" @selected($broadcast->screen_preset === $k)>{{ $p['label'] }}</option>@endforeach<option value="custom" @selected($broadcast->screen_preset === 'custom')>Custom size</option></select></div>
    <div class="field le-num"><label for="le-w">Width (px)</label><input id="le-w" type="number" min="{{ config('signage.screen_min') }}" max="{{ config('signage.screen_max') }}" value="{{ $broadcast->screen_width }}"></div>
    <div class="field le-num"><label for="le-h">Height (px)</label><input id="le-h" type="number" min="{{ config('signage.screen_min') }}" max="{{ config('signage.screen_max') }}" value="{{ $broadcast->screen_height }}"></div>
    <label class="le-check"><input type="checkbox" id="le-grid"> Grid</label>
    <label class="le-check"><input type="checkbox" id="le-snap" checked> Snap and guides</label>
  </div>

  <div class="le-main">
    <div class="le-stage">
      <div class="le-wrap"><div class="le-canvas" id="le-canvas" tabindex="0" aria-label="Screen canvas. Arrow keys move the selected box."></div></div>
      <p class="muted le-info" id="le-info" aria-live="polite"></p>
    </div>
    <aside class="le-side">
      <div class="le-group" id="le-palette">
        <h3>Add</h3>
        <div class="le-tile" id="le-template" draggable="true" title="Drag onto the screen">Box template</div>
        <button type="button" class="btn secondary small" id="le-add"><x-icon name="plus"/>Add box</button>
      </div>
      <div class="le-group">
        <h3>Playlists</h3>
        <p class="muted">Drag a playlist onto a box.</p>
        <div class="le-chips" id="le-playlists"></div>
      </div>
      <div class="le-group" id="le-inspector" hidden>
        <h3>Selected box</h3>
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
        <div class="field le-content"><label>Content</label>
          <ul class="picked" id="le-content"></ul>
          <div class="pick-add"><select id="le-add-pl" aria-label="Add a playlist to this box"><option value="">Choose a playlist</option></select><button type="button" class="btn secondary small" id="le-add-pl-btn"><x-icon name="plus"/>Add</button></div>
        </div>
      </div>
    </aside>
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
