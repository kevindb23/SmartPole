package app.signage.player

import android.app.Application
import android.os.Build
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineExceptionHandler
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancelAndJoin
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeoutOrNull
import org.json.JSONObject
import java.net.NetworkInterface
import kotlin.math.min
import kotlin.random.Random

enum class Mode { SETUP, PAIRING, PLAYER }

class AccountResult(val ok: Boolean, val json: JSONObject?, val code: Int, val message: String, val error: String?, val retryAfter: Int)

data class Ui(val mode: Mode, val duid: String? = null, val deviceName: String? = null, val message: String? = null)

/**
 * The player brain, independent of any activity: register -> pairing poll -> heartbeat loop,
 * manifest sync with resumable downloads, server commands. Keeps the last applied content playing offline.
 */
/** Seconds between snapshots of the player's own view. */
private const val SNAPSHOT_SECONDS = 60L

class Engine(private val app: Application) {
    val store = Store(app)
    private val api = Api(store)
    private val dl = Downloader(store, api)
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Default + CoroutineExceptionHandler { _, e -> Dbg.log("background error: $e") })

    val ui = MutableStateFlow(Ui(Mode.SETUP))
    val manifest = MutableStateFlow<Manifest?>(null)
    val settings = MutableStateFlow(DeviceSettings())

    /** Set by the activity. */
    @Volatile var nowPlaying: String? = null
    @Volatile var scheduleActive = true
    /** Captures the player's own view, scaled to at most maxWidth and JPEG quality. Set by the activity. */
    @Volatile var screenshot: (suspend (Int, Int) -> ByteArray?)? = null
    /** Shows a message full screen on the TV. Set by the activity; called on any thread. */
    @Volatile var showMessage: ((String) -> Unit)? = null

    @Volatile private var downloading = false
    @Volatile private var downloadPercent = 100
    @Volatile private var lastError: String? = null
    @Volatile private var forceSync = false
    @Volatile private var resync = false
    @Volatile private var nextSyncAt = 0L
    private var syncJob: Job? = null
    private val running = HashSet<Int>()
    private val wake = Channel<Unit>(Channel.CONFLATED)
    private var started = false

    @Synchronized
    fun start() {
        if (started) return
        started = true
        settings.value = store.settings
        if (store.manifestFile.exists()) {
            try { manifest.value = Manifest.parse(JSONObject(store.manifestFile.readText())) } catch (e: Exception) { Dbg.log("saved manifest unreadable: ${e.message}") }
        }
        ui.value = when {
            store.baseUrl.isBlank() -> Ui(Mode.SETUP)
            store.activated -> Ui(Mode.PLAYER, deviceName = store.deviceName)
            else -> Ui(Mode.PAIRING, duid = store.duid)
        }
        scope.launch { mainLoop() }
        scope.launch { snapshotLoop() }
    }

    /** A small snapshot of the player's own view, about once a minute while the device is paired. */
    private suspend fun snapshotLoop() {
        delay(20_000)
        while (true) {
            try {
                if (store.activated && store.token != null) {
                    val jpeg = screenshot?.invoke(960, 55)
                    if (jpeg != null) api.multipart("/snapshot", emptyMap(), "snapshot.jpg", "image/jpeg", jpeg)
                }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                Dbg.log("snapshot not sent: ${e.message}")
            }
            delay(SNAPSHOT_SECONDS * 1000L)
        }
    }


    fun pollNow() { wake.trySend(Unit) }

    /** In-app account calls (account endpoints under /api/device). The password is sent once and never stored. */
    suspend fun account(path: String, body: JSONObject): AccountResult = kotlinx.coroutines.withContext(Dispatchers.IO) {
        try {
            if (store.token == null) register()
            AccountResult(true, api.json("POST", "/account/$path", body), 0, "", null, 0)
        } catch (e: ApiException) {
            val err = e.body
            val fieldMsg = err?.optJSONObject("errors")?.let { o -> o.keys().asSequence().firstNotNullOfOrNull { k -> o.optJSONArray(k)?.optString(0) } }
            val code = err?.optString("error")?.ifEmpty { null }
            val friendly = when (code) {
                "invalid_code" -> "That code is not correct."
                "code_expired" -> "That code has expired. Press Resend code."
                "too_many_attempts" -> if (e.code == 423) "Too many wrong codes. Press Resend code for a new one." else "Too many attempts. Wait a few minutes and try again."
                "too_many_requests" -> "Please wait before asking again."
                "email_not_verified" -> "Your email is not confirmed yet."
                else -> null
            }
            AccountResult(false, err, e.code, fieldMsg ?: friendly ?: e.message ?: "Request failed", code, e.retryAfter)
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            AccountResult(false, null, 0, "No internet connection. Check the network and try again.", null, 0)
        }
    }

    fun resetDevice() {
        scope.launch {
            syncJob?.cancelAndJoin()
            wipeAll()
            wake.trySend(Unit)
        }
    }

    private fun wipeAll() {
        store.clearPairing()
        dl.wipe(true)
        manifest.value = null
        nowPlaying = null
        lastError = null
        ui.value = if (store.baseUrl.isBlank()) Ui(Mode.SETUP) else Ui(Mode.PAIRING)
    }

    // ---------------------------------------------------------------- main loop

    private fun backoff(n: Int): Long {
        val base = min(60_000L, 2000L shl min(n - 1, 5))
        return base + Random.nextLong(base / 4 + 1)
    }

    private suspend fun mainLoop() {
        var failures = 0
        while (true) {
            var waitMs = 1000L
            try {
                if (store.baseUrl.isBlank()) {
                    ui.value = Ui(Mode.SETUP)
                } else {
                    if (store.token == null) register()
                    if (!store.activated) pairStep() else heartbeatStep()
                    failures = 0
                    waitMs = store.pollSeconds * 1000L
                }
            } catch (e: CancellationException) {
                throw e
            } catch (e: ApiException) {
                when (e.code) {
                    401 -> { Dbg.log("token rejected, starting over"); syncJob?.cancelAndJoin(); wipeAll(); waitMs = 500 }
                    409 -> { store.activated = false; ui.value = Ui(Mode.PAIRING, duid = store.duid); waitMs = 1000 }
                    429 -> waitMs = maxOf(e.retryAfter, 5) * 1000L
                    else -> { failures++; waitMs = backoff(failures); netProblem("server error ${e.code}") }
                }
            } catch (e: Exception) {
                failures++
                waitMs = backoff(failures)
                netProblem(e.message ?: e.javaClass.simpleName)
            }
            withTimeoutOrNull(waitMs) { wake.receive() }
        }
    }

    private fun netProblem(msg: String) {
        Dbg.log("network: $msg")
        if (ui.value.mode == Mode.PAIRING) ui.value = ui.value.copy(message = "No internet connection. Retrying...")
    }

    private fun register() {
        val r = api.json(
            "POST", "/register",
            JSONObject().put("app_version", BuildConfig.VERSION_NAME).put("android_version", Build.VERSION.RELEASE), auth = false,
        )
        store.token = r.getString("token")
        store.duid = r.str("duid")
        store.expiresAt = r.str("expires_at")
        store.pollSeconds = r.optInt("poll_seconds", 4)
        store.activated = false
        ui.value = Ui(Mode.PAIRING, duid = store.duid)
        Dbg.log("registered, code ${store.duid}")
    }

    private fun pairStep() {
        val r = api.json("GET", "/status")
        store.pollSeconds = r.optInt("poll_seconds", 4)
        if (r.optBoolean("activated")) {
            store.activated = true
            store.deviceName = r.str("name")
            store.pollSeconds = r.optInt("poll_seconds", 30)
            ui.value = Ui(Mode.PLAYER, deviceName = store.deviceName)
            Dbg.log("activated as ${store.deviceName}")
        } else {
            r.str("duid")?.let { store.duid = it }
            ui.value = Ui(Mode.PAIRING, duid = store.duid)   // always show the latest code
        }
    }

    private fun currentState(): String {
        val m = manifest.value
        return when {
            downloading -> "downloading"
            lastError != null -> "error"
            m == null || !m.isPlay -> "idle"
            !scheduleActive -> "waiting_to_play"
            nowPlaying != null -> "playing"
            else -> "ready_to_play"
        }
    }

    private fun localIp(): String? = try {
        NetworkInterface.getNetworkInterfaces().toList().filter { it.isUp && !it.isLoopback }
            .flatMap { it.inetAddresses.toList() }
            .firstOrNull { it.isSiteLocalAddress && it.address.size == 4 }?.hostAddress
    } catch (e: Exception) { null }

    private suspend fun heartbeatStep() {
        val body = JSONObject()
            .put("app_version", BuildConfig.VERSION_NAME)
            .put("android_version", Build.VERSION.RELEASE)
            .put("state", currentState())
            .put("download_percent", downloadPercent)
            .put("storage_free_bytes", app.filesDir.usableSpace)
            .put("applied_version", store.appliedRevision)
        nowPlaying?.let { body.put("now_playing", it.take(120)) }
        localIp()?.let { body.put("ip", it) }
        val r = api.json("POST", "/heartbeat", body)

        store.pollSeconds = r.optInt("poll_seconds", 30)
        r.optJSONObject("settings")?.let {
            val s = DeviceSettings.from(it)
            if (s != settings.value) { store.settings = s; settings.value = s }
        }
        r.optJSONArray("tasks")?.let { a -> for (i in 0 until a.length()) store.addTask(a.getJSONObject(i).getInt("id")) }
        r.optJSONArray("commands")?.let { a ->
            for (i in 0 until a.length()) a.getJSONObject(i).let { store.addCommand(it.getInt("id"), it.optString("type"), it.optString("payload").ifEmpty { null }) }
        }
        runCommands()
        val mv = r.str("manifest_version")
        if (store.pendingTasks().isNotEmpty() || forceSync || (mv != null && mv != store.appliedVersion)) requestSync()
    }

    // ---------------------------------------------------------------- sync

    private fun requestSync() {
        if (syncJob?.isActive == true) { resync = true; return }
        if (!forceSync && store.pendingTasks().isEmpty() && System.currentTimeMillis() < nextSyncAt) return
        syncJob = scope.launch { runSync() }
    }

    private suspend fun runSync() {
        forceSync = false
        var attempt = 0
        try {
            while (true) {
                try {
                    val rawJson = api.json("GET", "/manifest")
                    val m = Manifest.parse(rawJson)
                    if (m.isPlay) {
                        downloading = m.files.any { !dl.has(it) }
                        dl.ensure(m.files) { done, total -> downloadPercent = if (total == 0L) 100 else (done * 100 / total).toInt() }
                        m.zones.flatMap { it.loop + it.ads }.flatMap { it.tracks }
                            .filter { it.source == "file" && it.type == "web" && it.uuid != null }
                            .forEach { dl.unpackWeb(it.uuid!!) }
                    }
                    apply(m, rawJson.toString())
                    downloading = false
                    downloadPercent = 100
                    lastError = null
                    nextSyncAt = 0
                    ackTasks("successful", null)
                    Dbg.log("applied revision ${m.revision} (${m.action})")
                    break
                } catch (e: CancellationException) {
                    throw e
                } catch (e: Exception) {
                    if (e is ApiException && e.code == 401) { Dbg.log("token rejected during sync"); wipeAll(); return }
                    attempt++
                    Dbg.log("sync attempt $attempt failed: ${e.message}")
                    if (attempt >= 3) {
                        lastError = e.message?.take(200) ?: "sync failed"
                        downloading = false
                        nextSyncAt = System.currentTimeMillis() + 60_000
                        ackTasks("failed", lastError)
                        return
                    }
                    delay(backoff(attempt))
                }
            }
        } finally {
            downloading = false
            if (resync) { resync = false; requestSync() }
        }
    }

    private fun apply(m: Manifest, raw: String) {
        val tmp = java.io.File(store.manifestFile.path + ".tmp")
        tmp.writeText(raw)
        tmp.renameTo(store.manifestFile)
        store.appliedVersion = m.version
        store.appliedRevision = m.revision
        manifest.value = m
        dl.cleanup(m.files.map { it.uuid }.toSet())
    }

    private fun ackTasks(status: String, message: String?) {
        for (id in store.pendingTasks()) {
            try {
                val b = JSONObject().put("status", status)
                if (message != null) b.put("message", message.take(250))
                api.json("POST", "/tasks/$id/ack", b)
                store.removeTask(id)
            } catch (e: ApiException) {
                if (e.code == 404) store.removeTask(id)
                else if (e.code == 401) return
            } catch (e: Exception) {
                // keep it, retried on the next successful heartbeat sync
            }
        }
    }

    // ---------------------------------------------------------------- commands

    private fun runCommands() {
        for (c in store.pendingCommands()) {
            val fresh = synchronized(running) { running.add(c.id) }
            if (fresh) scope.launch { exec(c.id, c.type, c.payload) }
        }
    }

    private suspend fun exec(id: Int, type: String, payload: String?) {
        var status = "successful"
        var result: String? = null
        var file: ByteArray? = null
        var mime = ""
        var fname = ""
        try {
            when (type) {
                "screenshot" -> {
                    val b = screenshot?.invoke(1280, 80)
                    if (b == null) { status = "failed"; result = "display not available" }
                    else { file = b; mime = "image/jpeg"; fname = "screenshot.jpg" }
                }
                "log" -> { file = Dbg.dump().toByteArray(); mime = "text/plain"; fname = "player.log" }
                "message" -> {
                    val text = payload?.trim()?.take(200)
                    val show = showMessage
                    if (text.isNullOrEmpty()) { status = "failed"; result = "empty message" }
                    else if (show == null) { status = "failed"; result = "display not available" }
                    else show(text)
                }
                "refresh" -> forceSync = true
                "reset_broadcast" -> { syncJob?.cancelAndJoin(); resetApplied(false); forceSync = true }
                "clear_cache" -> { syncJob?.cancelAndJoin(); resetApplied(true); forceSync = true }
                "restart" -> {}
                else -> { status = "failed"; result = "unsupported command $type" }
            }
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            status = "failed"; result = e.message?.take(500)
        }
        var acked = false
        for (i in 1..3) {
            try {
                if (file != null && (status == "successful")) {
                    api.multipart("/commands/$id/ack", mapOf("status" to status), fname, mime, file)
                } else {
                    val b = JSONObject().put("status", status)
                    if (result != null) b.put("result", result)
                    api.json("POST", "/commands/$id/ack", b)
                }
                acked = true; break
            } catch (e: ApiException) {
                if (e.code != 429 && e.code < 500) { Dbg.log("command $id ack refused: ${e.code} ${e.message}"); acked = true; break }   // 404 etc.: nothing more to do
            } catch (e: Exception) { /* retry */ }
            delay(2000)
        }
        if (acked) store.removeCommand(id)
        synchronized(running) { running.remove(id) }
        if (type == "restart") { Dbg.log("restart command"); delay(500); restartApp(app) }
        if (forceSync) requestSync()
    }

    private fun resetApplied(includeMedia: Boolean) {
        store.appliedVersion = null
        store.appliedRevision = 0
        store.manifestFile.delete()
        dl.wipe(includeMedia)
        manifest.value = null
        nowPlaying = null
    }
}
