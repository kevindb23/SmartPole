package app.signage.player

import android.content.Context
import android.view.View
import android.view.ViewGroup
import kotlin.math.roundToInt

/** Places each child at its percent rectangle [x, y, w, h] of this view. */
class ZonesLayout(ctx: Context) : ViewGroup(ctx) {
    private val rects = ArrayList<FloatArray>()

    fun addZone(v: View, rect: FloatArray) {
        rects.add(rect)
        addView(v)
    }

    fun clearZones() {
        removeAllViews()
        rects.clear()
    }

    private fun edges(i: Int, w: Int, h: Int): IntArray {
        val r = rects[i]
        return intArrayOf(
            (w * r[0] / 100f).roundToInt(), (h * r[1] / 100f).roundToInt(),
            (w * (r[0] + r[2]) / 100f).roundToInt(), (h * (r[1] + r[3]) / 100f).roundToInt(),
        )
    }

    override fun onMeasure(widthSpec: Int, heightSpec: Int) {
        val w = MeasureSpec.getSize(widthSpec)
        val h = MeasureSpec.getSize(heightSpec)
        setMeasuredDimension(w, h)
        for (i in 0 until childCount) {
            val e = edges(i, w, h)
            getChildAt(i).measure(
                MeasureSpec.makeMeasureSpec((e[2] - e[0]).coerceAtLeast(0), MeasureSpec.EXACTLY),
                MeasureSpec.makeMeasureSpec((e[3] - e[1]).coerceAtLeast(0), MeasureSpec.EXACTLY),
            )
        }
    }

    override fun onLayout(changed: Boolean, l: Int, t: Int, r: Int, b: Int) {
        val w = r - l
        val h = b - t
        for (i in 0 until childCount) {
            val e = edges(i, w, h)
            getChildAt(i).layout(e[0], e[1], e[2], e[3])
        }
    }
}
