package app.signage.player

import android.content.Context
import android.content.SharedPreferences

/**
 * Protects against items that kill the process while they start (a native decoder crash cannot be caught).
 * A zone writes "start:<zone>" = item id before it starts a video, and removes it once the item is ready.
 * If the marker is still there at the next start, that item is skipped for 30 minutes.
 */
object Poison {
    private const val PREFS = "poison"
    private const val SKIP_MS = 30 * 60_000L
    private const val SOFTWARE_MS = 30 * 60_000L
    private var prefs: SharedPreferences? = null

    /** Software decoders are preferred until this time, after a decoder failure. */
    @Volatile var softwareUntil = 0L

    fun init(ctx: Context) {
        try {
            val p = ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
            prefs = p
            val now = System.currentTimeMillis()
            val ed = p.edit()
            for ((k, v) in p.all) {
                if (k.startsWith("start:")) {
                    val uuid = v as? String
                    if (uuid != null) {
                        ed.putLong("bad:$uuid", now).remove(k)
                        Dbg.log("item $uuid was still starting when the app stopped: skipped for 30 min")
                    } else ed.remove(k)
                }
            }
            ed.commit()
        } catch (e: Throwable) {
            Dbg.log("poison init failed: ${e.message}")
        }
    }

    fun markStart(zone: Int, uuid: String?) {
        if (uuid == null) return
        try { prefs?.edit()?.putString("start:$zone", uuid)?.commit() } catch (e: Throwable) { }
    }

    fun markReady(zone: Int) {
        try { prefs?.edit()?.remove("start:$zone")?.apply() } catch (e: Throwable) { }
    }

    fun markDecoderFailure() {
        softwareUntil = System.currentTimeMillis() + SOFTWARE_MS
    }

    fun isBad(uuid: String?): Boolean {
        if (uuid == null) return false
        val t = try { prefs?.getLong("bad:$uuid", 0L) ?: 0L } catch (e: Throwable) { 0L }
        return t > 0 && System.currentTimeMillis() - t < SKIP_MS
    }

    /** True when software decoders should be used: after a decoder failure or a recent crash on an item. */
    fun preferSoftware(): Boolean {
        if (System.currentTimeMillis() < softwareUntil) return true
        val now = System.currentTimeMillis()
        return try {
            prefs?.all?.keys?.any { it.startsWith("bad:") && now - (prefs?.getLong(it, 0L) ?: 0L) < SKIP_MS } ?: false
        } catch (e: Throwable) { false }
    }
}
