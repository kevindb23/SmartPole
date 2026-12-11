package app.signage.player

import android.app.AlarmManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.os.Process

fun scheduleLaunch(ctx: Context, delayMs: Long) {
    val i = Intent(ctx, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TASK)
    val pi = PendingIntent.getActivity(ctx, 0, i, PendingIntent.FLAG_CANCEL_CURRENT or PendingIntent.FLAG_IMMUTABLE)
    (ctx.getSystemService(Context.ALARM_SERVICE) as AlarmManager).set(AlarmManager.RTC, System.currentTimeMillis() + delayMs, pi)
}

/** Relaunch the whole app process shortly after exiting. */
fun restartApp(ctx: Context) {
    scheduleLaunch(ctx, 1200)
    Process.killProcess(Process.myPid())
}
