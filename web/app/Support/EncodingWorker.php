<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/** Whether the queue worker that encodes videos is alive, as the Encoding queue dialog reports it. */
class EncodingWorker
{
    /** Cache key the queue worker writes its last heartbeat (a unix time) to. */
    public const HEARTBEAT_KEY = 'signage.queue-worker-seen';

    /** A worker that has not checked in for this long is treated as stopped. */
    public const STALE_SECONDS = 90;

    /** An encode that has not changed for this long is treated as stuck (the same as the encode lock). */
    public const STUCK_SECONDS = 7300;

    /** Unix time of the last heartbeat, or null when no worker has ever reported. */
    public static function lastSeen(): ?int
    {
        $seen = Cache::get(self::HEARTBEAT_KEY);

        return is_numeric($seen) ? (int) $seen : null;
    }

    /**
     * A worker is running when it checked in recently, or when a video is being encoded right now
     * (a long encode can keep the worker from checking in for a while).
     */
    public static function running(bool $encodingNow, ?int $lastSeen = null, ?int $now = null): bool
    {
        if ($encodingNow) {
            return true;
        }
        $lastSeen ??= self::lastSeen();
        $now ??= now()->timestamp;

        return $lastSeen !== null && $now - $lastSeen <= self::STALE_SECONDS;
    }
}
