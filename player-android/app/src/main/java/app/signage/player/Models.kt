package app.signage.player

import org.json.JSONArray
import org.json.JSONObject

fun JSONObject.str(k: String): String? = if (isNull(k)) null else optString(k).ifEmpty { null }

data class FileSpec(val uuid: String, val size: Long, val sha256: String?)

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
)

data class PlaylistM(val id: Int, val name: String, val mix: Boolean, val tracks: List<Track>)

/** rect = x, y, w, h in percent of the screen. */
data class Zone(val index: Int, val rect: FloatArray, val loop: List<PlaylistM>, val ads: List<PlaylistM>)

data class ScheduleM(
    val dateFrom: String?, val dateTo: String?, val timeFrom: String?, val timeTo: String?,
    val weekdays: Int, val timezone: String,
)

data class Manifest(
    val version: String,
    val revision: Int,
    val action: String,
    val name: String?,
    val layout: String?,
    val zones: List<Zone>,
    val schedule: ScheduleM?,
    val files: List<FileSpec>,
) {
    val isPlay get() = action == "play" && zones.isNotEmpty()

    companion object {
        fun parse(o: JSONObject): Manifest {
            val b = o.optJSONObject("broadcast")
            val zones = ArrayList<Zone>()
            var sched: ScheduleM? = null
            if (b != null) {
                val za = b.optJSONArray("zones") ?: JSONArray()
                for (i in 0 until za.length()) {
                    val z = za.getJSONObject(i)
                    val r = z.getJSONArray("rect")
                    zones.add(
                        Zone(
                            z.optInt("index", i),
                            floatArrayOf(r.getDouble(0).toFloat(), r.getDouble(1).toFloat(), r.getDouble(2).toFloat(), r.getDouble(3).toFloat()),
                            playlists(z.optJSONArray("loopback")),
                            playlists(z.optJSONArray("advertising")),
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
                files.add(FileSpec(f.getString("uuid"), f.getLong("size"), f.optString("sha256", "").takeIf { it.isNotEmpty() && !f.isNull("sha256") }?.lowercase()))
            }
            return Manifest(o.getString("version"), o.optInt("revision", 0), o.optString("action", "stop"), b?.str("name"), b?.str("layout"), zones, sched, files)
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
