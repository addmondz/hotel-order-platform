<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Exact rate-limit counters for the public pages, shared by every worker and process through
 * the database (table public_throttle). Laravel's own limiter on the database cache does a
 * read-then-write, so parallel requests lose counts and reset each other (the counter drifted
 * between 44 and 59 and 200 requests never reached 429). Here one hit is one atomic upsert:
 * the row is created, or its count is incremented, or (window over) restarted at 1.
 */
class PublicThrottle
{
    /**
     * Count one hit in $bucket and return [hits in the current window, seconds until the window ends].
     *
     * @return array{0:int,1:int}
     */
    public static function hit(string $bucket, int $decaySeconds): array
    {
        $bucket = self::key($bucket);
        $now = now()->getTimestamp();
        $end = $now + $decaySeconds;
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            // MySQL evaluates the assignments left to right: hits reads expires_at before it is changed.
            DB::statement('INSERT INTO public_throttle (bucket, hits, expires_at) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE hits = IF(expires_at <= ?, 1, hits + 1), expires_at = IF(expires_at <= ?, ?, expires_at)',
                [$bucket, $end, $now, $now, $end]);
        } else {
            DB::statement('INSERT INTO public_throttle (bucket, hits, expires_at) VALUES (?, 1, ?) ON CONFLICT (bucket) DO UPDATE SET hits = CASE WHEN expires_at <= ? THEN 1 ELSE hits + 1 END, expires_at = CASE WHEN expires_at <= ? THEN ? ELSE expires_at END',
                [$bucket, $end, $now, $now, $end]);
        }
        $row = DB::table('public_throttle')->where('bucket', $bucket)->first(['hits', 'expires_at']);
        if (random_int(1, 100) === 1) {
            DB::table('public_throttle')->where('expires_at', '<=', $now)->delete();
        }

        return [(int) ($row->hits ?? 1), max(1, (int) ($row->expires_at ?? $end) - $now)];
    }

    /** Hits so far in the current window, without counting one. */
    public static function peek(string $bucket): int
    {
        return (int) DB::table('public_throttle')->where('bucket', self::key($bucket))->where('expires_at', '>', now()->getTimestamp())->value('hits');
    }

    public static function retryAfter(string $bucket): int
    {
        return max(1, (int) DB::table('public_throttle')->where('bucket', self::key($bucket))->value('expires_at') - now()->getTimestamp());
    }

    private static function key(string $bucket): string
    {
        return sha1($bucket);
    }
}
