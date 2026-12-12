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
}
