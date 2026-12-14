package app.signage.player

import android.content.Context
import org.json.JSONArray
import org.json.JSONObject
import java.io.File

/** All persisted state. Private app storage only; backups are disabled in the manifest. */
class Store(ctx: Context) {
    private val sp = ctx.getSharedPreferences("player", Context.MODE_PRIVATE)

    val mediaDir = File(ctx.filesDir, "media")
    val webDir = File(ctx.filesDir, "web")
    val manifestFile = File(ctx.filesDir, "manifest.json")

    /** Fixed at build time (-PserverUrl). There is no user-facing setting for it. */
    val baseUrl: String get() = BuildConfig.DEFAULT_SERVER_URL.trimEnd('/')
    var token: String?
        get() = sp.getString("token", null)
        set(v) = sp.edit().putString("token", v).apply()
    var duid: String?
        get() = sp.getString("duid", null)
        set(v) = sp.edit().putString("duid", v).apply()
    var expiresAt: String?
        get() = sp.getString("expires", null)
        set(v) = sp.edit().putString("expires", v).apply()
    var activated: Boolean
        get() = sp.getBoolean("activated", false)
        set(v) = sp.edit().putBoolean("activated", v).apply()
    var deviceName: String?
        get() = sp.getString("name", null)
        set(v) = sp.edit().putString("name", v).apply()
    var pollSeconds: Int
        get() = sp.getInt("poll", 4)
        set(v) = sp.edit().putInt("poll", v.coerceIn(2, 600)).apply()
    var appliedVersion: String?
        get() = sp.getString("applied_version", null)
        set(v) = sp.edit().putString("applied_version", v).apply()
    var appliedRevision: Int
        get() = sp.getInt("applied_revision", 0)
        set(v) = sp.edit().putInt("applied_revision", v).apply()
    var lastCrash: Long
        get() = sp.getLong("last_crash", 0)
        set(v) = sp.edit().putLong("last_crash", v).apply()
    var settings: DeviceSettings
        get() = try { DeviceSettings.from(JSONObject(sp.getString("settings", "{}")!!)) } catch (e: Exception) { DeviceSettings() }
        set(v) = sp.edit().putString("settings", v.toJson()).apply()

    // Tasks and commands are returned by the server only once, so they are kept until acked.
    @Synchronized fun pendingTasks(): List<Int> = ids("tasks")
    @Synchronized fun addTask(id: Int) { val l = ids("tasks"); if (id !in l) save("tasks", l + id) }
    @Synchronized fun removeTask(id: Int) = save("tasks", ids("tasks") - id)

    @Synchronized
    fun pendingCommands(): List<Command> {
        val a = try { JSONArray(sp.getString("commands", "[]")) } catch (e: Exception) { JSONArray() }
        return (0 until a.length()).map { a.getJSONObject(it).let { o -> Command(o.getInt("id"), o.getString("type"), o.optString("payload").ifEmpty { null }) } }
    }

    @Synchronized
    fun addCommand(id: Int, type: String, payload: String?) {
        val l = pendingCommands()
        if (l.none { it.id == id }) saveCommands(l + Command(id, type, payload))
    }

    @Synchronized fun removeCommand(id: Int) = saveCommands(pendingCommands().filter { it.id != id })

    private fun saveCommands(l: List<Command>) {
        val a = JSONArray()
        l.forEach { c -> a.put(JSONObject().put("id", c.id).put("type", c.type).apply { c.payload?.let { put("payload", it) } }) }
        sp.edit().putString("commands", a.toString()).apply()
    }

    private fun ids(k: String): List<Int> {
        val a = try { JSONArray(sp.getString(k, "[]")) } catch (e: Exception) { JSONArray() }
        return (0 until a.length()).map { a.getInt(it) }
    }

    private fun save(k: String, l: List<Int>) = sp.edit().putString(k, JSONArray(l).toString()).apply()

    /** Forget the registration and any applied content (device removed on the server, or server changed). */
    fun clearPairing() {
        token = null; duid = null; expiresAt = null; activated = false; deviceName = null
        appliedVersion = null; appliedRevision = 0
        sp.edit().remove("tasks").remove("commands").apply()
        manifestFile.delete()
    }
}

/** A command from the server. payload is the text for "message". */
data class Command(val id: Int, val type: String, val payload: String?)
