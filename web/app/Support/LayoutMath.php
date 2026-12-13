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

    public const ZOOM_MIN = 1.0;
    public const ZOOM_MAX = 8.0;

    /** @return array{enabled:bool,zoom:float,cx:float,cy:float} */
    public static function defaultAlign(): array
    {
        return ['enabled' => false, 'zoom' => 1.0, 'cx' => 50.0, 'cy' => 50.0];
    }

    /**
     * Manual alignment of content inside a zone. Content (cw x ch px, native size) is scaled by
     * cover * zoom, where cover = max(zw/cw, zh/ch), and drawn so that the content point (cx %, cy %)
     * sits at the centre of the zone (zw x zh px). cx and cy are clamped so the content always covers the zone.
     *
     * @param array{zoom?:float,cx?:float,cy?:float} $a
     * @return array{scale:float,zoom:float,cx:float,cy:float,draw:array{x:float,y:float,w:float,h:float},source:array{x:float,y:float,w:float,h:float}}
     *         draw = the whole content in zone coordinates (clipped to the zone by the player); source = the visible part in content pixels.
     */
    public static function alignRects(float $cw, float $ch, float $zw, float $zh, array $a): array
    {
        $zoom = min(self::ZOOM_MAX, max(self::ZOOM_MIN, (float) ($a['zoom'] ?? 1)));
        $cover = max($zw / $cw, $zh / $ch);
        $s = $cover * $zoom;
        $dw = $cw * $s;
        $dh = $ch * $s;
        $dx = min(0.0, max($zw - $dw, $zw / 2 - ((float) ($a['cx'] ?? 50)) / 100 * $dw));
        $dy = min(0.0, max($zh - $dh, $zh / 2 - ((float) ($a['cy'] ?? 50)) / 100 * $dh));

        return [
            'scale' => $s, 'zoom' => $zoom,
            'cx' => ($zw / 2 - $dx) / $dw * 100, 'cy' => ($zh / 2 - $dy) / $dh * 100,
            'draw' => ['x' => $dx, 'y' => $dy, 'w' => $dw, 'h' => $dh],
            'source' => ['x' => -$dx / $s, 'y' => -$dy / $s, 'w' => $zw / $s, 'h' => $zh / $s],
        ];
    }

    /** Zoom at which the content width equals the zone width, limited to the allowed range (1.0 when that would not cover). */
    public static function fitWidthZoom(float $cw, float $ch, float $zw, float $zh): float
    {
        $cover = max($zw / $cw, $zh / $ch);

        return min(self::ZOOM_MAX, max(self::ZOOM_MIN, ($zw / $cw) / $cover));
    }
}
