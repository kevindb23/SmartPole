package app.signage.player

import org.json.JSONArray
import org.json.JSONObject

fun JSONObject.str(k: String): String? = if (isNull(k)) null else optString(k).ifEmpty { null }

data class FileSpec(val uuid: String, val size: Long, val sha256: String)

data class Track(
    val id: Int,
    val source: String,
    val name: String,
    val type: String,
    val duration: Int,
    val resume: Boolean,
    val muteOthers: Boolean,
    val intervalMin: Int,
    val dateFrom: String?,
    val dateTo: String?,
    val timeFrom: String?,
    val timeTo: String?,
    val weekdays: Int,
    val uuid: String?,
    val url: String?,
    val widgetType: String?,
    val widget: JSONObject?,
    val muted: Boolean = false,
    val volume: Int = 100,
    val fadeInMs: Long = 0,
    val fadeOutMs: Long = 0,
    val clips: List<Clip> = emptyList(),
)

data class PlaylistM(val id: Int, val name: String, val mix: Boolean, val tracks: List<Track>)

/** rect = x, y, w, h in percent of the screen. */
/** Manual alignment of the content inside a zone (custom layouts). */
data class Align(val zoom: Float, val cx: Float, val cy: Float)

/** rotate: 0, 90, 180 or 270 degrees clockwise. The box is turned on screen; its content turns with it. */
data class Zone(val index: Int, val rect: FloatArray, val loop: List<PlaylistM>, val ads: List<PlaylistM>, val z: Int = 0, val fit: String = "contain", val align: Align? = null, val audio: ZoneAudio? = null, val rotate: Int = 0)

data class ScheduleM(
    val dateFrom: String?, val dateTo: String?, val timeFrom: String?, val timeTo: String?,
    val weekdays: Int, val timezone: String,
)

/** Screen orientation sent with the broadcast. Only "portrait" turns the screen; anything else is landscape. */
object ScreenOrientation {
    fun isPortrait(value: String?): Boolean = value?.trim()?.lowercase() == "portrait"
}

data class Manifest(
    val version: String,
    val revision: Int,
    val action: String,
    val name: String?,
    val layout: String?,
    val zones: List<Zone>,
    val screenW: Float = 0f,
    val screenH: Float = 0f,
    val focusZone: Int? = null,
    val focusMode: String = "none",
    val schedule: ScheduleM?,
    val files: List<FileSpec>,
    val orientation: String = "landscape",
) {
    val isPlay get() = action == "play" && zones.isNotEmpty()

    companion object {
        fun parse(o: JSONObject): Manifest {
            val b = o.optJSONObject("broadcast")
            val zones = ArrayList<Zone>()
            var sched: ScheduleM? = null
            var sw = 0f; var sh = 0f; var fz: Int? = null; var fm = "none"; var so = "landscape"
            if (b != null) {
                b.optJSONObject("screen")?.let { sw = it.optDouble("width", 0.0).toFloat(); sh = it.optDouble("height", 0.0).toFloat(); so = it.optString("orientation", "landscape") }
                b.optJSONObject("focus")?.let {
                    if (!it.isNull("zone")) fz = it.optInt("zone")
                    fm = it.optString("mode", "none")
                }
                val za = b.optJSONArray("zones") ?: JSONArray()
                for (i in 0 until za.length()) {
                    val z = za.getJSONObject(i)
                    val rect = if (z.has("x") && z.has("w")) {
                        floatArrayOf(z.optDouble("x").toFloat(), z.optDouble("y").toFloat(), z.optDouble("w").toFloat(), z.optDouble("h").toFloat())
                    } else {
                        val r = z.getJSONArray("rect")
                        floatArrayOf(r.getDouble(0).toFloat(), r.getDouble(1).toFloat(), r.getDouble(2).toFloat(), r.getDouble(3).toFloat())
                    }
                    if (rect.any { it.isNaN() } || rect[2] <= 0f || rect[3] <= 0f) continue   // tiny or broken zone: skip
                    val fit = z.optString("fit", "contain").let { if (it == "cover" || it == "stretch") it else "contain" }
                    zones.add(
                        Zone(
                            z.optInt("index", i), rect,
                            playlists(z.optJSONArray("loopback")),
                            playlists(z.optJSONArray("advertising")),
                            z.optInt("z", 0), fit,
                            z.optJSONObject("align")?.takeIf { it.optBoolean("enabled", false) }?.let {
                                Align(it.optDouble("zoom", 1.0).toFloat().coerceIn(1f, 8f), it.optDouble("cx", 50.0).toFloat().coerceIn(0f, 100f), it.optDouble("cy", 50.0).toFloat().coerceIn(0f, 100f))
                            },
                            zoneAudio(z.optJSONObject("audio")),
                            rotate = z.optInt("rotate", 0).let { if (it == 90 || it == 180 || it == 270) it else 0 },
                        )
                    )
                }
                b.optJSONObject("schedule")?.let {
                    sched = ScheduleM(it.str("date_from"), it.str("date_to"), it.str("time_from"), it.str("time_to"), it.optInt("weekdays", 127), it.str("timezone") ?: "UTC")
                }
            }
            val files = ArrayList<FileSpec>()
            val fa = o.optJSONArray("files") ?: JSONArray()
            for (i in 0 until fa.length()) {
                val f = fa.getJSONObject(i)
                files.add(FileSpec(f.getString("uuid"), f.getLong("size"), f.getString("sha256").lowercase()))
            }
            return Manifest(o.getString("version"), o.optInt("revision", 0), o.optString("action", "stop"), b?.str("name"), b?.str("layout"), zones, sw, sh, fz, fm, sched, files, so)
        }

        /** The box audio track, or null when absent or without a file. */
        private fun zoneAudio(a: JSONObject?): ZoneAudio? {
            val uuid = a?.str("uuid") ?: return null
            return ZoneAudio(uuid, (a.optDouble("offset", 0.0).coerceAtLeast(0.0) * 1000).toLong(), a.optInt("volume", 100).coerceIn(0, 100), a.optBoolean("loop", false), a.optBoolean("muteVideo", false))
        }

        private fun clips(a: JSONArray?): List<Clip> {
            val out = ArrayList<Clip>()
            if (a == null) return out
            for (i in 0 until a.length()) {
                val c = a.optJSONObject(i) ?: continue
                val s = (c.optDouble("start", 0.0).coerceAtLeast(0.0) * 1000).toLong()
                val e = (c.optDouble("end", 0.0).coerceAtLeast(0.0) * 1000).toLong()
                if (e - s >= MediaEdit.MIN_CLIP_MS) out.add(Clip(s, e, MediaEdit.speedOf(c.optDouble("speed", 1.0).toFloat()), c.str("uuid")))
            }
            return out
        }

        private fun playlists(a: JSONArray?): List<PlaylistM> {
            val out = ArrayList<PlaylistM>()
            if (a == null) return out
            for (i in 0 until a.length()) {
                val p = a.getJSONObject(i)
                val ta = p.optJSONArray("tracks") ?: JSONArray()
                val tracks = ArrayList<Track>()
                for (j in 0 until ta.length()) {
                    val t = ta.getJSONObject(j)
                    val w = t.optJSONObject("widget")
                    tracks.add(
                        Track(
                            t.optInt("id"), t.optString("source", "file"), t.str("name") ?: "", t.str("type") ?: "",
                            t.optInt("duration", 0), t.optBoolean("resume", false), t.optBoolean("mute_others", false),
                            t.optInt("interval_min", 0), t.str("date_from"), t.str("date_to"), t.str("time_from"), t.str("time_to"),
                            t.optInt("weekdays", 127), t.str("uuid"), t.str("url"), w?.str("type"), w?.optJSONObject("config"),
                            t.optBoolean("muted", false), t.optInt("volume", 100).coerceIn(0, 100),
                            (t.optDouble("fadeIn", 0.0).coerceIn(0.0, 30.0) * 1000).toLong(), (t.optDouble("fadeOut", 0.0).coerceIn(0.0, 30.0) * 1000).toLong(),
                            clips(t.optJSONArray("clips")),
                        )
                    )
                }
                out.add(PlaylistM(p.optInt("id"), p.str("name") ?: "", p.optBoolean("mix", false), tracks))
            }
            return out
        }
    }
}

data class DeviceSettings(
    val startOnBoot: Boolean = true,
    val autoRestart: Boolean = true,
    val maxVolume: Boolean = false,
    val brightness: Int = 100,
) {
    fun toJson(): String = JSONObject().put("start_on_boot", startOnBoot).put("auto_restart", autoRestart)
        .put("max_volume", maxVolume).put("brightness", brightness).toString()

    companion object {
        fun from(o: JSONObject) = DeviceSettings(
            o.optBoolean("start_on_boot", true), o.optBoolean("auto_restart", true),
            o.optBoolean("max_volume", false), o.optInt("brightness", 100).coerceIn(0, 100),
        )
    }
}
