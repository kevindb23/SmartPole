package app.signage.player

import android.annotation.SuppressLint
import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Color
import android.net.Uri
import android.view.Gravity
import android.view.View
import android.webkit.WebResourceRequest
import android.webkit.WebResourceResponse
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.FrameLayout
import android.widget.ImageView
import android.widget.TextView
import com.google.android.exoplayer2.DefaultRenderersFactory
import com.google.android.exoplayer2.analytics.AnalyticsListener
import com.google.android.exoplayer2.mediacodec.MediaCodecSelector
import com.google.android.exoplayer2.mediacodec.MediaCodecUtil
import com.google.android.exoplayer2.MediaItem
import com.google.android.exoplayer2.PlaybackException
import com.google.android.exoplayer2.PlaybackParameters
import com.google.android.exoplayer2.Player
import com.google.android.exoplayer2.ExoPlayer
import com.google.android.exoplayer2.ui.AspectRatioFrameLayout
import com.google.android.exoplayer2.ui.PlayerView
import java.io.ByteArrayInputStream
import java.io.File

/**
 * One screen zone. Plays the zone's loopback playlists in order (looping), and interrupts them for advertising
 * tracks every interval_min minutes. All calls happen on the main thread.
 */
class ZoneController(
    private val ctx: Context,
    val zone: Zone,
    private val tz: String,
    private val host: Playback,
) {
    val view = FrameLayout(ctx).apply { setBackgroundColor(Color.BLACK); clipChildren = true }

    /** Renderers for the players: decoder fallback on, software decoders first after a decoder failure. */
    private fun renderers(): DefaultRenderersFactory {
        val f = DefaultRenderersFactory(ctx).setEnableDecoderFallback(true)
        if (Poison.preferSoftware()) f.setMediaCodecSelector(SOFTWARE_FIRST)
        return f
    }

    companion object {
        /** Software decoders first; the device's own decoders stay in the list as fallback. */
        val SOFTWARE_FIRST = MediaCodecSelector { mime, secure, tunnel ->
            val all = MediaCodecUtil.getDecoderInfos(mime, secure, tunnel)
            val sw = all.filter { it.name.startsWith("OMX.google.") || it.name.startsWith("c2.android.") }
            sw + all.filter { it !in sw }
        }
    }

    // Decoder fallback: if the device's hardware decoder fails to start, ExoPlayer tries the next decoder for the format.
    private val exo: ExoPlayer = ExoPlayer.Builder(ctx, renderers()).build().apply {
        addAnalyticsListener(object : AnalyticsListener {
            override fun onVideoDecoderInitialized(eventTime: AnalyticsListener.EventTime, decoderName: String, initializedTimestampMs: Long, initializationDurationMs: Long) {
                Dbg.log("zone ${zone.index}: video decoder $decoderName")
            }

            override fun onVideoCodecError(eventTime: AnalyticsListener.EventTime, videoCodecError: Exception) {
                Dbg.log("zone ${zone.index}: video codec error: ${videoCodecError.message}")
            }
        })
    }
    // A turned box uses a TextureView: a SurfaceView cannot be rotated with its view. Upright boxes keep the SurfaceView.
    private val playerView = (android.view.LayoutInflater.from(ctx).inflate(if (zone.rotate != 0) R.layout.zone_player_view_texture else R.layout.zone_player_view, null) as PlayerView).apply {
        useController = false
        resizeMode = if (zone.align != null) AspectRatioFrameLayout.RESIZE_MODE_FILL else when (zone.fit) { "cover" -> AspectRatioFrameLayout.RESIZE_MODE_ZOOM; "stretch" -> AspectRatioFrameLayout.RESIZE_MODE_FILL; else -> AspectRatioFrameLayout.RESIZE_MODE_FIT }
        setShutterBackgroundColor(Color.BLACK)
        player = exo
        visibility = View.GONE
    }
    private val image = ImageView(ctx).apply { scaleType = if (zone.align != null) ImageView.ScaleType.FIT_XY else when (zone.fit) { "cover" -> ImageView.ScaleType.CENTER_CROP; "stretch" -> ImageView.ScaleType.FIT_XY; else -> ImageView.ScaleType.FIT_CENTER }; visibility = View.GONE }
    /** Holds the picture/video. Fills the zone, or is sized and shifted when manual alignment is on. */
    private val box = FrameLayout(ctx)
    private var contentW = 0f
    private var contentH = 0f
    private val overlay = FrameLayout(ctx).apply { visibility = View.GONE }
    /** Box audio track (custom layouts), its own player. Null when the box has none. */
    private val audioExo: ExoPlayer? = zone.audio?.let { ExoPlayer.Builder(ctx, DefaultRenderersFactory(ctx).setEnableDecoderFallback(true)).build() }
    /** Consecutive failed items. After three, the zone waits 30 s before trying again, so errors never spin. */
    private var errorStreak = 0
    /** Set once the video track of the playing item has been checked (3 s after it starts). */
    private var videoChecked = false
    private var audioStartAt = 0L
    private var audioStarted = false
    /** Clamped clips of the playing item; empty when the item plays as one file. */
    private var curClips: List<Clip> = emptyList()
    private val fadeLoop = object : Runnable {
        override fun run() {
            val t = playing ?: return
            applyVolume()
            if (t.type == "video") playerView.alpha = fadeOf(t)
            if (t.type == "video" && !videoChecked && exo.playbackState == Player.STATE_READY && System.currentTimeMillis() - startedAt > 3000) {
                videoChecked = true
                val vf = exo.videoFormat
                if (vf == null) {
                    // the sound plays but the device has no decoder for this picture: never show audio-only video
                    Dbg.log("zone ${zone.index}: VIDEO UNSUPPORTED, audio only: '${t.name}', skipping")
                    endsAt = System.currentTimeMillis() + 1000
                } else {
                    Dbg.log("zone ${zone.index}: video ok '${t.name}': ${vf.sampleMimeType} ${vf.codecs} ${vf.width}x${vf.height} ${vf.frameRate} fps")
                }
            }
            view.postDelayed(this, 100)
        }
    }
    private var webView: WebView? = null
    private var widget: Widget? = null

    private var loop: List<Track> = emptyList()
    private var idx = -1
    private var current: Track? = null
    private var ad: Track? = null
    private var playing: Track? = null
    private var savedTrack: Track? = null
    private var savedOffset = 0L
    private var startedAt = 0L
    private var baseOffset = 0L
    private var endsAt = 0L
    private var retryAt = 0L
    private var renderId = 0
    var active = false
        private set

    val currentName: String? get() = if (active) playing?.name else null

    init {
        box.addView(playerView, FrameLayout.LayoutParams(-1, -1))
        box.addView(image, FrameLayout.LayoutParams(-1, -1))
        view.addView(box, FrameLayout.LayoutParams(-1, -1))
        view.addOnLayoutChangeListener { _, l, t, r, b, ol, ot, orr, ob -> if (r - l != orr - ol || b - t != ob - ot) placeMedia() }
        view.addView(overlay, FrameLayout.LayoutParams(-1, -1))
        exo.addListener(object : Player.Listener {
            override fun onVideoSizeChanged(size: com.google.android.exoplayer2.video.VideoSize) {
                guard("videoSize") {
                    if (size.width > 0 && size.height > 0) {
                        contentW = size.width * size.pixelWidthHeightRatio; contentH = size.height.toFloat()
                        placeMedia()
                    }
                }
            }

            override fun onMediaItemTransition(mediaItem: MediaItem?, reason: Int) { guard("mediaItemTransition") { applySpeed() } }

            override fun onPlaybackStateChanged(state: Int) {
                guard("playbackState") {
                    if (state == Player.STATE_READY) { errorStreak = 0; Poison.markReady(zone.index) }
                    if (state == Player.STATE_ENDED && playing != null) onEnded()
                }
            }

            override fun onPlayerError(error: PlaybackException) {
                guard("playerError") {
                    errorStreak++
                    Poison.markReady(zone.index)   // an error is not a crash: do not keep the start marker
                    // a decoder that cannot start or decode: prefer software decoders for a while
                    if (error.errorCodeName.contains("DECOD")) Poison.markDecoderFailure()
                    val t = playing
                    val cause = error.cause?.message ?: error.message
                    Dbg.log("playback error on '${t?.name}' (${t?.type}, ${t?.uuid}): ${error.errorCodeName}: $cause")
                    // skip to the next item after 1 s; after three failures in a row, wait 30 s before going on
                    val pause = if (errorStreak >= 3) 30_000L else 1_000L
                    endsAt = System.currentTimeMillis() + pause
                    if (errorStreak >= 3) Dbg.log("zone ${zone.index}: ${errorStreak} failures in a row, waiting 30 s")
                }
            }
        })
    }

    fun setActive(a: Boolean) {
        if (a == active) return
        active = a
        if (a) {
            loop = emptyList(); idx = -1; current = null; ad = null; retryAt = 0
            audioStarted = false
            audioStartAt = System.currentTimeMillis() + (zone.audio?.offsetMs ?: 0L)
        } else {
            stopRender()
            stopBoxAudio()
            playing = null; current = null; ad = null; savedTrack = null
        }
    }

    fun applyVolume() {
        val mutedByOther = host.mutedBy != null && host.mutedBy != zone.index
        exo.volume = if (mutedByOther) 0f else videoVolume()
        audioExo?.volume = if (mutedByOther) 0f else (zone.audio?.volume ?: 100) / 100f
    }

    /** Sound of the playing item: its mute, volume and fade, and the box's mute-video flag. */
    private fun videoVolume(): Float {
        val t = playing ?: return 1f
        return MediaEdit.itemVolume(t.muted, t.volume, t.type == "video", zone.audio?.muteVideo == true, fadeOf(t))
    }

    /** Fade gain 0..1 of the playing item right now. */
    private fun fadeOf(t: Track): Float {
        if (t.fadeInMs <= 0L && t.fadeOutMs <= 0L) return 1f
        val len = if (curClips.isNotEmpty()) MediaEdit.totalPlayMs(curClips) else t.duration * 1000L
        return MediaEdit.fadeGain(playPosMs(), len, t.fadeInMs, t.fadeOutMs)
    }

    /** Position on the edited timeline of the playing item, in ms. */
    private fun playPosMs(): Long {
        val t = playing ?: return 0L
        if (t.type != "video" && t.type != "audio") return System.currentTimeMillis() - startedAt + baseOffset
        if (curClips.isEmpty()) return exo.currentPosition
        val i = exo.currentMediaItemIndex.coerceIn(0, curClips.lastIndex)
        return MediaEdit.prefixMs(curClips, i) + (exo.currentPosition / MediaEdit.speedOf(curClips[i].speed)).toLong()
    }

    /** Speed of the clip being played (or normal speed for a whole file). */
    private fun applySpeed() {
        if (curClips.isEmpty()) { exo.playbackParameters = PlaybackParameters.DEFAULT; return }
        val i = exo.currentMediaItemIndex.coerceIn(0, curClips.lastIndex)
        exo.playbackParameters = PlaybackParameters(curClips[i].speed)
    }

    private fun clipItem(f: File, c: Clip): MediaItem = MediaItem.Builder()
        .setUri(Uri.fromFile(f))
        .setClippingConfiguration(MediaItem.ClippingConfiguration.Builder().setStartPositionMs(c.startMs).setEndPositionMs(c.endMs).build())
        .build()

    /** Box audio: starts at its offset after the zone is switched on, pauses during advertising, loops if asked. */
    private fun tickBoxAudio(now: Long) {
        val a = zone.audio ?: return
        val ae = audioExo ?: return
        if (!audioStarted) {
            if (now < audioStartAt) return
            audioStarted = true
            val f = host.files.file(a.uuid)
            if (f == null) { Dbg.log("zone ${zone.index}: box audio file missing"); return }
            ae.repeatMode = if (a.loop) Player.REPEAT_MODE_ONE else Player.REPEAT_MODE_OFF
            ae.setMediaItem(MediaItem.fromUri(Uri.fromFile(f)))
            ae.prepare()
        }
        applyVolume()
        ae.playWhenReady = ad == null
    }

    private fun stopBoxAudio() {
        audioExo?.let { it.stop(); it.clearMediaItems() }
        audioStarted = false
    }

    private fun file(t: Track): File? = t.uuid?.let { host.files.file(it) }

    private fun eligible(t: Track): Boolean {
        if (!Sched.within(t.dateFrom, t.dateTo, t.timeFrom, t.timeTo, t.weekdays, tz)) return false
        if (t.source == "file" && file(t) == null) return false
        if (t.source == "url" && t.url == null) return false
        if (Poison.isBad(t.uuid)) return false   // this item killed the app while starting: skipped for a while
        return true
    }

    private fun buildLoop(): List<Track> = zone.loop.flatMap { p -> if (p.mix) p.tracks.shuffled() else p.tracks }

    fun tick(now: Long) {
        if (!active) return
        tickBoxAudio(now)
        if (ad == null) {
            val due = zone.ads.flatMap { it.tracks }.firstOrNull {
                it.intervalMin > 0 && eligible(it) && now - (host.adLast[it.id] ?: 0L) >= it.intervalMin * 60_000L
            }
            if (due != null) { startAd(due, now); return }
        }
        if (playing == null) {
            if (now >= retryAt) next()
            return
        }
        if (endsAt > 0 && now >= endsAt) onEnded()
    }

    private fun elapsed(now: Long): Long = playPosMs()

    private fun startAd(t: Track, now: Long) {
        if (current != null && playing === current && t.resume) {
            savedTrack = current; savedOffset = elapsed(now)
        } else savedTrack = null
        stopRender()
        host.adLast[t.id] = now
        ad = t
        audioExo?.playWhenReady = false
        host.setMutedBy(if (t.muteOthers) zone.index else null)
        render(t, 0)
    }

    private fun onEnded() {
        if (ad != null) {
            ad = null
            host.setMutedBy(null)
            val s = savedTrack
            savedTrack = null
            if (s != null) { current = s; render(s, savedOffset) } else next()
        } else next()
    }

    private fun next() {
        if (loop.isEmpty()) loop = buildLoop()
        var tries = 0
        while (loop.isNotEmpty() && tries <= loop.size) {
            idx++
            if (idx >= loop.size) { idx = 0; loop = buildLoop(); if (loop.isEmpty()) break }
            val t = loop[idx]
            if (eligible(t)) { current = t; render(t, 0); return }
            Dbg.log("zone ${zone.index}: skipped '${t.name}' (${t.type}/${t.source}), not eligible: schedule or file missing")
            tries++
        }
        stopRender(); playing = null; current = null
        retryAt = System.currentTimeMillis() + 2000
    }

    private fun stopRender() {
        renderId++
        exo.stop()
        exo.clearMediaItems()
        exo.playbackParameters = PlaybackParameters.DEFAULT
        curClips = emptyList()
        view.removeCallbacks(fadeLoop)
        playerView.alpha = 1f
        playerView.visibility = View.GONE
        image.visibility = View.GONE
        image.setImageDrawable(null)
        contentW = 0f; contentH = 0f; placeMedia()
        widget?.cleanup?.invoke(); widget = null
        overlay.removeAllViews(); overlay.visibility = View.GONE
        webView?.let { it.visibility = View.GONE; it.loadUrl("about:blank") }
        endsAt = 0
    }

    /** Apply the zone's alignment (or fill the zone) for the content of known native size. */
    private fun placeMedia() {
        val a = zone.align
        val lp = FrameLayout.LayoutParams(-1, -1)
        val zs = zoneSize()
        if (a != null && contentW > 0f && contentH > 0f && zs[0] > 0 && zs[1] > 0) {
            val r = LayoutMath.align(zs[0].toFloat(), zs[1].toFloat(), contentW, contentH, a.zoom, a.cx, a.cy)
            lp.width = Math.round(r[2]); lp.height = Math.round(r[3])
            lp.gravity = android.view.Gravity.TOP or android.view.Gravity.START
            lp.leftMargin = Math.round(r[0]); lp.topMargin = Math.round(r[1])
        }
        box.layoutParams = lp
    }

    private fun zoneSize(): IntArray {
        val m = ctx.resources.displayMetrics
        return intArrayOf(
            if (view.width > 0) view.width else (m.widthPixels * zone.rect[2] / 100f).toInt(),
            if (view.height > 0) view.height else (m.heightPixels * zone.rect[3] / 100f).toInt(),
        )
    }

    @SuppressLint("SetJavaScriptEnabled")
    private fun web(): WebView {
        webView?.let { return it }
        val root = host.files.webRoot
        val wv = WebView(ctx)
        wv.setBackgroundColor(Color.BLACK)
        wv.settings.apply {
            javaScriptEnabled = true; domStorageEnabled = true; mediaPlaybackRequiresUserGesture = false
            allowFileAccess = true; allowFileAccessFromFileURLs = false; allowUniversalAccessFromFileURLs = false
            allowContentAccess = false
        }
        wv.webViewClient = object : WebViewClient() {
            override fun shouldInterceptRequest(v: WebView, r: WebResourceRequest): WebResourceResponse? {
                val u = r.url
                if (u.scheme == "file" && u.path?.startsWith(root) != true) {
                    return WebResourceResponse("text/plain", "utf-8", ByteArrayInputStream(ByteArray(0)))
                }
                return null
            }

            // Android 4.4 (API 19) WebView only calls this older overload.
            @Suppress("OVERRIDE_DEPRECATION", "DEPRECATION")
            override fun shouldInterceptRequest(v: WebView, url: String?): WebResourceResponse? {
                val u = Uri.parse(url ?: return null)
                if (u.scheme == "file" && u.path?.startsWith(root) != true) {
                    return WebResourceResponse("text/plain", "utf-8", ByteArrayInputStream(ByteArray(0)))
                }
                return null
            }
        }
        view.addView(wv, FrameLayout.LayoutParams(-1, -1))
        webView = wv
        return wv
    }

    private fun skip() { endsAt = System.currentTimeMillis() + 1 }

    private fun render(t: Track, offset: Long) {
        try {
            renderInner(t, offset)
        } catch (e: Throwable) {
            // any failure while starting an item ends in skip-to-next, never in a process exit
            Dbg.log("render '${t.name}' failed: ${e.javaClass.simpleName}: ${e.message}")
            skip()
        }
    }

    private fun renderInner(t: Track, offset: Long) {
        val now = System.currentTimeMillis()
        stopRender()
        Dbg.log("zone ${zone.index}: playing '${t.name}' (${t.type}), zone ${view.width}x${view.height}")
        playing = t
        startedAt = now
        baseOffset = offset
        val dur = t.duration * 1000L
        try {
            when (t.type) {
                "video", "audio" -> {
                    val f = file(t) ?: return skip()
                    applyVolume()
                    val known = if (t.duration > 0) t.duration * 1000L else null
                    val clips = if (t.clips.isEmpty()) emptyList() else MediaEdit.clamp(t.clips) { c -> if (c.uuid == null) known else null }
                    if (clips.isNotEmpty()) {
                        val items = ArrayList<MediaItem>()
                        for (c in clips) {
                            val cf = if (c.uuid == null) f else (host.files.file(c.uuid) ?: return skip())
                            items.add(clipItem(cf, c))
                        }
                        curClips = clips
                        exo.repeatMode = Player.REPEAT_MODE_OFF
                        exo.setMediaItems(items)
                        if (offset > 0) MediaEdit.locate(clips, offset)?.let { exo.seekTo(it.first, it.second) }
                    } else {
                        exo.repeatMode = if (ad == null && zone.ads.isEmpty() && loop.size == 1) Player.REPEAT_MODE_ONE else Player.REPEAT_MODE_OFF
                        exo.setMediaItem(MediaItem.fromUri(Uri.fromFile(f)))
                        if (offset > 0) exo.seekTo(offset)
                    }
                    applySpeed()
                    // marker: if the process dies while this item starts, the next start skips it (see Poison)
                    Poison.markStart(zone.index, t.uuid)
                    videoChecked = false
                    exo.prepare()
                    exo.playWhenReady = true
                    view.removeCallbacks(fadeLoop); view.post(fadeLoop)
                    if (t.type == "video") playerView.visibility = View.VISIBLE
                    else showText(t.name)
                }
                "picture" -> {
                    val f = file(t) ?: return skip()
                    endsAt = now + (if (dur > 0) dur else 10_000L) - offset
                    val id = renderId
                    val sz = zoneSize()
                    Thread {
                        val nat = nativeSize(f)
                        val bmp = decode(f, sz[0], sz[1], zone.align != null)
                        view.post {
                            if (id == renderId && bmp != null) {
                                contentW = nat[0].toFloat(); contentH = nat[1].toFloat(); placeMedia()
                                image.setImageBitmap(bmp); image.visibility = View.VISIBLE
                            }
                        }
                    }.start()
                }
                "web" -> {
                    endsAt = now + (if (dur > 0) dur else 30_000L) - offset
                    val wv = web()
                    wv.visibility = View.VISIBLE
                    if (t.source == "file") {
                        val idx = File(host.files.webRootDir, "${t.uuid}/index.html")
                        if (!idx.isFile) return skip()
                        wv.loadUrl("file://" + idx.absolutePath)
                    } else {
                        val u = t.url ?: return skip()
                        if (!u.startsWith("http://") && !u.startsWith("https://")) return skip()
                        wv.loadUrl(u)
                    }
                }
                "youtube" -> {
                    endsAt = now + (if (dur > 0) dur else 60_000L) - offset
                    val id = t.url?.let { Regex("(?:v=|youtu\\.be/|embed/|shorts/)([A-Za-z0-9_-]{11})").find(it)?.groupValues?.get(1) }
                        ?: t.url?.takeIf { it.length == 11 } ?: return skip()
                    val wv = web()
                    wv.visibility = View.VISIBLE
                    wv.loadDataWithBaseURL(
                        "https://www.youtube.com",
                        "<html><body style='margin:0;background:#000'><iframe style='position:fixed;left:0;top:0;width:100%;height:100%;border:0' " +
                            "src='https://www.youtube.com/embed/$id?autoplay=1&controls=0&loop=1&playlist=$id' allow='autoplay; encrypted-media'></iframe></body></html>",
                        "text/html", "utf-8", null,
                    )
                }
                "widget" -> {
                    endsAt = now + (if (dur > 0) dur else 3_600_000L) - offset
                    val sz = zoneSize()
                    val w = Widgets.build(ctx, t.widgetType, t.widget, sz[0], sz[1])
                    widget = w
                    overlay.addView(w.view, FrameLayout.LayoutParams(-1, -1))
                    overlay.visibility = View.VISIBLE
                }
                else -> skip()
            }
        } catch (e: Exception) {
            Dbg.log("render failed for '${t.name}': ${e.message}")
            skip()
        }
    }

    private fun showText(text: String) {
        overlay.addView(TextView(ctx).apply {
            this.text = text; setTextColor(Color.WHITE); gravity = Gravity.CENTER; textSize = 24f
        }, FrameLayout.LayoutParams(-1, -1))
        overlay.visibility = View.VISIBLE
    }

    private fun nativeSize(f: File): IntArray {
        val o = BitmapFactory.Options().apply { inJustDecodeBounds = true }
        BitmapFactory.decodeFile(f.path, o)
        return intArrayOf(o.outWidth, o.outHeight)
    }

    private fun decode(f: File, w0: Int, h0: Int, aligned: Boolean = false): Bitmap? {
        val o = BitmapFactory.Options().apply { inJustDecodeBounds = true }
        BitmapFactory.decodeFile(f.path, o)
        // with alignment the content is drawn larger than the zone: decode for that size
        var w = w0; var h = h0
        if (aligned && o.outWidth > 0 && o.outHeight > 0) {
            val a = zone.align!!
            val r = LayoutMath.align(w0.toFloat().coerceAtLeast(1f), h0.toFloat().coerceAtLeast(1f), o.outWidth.toFloat(), o.outHeight.toFloat(), a.zoom, a.cx, a.cy)
            w = r[2].toInt(); h = r[3].toInt()
        }
        var s = 1
        while (o.outWidth / (s * 2) >= w.coerceAtLeast(1) && o.outHeight / (s * 2) >= h.coerceAtLeast(1)) s *= 2
        return try {
            BitmapFactory.decodeFile(f.path, BitmapFactory.Options().apply { inSampleSize = s })
        } catch (e: OutOfMemoryError) {
            Dbg.log("picture too large for memory: ${f.name}")
            null
        }
    }

    fun release() {
        active = false
        stopRender()
        exo.release()
        audioExo?.release()
        webView?.destroy(); webView = null
    }
}
