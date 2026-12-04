<?php
declare(strict_types=1);

final class CommonController
{
    /** GET /common/app-config (public) */
    public static function appConfig(): void
    {
        Response::ok([
            'app_name'           => setting('app_name', 'FitSmart'),
            'min_version'        => setting('min_app_version', '1.0.0'),
            'latest_version'     => setting('latest_app_version', '1.0.0'),
            'force_update'       => setting('force_update', '0') === '1',
            'checkout_in_app'    => false, // store policy: trainer plans are managed on the web only
            'ai_enabled'         => setting('ai_enabled', '1') === '1',
            'policy_version'     => setting('policy_version', '2026-11'),
            'privacy_url'        => app_url('privacy.php'),
            'terms_url'          => app_url('terms.php'),
            'delete_account_url' => app_url('delete-account.php'),
            'support_phone'      => setting('support_phone', ''),
            'support_email'      => setting('support_email', ''),
            'disclaimer'         => 'Calories are AI estimates, not medical advice. Talk to your trainer or doctor before making diet changes.',
        ]);
    }

    /** GET /common/me */
    public static function me(): void
    {
        Auth::requireRole('any');
        $uid = (int) Auth::$user['id'];
        $profile = null;
        if (Auth::$role === 'trainer') {
            $t = Auth::$trainer;
            $plan = PlanService::planOf($t);
            $profile = [
                'id' => (int) $t['id'], 'name' => $t['name'], 'center_name' => $t['center_name'],
                'logo_url' => ImageService::url($t['logo_path']), 'onboarding_step' => (int) $t['onboarding_step'],
                'plan' => TrainerController::planState($t, $plan),
            ];
        } elseif (Auth::$role === 'member') {
            $profile = MemberController::profileData(Auth::$member);
        } else {
            $te = Auth::$trainee;
            $profile = [
                'id' => (int) $te['id'], 'name' => $te['name'], 'photo_url' => ImageService::url($te['photo_path']),
                'center_name' => Auth::$trainer['center_name'] ?? '', 'trainer_name' => Auth::$trainer['name'] ?? '',
                'trainer_phone' => DB::val('SELECT phone FROM users WHERE id = ?', [Auth::$trainer['user_id'] ?? 0]),
                'centre_status' => self::centreStatus(Auth::$trainer),
            ];
        }
        Response::ok([
            'phone'       => Auth::$user['phone'],
            'role'        => Auth::$role,
            'profile'     => $profile,
            'memberships' => Auth::memberships($uid),
            'consent'     => self::consentState($uid, Auth::$role),
        ]);
    }

    /** trainee view of their centre's plan: active | grace | paused */
    public static function centreStatus(?array $trainer): string
    {
        $s = $trainer['sub_status'] ?? 'expired';
        return in_array($s, ['trial', 'active'], true) ? 'active' : ($s === 'grace' ? 'grace' : 'paused');
    }

    /** POST /common/switch-role {role, profile_id} */
    public static function switchRole(): void
    {
        Auth::requireRole('any');
        $d = Validator::make(Request::body(), ['role' => 'required|string|in:trainer,trainee,member', 'profile_id' => 'required|int']);
        $choice = AuthController::pickMembership((int) Auth::$user['id'], $d['role'], (int) $d['profile_id']);
        DB::run('UPDATE auth_tokens SET revoked_at = NOW() WHERE id = ?', [Auth::$token['id']]);
        $token = Auth::issue((int) Auth::$user['id'], $choice['role'], $choice['profile_id'], [
            'device_name' => Auth::$token['device_name'], 'platform' => Auth::$token['platform'],
        ]);
        Response::ok(AuthController::sessionPayload($token, $choice, (int) Auth::$user['id']), 'Switched account.');
    }

    /** POST /common/fcm-token {fcm_token} */
    public static function fcmToken(): void
    {
        Auth::requireRole('any');
        $d = Validator::make(Request::body(), ['fcm_token' => 'required|string|max:255']);
        DB::update('auth_tokens', ['fcm_token' => $d['fcm_token']], 'id = :id', ['id' => Auth::$token['id']]);
        Response::ok(null, 'Saved.');
    }

    /** GET /common/notifications */
    public static function notifications(): void
    {
        Auth::requireRole('any');
        [$page, $per, $off] = Request::page();
        $args = [Auth::$user['id'], Auth::$role];
        $total = (int) DB::val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND role = ?', $args);
        $rows = DB::all("SELECT id, title, body, type, data, read_at, created_at FROM notifications WHERE user_id = ? AND role = ? ORDER BY id DESC LIMIT $per OFFSET $off", $args);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['data'] = $r['data'] ? json_decode($r['data'], true) : null;
            $r['is_read'] = $r['read_at'] !== null;
        }
        Response::paged($rows, $total, $page, $per);
    }

    /** POST /common/notifications/read {ids?: int[]} (no ids = all) */
    public static function notificationsRead(): void
    {
        Auth::requireRole('any');
        $ids = array_filter(array_map('intval', (array) Request::input('ids', [])));
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            DB::run("UPDATE notifications SET read_at = NOW() WHERE user_id = ? AND id IN ($in) AND read_at IS NULL", array_merge([Auth::$user['id']], $ids));
        } else {
            DB::run('UPDATE notifications SET read_at = NOW() WHERE user_id = ? AND role = ? AND read_at IS NULL', [Auth::$user['id'], Auth::$role]);
        }
        Response::ok(null, 'Marked as read.');
    }

    private const PREF_TYPES = ['meal_reminder', 'water_reminder', 'low_balance', 'tutorial', 'plan', 'daily_summary'];

    /** GET /common/notification-prefs */
    public static function prefs(): void
    {
        Auth::requireRole('any');
        $rows = DB::all('SELECT type, at_time, enabled FROM notification_prefs WHERE user_id = ?', [Auth::$user['id']]);
        $map = [];
        foreach ($rows as $r) {
            $map[$r['type']] = $r;
        }
        $defaults = ['meal_reminder' => '13:00:00', 'water_reminder' => '11:00:00'];
        $out = [];
        foreach (self::PREF_TYPES as $t) {
            $out[] = [
                'type'    => $t,
                'enabled' => isset($map[$t]) ? (bool) $map[$t]['enabled'] : true,
                'at_time' => $map[$t]['at_time'] ?? ($defaults[$t] ?? null),
            ];
        }
        Response::ok($out);
    }

    /** PUT /common/notification-prefs {prefs:[{type, enabled, at_time?}]} */
    public static function prefsUpdate(): void
    {
        Auth::requireRole('any');
        foreach ((array) Request::input('prefs', []) as $p) {
            if (!in_array($p['type'] ?? '', self::PREF_TYPES, true)) {
                continue;
            }
            $time = isset($p['at_time']) && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', (string) $p['at_time']) ? $p['at_time'] : null;
            DB::run(
                'INSERT INTO notification_prefs (user_id, type, at_time, enabled) VALUES (?,?,?,?)
                 ON DUPLICATE KEY UPDATE at_time = VALUES(at_time), enabled = VALUES(enabled)',
                [Auth::$user['id'], $p['type'], $time, !empty($p['enabled']) ? 1 : 0]
            );
        }
        self::prefs();
    }

    /** Which consents are still needed for this role. */
    public static function consentState(int $userId, string $role): array
    {
        $version = setting('policy_version', '2026-11');
        $rows = DB::all(
            'SELECT purpose FROM consents WHERE user_id = ? AND policy_version = ? AND withdrawn_at IS NULL',
            [$userId, $version]
        );
        $have = array_column($rows, 'purpose');
        $required = $role === 'trainer' ? ['terms_privacy', 'trainer_dpa'] : ['terms_privacy', 'health_data'];
        $optional = $role === 'trainer' ? [] : ['ai_photos', 'body_photos'];
        return [
            'policy_version' => $version,
            'required'       => $required,
            'optional'       => $optional,
            'granted'        => array_values($have),
            'missing'        => array_values(array_diff($required, $have)),
            'complete'       => !array_diff($required, $have),
        ];
    }

    /** GET /common/consents */
    public static function consents(): void
    {
        Auth::requireRole('any');
        Response::ok(self::consentState((int) Auth::$user['id'], Auth::$role));
    }

    /** POST /common/consents {purposes: [...], age_confirmed: bool} */
    public static function consentsGrant(): void
    {
        Auth::requireRole('any');
        $purposes = array_values(array_intersect(
            (array) Request::input('purposes', []),
            ['terms_privacy', 'health_data', 'ai_photos', 'body_photos', 'trainer_dpa']
        ));
        if (!$purposes) {
            throw ApiException::validation(['purposes' => 'Select at least one item.']);
        }
        if (in_array(Auth::$role, ['trainee', 'member'], true)) {
            if (!filter_var(Request::input('age_confirmed', false), FILTER_VALIDATE_BOOLEAN)) {
                throw ApiException::validation(['age_confirmed' => 'Please confirm you are 18 years or older.']);
            }
            $age = age_from_dob((Auth::$role === 'member' ? Auth::$member['dob'] : Auth::$trainee['dob']) ?? null);
            if ($age !== null && $age < 18) {
                throw new ApiException('FORBIDDEN', 'FitSmart is for users 18 and older.', 403);
            }
        }
        $version = setting('policy_version', '2026-11');
        foreach ($purposes as $p) {
            $exists = DB::val('SELECT id FROM consents WHERE user_id = ? AND purpose = ? AND policy_version = ? AND withdrawn_at IS NULL', [Auth::$user['id'], $p, $version]);
            if (!$exists) {
                DB::insert('consents', [
                    'user_id' => Auth::$user['id'], 'purpose' => $p, 'policy_version' => $version,
                    'ip' => client_ip(), 'device' => Auth::$token['device_name'],
                ]);
            }
        }
        $state = self::consentState((int) Auth::$user['id'], Auth::$role);
        if (Auth::$role === 'trainee' && $state['complete']) {
            DB::update('trainees', ['consent_done' => 1], 'id = :id', ['id' => Auth::$trainee['id']]);
        }
        Response::ok($state, 'Thank you. Your choices are saved.');
    }

    /** POST /common/consents/withdraw {purpose} */
    public static function consentsWithdraw(): void
    {
        Auth::requireRole('any');
        $d = Validator::make(Request::body(), ['purpose' => 'required|string|in:ai_photos,body_photos,health_data,terms_privacy']);
        DB::run('UPDATE consents SET withdrawn_at = NOW() WHERE user_id = ? AND purpose = ? AND withdrawn_at IS NULL', [Auth::$user['id'], $d['purpose']]);
        if (Auth::$role === 'trainee' && in_array($d['purpose'], ['health_data', 'terms_privacy'], true)) {
            DB::update('trainees', ['consent_done' => 0], 'id = :id', ['id' => Auth::$trainee['id']]);
        }
        Response::ok(self::consentState((int) Auth::$user['id'], Auth::$role), 'Consent withdrawn.');
    }

    /** POST /common/account/delete-otp */
    public static function deleteOtp(): void
    {
        Auth::requireRole('any');
        OtpService::send(Auth::$user['phone'], 'delete_account');
        Response::ok(['expires_in' => OtpService::EXPIRY_SECONDS], 'OTP sent to your registered number.');
    }

    /** POST /common/account/delete {otp} - 7-day grace, then purge by cron. */
    public static function deleteAccount(): void
    {
        Auth::requireRole('any');
        $d = Validator::make(Request::body(), ['otp' => 'required|string|min:6|max:6']);
        OtpService::verify(Auth::$user['phone'], (string) $d['otp'], 'delete_account');
        $id = AccountService::requestDeletion((int) Auth::$user['id'], Auth::$user['phone'], 'app');
        Auth::revokeAll((int) Auth::$user['id']);
        Response::ok(['request_id' => $id, 'purge_on' => date('Y-m-d', strtotime('+7 days'))],
            'Your account will be deleted in 7 days. Log in again before then to cancel.');
    }

    /** GET /common/export - the user's own data as JSON */
    public static function export(): void
    {
        Auth::requireRole('any');
        RateLimiter::enforce('export:' . Auth::$user['id'], 3, 86400, 'You can download your data 3 times a day.');
        Response::ok(AccountService::export((int) Auth::$user['id']), 'Your data');
    }

    /** GET /common/branding */
    public static function branding(): void
    {
        Auth::requireRole('any');
        $t = Auth::$trainer;
        Response::ok([
            'app_name'    => setting('app_name', 'FitSmart'),
            'center_name' => $t['center_name'] ?? null,
            'logo_url'    => ImageService::url($t['logo_path'] ?? null),
            'brand_color' => $t['brand_color'] ?? null,
        ]);
    }

    /** POST /sync/batch {ops:[{id, op, payload}]} - flush the offline outbox in one call. */
    public static function syncBatch(): void
    {
        Auth::requireRole('any');
        $ops = array_slice((array) Request::input('ops', []), 0, 50);
        $results = [];
        foreach ($ops as $op) {
            $key = (string) ($op['id'] ?? '');
            $res = ['id' => $key, 'ok' => false];
            if (!preg_match('/^[A-Za-z0-9\-]{8,64}$/', $key)) {
                $res['error'] = 'BAD_ID';
                $results[] = $res;
                continue;
            }
            $done = DB::one('SELECT response_body FROM idempotency_keys WHERE idem_key = ? AND user_id = ?', [$key, Auth::$user['id']]);
            if ($done) {
                $results[] = json_decode($done['response_body'], true) ?: ['id' => $key, 'ok' => true];
                continue;
            }
            try {
                $p = (array) ($op['payload'] ?? []);
                $res['data'] = match ($op['op'] ?? '') {
                    'shake_tick'  => self::syncShake($p),
                    'water'       => self::syncWater($p),
                    'meal_manual' => self::syncMealManual($p),
                    default       => throw new ApiException('VALIDATION_FAILED', 'Unknown operation', 422),
                };
                $res['ok'] = true;
            } catch (ApiException $e) {
                $res['error'] = $e->errorCode;
                $res['message'] = $e->getMessage();
            }
            DB::run(
                'INSERT IGNORE INTO idempotency_keys (idem_key, user_id, endpoint, response_code, response_body) VALUES (?,?,?,?,?)',
                [$key, Auth::$user['id'], 'sync/' . ($op['op'] ?? ''), 200, json_encode($res)]
            );
            $results[] = $res;
        }
        Response::ok($results);
    }

    private static function syncShake(array $p): array
    {
        if (Auth::$role !== 'trainer') {
            throw ApiException::forbidden();
        }
        Auth::requireTrainerWritable();
        $trainee = Policy::trainerTrainee((int) ($p['trainee_id'] ?? 0));
        $date = (string) ($p['date'] ?? today());
        $minDate = date('Y-m-d', strtotime('-' . (int) setting('shake_undo_days', '3') . ' days'));
        if ($date > today() || $date < $minDate) {
            $date = today();
        }
        return WalletService::tickShake($trainee, $date, (int) Auth::$trainer['id']);
    }

    private static function syncWater(array $p): array
    {
        if (Auth::$role !== 'trainee') {
            throw ApiException::forbidden();
        }
        return TraineeController::addWater((int) ($p['ml'] ?? 250));
    }

    private static function syncMealManual(array $p): array
    {
        if (Auth::$role !== 'trainee') {
            throw ApiException::forbidden();
        }
        return TraineeController::createManualMeal($p);
    }
}
