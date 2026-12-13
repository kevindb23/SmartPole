package app.signage.player

import org.junit.Assert.assertEquals
import org.junit.Test

class LayoutMathTest {
    private val d = 0.01f

    @Test fun none_stretchesCanvas() {
        val t = LayoutMath.transform(1920f, 1080f, 960f, 540f, null, "none")
        assertEquals(0.5f, t.sx, d); assertEquals(0.5f, t.sy, d); assertEquals(0f, t.tx, d); assertEquals(0f, t.ty, d)
    }

    @Test fun fit_portrait() {
        val t = LayoutMath.transform(1920f, 1080f, 480f, 800f, floatArrayOf(30f, 30f, 40f, 40f), "fit")
        assertEquals(0.625f, t.sx, 0.001f)
        val e = LayoutMath.edges(floatArrayOf(30f, 30f, 40f, 40f), 1920f, 1080f, t, true)
        assertEquals(0, e[0]); assertEquals(265, e[1]); assertEquals(480, e[2] - e[0]); assertEquals(270, e[3] - e[1])
    }

    @Test fun center_portrait() {
        val t = LayoutMath.transform(1920f, 1080f, 480f, 800f, floatArrayOf(30f, 30f, 40f, 40f), "center")
        assertEquals(0.7407f, t.sx, 0.001f)
        val e = LayoutMath.edges(floatArrayOf(30f, 30f, 40f, 40f), 1920f, 1080f, t, true)
        assertEquals(240f, (e[0] + e[2]) / 2f, 1f); assertEquals(400f, (e[1] + e[3]) / 2f, 1f)
    }

    @Test fun sameAspect_center() {
        val t = LayoutMath.transform(1920f, 1080f, 1280f, 720f, floatArrayOf(30f, 30f, 40f, 40f), "center")
        assertEquals(0.6667f, t.sx, 0.001f); assertEquals(0f, t.tx, 0.5f); assertEquals(0f, t.ty, 0.5f)
    }

    @Test fun offCentreZone_fit() {
        val t = LayoutMath.transform(1000f, 1000f, 300f, 200f, floatArrayOf(0f, 0f, 20f, 20f), "fit")
        assertEquals(1.0f, t.sx, 0.001f)
        val e = LayoutMath.edges(floatArrayOf(0f, 0f, 20f, 20f), 1000f, 1000f, t, true)
        assertEquals(150f, (e[0] + e[2]) / 2f, 0.5f); assertEquals(100f, (e[1] + e[3]) / 2f, 0.5f)
    }

    @Test fun badSizeFallsBackToDisplayPercent() {
        val t = LayoutMath.transform(0f, 0f, 1000f, 500f, null, "none")
        val e = LayoutMath.edges(floatArrayOf(10f, 20f, 50f, 50f), 0f, 0f, t, false)
        assertEquals(100, e[0]); assertEquals(100, e[1]); assertEquals(600, e[2]); assertEquals(350, e[3])
    }

    @Test fun unknownModeIsNone() {
        val t = LayoutMath.transform(1920f, 1080f, 960f, 540f, floatArrayOf(30f, 30f, 40f, 40f), "weird")
        assertEquals(0.5f, t.sx, d); assertEquals(0f, t.tx, d)
    }

    private fun a(cw: Float, ch: Float, zw: Float, zh: Float, zoom: Float, cx: Float, cy: Float) = LayoutMath.align(zw, zh, cw, ch, zoom, cx, cy)
    private fun same(exp: FloatArray, got: FloatArray) { for (i in 0..3) assertEquals(exp[i], got[i], 0.6f) }

    @Test fun align_v1_centre() = same(floatArrayOf(-600f, 0f, 1600f, 900f), a(1920f, 1080f, 400f, 900f, 1f, 50f, 50f))
    @Test fun align_v2_left() = same(floatArrayOf(0f, 0f, 1600f, 900f), a(1920f, 1080f, 400f, 900f, 1f, 0f, 50f))
    @Test fun align_v3_right() = same(floatArrayOf(-1200f, 0f, 1600f, 900f), a(1920f, 1080f, 400f, 900f, 1f, 100f, 50f))
    @Test fun align_v4_zoom2() = same(floatArrayOf(-1400f, -450f, 3200f, 1800f), a(1920f, 1080f, 400f, 900f, 2f, 50f, 50f))
    @Test fun align_v5_zoomClampedHigh() = same(a(1920f, 1080f, 400f, 900f, 8f, 50f, 50f), a(1920f, 1080f, 400f, 900f, 20f, 50f, 50f))
    @Test fun align_v6_zoomClampedLow() = same(a(1920f, 1080f, 400f, 900f, 1f, 50f, 50f), a(1920f, 1080f, 400f, 900f, 0.2f, 50f, 50f))
    @Test fun align_v7_top() = same(floatArrayOf(0f, 0f, 1000f, 750f), a(1600f, 1200f, 1000f, 400f, 1f, 50f, 0f))
    @Test fun align_v8_bottom() = same(floatArrayOf(0f, -350f, 1000f, 750f), a(1600f, 1200f, 1000f, 400f, 1f, 50f, 100f))
    @Test fun align_v9_smallerPicture() = same(floatArrayOf(-600f, 0f, 1600f, 900f), a(1280f, 720f, 400f, 900f, 1f, 50f, 50f))
    @Test fun align_v10_rotatedVideo() {
        val r = a(1080f, 1920f, 400f, 900f, 1f, 50f, 50f)
        assertEquals(506.2f, r[2], 0.5f); assertEquals(900f, r[3], 0.5f); assertEquals(-53.1f, r[0], 0.5f)
    }
}
