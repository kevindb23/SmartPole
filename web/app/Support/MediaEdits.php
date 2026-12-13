<?php

namespace App\Support;

/**
 * The non-destructive edit list of a broadcast: per box audio and per item mute, volume, fades and clips.
 * The same rules are in public/js/clip-math.js and described in docs/PLAYER_MEDIA_EDITS.md.
 *
 * Stored shape (broadcasts.media_edits):
 * { "zones": { "<box id>": {
 *     "audio": { "file_id": int, "offset": s, "volume": 0-100, "loop": bool, "mute_video": bool } | null,
 *     "items": { "<playlist track id>": { "removed": bool, "muted": bool, "volume": 0-100, "fade_in": s, "fade_out": s,
 *                "clips": [ { "file_id": int|null, "start": s, "end": s, "speed": 0.25-4, "keep": bool } ] } } } } }
 */
class MediaEdits
{
    public const SPEED_MIN = 0.25;

    public const SPEED_MAX = 4.0;

    public const FADE_MAX = 30.0;

    public const OFFSET_MAX = 3600.0;

    public const MAX_CLIPS = 60;

    private static function num($v, float $min, float $max, float $default, int $dec = 3): float
    {
        $v = is_numeric($v) ? (float) $v : $default;

        return round(min($max, max($min, $v)), $dec);
    }

    /** Seconds a clip takes on screen: its length divided by its speed. */
    public static function clipSeconds(array $c): float
    {
        return max(0.0, ((float) $c['end'] - (float) $c['start']) / max(self::SPEED_MIN, (float) ($c['speed'] ?? 1)));
    }

    /** Seconds of all kept clips as played. */
    public static function totalSeconds(array $clips): float
    {
        $t = 0.0;
        foreach ($clips as $c) {
            if (($c['keep'] ?? true) !== false) {
                $t += self::clipSeconds($c);
            }
        }

        return round($t, 3);
    }

    /**
     * Clean one clip. Returns null when the clip is unusable (end not after start).
     *
     * @return array{file_id:?int,start:float,end:float,speed:float,keep:bool}|null
     */
    public static function clip($c): ?array
    {
        if (! is_array($c)) {
            return null;
        }
        $start = self::num($c['start'] ?? 0, 0, 86400, 0);
        $end = self::num($c['end'] ?? 0, 0, 86400, 0);
        if ($end - $start < 0.1) {
            return null;
        }
        $fid = $c['file_id'] ?? null;

        return [
            'file_id' => is_numeric($fid) && (int) $fid > 0 ? (int) $fid : null,
            'start' => $start,
            'end' => $end,
            'speed' => self::num($c['speed'] ?? 1, self::SPEED_MIN, self::SPEED_MAX, 1),
            'keep' => ! array_key_exists('keep', $c) || filter_var($c['keep'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false,
        ];
    }

    /** Clean the edit of one item. Defaults mean "no change". */
    public static function item($e): array
    {
        $e = is_array($e) ? $e : [];
        $clips = [];
        foreach (array_slice(array_values((array) ($e['clips'] ?? [])), 0, self::MAX_CLIPS) as $c) {
            if ($c = self::clip($c)) {
                $clips[] = $c;
            }
        }

        return [
            'removed' => filter_var($e['removed'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'muted' => filter_var($e['muted'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'volume' => (int) round(self::num($e['volume'] ?? 100, 0, 100, 100, 0)),
            'fade_in' => self::num($e['fade_in'] ?? 0, 0, self::FADE_MAX, 0, 2),
            'fade_out' => self::num($e['fade_out'] ?? 0, 0, self::FADE_MAX, 0, 2),
            'clips' => $clips,
        ];
    }

    /** True when this item is taken out of its box for this broadcast. Its other edits are kept, so Restore brings them back. */
    public static function isRemoved($e): bool
    {
        return is_array($e) && self::item($e)['removed'];
    }

    /** True when an item edit changes nothing, so it need not be stored or sent to players. */
    public static function itemIsDefault(array $i): bool
    {
        return ! ($i['removed'] ?? false) && ! $i['muted'] && $i['volume'] === 100 && $i['fade_in'] == 0 && $i['fade_out'] == 0 && $i['clips'] === [];
    }

    /** Clean the audio track of a box, or null for none. */
    public static function audio($a): ?array
    {
        if (! is_array($a) || ! isset($a['file_id']) || (int) $a['file_id'] <= 0) {
            return null;
        }

        return [
            'file_id' => (int) $a['file_id'],
            'offset' => self::num($a['offset'] ?? 0, 0, self::OFFSET_MAX, 0),
            'volume' => (int) round(self::num($a['volume'] ?? 100, 0, 100, 100, 0)),
            'loop' => filter_var($a['loop'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'mute_video' => filter_var($a['mute_video'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /** The kept clips as the manifest shows them, with the uuid of another file where a clip joins in a different video. */
    public static function playerClips(array $clips, callable $uuidOf): array
    {
        $out = [];
        foreach ($clips as $c) {
            if ($c['keep'] === false) {
                continue;
            }
            $row = ['start' => $c['start'], 'end' => $c['end'], 'speed' => $c['speed']];
            if ($c['file_id'] !== null && ($u = $uuidOf($c['file_id']))) {
                $row['uuid'] = $u;
            }
            $out[] = $row;
        }

        return $out;
    }
}
