<?php
declare(strict_types=1);

/**
 * Account deletion and data export (Play / Apple / DPDP).
 * Deletion: 7-day grace, then personal data and photos are removed.
 * Financial rows (payments, invoices, ledger) are kept anonymised for GST record retention.
 */
final class AccountService
{
    public static function requestDeletion(?int $userId, string $phone, string $source): int
    {
        $existing = DB::val("SELECT id FROM deletion_requests WHERE phone = ? AND status = 'pending'", [$phone]);
        if ($existing) {
            return (int) $existing;
        }
        return DB::insert('deletion_requests', [
            'user_id' => $userId,
            'phone'   => $phone,
            'source'  => $source,
            'due_at'  => date('Y-m-d H:i:s', strtotime('+7 days')),
        ]);
    }

    /** Called by cron for due requests. */
    public static function purge(int $requestId): void
    {
        $req = DB::one('SELECT * FROM deletion_requests WHERE id = ?', [$requestId]);
        if (!$req || $req['status'] !== 'pending') {
            return;
        }
        DB::update('deletion_requests', ['status' => 'processing'], 'id = :id', ['id' => $requestId]);
        $user = $req['user_id'] ? DB::one('SELECT * FROM users WHERE id = ?', [$req['user_id']]) : DB::one('SELECT * FROM users WHERE phone = ?', [$req['phone']]);
        if ($user) {
            DB::tx(static function () use ($user) {
                $uid = (int) $user['id'];
                foreach (DB::all('SELECT id, photo_path FROM trainees WHERE user_id = ?', [$uid]) as $te) {
                    $tid = (int) $te['id'];
                    foreach (DB::all('SELECT photo_path, thumb_path FROM meal_logs WHERE trainee_id = ?', [$tid]) as $m) {
                        ImageService::delete($m['photo_path']);
                        ImageService::delete($m['thumb_path']);
                    }
                    foreach (DB::all('SELECT body_photo_path FROM body_metrics WHERE trainee_id = ?', [$tid]) as $b) {
                        ImageService::delete($b['body_photo_path']);
                    }
                    ImageService::delete($te['photo_path']);
                    DB::run('DELETE FROM meal_logs WHERE trainee_id = ?', [$tid]);
                    DB::run('DELETE FROM body_metrics WHERE trainee_id = ?', [$tid]);
                    DB::run('DELETE FROM water_logs WHERE trainee_id = ?', [$tid]);
                    DB::run('DELETE FROM trainee_daily_summary WHERE trainee_id = ?', [$tid]);
                    DB::run('DELETE FROM nutrition_targets WHERE trainee_id = ?', [$tid]);
                    DB::run('DELETE FROM video_views WHERE trainee_id = ?', [$tid]);
                    DB::run('DELETE FROM challenge_members WHERE trainee_id = ?', [$tid]);
                    DB::run("UPDATE trainees SET name = 'Deleted user', dob = NULL, height_cm = NULL, start_weight = NULL, target_weight = NULL,
                             address = NULL, photo_path = NULL, status = 'left', deleted_at = NOW() WHERE id = ?", [$tid]);
                }
                $tr = DB::one('SELECT id, logo_path FROM trainers WHERE user_id = ?', [$uid]);
                if ($tr) {
                    ImageService::delete($tr['logo_path']);
                    DB::run("UPDATE trainers SET name = 'Deleted trainer', email = NULL, address = NULL, logo_path = NULL, deleted_at = NOW(), sub_status = 'blocked' WHERE id = ?", [$tr['id']]);
                }
                // General-app profile: health details are removed, the row is kept only as a deleted marker.
                DB::run("UPDATE members SET name = NULL, gender = NULL, dob = NULL, height_cm = NULL, weight_kg = NULL, target_weight = NULL,
                         goal = NULL, activity_level = NULL, calorie_target = NULL, water_target_ml = NULL, deleted_at = NOW() WHERE user_id = ?", [$uid]);
                DB::run('DELETE d FROM member_days d JOIN members m ON m.id = d.member_id WHERE m.user_id = ?', [$uid]);
                DB::run('DELETE FROM club_requests WHERE user_id = ?', [$uid]);
                DB::run('DELETE FROM notifications WHERE user_id = ?', [$uid]);
                DB::run('DELETE FROM notification_prefs WHERE user_id = ?', [$uid]);
                DB::run('UPDATE auth_tokens SET revoked_at = NOW() WHERE user_id = ?', [$uid]);
                $anon = 'del' . $uid; // frees the phone number for future use
                DB::run("UPDATE users SET phone = ?, pin_hash = NULL, status = 'deleted', deleted_at = NOW() WHERE id = ?", [substr($anon, 0, 15), $uid]);
            });
        }
        DB::update('deletion_requests', ['status' => 'completed', 'completed_at' => now()], 'id = :id', ['id' => $requestId]);
        activity('system', null, 'account_purged', 'deletion_requests', $requestId);
    }

    public static function export(int $userId): array
    {
        $user = DB::one('SELECT phone, created_at FROM users WHERE id = ?', [$userId]);
        $out = ['generated_at' => now(), 'phone' => $user['phone'] ?? null, 'trainer' => null, 'trainee_memberships' => []];
        $tr = DB::one('SELECT id, name, center_name, email, address, city, created_at FROM trainers WHERE user_id = ? AND deleted_at IS NULL', [$userId]);
        if ($tr) {
            $out['trainer'] = $tr + [
                'subscriptions' => DB::all('SELECT plan_id, start_date, end_date, amount_total, status FROM trainer_subscriptions WHERE trainer_id = ?', [$tr['id']]),
                'invoices'      => DB::all('SELECT invoice_no, total, issued_at FROM invoices WHERE trainer_id = ?', [$tr['id']]),
            ];
        }
        foreach (DB::all('SELECT id, trainer_id, name, gender, dob, height_cm, start_weight, target_weight, goal, joined_on FROM trainees WHERE user_id = ? AND deleted_at IS NULL', [$userId]) as $te) {
            $tid = (int) $te['id'];
            $out['trainee_memberships'][] = $te + [
                'meals'    => DB::all('SELECT log_date, meal_type, items, kcal, protein_g, carbs_g, fat_g FROM meal_logs WHERE trainee_id = ? AND deleted_at IS NULL ORDER BY log_date', [$tid]),
                'metrics'  => DB::all('SELECT measured_on, weight, waist, chest, hip, arm, body_fat FROM body_metrics WHERE trainee_id = ? AND deleted_at IS NULL', [$tid]),
                'water'    => DB::all('SELECT log_date, SUM(ml) ml FROM water_logs WHERE trainee_id = ? GROUP BY log_date', [$tid]),
                'shakes'   => DB::all('SELECT log_date, amount FROM shake_logs WHERE trainee_id = ? AND active_key = 1', [$tid]),
                'packages' => DB::all('SELECT package_name, amount, shake_price, start_date, end_date, balance FROM trainee_packages WHERE trainee_id = ?', [$tid]),
            ];
        }
        $out['profile'] = DB::one(
            'SELECT name, gender, dob, height_cm, weight_kg, target_weight, goal, activity_level, calorie_target, water_target_ml,
                    step_goal, reward_points, onboarded_at, created_at FROM members WHERE user_id = ? AND deleted_at IS NULL',
            [$userId]
        );
        $out['consents'] = DB::all('SELECT purpose, policy_version, granted_at, withdrawn_at FROM consents WHERE user_id = ?', [$userId]);
        return $out;
    }
}
