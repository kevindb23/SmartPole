package app.signage.player

import kotlin.math.max
import kotlin.math.min
import kotlin.math.roundToInt

/** Maps the percent rectangles of a design canvas onto a display (see docs/PLAYER_CUSTOM_LAYOUTS.md). */
object LayoutMath {
    /** design pixel (px, py) -> display (px * sx + tx, py * sy + ty) */
    class Transform(val sx: Float, val sy: Float, val tx: Float, val ty: Float)

    /**
     * @param focus the focus zone as percent [x, y, w, h], or null for "none"
     * @param mode "fit" or "center"; anything else behaves like none
     */
    fun transform(designW: Float, designH: Float, dispW: Float, dispH: Float, focus: FloatArray?, mode: String): Transform {
        if (designW < 1f || designH < 1f || dispW <= 0f || dispH <= 0f) return Transform(dispW / 100f, dispH / 100f, 0f, 0f)
        if (focus == null || (mode != "fit" && mode != "center")) return Transform(dispW / designW, dispH / designH, 0f, 0f)
        val fw = focus[2] / 100f * designW
        val fh = focus[3] / 100f * designH
        if (fw <= 0f || fh <= 0f) return Transform(dispW / designW, dispH / designH, 0f, 0f)
        val cx = focus[0] / 100f * designW + fw / 2f
        val cy = focus[1] / 100f * designH + fh / 2f
        val s = if (mode == "fit") min(dispW / fw, dispH / fh) else max(dispW / designW, dispH / designH)
        return Transform(s, s, dispW / 2f - cx * s, dispH / 2f - cy * s)
    }

    /** Edges [left, top, right, bottom] in display pixels for a percent rect. */
    fun edges(rect: FloatArray, designW: Float, designH: Float, t: Transform, usable: Boolean): IntArray {
        val dw = if (usable) designW else 100f
        val dh = if (usable) designH else 100f
        val px = rect[0] / 100f * dw; val py = rect[1] / 100f * dh
        val pw = rect[2] / 100f * dw; val ph = rect[3] / 100f * dh
        return intArrayOf(
            (px * t.sx + t.tx).roundToInt(), (py * t.sy + t.ty).roundToInt(),
            ((px + pw) * t.sx + t.tx).roundToInt(), ((py + ph) * t.sy + t.ty).roundToInt(),
        )
    }
}
