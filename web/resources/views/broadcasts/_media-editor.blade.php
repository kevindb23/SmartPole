{{-- Video and audio editing per box. Non-destructive: saved as an edit list with the broadcast. Built by public/js/media-editor.js from the JSON below. --}}
<section class="panel" id="media-editor" data-save-url="{{ route('broadcasts.media-edits', $broadcast) }}" @if(! $manage) data-readonly="1" @endif>
  <h2>Video and audio</h2>
  <p class="muted">Mute, trim, split, join, speed and fade the videos in each box, and add one audio track per box. Remove any item from a box without changing its playlist. The original files are never changed.</p>
  <script type="application/json" id="me-config">@json($mediaEditor)</script>
  <div id="me-zones"></div>
  <div class="le-actions">
    @if($manage)<button type="button" class="btn" id="me-save"><x-icon name="save"/>Save video and audio</button>@endif
    <span class="le-msg" id="me-msg" role="status"></span>
  </div>

  <dialog id="me-dlg" class="wide me-dlg">
    <div class="dlg-head"><h2 id="me-dlg-title">Edit video</h2></div>
    <div class="dlg-body">
      <div class="me-edit">
        <div class="me-stage" id="me-stage-wrap">
          <div class="me-screen"><video id="me-video" playsinline preload="metadata"></video></div>
          <div class="me-player">
            <button type="button" class="btn secondary small" id="me-play"><x-icon name="play"/>Play</button>
            <span class="me-time" id="me-time" aria-live="off">0.0 / 0.0 s</span>
            @if($manage)<button type="button" class="btn secondary small" id="me-split"><x-icon name="scissors"/>Split at playhead</button>@endif
          </div>
          <div class="me-tl" id="me-tl" role="slider" tabindex="0" aria-label="Timeline" aria-valuemin="0" aria-valuenow="0"></div>
          <p class="le-az-err-text" id="me-err" hidden></p>
        </div>
        <div class="me-side">
          <h3>Sound</h3>
          <label class="le-check"><input type="checkbox" id="me-muted"> Mute this video</label>
          <div class="field"><label for="me-vol">Volume</label>
            <div class="le-az-zoomrow"><input id="me-vol" type="range" min="0" max="100" step="1" value="100"><input id="me-vol-n" type="number" min="0" max="100" step="1" value="100"></div></div>
          <div class="form-row">
            <div class="field"><label for="me-fin">Fade in (s)</label><input id="me-fin" type="number" min="0" max="{{ \App\Support\MediaEdits::FADE_MAX }}" step="0.5" value="0"></div>
            <div class="field"><label for="me-fout">Fade out (s)</label><input id="me-fout" type="number" min="0" max="{{ \App\Support\MediaEdits::FADE_MAX }}" step="0.5" value="0"></div>
          </div>
        </div>
      </div>
      <div id="me-clips-wrap">
        <h3>Clips</h3>
        <div class="table-wrap"><table class="me-clips">
          <thead><tr><th>#</th><th>Source</th><th>Start (s)</th><th>End (s)</th><th>Speed</th><th>Keep</th><th class="actions-col"></th></tr></thead>
          <tbody id="me-clip-rows"></tbody>
        </table></div>
        @if($manage)
        <div class="me-join">
          <select id="me-join-sel" aria-label="Video to join"><option value="">Join another video</option></select>
          <button type="button" class="btn secondary small" id="me-join"><x-icon name="plus"/>Add clip</button>
        </div>
        @endif
        <p class="muted" id="me-total"></p>
      </div>
    </div>
    <div class="dlg-foot">
      <button type="button" class="btn secondary" id="me-reset"><x-icon name="refresh"/>Reset edits</button>
      <button type="button" class="btn secondary" id="me-cancel"><x-icon name="x"/>Cancel</button>
      @if($manage)<button type="button" class="btn" id="me-apply"><x-icon name="check"/>Apply</button>@endif
    </div>
  </dialog>
</section>
