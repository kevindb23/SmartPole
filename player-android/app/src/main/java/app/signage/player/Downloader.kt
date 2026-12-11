package app.signage.player

import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.withContext
import java.io.File
import java.io.FileOutputStream
import java.io.IOException
import java.security.MessageDigest
import java.util.zip.ZipInputStream
import kotlin.coroutines.coroutineContext

class MediaGone(uuid: String) : IOException("media $uuid is no longer available")
class HashMismatch(uuid: String) : IOException("checksum mismatch for $uuid")

/**
 * Files live in app storage under their extensionless UUID name, next to a .nomedia file so gallery apps ignore them.
 * Downloads go to <uuid>.part, resume with Range/If-Range, and are verified (size + sha256) before the rename.
 */
class Downloader(private val store: Store, private val api: Api) {

    private fun dir(): File {
        store.mediaDir.mkdirs()
        File(store.mediaDir, ".nomedia").let { if (!it.exists()) it.createNewFile() }
        return store.mediaDir
    }

    fun has(spec: FileSpec): Boolean = File(store.mediaDir, spec.uuid).let { it.isFile && it.length() == spec.size }

    fun file(uuid: String): File? = File(store.mediaDir, uuid).takeIf { it.isFile }

    /** Sequential download of everything missing. onProgress(bytesDoneOfMissing, totalBytesOfMissing). */
    suspend fun ensure(files: List<FileSpec>, onProgress: (Long, Long) -> Unit) = withContext(Dispatchers.IO) {
        val d = dir()
        val missing = files.filter { !has(it) }
        val total = missing.sumOf { it.size }
        var base = 0L
        onProgress(0, total)
        for (spec in missing) {
            var attempt = 0
            while (true) {
                try {
                    download(d, spec) { onProgress(base + it, total) }
                    break
                } catch (e: HashMismatch) {
                    if (++attempt >= 3) throw e
                }
            }
            base += spec.size
            onProgress(base, total)
        }
    }

    private suspend fun download(d: File, spec: FileSpec, onBytes: (Long) -> Unit) {
        val dest = File(d, spec.uuid)
        val part = File(d, spec.uuid + ".part")
        var restarted = false
        while (true) {
            var offset = if (part.exists()) part.length() else 0L
            if (offset > spec.size) { part.delete(); offset = 0 }
            if (offset < spec.size) {
                val c = api.openMedia(spec.uuid, offset, spec.sha256)
                try {
                    var append = true
                    when (val code = c.responseCode) {
                        206 -> {}
                        200 -> { offset = 0; append = false }   // range ignored or file changed: restart
                        404 -> throw MediaGone(spec.uuid)
                        416 -> {
                            part.delete()
                            if (restarted) throw IOException("range rejected twice for ${spec.uuid}")
                            restarted = true
                            continue
                        }
                        else -> throw ApiException(code, "media http $code")
                    }
                    var done = offset
                    var lastReport = 0L
                    c.inputStream.use { input ->
                        FileOutputStream(part, append).use { out ->
                            val buf = ByteArray(64 * 1024)
                            while (true) {
                                coroutineContext.ensureActive()
                                val n = input.read(buf)
                                if (n < 0) break
                                out.write(buf, 0, n)
                                done += n
                                val now = System.currentTimeMillis()
                                if (now - lastReport > 500) { lastReport = now; onBytes(done) }
                            }
                        }
                    }
                } finally {
                    c.disconnect()
                }
            }
            if (part.length() != spec.size || (spec.sha256 != null && sha256(part) != spec.sha256)) {
                part.delete()
                throw HashMismatch(spec.uuid)
            }
            dest.delete()
            if (!part.renameTo(dest)) throw IOException("cannot move ${spec.uuid} into place")
            onBytes(spec.size)
            return
        }
    }

    private fun sha256(f: File): String {
        val md = MessageDigest.getInstance("SHA-256")
        f.inputStream().use { i ->
            val buf = ByteArray(64 * 1024)
            while (true) { val n = i.read(buf); if (n < 0) break; md.update(buf, 0, n) }
        }
        return md.digest().joinToString("") { "%02x".format(it) }
    }

    /** web tracks are zips: unpack once into web/<uuid>/ (entries cannot escape that folder). */
    fun unpackWeb(uuid: String) {
        val src = File(store.mediaDir, uuid)
        val out = File(store.webDir, uuid)
        if (File(out, ".ok").exists()) return
        out.deleteRecursively()
        out.mkdirs()
        val root = out.canonicalPath + File.separator
        var budget = 500L * 1024 * 1024
        ZipInputStream(src.inputStream().buffered()).use { z ->
            var e = z.nextEntry
            while (e != null) {
                val f = File(out, e.name)
                if (!f.canonicalPath.startsWith(root)) throw IOException("unsafe zip entry")
                if (e.isDirectory) f.mkdirs() else {
                    f.parentFile?.mkdirs()
                    f.outputStream().use { o ->
                        val buf = ByteArray(32 * 1024)
                        while (true) {
                            val n = z.read(buf); if (n < 0) break
                            budget -= n
                            if (budget < 0) throw IOException("zip too large")
                            o.write(buf, 0, n)
                        }
                    }
                }
                e = z.nextEntry
            }
        }
        File(out, ".ok").writeText("1")
    }

    fun cleanup(keep: Set<String>) {
        store.mediaDir.listFiles()?.forEach {
            if (it.name == ".nomedia") return@forEach
            if (it.name.removeSuffix(".part") !in keep) it.delete()
        }
        store.webDir.listFiles()?.forEach { if (it.name !in keep) it.deleteRecursively() }
    }

    fun wipe(includeMedia: Boolean) {
        store.webDir.deleteRecursively()
        if (includeMedia) store.mediaDir.listFiles()?.forEach { if (it.name != ".nomedia") it.delete() }
    }
}
