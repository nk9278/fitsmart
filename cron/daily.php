<?php
declare(strict_types=1);

/**
 * Daily jobs. Hostinger cron (once a day, e.g. 02:10):
 *   /usr/bin/php /home/USER/fitsmart-backend/cron/daily.php
 */
require __DIR__ . '/_job.php';

// 1) Trainer plan statuses + renewal / trial reminders (7, 3, 1, 0 days)
run_job('plan_status', 30, static function () {
    $n = 0;
    foreach (DB::all("SELECT * FROM trainers WHERE deleted_at IS NULL AND sub_status <> 'blocked'") as $t) {
        $before = $t['sub_status'];
        PlanService::refreshStatus($t);
        $end = $t['sub_status'] === 'trial' && !$t['sub_end_date'] ? $t['trial_ends_at'] : $t['sub_end_date'];
        if ($end) {
            $days = (int) ((strtotime($end) - strtotime(today())) / 86400);
            if (in_array($days, [7, 3, 1, 0], true)) {
                $what = $t['sub_status'] === 'trial' ? 'free trial' : 'plan';
                NotifyService::send((int) $t['user_id'], 'trainer', 'Renewal reminder', $days === 0 ? "Your $what ends today. Renew on the website to keep adding data." : "Your $what ends in $days days. Renew on the website.", 'plan');
            }
        }
        if ($before !== $t['sub_status'] && $t['sub_status'] === 'expired') {
            NotifyService::send((int) $t['user_id'], 'trainer', 'Plan expired', 'Your account is now read-only. Renew on the website to continue.', 'plan');
        }
        $n++;
    }
    return "checked $n trainers";
});

// 2) Packages: expire past end date, remind trainers about ones ending in 3 days
run_job('packages', 20, static function () {
    $exp = DB::run("UPDATE trainee_packages SET status = 'expired' WHERE status IN ('active','completed') AND end_date < CURDATE() AND deleted_at IS NULL")->rowCount();
    $soon = DB::all(
        "SELECT p.trainer_id, COUNT(*) n, t.user_id FROM trainee_packages p JOIN trainers t ON t.id = p.trainer_id
         WHERE p.status = 'active' AND p.end_date = DATE_ADD(CURDATE(), INTERVAL 3 DAY) GROUP BY p.trainer_id, t.user_id"
    );
    foreach ($soon as $s) {
        NotifyService::send((int) $s['user_id'], 'trainer', 'Packages ending soon', $s['n'] . ' trainee package(s) end in 3 days.', 'low_balance');
    }
    return "expired $exp, reminders " . count($soon);
});

// 3) Ledger reconciliation (cached balance must equal ledger sum)
run_job('reconcile', 10, static function () {
    $bad = WalletService::reconcile();
    if ($bad) {
        activity('system', null, 'ledger_mismatch', 'trainee_packages', null, ['package_ids' => $bad]);
    }
    $unpaidInv = (int) DB::val("SELECT COUNT(*) FROM payments p LEFT JOIN invoices i ON i.payment_id = p.id WHERE p.status = 'paid' AND i.id IS NULL");
    if ($unpaidInv) {
        activity('system', null, 'payment_without_invoice', 'payments', null, ['count' => $unpaidInv]);
    }
    return 'mismatches ' . count($bad) . ', payments without invoice ' . $unpaidInv;
});

// 4) MRR snapshot for reports
run_job('mrr_snapshot', 5, static function () {
    $mrr = (float) DB::val("SELECT COALESCE(SUM(amount_total / (DATEDIFF(end_date, start_date) + 1) * 30), 0) FROM trainer_subscriptions WHERE status = 'active' AND source <> 'trial' AND end_date >= CURDATE()");
    DB::run(
        'REPLACE INTO mrr_snapshots (snap_date, mrr, active_trainers, trial_trainers, ai_cost) VALUES (CURDATE(), ?, ?, ?, ?)',
        [
            round($mrr, 2),
            (int) DB::val("SELECT COUNT(*) FROM trainers WHERE sub_status IN ('active','grace') AND deleted_at IS NULL"),
            (int) DB::val("SELECT COUNT(*) FROM trainers WHERE sub_status = 'trial' AND deleted_at IS NULL"),
            (float) DB::val('SELECT COALESCE(SUM(cost_inr),0) FROM ai_requests WHERE DATE(created_at) = DATE_SUB(CURDATE(), INTERVAL 1 DAY)'),
        ]
    );
    return 'MRR ' . round($mrr);
});

// 5) Account deletions that are due
run_job('deletions', 30, static function () {
    $due = DB::all("SELECT id FROM deletion_requests WHERE status = 'pending' AND due_at <= NOW() LIMIT 100");
    foreach ($due as $r) {
        AccountService::purge((int) $r['id']);
    }
    return 'purged ' . count($due);
});

// 6) Retention clean-up
run_job('retention', 30, static function () {
    $out = [];
    $out[] = 'otp ' . DB::run('DELETE FROM otp_requests WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)')->rowCount();
    $out[] = 'sms ' . DB::run('DELETE FROM sms_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL 180 DAY)')->rowCount();
    $out[] = 'idem ' . DB::run('DELETE FROM idempotency_keys WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 DAY)')->rowCount();
    $out[] = 'rl ' . DB::run('DELETE FROM rate_limits WHERE window_start < DATE_SUB(NOW(), INTERVAL 2 DAY)')->rowCount();
    $out[] = 'tokens ' . DB::run('DELETE FROM auth_tokens WHERE expires_at < DATE_SUB(NOW(), INTERVAL 30 DAY)')->rowCount();
    $out[] = 'notif ' . DB::run('DELETE FROM notifications WHERE created_at < DATE_SUB(NOW(), INTERVAL 180 DAY)')->rowCount();
    DB::run("UPDATE ai_requests SET error = NULL WHERE created_at < DATE_SUB(NOW(), INTERVAL 180 DAY)");

    // Meal photos older than 90 days: keep only the small thumbnail
    $old = DB::all('SELECT id, photo_path FROM meal_logs WHERE photo_path IS NOT NULL AND thumb_path IS NOT NULL AND log_date < DATE_SUB(CURDATE(), INTERVAL 90 DAY) LIMIT 2000');
    foreach ($old as $m) {
        ImageService::delete($m['photo_path']);
        DB::run('UPDATE meal_logs SET photo_path = NULL WHERE id = ?', [$m['id']]);
    }
    $out[] = 'photos ' . count($old);

    // Failed / abandoned photo uploads
    foreach (DB::all("SELECT id, photo_path, thumb_path FROM meal_logs WHERE status IN ('pending','failed') AND created_at < DATE_SUB(NOW(), INTERVAL 2 DAY) LIMIT 1000") as $m) {
        ImageService::delete($m['photo_path']);
        ImageService::delete($m['thumb_path']);
        DB::run('DELETE FROM meal_logs WHERE id = ?', [$m['id']]);
    }
    return implode(', ', $out);
});

// 7) Encrypted database backup (keep 30 days). Copy storage/backups off-server regularly.
run_job('backup', 30, static function () {
    $dir = STORAGE_PATH . '/backups';
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $file = $dir . '/db-' . date('Ymd') . '.sql.gz.enc';
    $cmd = sprintf(
        'mysqldump --single-transaction --no-tablespaces -h%s -P%s -u%s -p%s %s 2>/dev/null | gzip',
        escapeshellarg((string) Env::get('DB_HOST')), escapeshellarg((string) Env::get('DB_PORT', '3306')),
        escapeshellarg((string) Env::get('DB_USER')), escapeshellarg((string) Env::get('DB_PASS')), escapeshellarg((string) Env::get('DB_NAME'))
    );
    $dump = shell_exec($cmd);
    if (!$dump) {
        return 'mysqldump not available';
    }
    $iv = random_bytes(16);
    $key = hash('sha256', 'backup|' . Env::get('APP_KEY'), true);
    file_put_contents($file, $iv . openssl_encrypt($dump, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv));
    foreach (glob($dir . '/db-*.sql.gz.enc') ?: [] as $f) {
        if (filemtime($f) < time() - 30 * 86400) {
            unlink($f);
        }
    }
    return 'saved ' . basename($file) . ' (' . round(filesize($file) / 1024) . ' KB)';
});
