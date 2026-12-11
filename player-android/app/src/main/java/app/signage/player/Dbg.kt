package app.signage.player

import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/** Small in-memory log, returned for the "log" command. Never write the token here. */
object Dbg {
    private val lines = ArrayDeque<String>()
    private val fmt = SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US)

    @Synchronized
    fun log(msg: String) {
        android.util.Log.i("SignagePlayer", msg)
        lines.addLast("${fmt.format(Date())} $msg")
        while (lines.size > 400) lines.removeFirst()
    }

    @Synchronized
    fun dump(): String = "Signage Player ${BuildConfig.VERSION_NAME}, Android ${android.os.Build.VERSION.RELEASE}\n" + lines.joinToString("\n")
}
