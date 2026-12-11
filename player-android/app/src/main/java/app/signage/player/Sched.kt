package app.signage.player

import java.util.Calendar
import java.util.Locale
import java.util.TimeZone

object Sched {
    private fun mins(s: String?): Int? {
        if (s == null) return null
        val p = s.split(":")
        if (p.size < 2) return null
        return (p[0].toIntOrNull() ?: return null) * 60 + (p[1].toIntOrNull() ?: return null)
    }

    /** Date/time/weekday window evaluated in the given timezone. Null limits mean no restriction. weekdays: bit0 = Monday. */
    fun within(
        dateFrom: String?, dateTo: String?, timeFrom: String?, timeTo: String?, weekdays: Int,
        tzId: String?, now: Long = System.currentTimeMillis(),
    ): Boolean {
        val c = Calendar.getInstance(TimeZone.getTimeZone(tzId ?: "UTC"))
        c.timeInMillis = now
        val date = String.format(Locale.US, "%04d-%02d-%02d", c.get(Calendar.YEAR), c.get(Calendar.MONTH) + 1, c.get(Calendar.DAY_OF_MONTH))
        if (dateFrom != null && date < dateFrom) return false
        if (dateTo != null && date > dateTo) return false
        val bit = (c.get(Calendar.DAY_OF_WEEK) + 5) % 7
        if (weekdays and (1 shl bit) == 0) return false
        val m = c.get(Calendar.HOUR_OF_DAY) * 60 + c.get(Calendar.MINUTE)
        val f = mins(timeFrom)
        val t = mins(timeTo)
        if (f != null && t != null) {
            if (f == t) return true
            return if (f < t) m in f until t else (m >= f || m < t)
        }
        if (f != null && m < f) return false
        if (t != null && m >= t) return false
        return true
    }
}
