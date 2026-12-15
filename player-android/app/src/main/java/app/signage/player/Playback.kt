package app.signage.player

import android.content.Context
import java.io.File

class FileAccess(private val store: Store) {
    val webRootDir: File get() = store.webDir
    val webRoot: String get() = store.webDir.canonicalPath + File.separator
    fun file(uuid: String): File? = File(store.mediaDir, uuid).takeIf { it.isFile }
}

/** Builds the zones of the applied manifest and ticks them; the broadcast schedule gates everything. */
class Playback(private val ctx: Context, private val container: ZonesLayout, private val engine: Engine) {
    val files = FileAccess(engine.store)
    val adLast = HashMap<Int, Long>()
    var mutedBy: Int? = null
        private set

    private var zones: List<ZoneController> = emptyList()
    private var current: Manifest? = null

    fun setMutedBy(z: Int?) {
        mutedBy = z
        zones.forEach { it.applyVolume() }
    }

    fun apply(m: Manifest?) {
        if (m?.version == current?.version && zones.isNotEmpty() == (m?.isPlay == true)) return
        zones.forEach { it.release() }
        container.clearZones()
        zones = emptyList()
        mutedBy = null
        current = m
        engine.nowPlaying = null
        if (m == null || !m.isPlay) return
        val tz = m.schedule?.timezone ?: "UTC"
        zones = m.zones.map { ZoneController(ctx, it, tz, this) }
        Dbg.log("layout: screen ${m.screenW.toInt()}x${m.screenH.toInt()} focus=${m.focusZone}/${m.focusMode} schedule=${m.schedule != null}")
        m.zones.forEach { z ->
            Dbg.log("zone ${z.index} rect=${z.rect.joinToString(",")} z=${z.z} fit=${z.fit} align=${z.align?.let { "${it.zoom}/${it.cx}/${it.cy}" } ?: "off"} loop=${z.loop.sumOf { it.tracks.size }} ads=${z.ads.sumOf { it.tracks.size }}")
        }
        val fz = m.zones.firstOrNull { it.index == m.focusZone }
        container.setCanvas(m.screenW, m.screenH, fz?.rect, if (fz != null) m.focusMode else "none")
        zones.forEach { container.addZone(it.view, it.zone.rect, it.zone.z, it.zone.rotate) }
        tick()
    }

    fun tick() {
        val m = current ?: return
        val s = m.schedule
        val on = s == null || Sched.within(s.dateFrom, s.dateTo, s.timeFrom, s.timeTo, s.weekdays, s.timezone)
        engine.scheduleActive = on
        val now = System.currentTimeMillis()
        zones.forEach { it.setActive(on); it.tick(now) }
        engine.nowPlaying = if (on) zones.sortedBy { it.zone.index }.firstNotNullOfOrNull { it.currentName } else null
    }

    fun release() {
        zones.forEach { it.release() }
        zones = emptyList()
        container.clearZones()
        current = null
    }
}
