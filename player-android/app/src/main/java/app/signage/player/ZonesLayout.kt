package app.signage.player

import android.content.Context
import android.view.View
import android.view.ViewGroup

/**
 * Places each zone at its percent rectangle of the design canvas, mapped to the display
 * with the optional focus transform. Zones are stacked by ascending z (manifest order on ties).
 */
class ZonesLayout(ctx: Context) : ViewGroup(ctx) {
    private class Item(val v: View, val rect: FloatArray, val z: Int, val order: Int, val rot: Int)
    private val items = ArrayList<Item>()
    private var designW = 0f
    private var designH = 0f
    private var focus: FloatArray? = null
    private var mode = "none"

    init { clipChildren = true; clipToPadding = true }

    /** Describe the canvas before adding zones. focusRect is the percent rect of the focus zone. */
    fun setCanvas(w: Float, h: Float, focusRect: FloatArray?, focusMode: String) {
        designW = w; designH = h; focus = focusRect; mode = focusMode
        requestLayout()
    }

    /** rot: 90 or 270 lays the view out with its width and height swapped, then turns it, so it fills the same box. */
    fun addZone(v: View, rect: FloatArray, z: Int = 0, rot: Int = 0) {
        items.add(Item(v, rect, z, items.size, rot))
        v.rotation = rot.toFloat()
        items.sortWith(compareBy<Item>({ it.z }, { it.order }))
        removeAllViews()
        items.forEach { addView(it.v) }
    }

    fun clearZones() {
        removeAllViews()
        items.clear()
        designW = 0f; designH = 0f; focus = null; mode = "none"
    }

    private fun edges(i: Int, w: Int, h: Int): IntArray {
        val usable = designW >= 1f && designH >= 1f
        val t = if (usable) LayoutMath.transform(designW, designH, w.toFloat(), h.toFloat(), focus, mode)
        else LayoutMath.Transform(w / 100f, h / 100f, 0f, 0f)
        val e = LayoutMath.edges(items[i].rect, designW, designH, t, usable)
        val rot = items[i].rot
        if (rot != 90 && rot != 270) return e
        // Swap width and height around the centre; the view turns back onto the box.
        val cx = (e[0] + e[2]) / 2
        val cy = (e[1] + e[3]) / 2
        val hw = (e[3] - e[1]) / 2
        val hh = (e[2] - e[0]) / 2
        return intArrayOf(cx - hw, cy - hh, cx + hw, cy + hh)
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
