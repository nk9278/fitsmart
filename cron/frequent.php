<?php
declare(strict_types=1);

/**
 * Every 15 minutes (Hostinger cron: minute = 0,15,30,45; every hour):
 *   /usr/bin/php /home/USER/fitsmart-backend/cron/frequent.php
 */
require __DIR__ . '/_job.php';

// Meal / water reminders at each user's chosen time (default 13:00 meal, 11:00 water)
run_job('reminders', 10, static function () {
    $now = date('H:i:00');
    $from = date('H:i:00', time() - 15 * 60);
    $count = 0;
    $types = ['meal_reminder' => ['13:00:00', 'Time to log your meal', 'Snap a photo of your meal to keep your streak going.'],
              'water_reminder' => ['11:00:00', 'Water break', 'Have a glass of water and tap + in the app.']];
    foreach ($types as $type => [$default, $title, $body]) {
        $rows = DB::all(
            "SELECT te.user_id FROM trainees te
             JOIN trainers tr ON tr.id = te.trainer_id AND tr.sub_status IN ('trial','active','grace')
             LEFT JOIN notification_prefs np ON np.user_id = te.user_id AND np.type = ?
             WHERE te.status = 'active' AND te.deleted_at IS NULL AND te.first_login_at IS NOT NULL
               AND COALESCE(np.enabled, 1) = 1 AND COALESCE(np.at_time, ?) > ? AND COALESCE(np.at_time, ?) <= ?",
            [$type, $default, $from, $default, $now]
        );
        foreach ($rows as $r) {
            NotifyService::send((int) $r['user_id'], 'trainee', $title, $body, $type);
            $count++;
        }
    }
    return "queued $count";
});

// Send queued push notifications
run_job('push', 10, static fn() => 'sent ' . PushService::flush());

// Trainer videos: upload to YouTube anything that is waiting or failed (max 3 tries each)
run_job('video_uploads', 14, static fn() => 'uploaded ' . VideoService::retryPending());
