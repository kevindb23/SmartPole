package app.signage.player

import android.animation.ValueAnimator
import android.content.Context
import android.graphics.Color
import android.graphics.Typeface
import android.os.Handler
import android.os.Looper
import android.util.TypedValue
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.view.animation.LinearInterpolator
import android.widget.FrameLayout
import android.widget.LinearLayout
import android.widget.TextClock
import android.widget.TextView
import androidx.core.widget.TextViewCompat
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL
import java.net.URLEncoder
import java.util.TimeZone

class Widget(val view: View, val cleanup: () -> Unit)

/** Flat, solid-colour widgets built from code. Missing config keys fall back to white on black. */
object Widgets {
    private val main = Handler(Looper.getMainLooper())

    private fun color(c: JSONObject?, key: String, def: Int): Int =
        try { c?.str(key)?.let { Color.parseColor(it) } ?: def } catch (e: Exception) { def }

    fun build(ctx: Context, type: String?, cfg: JSONObject?, w: Int, h: Int): Widget = when (type) {
        "scrolling_text" -> ticker(ctx, cfg, w, h)
        "clock" -> clock(ctx, cfg, false)
        "compact_clock" -> clock(ctx, cfg, true)
        "weather" -> weather(ctx, cfg, false)
        "compact_weather" -> weather(ctx, cfg, true)
        "digital_board" -> board(ctx, cfg)
        else -> Widget(label(ctx, "Unsupported widget"), {})
    }

    private fun label(ctx: Context, text: String, fg: Int = Color.WHITE, bg: Int = Color.BLACK): TextView = TextView(ctx).apply {
        this.text = text; setTextColor(fg); setBackgroundColor(bg); gravity = Gravity.CENTER
        layoutParams = ViewGroup.LayoutParams(-1, -1)
        setTextSize(TypedValue.COMPLEX_UNIT_SP, 24f)
    }

    private fun autosize(tv: TextView) {
        TextViewCompat.setAutoSizeTextTypeUniformWithConfiguration(tv, 10, 400, 2, TypedValue.COMPLEX_UNIT_SP)
    }

    private fun ticker(ctx: Context, cfg: JSONObject?, w: Int, h: Int): Widget {
        val fg = color(cfg, "text_color", Color.WHITE)
        val bg = color(cfg, "background_color", Color.BLACK)
        val box = FrameLayout(ctx).apply { setBackgroundColor(bg); clipChildren = true; layoutParams = ViewGroup.LayoutParams(-1, -1) }
        val d = ctx.resources.displayMetrics.density
        val sizePx = cfg?.optInt("font_size", 0)?.takeIf { it > 0 }?.let { (it * d).coerceAtMost(h * 0.8f) } ?: (h * 0.45f)
        val tv = TextView(ctx).apply {
            text = cfg?.str("text") ?: ""; setTextColor(fg); setSingleLine(true); setTextSize(TypedValue.COMPLEX_UNIT_PX, sizePx.coerceAtLeast(12f))
            layoutParams = FrameLayout.LayoutParams(-2, -1).apply { gravity = Gravity.CENTER_VERTICAL }
            gravity = Gravity.CENTER_VERTICAL
        }
        box.addView(tv)
        val speed = when (cfg?.str("speed")) { "slow" -> 80f; "fast" -> 320f; else -> 160f } * d   // px per second
        var anim: ValueAnimator? = null
        box.post {
            val bw = if (box.width > 0) box.width else w
            tv.measure(View.MeasureSpec.UNSPECIFIED, View.MeasureSpec.UNSPECIFIED)
            val tw = tv.measuredWidth
            val dist = (bw + tw).toFloat()
            anim = ValueAnimator.ofFloat(bw.toFloat(), -tw.toFloat()).apply {
                duration = (dist / speed * 1000).toLong().coerceAtLeast(1000)
                interpolator = LinearInterpolator(); repeatCount = ValueAnimator.INFINITE
                addUpdateListener { tv.translationX = it.animatedValue as Float }
                start()
            }
        }
        return Widget(box) { anim?.cancel() }
    }

    private fun clock(ctx: Context, cfg: JSONObject?, compact: Boolean): Widget {
        val fg = color(cfg, "text_color", Color.WHITE)
        val bg = color(cfg, "background_color", Color.BLACK)
        val tz = cfg?.str("timezone")?.let { TimeZone.getTimeZone(it).id }
        val h24 = cfg?.str("format") == "24h"
        val secs = !compact && cfg?.optBoolean("show_seconds", false) == true
        val fmt = (if (h24) "HH:mm" else "h:mm") + (if (secs) ":ss" else "") + (if (h24) "" else " a")
        val col = LinearLayout(ctx).apply { orientation = LinearLayout.VERTICAL; setBackgroundColor(bg); gravity = Gravity.CENTER; layoutParams = ViewGroup.LayoutParams(-1, -1); setPadding(8, 8, 8, 8) }
        fun tc(format: String, weight: Float) = TextClock(ctx).apply {
            format12Hour = format; format24Hour = format; timeZone = tz
            setTextColor(fg); gravity = Gravity.CENTER; setTypeface(Typeface.DEFAULT_BOLD)
            layoutParams = LinearLayout.LayoutParams(-1, 0, weight); autosize(this)
        }
        col.addView(tc(fmt, 3f))
        if (!compact && cfg?.optBoolean("show_date", true) != false) col.addView(tc("EEEE, d MMMM yyyy", 1f))
        return Widget(col) {}
    }

    private val wmo = mapOf(
        0 to "Clear", 1 to "Mostly clear", 2 to "Partly cloudy", 3 to "Overcast", 45 to "Fog", 48 to "Fog", 51 to "Drizzle", 53 to "Drizzle", 55 to "Drizzle",
        61 to "Rain", 63 to "Rain", 65 to "Heavy rain", 71 to "Snow", 73 to "Snow", 75 to "Heavy snow", 80 to "Showers", 81 to "Showers", 82 to "Heavy showers", 95 to "Thunderstorm",
    )

    private fun weather(ctx: Context, cfg: JSONObject?, compact: Boolean): Widget {
        val fg = color(cfg, "text_color", Color.WHITE)
        val bg = color(cfg, "background_color", Color.BLACK)
        val city = cfg?.str("city") ?: ""
        val imperial = cfg?.str("units") == "imperial"
        val tv = TextView(ctx).apply {
            setTextColor(fg); setBackgroundColor(bg); gravity = Gravity.CENTER; setTypeface(Typeface.DEFAULT_BOLD)
            layoutParams = ViewGroup.LayoutParams(-1, -1); text = if (city.isEmpty()) "Set a city" else city
            setPadding(12, 8, 12, 8); autosize(this)
        }
        var alive = true
        var last: String? = null
        fun refresh() {
            if (city.isEmpty()) return
            Thread {
                try {
                    val g = get("https://geocoding-api.open-meteo.com/v1/search?count=1&name=" + URLEncoder.encode(city, "UTF-8"))
                    val r = JSONObject(g).getJSONArray("results").getJSONObject(0)
                    val f = get(
                        "https://api.open-meteo.com/v1/forecast?current=temperature_2m,weather_code&latitude=${r.getDouble("latitude")}&longitude=${r.getDouble("longitude")}" +
                            if (imperial) "&temperature_unit=fahrenheit" else ""
                    )
                    val cur = JSONObject(f).getJSONObject("current")
                    val t = Math.round(cur.getDouble("temperature_2m")).toInt()
                    val desc = wmo[cur.optInt("weather_code", -1)] ?: ""
                    val unit = if (imperial) "°F" else "°C"
                    last = if (compact) "$t$unit $desc" else "${r.optString("name", city)}\n$t$unit\n$desc"
                } catch (e: Exception) {
                    Dbg.log("weather: ${e.message}")
                }
                main.post { if (alive) tv.text = last ?: "$city\nWeather unavailable" }
            }.start()
        }
        val again = object : Runnable { override fun run() { if (alive) { refresh(); main.postDelayed(this, 15 * 60_000L) } } }
        main.post(again)
        return Widget(tv) { alive = false; main.removeCallbacks(again) }
    }

    private fun get(u: String): String {
        val c = URL(u).openConnection() as HttpURLConnection
        c.connectTimeout = 10000; c.readTimeout = 10000
        try { return c.inputStream.bufferedReader().readText() } finally { c.disconnect() }
    }

    private fun board(ctx: Context, cfg: JSONObject?): Widget {
        val fg = color(cfg, "text_color", Color.WHITE)
        val bg = color(cfg, "background_color", Color.BLACK)
        val col = LinearLayout(ctx).apply { orientation = LinearLayout.VERTICAL; setBackgroundColor(bg); setPadding(32, 24, 32, 24); layoutParams = ViewGroup.LayoutParams(-1, -1) }
        val title = TextView(ctx).apply {
            text = cfg?.str("title") ?: ""; setTextColor(fg); setTypeface(Typeface.DEFAULT_BOLD)
            layoutParams = LinearLayout.LayoutParams(-1, 0, 1f); gravity = Gravity.CENTER_VERTICAL; autosize(this)
        }
        val lines = (cfg?.str("lines") ?: "").split("\n").map { it.trim() }.filter { it.isNotEmpty() }
        col.addView(title)
        val body = TextView(ctx).apply {
            text = lines.joinToString("\n"); setTextColor(fg)
            layoutParams = LinearLayout.LayoutParams(-1, 0, 3f); autosize(this)
        }
        col.addView(body)
        return Widget(col) {}
    }
}
