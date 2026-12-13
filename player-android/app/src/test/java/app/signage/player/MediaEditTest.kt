package app.signage.player

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class MediaEditTest {
    private val two = listOf(Clip(0, 4000, 1f, null), Clip(4000, 8000, 2f, null))

    @Test fun editedDuration() {
        assertEquals(6000L, MediaEdit.totalPlayMs(two))
        val other = listOf(Clip(0, 3000, 1f, null), Clip(5000, 9000, 0.5f, "x"))
        assertEquals(11000L, MediaEdit.totalPlayMs(other))
        assertEquals(4000L, MediaEdit.totalPlayMs(listOf(Clip(0, 1000, 0.01f, null))) )
    }

    @Test fun timelineToSource() {
        // position 1 s -> source 1 s; 4 s -> clip 2 at source 4 s; 5 s -> source 6 s; 6 s is the end
        assertEquals(0 to 1000L, MediaEdit.locate(two, 1000)!!)
        assertEquals(1 to 0L, MediaEdit.locate(two, 4000)!!)
        assertEquals(1 to 2000L, MediaEdit.locate(two, 5000)!!)
        assertNull(MediaEdit.locate(two, 7000))
    }

    @Test fun fades() {
        assertEquals(0f, MediaEdit.fadeGain(0, 10000, 2000, 2000), 1e-6f)
        assertEquals(0.5f, MediaEdit.fadeGain(1000, 10000, 2000, 2000), 1e-6f)
        assertEquals(1f, MediaEdit.fadeGain(5000, 10000, 2000, 2000), 1e-6f)
        assertEquals(0.5f, MediaEdit.fadeGain(9000, 10000, 2000, 2000), 1e-6f)
        assertEquals(0f, MediaEdit.fadeGain(10000, 10000, 2000, 2000), 1e-6f)
    }

    @Test fun soundOrder() {
        assertEquals(0f, MediaEdit.itemVolume(true, 100, true, false, 1f), 1e-6f)
        assertEquals(0f, MediaEdit.itemVolume(false, 100, true, true, 1f), 1e-6f)
        assertEquals(1f, MediaEdit.itemVolume(false, 100, false, true, 1f), 1e-6f)
        assertEquals(0.4f, MediaEdit.itemVolume(false, 40, true, false, 1f), 1e-6f)
    }
}
