<?php
declare(strict_types=1);

/** Fixed-window rate limiter stored in MySQL (works on shared hosting). */
final class RateLimiter
{
    /** Returns true if allowed; false if limit is exceeded. */
    public static function hit(string $key, int $max, int $windowSeconds): bool
    {
        $key = substr($key, 0, 190);
        return (bool) DB::tx(static function () use ($key, $max, $windowSeconds) {
            $row = DB::one('SELECT hits, window_start FROM rate_limits WHERE rl_key = ? FOR UPDATE', [$key]);
            $now = time();
            if (!$row || strtotime($row['window_start']) + $windowSeconds <= $now) {
                DB::run(
                    'INSERT INTO rate_limits (rl_key, hits, window_start) VALUES (?, 1, NOW())
                     ON DUPLICATE KEY UPDATE hits = 1, window_start = NOW()',
                    [$key]
                );
                return true;
            }
            if ((int) $row['hits'] >= $max) {
                return false;
            }
            DB::run('UPDATE rate_limits SET hits = hits + 1 WHERE rl_key = ?', [$key]);
            return true;
        });
    }

    public static function enforce(string $key, int $max, int $windowSeconds, string $message = 'Too many attempts. Please try again later.'): void
    {
        if (!self::hit($key, $max, $windowSeconds)) {
            throw new ApiException('RATE_LIMITED', $message, 429);
        }
    }
}
