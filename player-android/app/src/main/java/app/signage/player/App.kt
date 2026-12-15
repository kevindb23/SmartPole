package app.signage.player

import android.app.Application
import android.content.Context
import androidx.multidex.MultiDex

class App : Application() {
    lateinit var engine: Engine
        private set

    override fun attachBaseContext(base: Context) {
        super.attachBaseContext(base)
        // API 19 has no native multidex support; the app exceeds the 64K method limit.
        MultiDex.install(this)
    }

    override fun onCreate() {
        super.onCreate()
        Poison.init(this)
        engine = Engine(this)
        val previous = Thread.getDefaultUncaughtExceptionHandler()
        Thread.setDefaultUncaughtExceptionHandler { t, e ->
            // Any thread (main or background). Log, schedule a quiet relaunch, then always end the process,
            // so a crashed process cannot linger with a dead activity. If the alarm cannot be set, the kill
            // still lets Android or the watchdog alarm recover the app.
            try { Dbg.log("crash on ${t.name}: $e") } catch (x: Throwable) { }
            try {
                val now = System.currentTimeMillis()
                // At most one relaunch every 5 s, so a crash loop cannot spin.
                if (now - engine.store.lastCrash > 5_000) {
                    engine.store.lastCrash = now
                    scheduleLaunch(this, 2000)
                }
            } catch (x: Throwable) { }
            // Do not call the framework's previous handler: it waits on the system server for the crashed
            // activity, which never answers, so the process would linger. Keep the stack trace in logcat instead.
            try { android.util.Log.e("SignagePlayer", "uncaught on ${t.name}", e) } catch (x: Throwable) { }
            android.os.Process.killProcess(android.os.Process.myPid())
            Runtime.getRuntime().halt(10)
        }
        // Sync and commands keep running even when the boot launch of the screen is refused by the system.
        engine.start()
    }
}
