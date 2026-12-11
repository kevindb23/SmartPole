package app.signage.player

import android.app.Application

class App : Application() {
    lateinit var engine: Engine
        private set

    override fun onCreate() {
        super.onCreate()
        engine = Engine(this)
        val previous = Thread.getDefaultUncaughtExceptionHandler()
        Thread.setDefaultUncaughtExceptionHandler { t, e ->
            Dbg.log("crash: $e")
            val now = System.currentTimeMillis()
            // relaunch after a crash, but not in a tight loop
            if (engine.store.settings.autoRestart && now - engine.store.lastCrash > 20_000) {
                engine.store.lastCrash = now
                scheduleLaunch(this, 2000)
            }
            previous?.uncaughtException(t, e)
        }
        // Sync and commands keep running even when the boot launch of the screen is refused by the system.
        engine.start()
    }
}
