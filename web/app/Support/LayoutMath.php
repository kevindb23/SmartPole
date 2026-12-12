<?php

namespace App\Support;

/**
 * Pure geometry for screen layouts. Zones are percentages (0 to 100) of the design screen.
 * The same formulas are implemented in public/js/layout-math.js and described in docs/PLAYER_CUSTOM_LAYOUTS.md.
 */
class LayoutMath
{
    /** A preset zone [x, y, w, h] as a percentage rectangle. @return array{x:float,y:float,w:float,h:float} */
    public static function presetRect(array $rect): array
    {
        return ['x' => (float) $rect[0], 'y' => (float) $rect[1], 'w' => (float) $rect[2], 'h' => (float) $rect[3]];
    }

    /** Percent rectangle to pixels of a W x H screen. @return array{x:float,y:float,w:float,h:float} */
    public static function toPixels(array $z, float $W, float $H): array
    {
        return ['x' => $z['x'] / 100 * $W, 'y' => $z['y'] / 100 * $H, 'w' => $z['w'] / 100 * $W, 'h' => $z['h'] / 100 * $H];
    }

    /**
     * How the design canvas (W x H) is placed on a display (Dw x Dh) so that the focus zone is what you see.
     * A design point (px, py) is drawn at (px * s + tx, py * s + ty) on the display. The rest is clipped.
     *
     * - none:   the design is stretched to the display (s is per axis, see sx and sy), as for normal playback.
     * - fit:    uniform scale so the focus zone is fully visible and as large as possible, centred on the display.
     * - center: uniform "cover" scale (the design fills the display), the focus zone centred on the display.
     *
     * @return array{mode:string,s:float,sx:float,sy:float,tx:float,ty:float}
     */
    public static function focusTransform(float $W, float $H, ?array $zone, float $Dw, float $Dh, string $mode): array
    {
        if ($mode === 'none' || $zone === null) {
            return ['mode' => 'none', 's' => $Dw / $W, 'sx' => $Dw / $W, 'sy' => $Dh / $H, 'tx' => 0.0, 'ty' => 0.0];
        }
        $p = self::toPixels($zone, $W, $H);
        $cx = $p['x'] + $p['w'] / 2;
        $cy = $p['y'] + $p['h'] / 2;
        $s = $mode === 'fit'
            ? min($Dw / $p['w'], $Dh / $p['h'])
            : max($Dw / $W, $Dh / $H);

        return ['mode' => $mode, 's' => $s, 'sx' => $s, 'sy' => $s, 'tx' => $Dw / 2 - $cx * $s, 'ty' => $Dh / 2 - $cy * $s];
    }

    /** Where a zone ends up on the display (pixels, unclipped) for a transform from focusTransform(). */
    public static function placeZone(array $zone, float $W, float $H, array $t): array
    {
        $p = self::toPixels($zone, $W, $H);

        return ['x' => $p['x'] * $t['sx'] + $t['tx'], 'y' => $p['y'] * $t['sy'] + $t['ty'], 'w' => $p['w'] * $t['sx'], 'h' => $p['h'] * $t['sy']];
    }
}
