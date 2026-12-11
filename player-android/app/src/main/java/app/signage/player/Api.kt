package app.signage.player

import org.json.JSONObject
import java.io.ByteArrayOutputStream
import java.net.HttpURLConnection
import java.net.URL

class ApiException(val code: Int, message: String, val retryAfter: Int = 0) : Exception(message)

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

    /**
     * Caller must disconnect. The media URL is always built from the configured server, never from the manifest host.
     * The server may answer 302 to a presigned storage URL on another host (direct-to-storage deployments). That ONE redirect
     * is followed by hand: Range is kept, the Authorization header is NOT sent to the other host, and If-Range is dropped
     * (the storage ETag is not the manifest sha256). A downgrade from https to http is refused.
     */
    fun openMedia(uuid: String, offset: Long, etag: String?): HttpURLConnection {
        val first = URL(store.baseUrl + "/api/device/media/" + uuid)
        val c = first.openConnection() as HttpURLConnection
        c.connectTimeout = 15000
        c.readTimeout = 30000
        c.instanceFollowRedirects = false
        c.setRequestProperty("Authorization", "Bearer ${store.token}")
        if (offset > 0) {
            c.setRequestProperty("Range", "bytes=$offset-")
            if (etag != null) c.setRequestProperty("If-Range", "\"$etag\"")
        }
        val code = c.responseCode
        if (code != 301 && code != 302 && code != 303 && code != 307 && code != 308) return c
        val loc = c.getHeaderField("Location")
        c.disconnect()
        if (loc.isNullOrBlank()) throw ApiException(code, "redirect without Location")
        val target = URL(first, loc)
        if (target.protocol != "https" && target.protocol != first.protocol) throw ApiException(code, "redirect to insecure URL refused")
        if (target.protocol != "http" && target.protocol != "https") throw ApiException(code, "redirect to unsupported URL refused")
        val c2 = target.openConnection() as HttpURLConnection
        c2.connectTimeout = 15000
        c2.readTimeout = 30000
        c2.instanceFollowRedirects = false
        if (offset > 0) c2.setRequestProperty("Range", "bytes=$offset-")
        return c2
    }

    private fun read(c: HttpURLConnection): JSONObject {
        val code = c.responseCode
        val stream = if (code >= 400) c.errorStream else c.inputStream
        val text = stream?.bufferedReader()?.use { it.readText() } ?: ""
        if (code in 300..399) throw ApiException(code, "redirect not followed (use the exact server URL, https if the server forces it)")
        if (code >= 400) {
            val msg = try {
                JSONObject(text).let { it.optString("message", "").ifEmpty { it.optString("error", "http $code") } }
            } catch (e: Exception) { "http $code" }
            throw ApiException(code, msg, c.getHeaderField("Retry-After")?.toIntOrNull() ?: 0)
        }
        return if (text.isBlank()) JSONObject() else JSONObject(text)
    }
}
