package app.signage.player

import android.util.Log

/** Runs block; a Throwable is logged through Dbg and does not kill the app (the zone keeps going). */
inline fun guard(tag: String, block: () -> Unit) {
    try {
        block()
    } catch (t: Throwable) {
        Log.w("SignagePlayer", "$tag failed", t)
        Dbg.log("$tag failed: ${t.javaClass.simpleName}: ${t.message}")
    }
}
