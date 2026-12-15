package app.signage.player

import android.app.Activity
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.graphics.drawable.StateListDrawable
import android.os.Build
import android.text.InputType
import android.view.Gravity
import android.view.View
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch
import org.json.JSONObject

/**
 * In-app account screens: sign in, create account, enter the 6-digit email code.
 * A successful sign-in claims this screen for that account (same as typing the pairing code in the dashboard).
 * The password only lives in memory for the length of the sign-up flow.
 */
class AccountPanel(
    private val act: Activity,
    private val engine: Engine,
    private val scope: CoroutineScope,
    private val onClose: () -> Unit,
) {
    enum class Step { SIGN_IN, SIGN_UP, VERIFY }

    private val d = act.resources.displayMetrics.density
    private fun dp(v: Int) = (v * d).toInt()

    private var step = Step.SIGN_IN
    private var password: String? = null
    private var email = ""
    private var resendAt = 0L
    private var busy = false

    private val title = label("", 26f, Color.WHITE, true)
    private val info = label("", 16f, Color.parseColor("#9CA3AF"))
    private val error = label("", 16f, Color.parseColor("#F87171"))
    private val name = field("Your name", InputType.TYPE_TEXT_FLAG_CAP_WORDS)
    private val mail = field("Email", InputType.TYPE_TEXT_VARIATION_EMAIL_ADDRESS)
    private val pass = field("Password", InputType.TYPE_TEXT_VARIATION_PASSWORD)
    private val pass2 = field("Repeat password", InputType.TYPE_TEXT_VARIATION_PASSWORD)
    private val screen = field("Name for this screen", InputType.TYPE_TEXT_FLAG_CAP_SENTENCES)
    private val code = field("6-digit code", InputType.TYPE_CLASS_NUMBER).apply { filters = arrayOf(android.text.InputFilter.LengthFilter(6)) }
    private val primary = button("")
    private val resend = button("Resend code")
    private val switch = button("")
    private val back = button("Back")

    val view: View = ScrollView(act).apply {
        setBackgroundColor(Color.BLACK); visibility = View.GONE; isFillViewport = true
        addView(LinearLayout(act).apply {
            orientation = LinearLayout.VERTICAL; gravity = Gravity.CENTER_HORIZONTAL
            setPadding(dp(32), dp(24), dp(32), dp(24))
            addView(title); addView(info)
            for (f in listOf(name, mail, pass, pass2, screen, code)) addView(f, LinearLayout.LayoutParams(dp(520), -2).apply { topMargin = dp(8) })
            addView(error, LinearLayout.LayoutParams(-2, -2).apply { topMargin = dp(8) })
            val row = LinearLayout(act).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER }
            for (b in listOf(primary, resend, switch, back)) row.addView(b, LinearLayout.LayoutParams(-2, -2).apply { setMargins(dp(6), dp(10), dp(6), dp(0)) })
            addView(row)
        })
    }

    init {
        for (f in listOf(screen, code)) {
            f.imeOptions = android.view.inputmethod.EditorInfo.IME_ACTION_DONE or android.view.inputmethod.EditorInfo.IME_FLAG_NO_EXTRACT_UI
            f.setOnEditorActionListener { _, a, _ -> if (a == android.view.inputmethod.EditorInfo.IME_ACTION_DONE) { submit(); true } else false }
        }
        primary.setOnClickListener { submit() }
        resend.setOnClickListener { doResend() }
        switch.setOnClickListener { show(if (step == Step.SIGN_IN) Step.SIGN_UP else Step.SIGN_IN) }
        back.setOnClickListener { close() }
    }

    private fun label(t: String, sp: Float, color: Int, bold: Boolean = false) = TextView(act).apply {
        text = t; setTextColor(color); textSize = sp; gravity = Gravity.CENTER
        if (bold) typeface = Typeface.DEFAULT_BOLD
        setPadding(0, dp(4), 0, dp(4))
    }

    private fun field(hintText: String, type: Int) = EditText(act).apply {
        hint = hintText; setHintTextColor(Color.GRAY); setTextColor(Color.WHITE); textSize = 20f; setSingleLine(true)
        inputType = if (type and InputType.TYPE_MASK_CLASS == 0) InputType.TYPE_CLASS_TEXT or type else type
        // Autofill is API 26+; on Android 4.4 (API 19) this call throws NoSuchMethodError at startup.
        if (Build.VERSION.SDK_INT >= 26) importantForAutofill = View.IMPORTANT_FOR_AUTOFILL_NO
        imeOptions = android.view.inputmethod.EditorInfo.IME_ACTION_NEXT or android.view.inputmethod.EditorInfo.IME_FLAG_NO_EXTRACT_UI
        background = GradientDrawable().apply { setColor(Color.BLACK); setStroke(dp(2), Color.WHITE) }
        setPadding(dp(12), dp(10), dp(12), dp(10))
    }

    private fun button(t: String) = Button(act).apply {
        text = t; isAllCaps = false; textSize = 18f; setTextColor(Color.WHITE); setPadding(dp(20), dp(8), dp(20), dp(8))
        fun box(fill: Int) = GradientDrawable().apply { setColor(fill); setStroke(dp(2), Color.WHITE) }
        background = StateListDrawable().apply {
            addState(intArrayOf(android.R.attr.state_focused), box(Color.parseColor("#2563EB")))
            addState(intArrayOf(android.R.attr.state_pressed), box(Color.parseColor("#2563EB")))
            addState(intArrayOf(), box(Color.BLACK))
        }
    }

    val isOpen get() = view.visibility == View.VISIBLE

    fun open() {
        view.visibility = View.VISIBLE
        show(Step.SIGN_IN)
    }

    fun close() {
        password = null
        view.visibility = View.GONE
        onClose()
    }

    private fun vis(v: View, on: Boolean) { v.visibility = if (on) View.VISIBLE else View.GONE }

    private fun show(s: Step, message: String = "") {
        step = s
        error.text = message
        info.text = ""
        vis(name, s == Step.SIGN_UP)
        vis(mail, s != Step.VERIFY)
        vis(pass, s != Step.VERIFY)
        vis(pass2, s == Step.SIGN_UP)
        vis(screen, s != Step.VERIFY)
        vis(code, s == Step.VERIFY)
        vis(resend, s == Step.VERIFY)
        vis(switch, s != Step.VERIFY)
        if (screen.text.isEmpty()) screen.setText(Build.MODEL ?: "Screen")
        when (s) {
            Step.SIGN_IN -> { title.text = "Sign in"; primary.text = "Sign in"; switch.text = "Create account"
                info.text = "Sign in to link this screen to your account."; if (mail.text.isEmpty()) mail.setText(email) }
            Step.SIGN_UP -> { title.text = "Create account"; primary.text = "Create account"; switch.text = "I have an account"
                info.text = "We email a 6-digit code and a link to confirm your address." }
            Step.VERIFY -> { title.text = "Confirm your email"; primary.text = "Verify"
                info.text = "Enter the 6-digit code sent to $email, or open the link in that email."; code.setText("") }
        }
        (when (s) { Step.SIGN_UP -> name; Step.SIGN_IN -> mail; Step.VERIFY -> code }).requestFocus()
        tick()
    }

    /** Called about twice a second by the activity. */
    fun tick() {
        if (!isOpen) return
        val wait = ((resendAt - System.currentTimeMillis()) / 1000).toInt()
        resend.isEnabled = !busy && wait <= 0
        resend.text = if (wait > 0) "Resend code (${wait}s)" else "Resend code"
        primary.isEnabled = !busy
    }

    private fun setBusy(b: Boolean) { busy = b; tick() }

    private fun submit() {
        if (busy) return
        error.text = ""
        when (step) {
            Step.SIGN_UP -> signUp()
            Step.SIGN_IN -> signIn()
            Step.VERIFY -> verify()
        }
    }

    private fun need(vararg f: EditText): Boolean {
        if (f.any { it.text.toString().isBlank() }) { error.text = "Fill in every field"; return false }
        return true
    }

    private fun signUp() {
        if (!need(name, mail, pass, pass2, screen)) return
        if (pass.text.toString() != pass2.text.toString()) { error.text = "Passwords do not match"; return }
        val em = mail.text.toString().trim()
        setBusy(true)
        scope.launch {
            val r = engine.account(
                "register",
                JSONObject().put("name", name.text.toString().trim()).put("email", em)
                    .put("password", pass.text.toString()).put("password_confirmation", pass2.text.toString()),
            )
            setBusy(false)
            if (r.ok) {
                email = em; password = pass.text.toString()
                resendAt = System.currentTimeMillis() + (r.json?.optInt("resend_after_seconds", 60) ?: 60) * 1000L
                pass.setText(""); pass2.setText("")
                show(Step.VERIFY)
            } else error.text = r.message
        }
    }

    private fun verify() {
        val c = code.text.toString().trim()
        if (c.length != 6) { error.text = "Enter the 6-digit code"; return }
        setBusy(true)
        scope.launch {
            val r = engine.account("verify", JSONObject().put("email", email).put("code", c))
            setBusy(false)
            if (r.ok) {
                val pw = password
                if (pw != null) login(email, pw) else { show(Step.SIGN_IN, ""); info.text = "Email confirmed. Sign in to link this screen." }
            } else {
                val left = r.json?.optInt("attempts_left", -1) ?: -1
                error.text = r.message + (if (left >= 0) " ($left tries left)" else "")
                code.setText("")
            }
        }
    }

    private fun signIn() {
        if (!need(mail, pass, screen)) return
        val em = mail.text.toString().trim()
        val pw = pass.text.toString()
        email = em
        login(em, pw)
    }

    private fun login(em: String, pw: String) {
        setBusy(true)
        scope.launch {
            val r = engine.account("login", JSONObject().put("email", em).put("password", pw).put("device_name", screen.text.toString().trim()))
            setBusy(false)
            when {
                r.ok || r.error == "already_activated" -> { password = null; pass.setText(""); close(); engine.pollNow() }
                r.error == "email_not_verified" -> {
                    password = pw; email = em; resendAt = 0
                    show(Step.VERIFY)
                    info.text = "Your email is not confirmed yet. Enter the code we sent to $em, or press Resend code."
                }
                else -> { password = null; error.text = r.message }
            }
        }
    }

    private fun doResend() {
        setBusy(true)
        scope.launch {
            val r = engine.account("resend", JSONObject().put("email", email))
            setBusy(false)
            if (r.ok) {
                resendAt = System.currentTimeMillis() + (r.json?.optInt("resend_after_seconds", 60) ?: 60) * 1000L
                error.text = ""; info.text = "A new code was sent to $email."
            } else {
                if (r.code == 429 && r.retryAfter > 0) resendAt = System.currentTimeMillis() + r.retryAfter * 1000L
                error.text = r.message
            }
        }
    }
}
