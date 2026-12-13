package app.signage.player

import kotlin.math.roundToLong

/** One kept part of a video, in milliseconds of its source file. uuid is null for the item's own file. */
data class Clip(val startMs: Long, val endMs: Long, val speed: Float, val uuid: String?)

/** The extra audio track of a box (manifest zones[i].audio). */
data class ZoneAudio(val uuid: String, val offsetMs: Long, val volume: Int, val loop: Boolean, val muteVideo: Boolean)

/**
 * Pure maths of the video and audio edits, as in docs/PLAYER_MEDIA_EDITS.md (same vectors as the web editor's clip-math).
 * Nothing here touches Android, so it is covered by plain unit tests.
 */
object MediaEdit {
    const val SPEED_MIN = 0.25f
    const val SPEED_MAX = 4f
    const val MIN_CLIP_MS = 100L

    /** Speed kept between 0.25 and 4; a missing or broken value means 1. */
    fun speedOf(s: Float): Float = if (s.isNaN() || s <= 0f) (if (s.isNaN()) 1f else SPEED_MIN) else s.coerceIn(SPEED_MIN, SPEED_MAX)

    /** Milliseconds a clip takes when played. */
    fun clipPlayMs(c: Clip): Long = ((c.endMs - c.startMs) / speedOf(c.speed)).roundToLong().coerceAtLeast(0)

    fun totalPlayMs(clips: List<Clip>): Long = clips.sumOf { clipPlayMs(it) }

    /** Milliseconds of the edited timeline before clip index. */
    fun prefixMs(clips: List<Clip>, index: Int): Long = clips.take(index).sumOf { clipPlayMs(it) }

    /**
     * Clamp each clip's end to the real length of its source (lengthOf gives milliseconds, or null when unknown) and drop clips
     * that are then shorter than 100 ms. An empty result means: play the whole file.
     */
    fun clamp(clips: List<Clip>, lengthOf: (Clip) -> Long?): List<Clip> = clips.mapNotNull { c ->
        val len = lengthOf(c)
        val end = if (len != null && len > 0) minOf(c.endMs, len) else c.endMs
        val start = c.startMs.coerceAtLeast(0)
        if (end - start < MIN_CLIP_MS) null else c.copy(startMs = start, endMs = end, speed = speedOf(c.speed))
    }

    /** Where position posMs of the edited timeline falls: the clip index and the offset in that clip's own timeline (source milliseconds from its start). Null past the end. */
    fun locate(clips: List<Clip>, posMs: Long): Pair<Int, Long>? {
        var t = 0L
        for ((i, c) in clips.withIndex()) {
            val len = clipPlayMs(c)
            if (posMs < t + len || (i == clips.lastIndex && posMs <= t + len)) {
                val rel = ((posMs - t) * speedOf(c.speed)).roundToLong().coerceIn(0, c.endMs - c.startMs)
                return i to rel
            }
            t += len
        }
        return null
    }

    /** Linear fade gain 0..1 at position posMs of an item lenMs long. */
    fun fadeGain(posMs: Long, lenMs: Long, fadeInMs: Long, fadeOutMs: Long): Float {
        var g = 1f
        if (fadeInMs > 0 && posMs < fadeInMs) g = minOf(g, posMs.toFloat() / fadeInMs)
        if (fadeOutMs > 0 && posMs > lenMs - fadeOutMs) g = minOf(g, (lenMs - posMs).toFloat() / fadeOutMs)
        return g.coerceIn(0f, 1f)
    }

    /**
     * Sound level of an item, 0..1, in the order of the contract: muted, then the box audio's muteVideo (video items only),
     * otherwise volume / 100. The fade gain multiplies it.
     */
    fun itemVolume(muted: Boolean, volume: Int, isVideo: Boolean, boxMuteVideo: Boolean, fade: Float): Float {
        if (muted) return 0f
        if (isVideo && boxMuteVideo) return 0f
        return volume.coerceIn(0, 100) / 100f * fade.coerceIn(0f, 1f)
    }
}
