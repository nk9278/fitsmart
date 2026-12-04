<?php
declare(strict_types=1);

/**
 * Idempotency-Key support for app writes (shake tick, meals, income, sync).
 * The same key from the same user returns the first response again (24 h).
 */
final class Idempotency
{
    private static ?string $key = null;

    public static function replay(string $endpoint): bool
    {
        $key = Request::header('Idempotency-Key');
        if (!$key || !preg_match('/^[A-Za-z0-9\-]{8,64}$/', $key) || !Auth::$user) {
            self::$key = null;
            return false;
        }
        self::$key = $key;
        $row = DB::one(
            'SELECT response_code, response_body FROM idempotency_keys
             WHERE idem_key = ? AND user_id = ? AND created_at > (NOW() - INTERVAL 24 HOUR)',
            [$key, Auth::$user['id']]
        );
        if (!$row) {
            return false;
        }
        http_response_code((int) $row['response_code']);
        header('Content-Type: application/json; charset=utf-8');
        header('Idempotent-Replay: true');
        echo $row['response_body'];
        return true;
    }

    public static function store(string $endpoint): void
    {
        if (!self::$key || !Auth::$user || Response::$lastBody === null || Response::$lastStatus >= 500) {
            return;
        }
        DB::run(
            'INSERT IGNORE INTO idempotency_keys (idem_key, user_id, endpoint, response_code, response_body) VALUES (?,?,?,?,?)',
            [self::$key, Auth::$user['id'], substr($endpoint, 0, 120), Response::$lastStatus, Response::$lastBody]
        );
    }
}
