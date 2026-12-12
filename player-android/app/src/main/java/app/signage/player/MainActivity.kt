package app.signage.player

import android.app.Activity
import android.content.Context
import android.content.Intent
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
import android.view.WindowManager
import android.view.inputmethod.EditorInfo
import android.widget.Button
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.LinearLayout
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
    private lateinit var pairing: LinearLayout
    private lateinit var codeText: TextView
    private lateinit var pairStatus: TextView
    private lateinit var menu: LinearLayout
    private lateinit var menuTitle: TextView
    private lateinit var urlEdit: EditText
    private lateinit var menuCancel: Button
    private lateinit var menuReset: Button
    private lateinit var menuOverlay: Button
    private lateinit var menuError: TextView
    private lateinit var pairChange: Button
    private lateinit var account: AccountPanel

    private val handler = Handler(Looper.getMainLooper())
    private val scope: CoroutineScope = MainScope()
    private var menuOpen = false
    private var menuAuto = false   // opened by itself because no server was set yet
    private var lastUi = Ui(Mode.SETUP)

    private val ticker = object : Runnable {
        override fun run() {
            playback.tick()
            account.tick()
            handler.postDelayed(this, 500)
        }
    }

    private val d get() = resources.displayMetrics.density
    private fun dp(v: Int) = (v * d).toInt()

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        engine = (application as App).engine
        // Provisioning: adb shell am start -n app.signage.player/.MainActivity --es server_url http://192.168.1.10:8101
        intent?.getStringExtra("server_url")?.let { if (engine.store.baseUrl.isBlank()) engine.store.baseUrl = normalizeUrl(it) }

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

        engine.screenshot = { capture() }
        engine.start()

        scope.launch { engine.ui.collect { lastUi = it; render() } }
        scope.launch { engine.manifest.collect { playback.apply(it); render() } }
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
        pairing = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; gravity = Gravity.CENTER; setBackgroundColor(Color.BLACK); visibility = View.GONE
            setPadding(dp(32), dp(24), dp(32), dp(24))
        }
        pairing.addView(text("Pair this screen", 24f, Color.parseColor("#9CA3AF")).apply { gravity = Gravity.CENTER })
        codeText = text("------", 72f, Color.WHITE, true).apply { typeface = Typeface.MONOSPACE; setPadding(0, dp(12), 0, dp(12)); gravity = Gravity.CENTER }
        pairing.addView(codeText, LinearLayout.LayoutParams(-1, -2))
        pairing.addView(text("In the web dashboard open Devices, press Activate device and enter this code.", 20f, Color.WHITE).apply { gravity = Gravity.CENTER }, LinearLayout.LayoutParams(-1, -2))
        pairStatus = text("", 16f, Color.parseColor("#9CA3AF")).apply { setPadding(0, dp(16), 0, dp(16)); gravity = Gravity.CENTER }
        pairing.addView(pairStatus)
        pairChange = flatButton("Change server").apply { visibility = View.GONE; setOnClickListener { openMenu() } }
        val acct = flatButton("Sign in or create account").apply { setOnClickListener { account.open() } }
        pairing.addView(acct, LinearLayout.LayoutParams(-2, -2).apply { bottomMargin = dp(12) })
        pairing.addView(pairChange, LinearLayout.LayoutParams(-2, -2))
        return pairing
    }

    private fun buildMenu(): View {
        menu = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; gravity = Gravity.CENTER; setBackgroundColor(Color.BLACK); visibility = View.GONE
            setPadding(dp(48), dp(24), dp(48), dp(24)); isClickable = true
        }
        menuTitle = text("Server", 26f, Color.WHITE, true)
        menu.addView(menuTitle)
        menu.addView(text("Server address, for example http://192.168.1.10:8101", 16f, Color.parseColor("#9CA3AF")).apply { setPadding(0, dp(8), 0, dp(8)) })
        urlEdit = EditText(this).apply {
            setTextColor(Color.WHITE); textSize = 22f; setSingleLine(true)
            inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_URI
            imeOptions = EditorInfo.IME_ACTION_DONE; hint = "http://"; setHintTextColor(Color.GRAY)
            background = GradientDrawable().apply { setColor(Color.BLACK); setStroke(dp(2), Color.WHITE) }
            setPadding(dp(12), dp(10), dp(12), dp(10))
            setOnEditorActionListener { _, a, _ -> if (a == EditorInfo.IME_ACTION_DONE) { saveServer(); true } else false }
        }
        menu.addView(urlEdit, LinearLayout.LayoutParams(dp(560), -2))
        menuError = text("", 16f, Color.parseColor("#F87171")).apply { setPadding(0, dp(8), 0, dp(8)) }
        menu.addView(menuError)
        val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER }
        val save = flatButton("Save").apply { setOnClickListener { saveServer() } }
        menuCancel = flatButton("Close").apply { setOnClickListener { closeMenu() } }
        menuReset = flatButton("Unpair device").apply { setOnClickListener { engine.resetDevice(); closeMenu() } }
        for (b in listOf(save, menuCancel, menuReset)) row.addView(b, LinearLayout.LayoutParams(-2, -2).apply { setMargins(dp(8), dp(8), dp(8), dp(8)) })
        menu.addView(row)
        menuOverlay = flatButton("Allow start on boot (Android 10+)").apply {
            setOnClickListener {
                try {
                    startActivity(Intent(Settings.ACTION_MANAGE_OVERLAY_PERMISSION, Uri.parse("package:$packageName")))
                } catch (e: Exception) { menuError.text = "Open Settings > Apps > Signage Player > Display over other apps" }
            }
        }
        menu.addView(menuOverlay, LinearLayout.LayoutParams(-2, -2).apply { topMargin = dp(16) })
        return menu
    }

    private fun normalizeUrl(raw: String): String {
        var u = raw.trim()
        if (u.isEmpty()) return ""
        if (!u.startsWith("http://") && !u.startsWith("https://")) u = "http://$u"
        u = u.trimEnd('/')
        if (u.endsWith("/api/device")) u = u.removeSuffix("/api/device")
        return u
    }

    private fun saveServer() {
        val u = normalizeUrl(urlEdit.text.toString())
        if (u.isEmpty() || Uri.parse(u).host.isNullOrEmpty()) { menuError.text = "Enter a valid address"; return }
        menuError.text = ""
        engine.changeServer(u)
        closeMenu()
    }

    private fun openMenu() {
        menuOpen = true
        urlEdit.setText(engine.store.baseUrl)
        menuError.text = ""
        val setup = lastUi.mode == Mode.SETUP
        menuTitle.text = if (setup) "Connect to a server" else "Server settings"
        menuCancel.visibility = if (setup) View.GONE else View.VISIBLE
        menuReset.visibility = if (lastUi.mode == Mode.PLAYER) View.VISIBLE else View.GONE
        menuOverlay.visibility = if (Build.VERSION.SDK_INT >= 29 && !Settings.canDrawOverlays(this)) View.VISIBLE else View.GONE
        render()
        urlEdit.requestFocus()
    }

    private fun closeMenu() {
        menuOpen = false
        menuAuto = false
        render()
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
            pairStatus.text = (ui.message ?: "Waiting for activation...") + "\n" + engine.store.baseUrl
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

    private suspend fun capture(): ByteArray? = withContext(Dispatchers.Main) {
        val v = window.decorView
        if (v.width == 0 || v.height == 0) return@withContext null
        val bmp = Bitmap.createBitmap(v.width, v.height, Bitmap.Config.ARGB_8888)
        val ok = if (Build.VERSION.SDK_INT >= 26) {
            suspendCancellableCoroutine<Boolean> { c -> PixelCopy.request(window, bmp, { r -> c.resume(r == PixelCopy.SUCCESS) }, handler) }
        } else {
            v.draw(Canvas(bmp)); true
        }
        if (!ok) return@withContext null
        val out = if (bmp.width > 1280) Bitmap.createScaledBitmap(bmp, 1280, bmp.height * 1280 / bmp.width, true) else bmp
        ByteArrayOutputStream().also { out.compress(Bitmap.CompressFormat.JPEG, 80, it) }.toByteArray()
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
        engine.screenshot = null
        handler.removeCallbacks(ticker)
        playback.release()
        scope.cancel()
        super.onDestroy()
    }
}
