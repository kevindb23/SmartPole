package app.signage.player

import android.app.Activity
import android.content.Context
import android.content.Intent
import android.content.pm.ActivityInfo
import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.graphics.drawable.StateListDrawable
import android.media.AudioManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.provider.Settings
import android.text.InputType
import android.view.Gravity
import android.view.KeyEvent
import android.view.PixelCopy
import android.view.View
import android.view.ViewGroup
import android.view.WindowManager
import android.view.inputmethod.EditorInfo
import android.widget.Button
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.WindowInsetsControllerCompat
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.MainScope
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.collect
import kotlinx.coroutines.launch
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withContext
import java.io.ByteArrayOutputStream
import kotlin.coroutines.resume

class MainActivity : Activity() {
    private lateinit var engine: Engine
    private lateinit var zones: ZonesLayout
    private lateinit var playback: Playback
    private lateinit var idle: TextView
    private lateinit var pairing: FrameLayout
    private lateinit var codeText: TextView
    private lateinit var pairStatus: TextView
    private lateinit var menu: LinearLayout
    private lateinit var menuTitle: TextView
    private lateinit var menuCancel: Button
    private lateinit var menuReset: Button
    private lateinit var menuOverlay: Button
    private lateinit var menuError: TextView
    private lateinit var account: AccountPanel

    private val handler = Handler(Looper.getMainLooper())
    private val scope: CoroutineScope = MainScope()
    private var lastWatchdog = 0L
    private var menuOpen = false
    private var menuAuto = false   // opened by itself because no server was set yet
    private var lastUi = Ui(Mode.SETUP)

    private val ticker = object : Runnable {
        override fun run() {
            // onResume starts this loop, so guard against it running before setUp() has initialised these.
            guard("tick") {
                if (::playback.isInitialized) playback.tick()
                if (::account.isInitialized) account.tick()
                // watchdog: keep pushing the relaunch alarm back while the player runs (see armWatchdog)
                val now = System.currentTimeMillis()
                if (now - lastWatchdog > 30_000L) { lastWatchdog = now; armWatchdog(this@MainActivity) }
            }
            handler.postDelayed(this, 500)
        }
    }

    private val d get() = resources.displayMetrics.density
    private fun dp(v: Int) = (v * d).toInt()

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        engine = (application as App).engine

        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
        WindowCompat.setDecorFitsSystemWindows(window, false)

        val root = FrameLayout(this).apply { setBackgroundColor(Color.BLACK) }
        zones = ZonesLayout(this)
        playback = Playback(this, zones, engine)
        idle = text("", 28f, Color.WHITE).apply { gravity = Gravity.CENTER }
        root.addView(zones, FrameLayout.LayoutParams(-1, -1))
        root.addView(idle, FrameLayout.LayoutParams(-1, -1))
        root.addView(buildPairing(), FrameLayout.LayoutParams(-1, -1))
        account = AccountPanel(this, engine, scope) { render() }
        root.addView(account.view, FrameLayout.LayoutParams(-1, -1))
        root.addView(buildMenu(), FrameLayout.LayoutParams(-1, -1))
        root.setOnLongClickListener { openMenu(); true }
        setContentView(root)

        engine.screenshot = { w, q -> capture(w, q) }
        engine.showMessage = { text -> showMessage(text) }
        engine.start()

        scope.launch { engine.ui.collect { lastUi = it; render() } }
        scope.launch { engine.manifest.collect { applyOrientation(it); playback.apply(it); render() } }
        scope.launch { engine.settings.collect { applySettings(it) } }
    }

    // ------------------------------------------------------------------ UI building (flat, solid colours only)

    private fun text(s: String, sp: Float, color: Int, bold: Boolean = false) = TextView(this).apply {
        text = s; setTextColor(color); textSize = sp
        if (bold) typeface = Typeface.DEFAULT_BOLD
    }

    private fun flatButton(label: String): Button = Button(this).apply {
        text = label; isAllCaps = false; textSize = 18f; setPadding(dp(24), dp(10), dp(24), dp(10))
        setTextColor(Color.WHITE)
        fun box(fill: Int) = GradientDrawable().apply { setColor(fill); setStroke(dp(2), Color.WHITE) }
        background = StateListDrawable().apply {
            addState(intArrayOf(android.R.attr.state_focused), box(Color.parseColor("#2563EB")))
            addState(intArrayOf(android.R.attr.state_pressed), box(Color.parseColor("#2563EB")))
            addState(intArrayOf(), box(Color.BLACK))
        }
        isFocusable = true
    }

    private fun buildPairing(): View {
        pairing = FrameLayout(this).apply { setBackgroundColor(Color.parseColor("#090E1A")); visibility = View.GONE }
        pairing.addView(ImageView(this).apply {
            scaleType = ImageView.ScaleType.CENTER_CROP
            setImageResource(R.drawable.pair_bg)
            importantForAccessibility = View.IMPORTANT_FOR_ACCESSIBILITY_NO
        }, FrameLayout.LayoutParams(-1, -1))
        val col = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; gravity = Gravity.CENTER; setPadding(dp(24), dp(16), dp(24), dp(16)) }
        pairing.addView(col, FrameLayout.LayoutParams(-1, -1))
        // header: logo + name
        val head = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL }
        head.addView(ImageView(this).apply { setImageResource(R.drawable.pair_logo) }, LinearLayout.LayoutParams(dp(72), dp(72)))
        head.addView(text("1WAN Signage", 24f, Color.WHITE, true).apply { setPadding(dp(14), 0, 0, 0) })
        col.addView(head, LinearLayout.LayoutParams(-2, -2).apply { bottomMargin = dp(18) })
        // flat solid card holding the code
        val card = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; gravity = Gravity.CENTER
            setBackgroundColor(Color.parseColor("#E6050A14"))
            setPadding(dp(40), dp(18), dp(40), dp(18))
        }
        // View.setLetterSpacing is API 21+; calling it unguarded crashes on Android 4.4 (API 19) at startup.
        val spacing = Build.VERSION.SDK_INT >= 21
        card.addView(text("Pair this screen", 18f, Color.parseColor("#7DD3FC")).apply { gravity = Gravity.CENTER; if (spacing) letterSpacing = 0.08f; isAllCaps = true })
        codeText = text("------", 76f, Color.WHITE, true).apply { typeface = Typeface.MONOSPACE; setPadding(0, dp(6), 0, dp(6)); gravity = Gravity.CENTER; if (spacing) letterSpacing = 0.06f }
        card.addView(codeText, LinearLayout.LayoutParams(-2, -2))
        card.addView(View(this).apply { setBackgroundColor(Color.parseColor("#14B8A6")) }, LinearLayout.LayoutParams(dp(72), dp(3)).apply { topMargin = dp(4); bottomMargin = dp(12) })
        card.addView(text("In the web dashboard open Devices,\npress Activate device and enter this code.", 16f, Color.WHITE).apply { gravity = Gravity.CENTER; maxLines = 3 })
        col.addView(card, LinearLayout.LayoutParams(-2, -2))
        pairStatus = text("", 14f, Color.parseColor("#CBD5E1")).apply { setPadding(0, dp(14), 0, dp(12)); gravity = Gravity.CENTER }
        col.addView(pairStatus)
        val acct = flatButton("Sign in or create account").apply { setOnClickListener { account.open() } }
        col.addView(acct, LinearLayout.LayoutParams(-2, -2).apply { bottomMargin = dp(8) })
        return pairing
    }

    private fun buildMenu(): View {
        menu = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; gravity = Gravity.CENTER; setBackgroundColor(Color.BLACK); visibility = View.GONE
            setPadding(dp(48), dp(24), dp(48), dp(24)); isClickable = true
        }
        menuTitle = text("Device settings", 26f, Color.WHITE, true)
        menu.addView(menuTitle)
        menuError = text("", 16f, Color.parseColor("#F87171")).apply { setPadding(0, dp(8), 0, dp(8)) }
        menu.addView(menuError)
        val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER }
        menuCancel = flatButton("Close").apply { setOnClickListener { closeMenu() } }
        menuReset = flatButton("Unpair device").apply { setOnClickListener { engine.resetDevice(); closeMenu() } }
        for (b in listOf(menuCancel, menuReset)) row.addView(b, LinearLayout.LayoutParams(-2, -2).apply { setMargins(dp(8), dp(8), dp(8), dp(8)) })
        menu.addView(row)
        menuOverlay = flatButton("Allow start on boot (Android 10+)").apply {
            setOnClickListener {
                try {
                    startActivity(Intent(Settings.ACTION_MANAGE_OVERLAY_PERMISSION, Uri.parse("package:$packageName")))
                } catch (e: Exception) { menuError.text = "Open Settings > Apps > Signage Player > Display over other apps" }
            }
        }
        menu.addView(menuOverlay, LinearLayout.LayoutParams(-2, -2).apply { topMargin = dp(16) })
        // lets the device leave this launcher: Android's own home-app picker
        val menuHome = flatButton("Choose home app").apply {
            setOnClickListener {
                try {
                    startActivity(Intent(Settings.ACTION_HOME_SETTINGS))
                } catch (e: Exception) {
                    try { startActivity(Intent(Settings.ACTION_SETTINGS)) } catch (e2: Exception) { menuError.text = "Open Settings > Apps > Default apps > Home app" }
                }
            }
        }
        menu.addView(menuHome, LinearLayout.LayoutParams(-2, -2).apply { topMargin = dp(12) })
        return menu
    }


    private fun openMenu() {
        menuOpen = true
        menuError.text = ""
        menuReset.visibility = if (lastUi.mode == Mode.PLAYER) View.VISIBLE else View.GONE
        menuOverlay.visibility = if (Build.VERSION.SDK_INT >= 29 && !Settings.canDrawOverlays(this)) View.VISIBLE else View.GONE
        render()
        menuCancel.requestFocus()
    }

    private fun closeMenu() {
        menuOpen = false
        menuAuto = false
        render()
    }

    /** Portrait broadcasts turn the activity upright. Idle, setup and pairing stay landscape, as before. */
    private fun applyOrientation(m: Manifest?) {
        val portrait = m != null && m.isPlay && ScreenOrientation.isPortrait(m.orientation)
        val want = if (portrait) ActivityInfo.SCREEN_ORIENTATION_PORTRAIT else ActivityInfo.SCREEN_ORIENTATION_SENSOR_LANDSCAPE
        if (requestedOrientation != want) requestedOrientation = want
    }

    private fun render() {
        val ui = lastUi
        if (ui.mode != Mode.SETUP && menuOpen && menuAuto) { menuOpen = false; menuAuto = false }
        if (ui.mode == Mode.SETUP && !menuOpen) { menuAuto = true; openMenu(); return }
        menu.visibility = if (menuOpen) View.VISIBLE else View.GONE
        pairing.visibility = if (ui.mode == Mode.PAIRING && !menuOpen && !account.isOpen) View.VISIBLE else View.GONE
        if (ui.mode != Mode.PAIRING && account.isOpen) account.close()
        zones.visibility = if (ui.mode == Mode.PLAYER) View.VISIBLE else View.GONE
        val m = engine.manifest.value
        val showIdle = ui.mode == Mode.PLAYER && (m == null || !m.isPlay)
        idle.visibility = if (showIdle && !menuOpen) View.VISIBLE else View.GONE
        idle.text = (ui.deviceName ?: "Device") + "\nNo content is playing"
        if (ui.mode == Mode.PAIRING) {
            val c = ui.duid ?: "------"
            codeText.text = if (c.length == 6) c.substring(0, 3) + " " + c.substring(3) else c
            pairStatus.text = (ui.message ?: "Waiting for activation...")
            if (!menuOpen) pairing.requestFocus()
        }
    }

    private fun applySettings(s: DeviceSettings) {
        val lp = window.attributes
        lp.screenBrightness = if (s.brightness >= 100) WindowManager.LayoutParams.BRIGHTNESS_OVERRIDE_NONE else (s.brightness / 100f).coerceAtLeast(0.02f)
        window.attributes = lp
        if (s.maxVolume) {
            val am = getSystemService(Context.AUDIO_SERVICE) as AudioManager
            am.setStreamVolume(AudioManager.STREAM_MUSIC, am.getStreamMaxVolume(AudioManager.STREAM_MUSIC), 0)
        }
    }

    // ------------------------------------------------------------------ screenshots

    private suspend fun capture(maxWidth: Int, quality: Int): ByteArray? = withContext(Dispatchers.Main) {
        val v = window.decorView
        if (v.width == 0 || v.height == 0) return@withContext null
        val bmp = Bitmap.createBitmap(v.width, v.height, Bitmap.Config.ARGB_8888)
        val ok = if (Build.VERSION.SDK_INT >= 26) {
            suspendCancellableCoroutine<Boolean> { c -> PixelCopy.request(window, bmp, { r -> c.resume(r == PixelCopy.SUCCESS) }, handler) }
        } else {
            v.draw(Canvas(bmp)); true
        }
        if (!ok) return@withContext null
        val out = if (bmp.width > maxWidth) Bitmap.createScaledBitmap(bmp, maxWidth, bmp.height * maxWidth / bmp.width, true) else bmp
        ByteArrayOutputStream().also { out.compress(Bitmap.CompressFormat.JPEG, quality, it) }.toByteArray()
    }

    // ------------------------------------------------------------------ remote message

    private var messageOverlay: View? = null
    private val hideMessageRunnable = Runnable { hideMessage() }

    /** Full-screen text from the Remote page. Tap to close; it also closes by itself after 5 minutes. */
    private fun showMessage(text: String) {
        runOnUiThread {
            hideMessage()
            val overlay = FrameLayout(this@MainActivity).apply {
                setBackgroundColor(Color.BLACK)
                isClickable = true
                setOnClickListener { hideMessage() }
                addView(TextView(this@MainActivity).apply {
                    this.text = text
                    setTextColor(Color.WHITE)
                    textSize = 40f
                    gravity = Gravity.CENTER
                    setPadding(dp(48), dp(48), dp(48), dp(48))
                }, FrameLayout.LayoutParams(-1, -1))
            }
            findViewById<ViewGroup>(android.R.id.content).addView(overlay, FrameLayout.LayoutParams(-1, -1))
            messageOverlay = overlay
            handler.removeCallbacks(hideMessageRunnable)
            handler.postDelayed(hideMessageRunnable, 5 * 60_000L)
        }
    }

    private fun hideMessage() {
        handler.removeCallbacks(hideMessageRunnable)
        messageOverlay?.let { (it.parent as? ViewGroup)?.removeView(it) }
        messageOverlay = null
    }

    // ------------------------------------------------------------------ lifecycle and keys

    override fun onNewIntent(intent: Intent?) {
        super.onNewIntent(intent)
        setIntent(intent)
    }

    override fun onResume() {
        super.onResume()
        hideBars()
        handler.post(ticker)
    }

    override fun onPause() {
        handler.removeCallbacks(ticker)
        super.onPause()
    }

    override fun onWindowFocusChanged(hasFocus: Boolean) {
        super.onWindowFocusChanged(hasFocus)
        if (hasFocus) hideBars()
    }

    private fun hideBars() {
        WindowInsetsControllerCompat(window, window.decorView).apply {
            hide(WindowInsetsCompat.Type.systemBars())
            systemBarsBehavior = WindowInsetsControllerCompat.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE
        }
    }

    override fun onKeyDown(keyCode: Int, event: KeyEvent): Boolean {
        when (keyCode) {
            KeyEvent.KEYCODE_MENU, KeyEvent.KEYCODE_SETTINGS -> { if (menuOpen) closeMenu() else openMenu(); return true }
            KeyEvent.KEYCODE_BACK -> { if (account.isOpen) { account.close(); return true }; if (menuOpen && lastUi.mode != Mode.SETUP) closeMenu(); return true }   // kiosk: never leave the app
        }
        return super.onKeyDown(keyCode, event)
    }

    override fun onDestroy() {
        if (::engine.isInitialized) { engine.screenshot = null; engine.showMessage = null }
        handler.removeCallbacks(ticker)
        if (::playback.isInitialized) playback.release()
        scope.cancel()
        super.onDestroy()
    }
}
