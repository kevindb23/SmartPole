package app.signage.player

import org.json.JSONObject
import java.io.ByteArrayOutputStream
import java.net.HttpURLConnection
import java.net.URL

class ApiException(val code: Int, message: String, val retryAfter: Int = 0, val body: JSONObject? = null) : Exception(message)

/** Plain HttpURLConnection client for /api/device. Redirects are never followed (token must not leave the host). */
class Api(private val store: Store) {

    private fun open(method: String, path: String, auth: Boolean): HttpURLConnection {
        val c = URL(store.baseUrl + "/api/device" + path).openConnection() as HttpURLConnection
        c.requestMethod = method
        c.connectTimeout = 15000
        c.readTimeout = 30000
        c.instanceFollowRedirects = false
        c.setRequestProperty("Accept", "application/json")
        if (auth) store.token?.let { c.setRequestProperty("Authorization", "Bearer $it") }
        return c
    }

    fun json(method: String, path: String, body: JSONObject? = null, auth: Boolean = true): JSONObject {
        val c = open(method, path, auth)
        try {
            if (body != null) {
                c.doOutput = true
                c.setRequestProperty("Content-Type", "application/json")
                c.outputStream.use { it.write(body.toString().toByteArray()) }
            }
            return read(c)
        } finally {
            c.disconnect()
        }
    }

    /** multipart/form-data ack with an optional file (screenshot / log). */
    fun multipart(path: String, fields: Map<String, String>, fileName: String, mime: String, data: ByteArray): JSONObject {
        val boundary = "----signage" + System.nanoTime()
        val c = open("POST", path, true)
        try {
            c.doOutput = true
            c.setRequestProperty("Content-Type", "multipart/form-data; boundary=$boundary")
            val out = ByteArrayOutputStream()
            fun w(s: String) = out.write(s.toByteArray())
            for ((k, v) in fields) {
                w("--$boundary\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n")
            }
            w("--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$fileName\"\r\nContent-Type: $mime\r\n\r\n")
            out.write(data)
            w("\r\n--$boundary--\r\n")
            c.setFixedLengthStreamingMode(out.size())
            c.outputStream.use { it.write(out.toByteArray()) }
            return read(c)
        } finally {
            c.disconnect()
        }
    }

    /** Caller must disconnect. The media URL is always built from the configured server, never from the manifest host. */
    fun openMedia(uuid: String, offset: Long, etag: String): HttpURLConnection {
        val c = URL(store.baseUrl + "/api/device/media/" + uuid).openConnection() as HttpURLConnection
        c.connectTimeout = 15000
        c.readTimeout = 30000
        c.instanceFollowRedirects = false
        c.setRequestProperty("Authorization", "Bearer ${store.token}")
        if (offset > 0) {
            c.setRequestProperty("Range", "bytes=$offset-")
            c.setRequestProperty("If-Range", "\"$etag\"")
        }
        return c
    }

    private fun read(c: HttpURLConnection): JSONObject {
        val code = c.responseCode
        val stream = if (code >= 400) c.errorStream else c.inputStream
        val text = stream?.bufferedReader()?.use { it.readText() } ?: ""
        if (code in 300..399) throw ApiException(code, "redirect not followed (use the exact server URL, https if the server forces it)")
        if (code >= 400) {
            val parsed = try { JSONObject(text) } catch (e: Exception) { null }
            val msg = parsed?.let { it.optString("message", "").ifEmpty { it.optString("error", "http $code") } } ?: "http $code"
            throw ApiException(code, msg, c.getHeaderField("Retry-After")?.toIntOrNull() ?: 0, parsed)
        }
        return if (text.isBlank()) JSONObject() else JSONObject(text)
    }
}
