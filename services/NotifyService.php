<?php
declare(strict_types=1);

/**
 * In-app notifications. Push is sent later by cron/push_queue.php.
 * Push text never contains health data (no calories, weight, etc.).
 */
final class NotifyService
{
    public static function send(int $userId, string $role, string $title, string $body, string $type, array $data = []): void
    {
        $pref = DB::one('SELECT enabled FROM notification_prefs WHERE user_id = ? AND type = ?', [$userId, $type]);
        if ($pref && (int) $pref['enabled'] === 0) {
            return;
        }
        DB::insert('notifications', [
            'user_id' => $userId,
            'role'    => $role,
            'title'   => mb_substr($title, 0, 120),
            'body'    => mb_substr($body, 0, 255),
            'type'    => $type,
            'data'    => $data ? json_encode($data) : null,
        ]);
    }
}
