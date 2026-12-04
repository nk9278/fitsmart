<?php
declare(strict_types=1);

/**
 * General app (self sign-up) users.
 * Flow: OTP -> PIN -> consent -> quick setup (club code, name, height/weight) -> home.
 * Daily tasks and reward points will be added on top of this profile.
 */
final class MemberController
{
    public const DEFAULT_STEP_GOAL = 10000;

    /** Public profile shape used by /member/profile, /member/home and /common/me. */
    public static function profileData(array $m): array
    {
        $weight = $m['weight_kg'] !== null ? (float) $m['weight_kg'] : null;
        $height = $m['height_cm'] !== null ? (float) $m['height_cm'] : null;
        $bmi = NutritionService::bmi($weight, $height);
        $targets = null;
        if ($m['onboarded_at'] && $weight && $height) {
            $s = self::suggest($m);
            $targets = [
                'kcal'      => (int) ($m['calorie_target'] ?: $s['kcal']),
                'protein_g' => $s['protein_g'],
                'carbs_g'   => $s['carbs_g'],
                'fat_g'     => $s['fat_g'],
                'water_ml'  => (int) ($m['water_target_ml'] ?: $s['water_ml']),
                'steps'     => (int) ($m['step_goal'] ?: self::DEFAULT_STEP_GOAL),
            ];
        }
        return [
            'id'             => (int) $m['id'],
            'name'           => $m['name'],
            'gender'         => $m['gender'],
            'dob'            => $m['dob'],
            'age'            => age_from_dob($m['dob']),
            'height_cm'      => $height,
            'weight_kg'      => $weight,
            'target_weight'  => $m['target_weight'] !== null ? (float) $m['target_weight'] : null,
            'goal'           => $m['goal'],
            'activity_level' => $m['activity_level'],
            'onboarded'      => $m['onboarded_at'] !== null,
            'bmi'            => $bmi,
            'bmi_label'      => self::bmiLabel($bmi),
            'targets'        => $targets,
            'reward_points'  => (int) $m['reward_points'],
        ];
    }

    /** GET /member/profile */
    public static function profile(): void
    {
        Response::ok(self::profileData(Auth::$member));
    }

    /**
     * POST /member/profile - first-time setup and later edits.
     * Only the name is required. Height, weight and the rest are optional:
     * fields that are sent are saved, fields that are left out stay as they are.
     */
    public static function saveProfile(): void
    {
        $consent = CommonController::consentState((int) Auth::$user['id'], 'member');
        if (!$consent['complete']) {
            throw new ApiException('CONSENT_REQUIRED', 'Please accept the privacy terms first.', 403);
        }
        $d = Validator::make(Request::body(), [
            'name'           => 'required|string|min:2|max:60',
            'gender'         => 'nullable|string|in:male,female,other',
            'dob'            => 'nullable|date',
            'height_cm'      => 'nullable|numeric|min:100|max:230',
            'weight_kg'      => 'nullable|numeric|min:25|max:250',
            'target_weight'  => 'nullable|numeric|min:25|max:250',
            'goal'           => 'nullable|string|in:weight_loss,maintain,muscle_gain',
            'activity_level' => 'nullable|string|in:sedentary,light,moderate,active,very_active',
        ]);
        if (!empty($d['dob'])) {
            $age = age_from_dob($d['dob']);
            if ($age === null || $age > 100 || strtotime($d['dob']) > time()) {
                throw ApiException::validation(['dob' => 'Please enter a valid date of birth.']);
            }
            if ($age < 18) {
                throw ApiException::validation(['dob' => 'FitSmart is for users 18 and older.']);
            }
        }
        foreach (['height_cm', 'weight_kg', 'target_weight'] as $k) {
            if (isset($d[$k])) {
                $d[$k] = round((float) $d[$k], 1);
            }
        }

        $row = $d; // only the fields that were sent
        $merged = array_merge(Auth::$member, $row);
        if (self::hasBody($merged)) {
            $s = self::suggest($merged);
            $row['calorie_target'] = $s['kcal'];
            $row['water_target_ml'] = $s['water_ml'];
        } else {
            $row['calorie_target'] = null;
            $row['water_target_ml'] = null;
        }
        $first = Auth::$member['onboarded_at'] === null;
        if ($first) {
            $row['onboarded_at'] = now();
        }
        DB::update('members', $row, 'id = :id', ['id' => Auth::$member['id']]);
        activity('member', (int) Auth::$member['id'], $first ? 'onboarded' : 'profile_updated');

        $m = DB::one('SELECT * FROM members WHERE id = ?', [Auth::$member['id']]);
        Response::ok(self::profileData($m), $first ? 'Welcome to FitSmart.' : 'Profile updated.');
    }

    /** GET /member/club?code=XXXXXX - shows which club a code belongs to before joining. */
    public static function clubCheck(): void
    {
        RateLimiter::enforce('club:check:' . Auth::$user['id'], 20, 3600, 'Too many tries. Please try again later.');
        $t = ClubService::find((string) ($_GET['code'] ?? ''));
        Response::ok(ClubService::publicInfo($t));
    }

    /**
     * POST /member/club/join {code}
     * Adds the member to the coach's club and switches the session to that club account.
     */
    public static function joinClub(): void
    {
        RateLimiter::enforce('club:join:' . Auth::$user['id'], 10, 3600, 'Too many tries. Please try again later.');
        $d = Validator::make(Request::body(), ['code' => 'required|string|max:12']);
        try {
            $t = ClubService::find($d['code']);
        } catch (ApiException $e) {
            throw ApiException::validation(['code' => $e->fields['club_code'] ?? $e->getMessage()]);
        }
        if ((int) $t['user_id'] === (int) Auth::$user['id']) {
            throw ApiException::validation(['code' => 'This is your own club code.']);
        }
        $traineeId = ClubService::join($t, Auth::$user, Auth::$member);

        $choice = AuthController::pickMembership((int) Auth::$user['id'], 'trainee', $traineeId);
        DB::run('UPDATE auth_tokens SET revoked_at = NOW() WHERE id = ?', [Auth::$token['id']]);
        $token = Auth::issue((int) Auth::$user['id'], $choice['role'], $choice['profile_id'], [
            'device_name' => Auth::$token['device_name'], 'platform' => Auth::$token['platform'],
        ]);
        Response::ok(
            AuthController::sessionPayload($token, $choice, (int) Auth::$user['id']) + ['club' => ClubService::publicInfo($t)],
            'You have joined ' . $t['center_name'] . '.'
        );
    }

    /**
     * POST /member/become-trainer {name, center_name, city, referral_code?, agree}
     * Registers this user (already logged in with OTP) as a trainer with a free trial,
     * creates their club code, and switches the session to the trainer account.
     * Monthly payment is set up later from the trainer's plan screen.
     */
    public static function becomeTrainer(): void
    {
        $d = Validator::make(Request::body(), [
            'name'          => 'required|string|min:2|max:100',
            'center_name'   => 'required|string|min:2|max:150',
            'city'          => 'required|string|min:2|max:80',
            'referral_code' => 'nullable|string|max:12',
            'agree'         => 'required|bool',
        ]);
        if (!$d['agree']) {
            throw ApiException::validation(['agree' => 'Please accept the terms and the trainer data processing terms.']);
        }
        $uid = (int) Auth::$user['id'];
        if (DB::val('SELECT id FROM trainers WHERE user_id = ? AND deleted_at IS NULL', [$uid])) {
            throw ApiException::validation(['center_name' => 'This number already has a trainer account. Use Switch account in your profile.']);
        }
        $ref = strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', (string) ($d['referral_code'] ?? '')));
        $referrer = $ref !== '' ? DB::one('SELECT id FROM trainers WHERE referral_code = ? AND deleted_at IS NULL', [$ref]) : null;
        if ($ref !== '' && !$referrer) {
            throw ApiException::validation(['referral_code' => 'This referral code is not valid.']);
        }

        $tid = DB::tx(static function () use ($d, $uid, $referrer) {
            do {
                $code = strtoupper(substr((string) preg_replace('/[^A-Z]/i', '', $d['center_name']) . 'FIT', 0, 3)) . random_int(1000, 9999);
            } while (DB::val('SELECT id FROM trainers WHERE referral_code = ?', [$code]));
            $tid = DB::insert('trainers', [
                'user_id' => $uid, 'name' => trim($d['name']), 'center_name' => trim($d['center_name']), 'city' => trim($d['city']),
                'state_code' => '09', 'referral_code' => $code, 'referred_by' => $referrer['id'] ?? null,
                'signup_source' => $referrer ? 'app-referral' : 'app',
            ]);
            PlanService::startTrial($tid);
            if ($referrer) {
                DB::insert('referrals', ['referrer_trainer_id' => $referrer['id'], 'referred_trainer_id' => $tid]);
            }
            $version = setting('policy_version', '2026-11');
            foreach (['terms_privacy', 'trainer_dpa'] as $p) {
                if (!DB::val('SELECT id FROM consents WHERE user_id = ? AND purpose = ? AND withdrawn_at IS NULL', [$uid, $p])) {
                    DB::insert('consents', ['user_id' => $uid, 'purpose' => $p, 'policy_version' => $version, 'ip' => client_ip(), 'device' => 'app-signup']);
                }
            }
            return $tid;
        });
        ClubService::codeFor(DB::one('SELECT * FROM trainers WHERE id = ?', [$tid]));
        activity('trainer', $tid, 'trial_signup_app');

        $choice = AuthController::pickMembership($uid, 'trainer', $tid);
        DB::run('UPDATE auth_tokens SET revoked_at = NOW() WHERE id = ?', [Auth::$token['id']]);
        $token = Auth::issue($uid, $choice['role'], $choice['profile_id'], [
            'device_name' => Auth::$token['device_name'], 'platform' => Auth::$token['platform'],
        ]);
        Response::ok(AuthController::sessionPayload($token, $choice, $uid), 'Your trainer account is ready. Your free trial has started.');
    }

    /** Points for each daily goal. Kept small and simple. */
    public const POINTS = ['steps' => 10, 'water' => 5, 'workout' => 10];
    public const WATER_GLASS_ML = 250;

    /**
     * POST /member/day {day, steps, water_glasses, workout_done}
     * The phone sends today's numbers; points are worked out here so they cannot be set directly.
     * Numbers only go up during a day (a late, smaller upload never removes points).
     */
    public static function saveDay(): void
    {
        $d = Validator::make(Request::body(), [
            'day'           => 'required|date',
            'steps'         => 'required|int|min:0|max:100000',
            'water_glasses' => 'required|int|min:0|max:30',
            'workout_done'  => 'nullable|bool',
        ]);
        // Only today or yesterday (late upload after midnight).
        if (!in_array($d['day'], [today(), date('Y-m-d', strtotime('-1 day'))], true)) {
            throw ApiException::validation(['day' => 'Only today can be updated.']);
        }
        $m = Auth::$member;
        $old = DB::one('SELECT * FROM member_days WHERE member_id = ? AND day = ?', [$m['id'], $d['day']]);
        $steps = max((int) $d['steps'], (int) ($old['steps'] ?? 0));
        $water = max((int) $d['water_glasses'], (int) ($old['water_glasses'] ?? 0));
        $workout = (int) (!empty($d['workout_done']) || !empty($old['workout_done']));

        $goals = self::goals($m);
        $points = ($steps >= $goals['steps'] ? self::POINTS['steps'] : 0)
            + ($water >= $goals['water_glasses'] ? self::POINTS['water'] : 0)
            + ($workout ? self::POINTS['workout'] : 0);

        DB::run(
            'INSERT INTO member_days (member_id, day, steps, water_glasses, workout_done, points) VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE steps = VALUES(steps), water_glasses = VALUES(water_glasses),
               workout_done = VALUES(workout_done), points = VALUES(points)',
            [$m['id'], $d['day'], $steps, $water, $workout, $points]
        );
        $total = (int) DB::val('SELECT COALESCE(SUM(points), 0) FROM member_days WHERE member_id = ?', [$m['id']]);
        DB::update('members', ['reward_points' => $total], 'id = :id', ['id' => $m['id']]);
        Response::ok(['points_today' => $points, 'reward_points' => $total, 'goals' => $goals]);
    }

    /** Daily goals for a member: steps, and water in 250 ml glasses. */
    public static function goals(array $m): array
    {
        $waterMl = (int) ($m['water_target_ml'] ?: 2000);
        return [
            'steps'         => (int) ($m['step_goal'] ?: self::DEFAULT_STEP_GOAL),
            'water_glasses' => (int) max(6, min(16, round($waterMl / self::WATER_GLASS_ML))),
            'points'        => self::POINTS,
        ];
    }

    /** POST /member/club/request {city, best_time?} - "I'm interested" in a nutrition club. */
    public static function clubRequest(): void
    {
        RateLimiter::enforce('club:request:' . Auth::$user['id'], 6, 86400, 'Your request is already with us. A coach will call you soon.');
        $d = Validator::make(Request::body(), [
            'city'      => 'required|string|min:2|max:80',
            'best_time' => 'nullable|string|max:20',
        ]);
        // Either a part of the day, or an exact slot "YYYY-MM-DD HH:MM" from the booking screen.
        $bt = $d['best_time'] ?? null;
        if ($bt !== null && !in_array($bt, ['morning', 'afternoon', 'evening'], true)) {
            $ts = DateTime::createFromFormat('Y-m-d H:i', $bt);
            if (!$ts || $ts->format('Y-m-d H:i') !== $bt || $ts->getTimestamp() < time() - 3600 || $ts->getTimestamp() > time() + 8 * 86400) {
                throw ApiException::validation(['best_time' => 'Please choose a time again.']);
            }
        }
        $open = DB::val("SELECT id FROM club_requests WHERE user_id = ? AND status IN ('new','contacted')", [Auth::$user['id']]);
        if ($open) {
            // A new time replaces the old one.
            DB::update('club_requests', ['city' => $d['city'], 'best_time' => $bt], 'id = :id', ['id' => $open]);
        } else {
            DB::insert('club_requests', [
                'user_id'   => Auth::$user['id'],
                'member_id' => Auth::$member['id'],
                'name'      => Auth::$member['name'] ?: 'Member',
                'phone'     => Auth::$user['phone'],
                'city'      => $d['city'],
                'best_time' => $bt,
            ]);
            activity('member', (int) Auth::$member['id'], 'club_requested');
        }
        Response::ok(null, 'Thank you. A coach near you will call you soon.');
    }

    private static function hasBody(array $m): bool
    {
        return !empty($m['height_cm']) && !empty($m['weight_kg']);
    }

    /** GET /member/home */
    public static function home(): void
    {
        $m = Auth::$member;
        $hour = (int) date('G');
        $greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
        $first = trim(explode(' ', (string) $m['name'])[0] ?? '');
        Response::ok([
            'greeting' => $first !== '' ? "$greet, $first" : $greet,
            'date'     => today(),
            'profile'  => self::profileData($m),
            'today'    => [
                'points_today' => (int) DB::val('SELECT points FROM member_days WHERE member_id = ? AND day = ?', [$m['id'], today()]),
            ],
            'goals'        => self::goals($m),
            'rewards_live' => true,
        ]);
    }

    /** Daily target suggestion from the member's profile (same formula as trainees). */
    private static function suggest(array $m): array
    {
        $s = NutritionService::suggest([
            'start_weight'   => $m['weight_kg'] ?? null,
            'height_cm'      => $m['height_cm'] ?? null,
            'dob'            => $m['dob'] ?? null,
            'gender'         => $m['gender'] ?? null,
            'activity_level' => $m['activity_level'] ?? 'light',
            'goal'           => $m['goal'] ?? 'maintain',
        ]);
        // Keep water advice sensible for very heavy users.
        $s['water_ml'] = (int) min(4000, $s['water_ml']);
        return $s;
    }

    /** BMI label using Asian cut-offs (WHO, 2004). */
    private static function bmiLabel(?float $bmi): ?string
    {
        if ($bmi === null) {
            return null;
        }
        return match (true) {
            $bmi < 18.5 => 'Below healthy range',
            $bmi < 23   => 'Healthy range',
            $bmi < 25   => 'Slightly above healthy range',
            default     => 'Above healthy range',
        };
    }
}
