<?php
declare(strict_types=1);

final class TrainerController
{
    private static function tid(): int
    {
        return (int) Auth::$trainer['id'];
    }

    // ------------------------------------------------------------------
    // Plan / home / dashboard
    // ------------------------------------------------------------------

    public static function planState(array $t, ?array $plan = null): array
    {
        $plan ??= PlanService::planOf($t);
        $end = $t['sub_status'] === 'trial' && !$t['sub_end_date'] ? $t['trial_ends_at'] : $t['sub_end_date'];
        $daysLeft = $end ? (int) ((strtotime($end) - strtotime(today())) / 86400) + 1 : 0;
        $active = PlanService::activeTraineeCount((int) $t['id']);
        return [
            'status'        => $t['sub_status'],
            'plan_name'     => $plan['name'],
            'is_trial'      => (bool) $plan['is_trial'],
            'end_date'      => $end,
            'days_left'     => max(0, $daysLeft),
            'grace_ends_at' => $t['grace_ends_at'],
            'trainee_limit' => (int) $plan['max_trainees'],
            'trainees_used' => $active,
            'usage_pct'     => (int) min(100, round($active * 100 / max(1, (int) $plan['max_trainees']))),
            'read_only'     => in_array($t['sub_status'], ['expired', 'blocked'], true),
            // No prices, buy buttons or links in the app (store policy). Text only.
            'billing_note'  => 'Your plan and billing are managed on the FitSmart website.',
        ];
    }

    /** GET /trainer/home - "Today" to-do list. */
    public static function home(): void
    {
        $tid = self::tid();
        $today = today();
        $active = (int) DB::val("SELECT COUNT(*) FROM trainees WHERE trainer_id = ? AND status = 'active' AND deleted_at IS NULL", [$tid]);
        $shakes = (int) DB::val('SELECT COUNT(*) FROM shake_logs WHERE trainer_id = ? AND log_date = ? AND active_key = 1', [$tid, $today]);
        $withPkg = (int) DB::val(
            "SELECT COUNT(DISTINCT p.trainee_id) FROM trainee_packages p JOIN trainees t ON t.id = p.trainee_id
             WHERE p.trainer_id = ? AND p.status = 'active' AND p.deleted_at IS NULL AND t.status = 'active' AND t.deleted_at IS NULL AND p.start_date <= ?",
            [$tid, $today]
        );
        $notLogged = DB::all(
            "SELECT t.id, t.name, t.photo_path FROM trainees t
             LEFT JOIN trainee_daily_summary s ON s.trainee_id = t.id AND s.sum_date = ?
             WHERE t.trainer_id = ? AND t.status = 'active' AND t.deleted_at IS NULL AND COALESCE(s.meals_count, 0) = 0
             ORDER BY t.name LIMIT 50",
            [$today, $tid]
        );
        $low = DB::all(
            "SELECT t.id, t.name, p.balance, p.shake_price FROM trainee_packages p JOIN trainees t ON t.id = p.trainee_id
             WHERE p.trainer_id = ? AND p.status IN ('active','completed') AND p.deleted_at IS NULL AND t.status = 'active'
             AND p.balance < p.shake_price * 3 ORDER BY p.balance ASC LIMIT 50",
            [$tid]
        );
        $ending = DB::all(
            "SELECT t.id, t.name, p.end_date FROM trainee_packages p JOIN trainees t ON t.id = p.trainee_id
             WHERE p.trainer_id = ? AND p.status = 'active' AND p.deleted_at IS NULL AND t.status = 'active'
             AND p.end_date BETWEEN ? AND DATE_ADD(?, INTERVAL 3 DAY) ORDER BY p.end_date LIMIT 50",
            [$tid, $today, $today]
        );
        $over = (int) DB::val('SELECT COUNT(*) FROM trainee_daily_summary WHERE trainer_id = ? AND sum_date = ? AND over_target = 1', [$tid, $today]);
        $monthIncome = (float) DB::val(
            'SELECT COALESCE(SUM(amount),0) FROM trainer_income WHERE trainer_id = ? AND deleted_at IS NULL AND received_on >= ?',
            [$tid, date('Y-m-01')]
        );
        $mini = fn(array $rows) => array_map(static fn($r) => [
            'id' => (int) $r['id'], 'name' => $r['name'],
        ] + (isset($r['balance']) ? ['balance' => money($r['balance'])] : [])
          + (isset($r['end_date']) ? ['end_date' => $r['end_date']] : []), $rows);

        $t = Auth::$trainer;
        $checklist = [
            ['key' => 'profile', 'title' => 'Complete centre profile', 'done' => !empty($t['address']) && !empty($t['city'])],
            ['key' => 'trainee', 'title' => 'Add your first trainee', 'done' => $active > 0],
            ['key' => 'shake',   'title' => 'Tick your first shake', 'done' => (bool) DB::val('SELECT 1 FROM shake_logs WHERE trainer_id = ? LIMIT 1', [$tid])],
        ];

        Response::ok([
            'greeting'       => self::greeting() . ', ' . explode(' ', (string) $t['name'])[0],
            'center_name'    => $t['center_name'],
            'plan'           => self::planState($t),
            'today'          => [
                'date'           => $today,
                'shakes_done'    => $shakes,
                'shakes_total'   => $withPkg,
                'active_trainees'=> $active,
                'logged_pct'     => $active ? (int) round(($active - count($notLogged)) * 100 / $active) : 0,
                'over_target'    => $over,
            ],
            'month_income'   => money($monthIncome),
            'todo'           => [
                'not_logged'  => $mini($notLogged),
                'low_balance' => $mini($low),
                'ending_soon' => $mini($ending),
            ],
            'checklist'      => $checklist,
            'show_checklist' => in_array(false, array_column($checklist, 'done'), true),
        ]);
    }

    private static function greeting(): string
    {
        $h = (int) date('G');
        return $h < 12 ? 'Good morning' : ($h < 17 ? 'Good afternoon' : 'Good evening');
    }

    /** GET /trainer/dashboard?range=7|30|90 - chart data for Reports. */
    public static function dashboard(): void
    {
        $tid = self::tid();
        $range = in_array((int) Request::query('range', 30), [7, 14, 30, 90], true) ? (int) Request::query('range', 30) : 30;
        $from = date('Y-m-d', strtotime('-' . ($range - 1) . ' days'));
        $days = [];
        for ($i = 0; $i < $range; $i++) {
            $days[date('Y-m-d', strtotime("$from +$i days"))] = 0;
        }
        $fill = static function (array $rows, string $k, string $v) use ($days): array {
            $out = $days;
            foreach ($rows as $r) {
                if (isset($out[$r[$k]])) {
                    $out[$r[$k]] = round((float) $r[$v], 2);
                }
            }
            $series = [];
            foreach ($out as $d => $val) {
                $series[] = ['date' => $d, 'value' => $val];
            }
            return $series;
        };
        $shakes = DB::all('SELECT log_date d, COUNT(*) v FROM shake_logs WHERE trainer_id = ? AND log_date >= ? AND active_key = 1 GROUP BY log_date', [$tid, $from]);
        $income = DB::all('SELECT received_on d, SUM(amount) v FROM trainer_income WHERE trainer_id = ? AND received_on >= ? AND deleted_at IS NULL GROUP BY received_on', [$tid, $from]);
        $adherence = DB::all(
            'SELECT sum_date d, ROUND(100 * SUM(meals_count > 0 AND over_target = 0) / NULLIF(COUNT(*),0)) v
             FROM trainee_daily_summary WHERE trainer_id = ? AND sum_date >= ? GROUP BY sum_date',
            [$tid, $from]
        );
        $newPk = (int) DB::val('SELECT COUNT(*) FROM trainee_packages WHERE trainer_id = ? AND start_date >= ? AND deleted_at IS NULL', [$tid, $from]);
        $endPk = (int) DB::val('SELECT COUNT(*) FROM trainee_packages WHERE trainer_id = ? AND end_date BETWEEN ? AND CURDATE() AND deleted_at IS NULL', [$tid, $from]);
        $byCat = DB::all('SELECT category, SUM(amount) total FROM trainer_income WHERE trainer_id = ? AND received_on >= ? AND deleted_at IS NULL GROUP BY category', [$tid, $from]);
        $expense = (float) DB::val('SELECT COALESCE(SUM(amount),0) FROM trainer_expenses WHERE trainer_id = ? AND spent_on >= ? AND deleted_at IS NULL', [$tid, $from]);

        $incomeSeries = $fill($income, 'd', 'v');
        Response::ok([
            'range'          => $range,
            'shakes'         => $fill($shakes, 'd', 'v'),
            'income'         => $incomeSeries,
            'adherence'      => $fill($adherence, 'd', 'v'),
            'packages'       => ['new' => $newPk, 'ended' => $endPk],
            'income_by_category' => array_map(static fn($r) => ['category' => $r['category'], 'total' => money($r['total'])], $byCat),
            'totals'         => [
                'income'  => money(array_sum(array_column($incomeSeries, 'value'))),
                'expense' => money($expense),
                'shakes'  => array_sum(array_column($fill($shakes, 'd', 'v'), 'value')),
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // Trainees
    // ------------------------------------------------------------------

    /** GET /trainer/trainees */
    public static function trainees(): void
    {
        $tid = self::tid();
        [$page, $per, $off] = Request::page();
        $where = ['t.trainer_id = ?', 't.deleted_at IS NULL'];
        $args = [$tid];
        $status = Request::query('status', 'active');
        if ($status !== 'all') {
            $where[] = 't.status = ?';
            $args[] = in_array($status, ['active', 'paused', 'completed', 'left'], true) ? $status : 'active';
        }
        if ($g = Request::query('goal')) {
            $where[] = 't.goal = ?';
            $args[] = $g;
        }
        if ($gen = Request::query('gender')) {
            $where[] = 't.gender = ?';
            $args[] = $gen;
        }
        if ($q = Request::query('q')) {
            $where[] = '(t.name LIKE ? OR u.phone LIKE ?)';
            $args[] = '%' . $q . '%';
            $args[] = '%' . preg_replace('/\D/', '', $q) . '%';
        }
        if ($from = Request::query('joined_from')) {
            $where[] = 't.joined_on >= ?';
            $args[] = $from;
        }
        if ($to = Request::query('joined_to')) {
            $where[] = 't.joined_on <= ?';
            $args[] = $to;
        }
        switch (Request::query('filter')) {
            case 'not_logged':
                $where[] = 'COALESCE(s.meals_count,0) = 0';
                break;
            case 'over_target':
                $where[] = 's.over_target = 1';
                break;
            case 'low_balance':
                $where[] = 'p.id IS NOT NULL AND p.balance < p.shake_price * 3';
                break;
            case 'ending_soon':
                $days = in_array((int) Request::query('days', 7), [3, 7, 15], true) ? (int) Request::query('days', 7) : 7;
                $where[] = "p.status = 'active' AND p.end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL $days DAY)";
                break;
            case 'shake_pending':
                $where[] = "p.status = 'active' AND COALESCE(s.shake_taken,0) = 0";
                break;
        }
        $sort = match (Request::query('sort', 'name')) {
            'joined'  => 't.joined_on DESC',
            'balance' => 'p.balance ASC',
            'lost'    => '(t.start_weight - COALESCE(lw.weight, t.start_weight)) DESC',
            default   => 't.name ASC',
        };
        $from = "FROM trainees t JOIN users u ON u.id = t.user_id
            LEFT JOIN trainee_daily_summary s ON s.trainee_id = t.id AND s.sum_date = CURDATE()
            LEFT JOIN trainee_packages p ON p.id = (SELECT id FROM trainee_packages WHERE trainee_id = t.id AND deleted_at IS NULL
                 AND status IN ('active','completed') ORDER BY (status='active') DESC, id DESC LIMIT 1)
            LEFT JOIN body_metrics lw ON lw.id = (SELECT id FROM body_metrics WHERE trainee_id = t.id AND weight IS NOT NULL AND deleted_at IS NULL ORDER BY measured_on DESC, id DESC LIMIT 1)
            WHERE " . implode(' AND ', $where);
        $total = (int) DB::val("SELECT COUNT(*) $from", $args);
        $rows = DB::all(
            "SELECT t.id, t.name, u.phone, t.photo_path, t.avatar_color, t.status, t.goal, t.start_weight, t.joined_on, t.first_login_at,
                    s.kcal, s.target_kcal, s.meals_count, s.shake_taken, s.over_target,
                    p.id pkg_id, p.balance, p.shake_price, p.end_date, p.status pkg_status, lw.weight current_weight
             $from ORDER BY $sort LIMIT $per OFFSET $off",
            $args
        );
        $items = array_map(static fn($r) => [
            'id'             => (int) $r['id'],
            'name'           => $r['name'],
            'phone'          => $r['phone'],
            'photo_url'      => ImageService::url($r['photo_path']),
            'avatar_color'   => $r['avatar_color'],
            'status'         => $r['status'],
            'goal'           => $r['goal'],
            'app_joined'     => $r['first_login_at'] !== null,
            'today'          => [
                'kcal'        => (int) ($r['kcal'] ?? 0),
                'target_kcal' => $r['target_kcal'] !== null ? (int) $r['target_kcal'] : null,
                'meals'       => (int) ($r['meals_count'] ?? 0),
                'shake_taken' => (bool) ($r['shake_taken'] ?? false),
                'over_target' => (bool) ($r['over_target'] ?? false),
            ],
            'package'        => $r['pkg_id'] ? [
                'id' => (int) $r['pkg_id'], 'balance' => money($r['balance']), 'end_date' => $r['end_date'],
                'status' => $r['pkg_status'], 'low_balance' => (float) $r['balance'] < (float) $r['shake_price'] * 3,
            ] : null,
            'weight_lost'    => ($r['start_weight'] && $r['current_weight']) ? round((float) $r['start_weight'] - (float) $r['current_weight'], 1) : 0.0,
        ], $rows);
        Response::paged($items, $total, $page, $per);
    }

    /** POST /trainer/trainees - step 1 needs only name + phone. */
    public static function traineeCreate(): void
    {
        Auth::requireTrainerWritable();
        $d = Validator::make(Request::body(), [
            'name'           => 'required|string|min:2|max:100',
            'phone'          => 'required|phone',
            'gender'         => 'nullable|string|in:male,female,other',
            'dob'            => 'nullable|date',
            'height_cm'      => 'nullable|numeric|min:90|max:250',
            'start_weight'   => 'nullable|numeric|min:25|max:300',
            'target_weight'  => 'nullable|numeric|min:25|max:300',
            'goal'           => 'nullable|string|in:weight_loss,weight_gain,healthy_life,muscle_gain',
            'activity_level' => 'nullable|string|in:sedentary,light,moderate,active,very_active',
            'diet_type'      => 'nullable|string|in:veg,nonveg,egg',
            'address'        => 'nullable|string|max:255',
            'informed_trainee' => 'required|bool',
        ]);
        if (!$d['informed_trainee']) {
            throw ApiException::validation(['informed_trainee' => 'Please confirm you have told the trainee that their data will be stored in FitSmart.']);
        }
        if (!empty($d['dob']) && age_from_dob($d['dob']) < 18) {
            throw ApiException::validation(['dob' => 'Trainees must be 18 or older to use the app.']);
        }
        $tid = self::createTrainee($d);
        activity('trainer', self::tid(), 'trainee_added', 'trainees', $tid);
        Response::ok(['id' => $tid, 'invite' => self::inviteFor($tid)], 'Trainee added. Share the app link with them on WhatsApp.');
    }

    /** Shared by "add trainee" and "convert lead". Returns trainee id. */
    private static function createTrainee(array $d): int
    {
        $t = Auth::$trainer;
        return DB::tx(static function () use ($d, $t) {
            PlanService::assertCanAddTrainee($t);
            $user = DB::one('SELECT * FROM users WHERE phone = ?', [$d['phone']]);
            if ($user && $user['status'] !== 'active') {
                throw ApiException::validation(['phone' => 'This number cannot be added right now.']);
            }
            $uid = $user ? (int) $user['id'] : DB::insert('users', ['phone' => $d['phone']]);
            $exists = DB::one('SELECT id, status, deleted_at FROM trainees WHERE trainer_id = ? AND user_id = ?', [$t['id'], $uid]);
            if ($exists && $exists['deleted_at'] === null && $exists['status'] !== 'left') {
                throw new ApiException('DUPLICATE', 'This number is already your trainee.', 409, [], ['trainee_id' => (int) $exists['id']]);
            }
            $colors = ['#4DA3FF', '#FF7A45', '#7C5CFF', '#22C55E', '#F5A524', '#FF5C8A', '#14B8A6'];
            $row = [
                'name'           => $d['name'],
                'gender'         => $d['gender'] ?? null,
                'dob'            => $d['dob'] ?? null,
                'height_cm'      => $d['height_cm'] ?? null,
                'start_weight'   => $d['start_weight'] ?? null,
                'target_weight'  => $d['target_weight'] ?? null,
                'goal'           => $d['goal'] ?? 'weight_loss',
                'activity_level' => $d['activity_level'] ?? 'light',
                'diet_type'      => $d['diet_type'] ?? null,
                'address'        => $d['address'] ?? null,
                'status'         => 'active',
                'joined_on'      => today(),
                'deleted_at'     => null,
            ];
            if ($exists) {
                DB::update('trainees', $row, 'id = :id', ['id' => $exists['id']]);
                $id = (int) $exists['id'];
            } else {
                $id = DB::insert('trainees', $row + ['user_id' => $uid, 'trainer_id' => $t['id'], 'avatar_color' => $colors[array_rand($colors)]]);
            }
            if (!empty($d['start_weight'])) {
                DB::insert('body_metrics', ['trainer_id' => $t['id'], 'trainee_id' => $id, 'measured_on' => today(), 'weight' => $d['start_weight'], 'entered_by' => 'trainer']);
            }
            PlanService::updatePeak((int) $t['id']);
            if ((int) $t['onboarding_step'] < 2) {
                DB::update('trainers', ['onboarding_step' => 2], 'id = :id', ['id' => $t['id']]);
            }
            return $id;
        });
    }

    private static function inviteFor(int $traineeId): array
    {
        $row = DB::one('SELECT t.name, u.phone FROM trainees t JOIN users u ON u.id = t.user_id WHERE t.id = ?', [$traineeId]);
        $link = app_url('get-app.php') . '?ref=' . rawurlencode(Auth::$trainer['referral_code']);
        $text = sprintf(
            "Hi %s, %s has added you to the FitSmart app. Download: %s\nLog in with your number %s and the OTP you receive.",
            $row['name'],
            Auth::$trainer['center_name'],
            $link,
            $row['phone']
        );
        return ['text' => $text, 'link' => $link, 'whatsapp_url' => 'https://wa.me/91' . $row['phone'] . '?text=' . rawurlencode($text)];
    }

    /** GET /trainer/trainees/{id}/invite */
    public static function traineeInvite(array $p): void
    {
        Policy::trainerTrainee($p['id']);
        Response::ok(self::inviteFor($p['id']));
    }

    /** GET /trainer/trainees/{id} */
    public static function traineeShow(array $p): void
    {
        $t = Policy::trainerTrainee($p['id']);
        Response::ok(self::traineeDetail($t));
    }

    public static function traineeDetail(array $t): array
    {
        $tid = (int) $t['id'];
        $phone = DB::val('SELECT phone FROM users WHERE id = ?', [$t['user_id']]);
        $latest = DB::one('SELECT weight, measured_on FROM body_metrics WHERE trainee_id = ? AND weight IS NOT NULL AND deleted_at IS NULL ORDER BY measured_on DESC, id DESC LIMIT 1', [$tid]);
        $today = DB::one('SELECT * FROM trainee_daily_summary WHERE trainee_id = ? AND sum_date = CURDATE()', [$tid]);
        $target = NutritionService::targetFor($tid);
        $w = $latest ? (float) $latest['weight'] : ($t['start_weight'] ? (float) $t['start_weight'] : null);
        return [
            'id'              => $tid,
            'name'            => $t['name'],
            'phone'           => $phone,
            'gender'          => $t['gender'],
            'dob'             => $t['dob'],
            'age'             => age_from_dob($t['dob']),
            'height_cm'       => $t['height_cm'] !== null ? (float) $t['height_cm'] : null,
            'start_weight'    => $t['start_weight'] !== null ? (float) $t['start_weight'] : null,
            'target_weight'   => $t['target_weight'] !== null ? (float) $t['target_weight'] : null,
            'current_weight'  => $w,
            'weight_lost'     => ($t['start_weight'] && $w) ? round((float) $t['start_weight'] - $w, 1) : 0.0,
            'bmi'             => NutritionService::bmi($w, $t['height_cm'] ? (float) $t['height_cm'] : null),
            'goal'            => $t['goal'],
            'activity_level'  => $t['activity_level'],
            'diet_type'       => $t['diet_type'],
            'address'         => $t['address'],
            'photo_url'       => ImageService::url($t['photo_path']),
            'avatar_color'    => $t['avatar_color'],
            'status'          => $t['status'],
            'joined_on'       => $t['joined_on'],
            'app_joined'      => $t['first_login_at'] !== null,
            'profile_complete'=> $t['gender'] && $t['height_cm'] && $t['start_weight'] && $target,
            'streak'          => SummaryService::streak($tid),
            'today'           => [
                'kcal'        => (int) ($today['kcal'] ?? 0),
                'protein_g'   => (float) ($today['protein_g'] ?? 0),
                'carbs_g'     => (float) ($today['carbs_g'] ?? 0),
                'fat_g'       => (float) ($today['fat_g'] ?? 0),
                'water_ml'    => (int) ($today['water_ml'] ?? 0),
                'meals'       => (int) ($today['meals_count'] ?? 0),
                'shake_taken' => (bool) ($today['shake_taken'] ?? false),
            ],
            'targets'         => $target ? array_map('intval', array_intersect_key($target, array_flip(['kcal', 'protein_g', 'carbs_g', 'fat_g', 'water_ml']))) : null,
            'package'         => WalletService::packageView(WalletService::activePackage($tid)),
            'meal_plan'       => DB::one(
                'SELECT m.id, m.title, m.kcal FROM trainee_meal_plans tm JOIN meal_plan_templates m ON m.id = tm.template_id
                 WHERE tm.trainee_id = ? AND tm.is_active = 1 ORDER BY tm.id DESC LIMIT 1',
                [$tid]
            ),
        ];
    }

    /** PUT /trainer/trainees/{id} */
    public static function traineeUpdate(array $p): void
    {
        Auth::requireTrainerWritable();
        Policy::trainerTrainee($p['id']);
        $d = Validator::make(Request::body(), [
            'name'           => 'nullable|string|min:2|max:100',
            'gender'         => 'nullable|string|in:male,female,other',
            'dob'            => 'nullable|date',
            'height_cm'      => 'nullable|numeric|min:90|max:250',
            'start_weight'   => 'nullable|numeric|min:25|max:300',
            'target_weight'  => 'nullable|numeric|min:25|max:300',
            'goal'           => 'nullable|string|in:weight_loss,weight_gain,healthy_life,muscle_gain',
            'activity_level' => 'nullable|string|in:sedentary,light,moderate,active,very_active',
            'diet_type'      => 'nullable|string|in:veg,nonveg,egg',
            'address'        => 'nullable|string|max:255',
            'allow_self_weight' => 'nullable|bool',
        ]);
        $d = array_filter($d, static fn($v) => $v !== null);
        if (!empty($d['dob']) && age_from_dob($d['dob']) < 18) {
            throw ApiException::validation(['dob' => 'Trainees must be 18 or older.']);
        }
        if ($d) {
            DB::update('trainees', $d, 'id = :id', ['id' => $p['id']]);
        }
        Response::ok(self::traineeDetail(Policy::trainerTrainee($p['id'])), 'Saved.');
    }

    /** POST /trainer/trainees/{id}/status {status} */
    public static function traineeStatus(array $p): void
    {
        Auth::requireTrainerWritable();
        $t = Policy::trainerTrainee($p['id']);
        $d = Validator::make(Request::body(), ['status' => 'required|string|in:active,paused,completed,left']);
        DB::tx(static function () use ($t, $d) {
            if ($d['status'] === 'active' && $t['status'] !== 'active') {
                PlanService::assertCanAddTrainee(Auth::$trainer);
            }
            DB::update('trainees', ['status' => $d['status']], 'id = :id', ['id' => $t['id']]);
            if ($d['status'] === 'left') {
                // trainee leaves: their app access to this centre ends immediately
                DB::run("UPDATE auth_tokens SET revoked_at = NOW() WHERE active_role = 'trainee' AND profile_id = ? AND revoked_at IS NULL", [$t['id']]);
            }
            PlanService::updatePeak((int) Auth::$trainer['id']);
        });
        Response::ok(['status' => $d['status']], 'Status updated.');
    }

    /** GET /trainer/trainees/{id}/meals?date= */
    public static function traineeMeals(array $p): void
    {
        Policy::trainerTrainee($p['id']);
        $date = self::dateParam();
        Response::ok(TraineeController::mealsFor($p['id'], $date));
    }

    /** GET /trainer/trainees/{id}/progress?range= */
    public static function traineeProgress(array $p): void
    {
        $t = Policy::trainerTrainee($p['id']);
        Response::ok(TraineeController::progressFor($t, (string) Request::query('range', '30d')));
    }

    /** POST /trainer/trainees/{id}/metrics */
    public static function traineeMetrics(array $p): void
    {
        Auth::requireTrainerWritable();
        $t = Policy::trainerTrainee($p['id']);
        $d = Validator::make(Request::body(), [
            'measured_on'   => 'nullable|date',
            'weight'        => 'nullable|numeric|min:25|max:300',
            'waist'         => 'nullable|numeric|min:30|max:250',
            'chest'         => 'nullable|numeric|min:30|max:250',
            'hip'           => 'nullable|numeric|min:30|max:250',
            'arm'           => 'nullable|numeric|min:10|max:100',
            'body_fat'      => 'nullable|numeric|min:2|max:70',
            'visceral_fat'  => 'nullable|numeric|min:1|max:60',
            'muscle_pct'    => 'nullable|numeric|min:5|max:80',
            'metabolic_age' => 'nullable|int|min:10|max:100',
            'bmr'           => 'nullable|int|min:600|max:5000',
        ]);
        $d = array_filter($d, static fn($v) => $v !== null);
        if (count(array_diff_key($d, ['measured_on' => 1])) === 0) {
            throw ApiException::validation(['weight' => 'Enter at least one measurement.']);
        }
        $date = $d['measured_on'] ?? today();
        if ($date > today()) {
            throw ApiException::validation(['measured_on' => 'Date cannot be in the future.']);
        }
        $id = DB::insert('body_metrics', $d + ['trainer_id' => self::tid(), 'trainee_id' => $t['id'], 'measured_on' => $date, 'entered_by' => 'trainer']);
        $suggest = null;
        if (!empty($d['weight'])) {
            $target = NutritionService::targetFor((int) $t['id']);
            $s = NutritionService::suggest($t, (float) $d['weight']);
            $prevW = (float) (DB::val('SELECT weight FROM body_metrics WHERE trainee_id = ? AND id <> ? AND weight IS NOT NULL ORDER BY measured_on DESC, id DESC LIMIT 1', [$t['id'], $id]) ?? $t['start_weight']);
            if ($target && abs($prevW - (float) $d['weight']) >= 2 && abs($s['kcal'] - (int) $target['kcal']) >= 50) {
                $suggest = $s; // suggest only; trainer decides
            }
        }
        Response::ok(['id' => $id, 'suggested_targets' => $suggest], 'Measurement saved.');
    }

    /** POST /trainer/trainees/{id}/body-photo (multipart: photo) - private, never sent to AI */
    public static function traineeBodyPhoto(array $p): void
    {
        Auth::requireTrainerWritable();
        $t = Policy::trainerTrainee($p['id']);
        $f = Request::file('photo');
        if (!$f) {
            throw ApiException::validation(['photo' => 'Please choose a photo.']);
        }
        $stored = ImageService::store($f, 'body', 1024, false);
        $id = DB::insert('body_metrics', [
            'trainer_id' => self::tid(), 'trainee_id' => $t['id'], 'measured_on' => today(),
            'body_photo_path' => $stored['path'], 'entered_by' => 'trainer',
        ]);
        Response::ok(['id' => $id, 'url' => ImageService::url($stored['path'], 900)], 'Photo saved privately.');
    }

    /** GET /trainer/trainees/{id}/targets/suggest */
    public static function targetSuggest(array $p): void
    {
        $t = Policy::trainerTrainee($p['id']);
        $w = DB::val('SELECT weight FROM body_metrics WHERE trainee_id = ? AND weight IS NOT NULL ORDER BY measured_on DESC, id DESC LIMIT 1', [$t['id']]);
        Response::ok(NutritionService::suggest($t, $w !== null ? (float) $w : null));
    }

    /** PUT /trainer/trainees/{id}/targets */
    public static function targetUpdate(array $p): void
    {
        Auth::requireTrainerWritable();
        $t = Policy::trainerTrainee($p['id']);
        $d = Validator::make(Request::body(), [
            'kcal'      => 'required|int|min:800|max:6000',
            'protein_g' => 'nullable|int|min:0|max:500',
            'carbs_g'   => 'nullable|int|min:0|max:900',
            'fat_g'     => 'nullable|int|min:0|max:400',
            'water_ml'  => 'nullable|int|min:500|max:8000',
        ]);
        $floor = NutritionService::floorFor($t['gender']);
        $warning = $d['kcal'] < $floor ? "This is below the usual safe minimum of $floor kcal. Make sure this is supervised." : null;
        $k = (int) $d['kcal'];
        DB::insert('nutrition_targets', [
            'trainer_id'     => self::tid(),
            'trainee_id'     => $t['id'],
            'kcal'           => $k,
            'protein_g'      => $d['protein_g'] ?? (int) round($k * 0.30 / 4),
            'carbs_g'        => $d['carbs_g'] ?? (int) round($k * 0.40 / 4),
            'fat_g'          => $d['fat_g'] ?? (int) round($k * 0.30 / 9),
            'water_ml'       => $d['water_ml'] ?? 3000,
            'effective_from' => today(),
        ]);
        SummaryService::recompute((int) $t['id'], today());
        Response::ok(['targets' => NutritionService::targetFor((int) $t['id']), 'warning' => $warning], 'Targets saved.');
    }

    // ------------------------------------------------------------------
    // Packages (ledger)
    // ------------------------------------------------------------------

    /** POST /trainer/trainees/{id}/packages */
    public static function packageCreate(array $p): void
    {
        Auth::requireTrainerWritable();
        $t = Policy::trainerTrainee($p['id']);
        $d = Validator::make(Request::body(), [
            'package_name'    => 'nullable|string|max:100',
            'amount'          => 'required|numeric|min:1|max:500000',
            'amount_received' => 'nullable|numeric|min:0|max:500000',
            'shake_price'     => 'nullable|numeric|min:1|max:5000',
            'start_date'      => 'nullable|date',
            'end_date'        => 'nullable|date',
            'duration_days'   => 'nullable|int|min:1|max:730',
            'mode'            => 'nullable|string|in:cash,upi,card,bank,other',
            'carry_forward'   => 'nullable|bool',
            'allow_credit'    => 'nullable|bool',
        ]);
        if (isset($d['amount_received']) && $d['amount_received'] > $d['amount']) {
            throw ApiException::validation(['amount_received' => 'Received amount cannot be more than the package amount.']);
        }
        $pkg = WalletService::createPackage(Auth::$trainer, $t, $d);
        Response::ok(WalletService::packageView($pkg), 'Package created.');
    }

    /** POST /trainer/packages/{id}/topup {amount, amount_received?, mode?} */
    public static function packageTopup(array $p): void
    {
        Auth::requireTrainerWritable();
        Policy::trainerPackage($p['id']);
        $d = Validator::make(Request::body(), [
            'amount' => 'required|numeric|min:1|max:500000', 'amount_received' => 'nullable|numeric|min:0|max:500000',
            'mode' => 'nullable|string|in:cash,upi,card,bank,other',
        ]);
        $pkg = WalletService::topup($p['id'], (float) $d['amount'], (float) ($d['amount_received'] ?? $d['amount']), $d['mode'] ?? 'cash', self::tid());
        Response::ok(WalletService::packageView($pkg), 'Package topped up.');
    }

    /** POST /trainer/packages/{id}/refund {amount, reason} */
    public static function packageRefund(array $p): void
    {
        Auth::requireTrainerWritable();
        Policy::trainerPackage($p['id']);
        $d = Validator::make(Request::body(), ['amount' => 'required|numeric|min:1', 'reason' => 'required|string|min:3|max:200']);
        $pkg = WalletService::refund($p['id'], (float) $d['amount'], $d['reason'], self::tid());
        Response::ok(WalletService::packageView($pkg), 'Refund recorded.');
    }

    /** POST /trainer/packages/{id}/adjust {amount (+/-), reason} */
    public static function packageAdjust(array $p): void
    {
        Auth::requireTrainerWritable();
        Policy::trainerPackage($p['id']);
        $d = Validator::make(Request::body(), ['amount' => 'required|numeric|min:-500000|max:500000', 'reason' => 'required|string|min:3|max:200']);
        if ((float) $d['amount'] == 0.0) {
            throw ApiException::validation(['amount' => 'Amount cannot be zero.']);
        }
        $pkg = WalletService::adjust($p['id'], (float) $d['amount'], $d['reason'], 'trainer', self::tid());
        Response::ok(WalletService::packageView($pkg), 'Adjustment saved.');
    }

    /** PUT /trainer/packages/{id} {package_name?, end_date?, shake_price?, allow_credit?} */
    public static function packageUpdate(array $p): void
    {
        Auth::requireTrainerWritable();
        $pkg = Policy::trainerPackage($p['id']);
        $d = Validator::make(Request::body(), [
            'package_name' => 'nullable|string|max:100', 'end_date' => 'nullable|date',
            'shake_price' => 'nullable|numeric|min:1|max:5000', 'allow_credit' => 'nullable|bool',
        ]);
        $d = array_filter($d, static fn($v) => $v !== null);
        if (isset($d['end_date']) && $d['end_date'] < $pkg['start_date']) {
            throw ApiException::validation(['end_date' => 'End date must be after the start date.']);
        }
        if (isset($d['end_date']) && $d['end_date'] >= today() && $pkg['status'] === 'expired') {
            $d['status'] = 'active';
        }
        if ($d) {
            DB::update('trainee_packages', $d, 'id = :id', ['id' => $pkg['id']]);
        }
        Response::ok(WalletService::packageView(Policy::trainerPackage($p['id'])), 'Package updated. New shake price applies to future shakes only.');
    }

    /** GET /trainer/packages/{id}/ledger */
    public static function packageLedger(array $p): void
    {
        Policy::trainerPackage($p['id']);
        $rows = DB::all('SELECT id, type, amount, balance_after, reason, created_at FROM package_transactions WHERE package_id = ? ORDER BY id DESC LIMIT 200', [$p['id']]);
        Response::ok(array_map(static fn($r) => [
            'id' => (int) $r['id'], 'type' => $r['type'], 'amount' => money($r['amount']),
            'balance_after' => money($r['balance_after']), 'reason' => $r['reason'], 'created_at' => $r['created_at'],
        ], $rows));
    }

    /** PUT /trainer/meals/{id} - trainer override */
    public static function mealUpdate(array $p): void
    {
        Auth::requireTrainerWritable();
        $m = Policy::trainerMeal($p['id']);
        $d = Validator::make(Request::body(), [
            'kcal' => 'required|int|min:0|max:5000', 'protein_g' => 'nullable|numeric|min:0|max:500',
            'carbs_g' => 'nullable|numeric|min:0|max:900', 'fat_g' => 'nullable|numeric|min:0|max:400',
            'note' => 'nullable|string|max:255',
        ]);
        DB::update('meal_logs', [
            'kcal' => $d['kcal'], 'protein_g' => $d['protein_g'] ?? $m['protein_g'], 'carbs_g' => $d['carbs_g'] ?? $m['carbs_g'],
            'fat_g' => $d['fat_g'] ?? $m['fat_g'], 'note' => $d['note'] ?? $m['note'], 'trainer_edited' => 1,
            'status' => in_array($m['status'], ['confirmed', 'manual'], true) ? $m['status'] : 'confirmed',
        ], 'id = :id', ['id' => $m['id']]);
        SummaryService::recompute((int) $m['trainee_id'], $m['log_date']);
        Response::ok(null, 'Meal updated (marked as trainer edited).');
    }

    // ------------------------------------------------------------------
    // Shakes
    // ------------------------------------------------------------------

    private static function dateParam(string $key = 'date'): string
    {
        $date = (string) Request::input($key, today());
        $d = DateTime::createFromFormat('Y-m-d', $date);
        return ($d && $d->format('Y-m-d') === $date) ? $date : today();
    }

    /** GET /trainer/shakes?date=&filter=pending|done&q= */
    public static function shakes(): void
    {
        $tid = self::tid();
        $date = self::dateParam();
        $args = [$date, $tid, $date];
        $extra = '';
        if ($q = Request::query('q')) {
            $extra .= ' AND t.name LIKE ?';
            $args[] = '%' . $q . '%';
        }
        $rows = DB::all(
            "SELECT t.id, t.name, t.photo_path, t.avatar_color, sl.id shake_id, sl.amount,
                    p.id pkg_id, p.balance, p.shake_price, p.end_date, p.status pkg_status, p.allow_credit
             FROM trainees t
             LEFT JOIN shake_logs sl ON sl.trainee_id = t.id AND sl.log_date = ? AND sl.active_key = 1
             LEFT JOIN trainee_packages p ON p.id = (SELECT id FROM trainee_packages WHERE trainee_id = t.id AND deleted_at IS NULL
                   AND status IN ('active','completed') ORDER BY (status='active') DESC, id DESC LIMIT 1)
             WHERE t.trainer_id = ? AND t.status = 'active' AND t.deleted_at IS NULL AND (p.id IS NOT NULL OR sl.id IS NOT NULL)
               AND (p.start_date IS NULL OR p.start_date <= ?) $extra
             ORDER BY (sl.id IS NOT NULL), t.name",
            $args
        );
        $filter = Request::query('filter');
        $items = [];
        foreach ($rows as $r) {
            $done = $r['shake_id'] !== null;
            if (($filter === 'pending' && $done) || ($filter === 'done' && !$done)) {
                continue;
            }
            $bal = (float) ($r['balance'] ?? 0);
            $price = (float) ($r['shake_price'] ?? 0);
            $items[] = [
                'trainee_id'  => (int) $r['id'],
                'name'        => $r['name'],
                'photo_url'   => ImageService::url($r['photo_path']),
                'avatar_color'=> $r['avatar_color'],
                'ticked'      => $done,
                'shake_id'    => $done ? (int) $r['shake_id'] : null,
                'balance'     => money($bal),
                'shake_price' => money($price),
                'can_tick'    => !$done && $r['pkg_id'] && $r['end_date'] >= $date && ($bal >= $price || (int) $r['allow_credit'] === 1),
                'warning'     => !$r['pkg_id'] ? 'No package' : ($r['end_date'] < $date ? 'Package ended' : ($bal < $price ? 'Low balance' : null)),
            ];
        }
        Response::ok([
            'date'  => $date,
            'done'  => count(array_filter($items, static fn($i) => $i['ticked'])),
            'total' => count($items),
            'items' => $items,
        ]);
    }

    /** POST /trainer/shakes {trainee_id, date?} (Idempotency-Key supported) */
    public static function shakeTick(): void
    {
        Auth::requireTrainerWritable();
        $d = Validator::make(Request::body(), ['trainee_id' => 'required|int', 'date' => 'nullable|date']);
        $t = Policy::trainerTrainee((int) $d['trainee_id']);
        $date = $d['date'] ?? today();
        $min = date('Y-m-d', strtotime('-' . (int) setting('shake_undo_days', '3') . ' days'));
        if ($date > today() || $date < $min) {
            throw ApiException::validation(['date' => 'You can tick shakes for today or the last few days only.']);
        }
        $row = WalletService::tickShake($t, $date, self::tid());
        if ((int) Auth::$trainer['onboarding_step'] < 3) {
            DB::update('trainers', ['onboarding_step' => 3], 'id = :id', ['id' => self::tid()]);
        }
        Response::ok([
            'shake_id' => (int) $row['id'], 'trainee_id' => (int) $t['id'], 'date' => $date,
            'amount' => money($row['amount']), 'balance_after' => money($row['balance_after']),
        ], 'Shake ticked.');
    }

    /** POST /trainer/shakes/bulk {trainee_ids: int[]} - "Tick all present" */
    public static function shakeBulk(): void
    {
        Auth::requireTrainerWritable();
        $ids = array_slice(array_unique(array_map('intval', (array) Request::input('trainee_ids', []))), 0, 200);
        if (!$ids) {
            throw ApiException::validation(['trainee_ids' => 'Select at least one trainee.']);
        }
        $ok = [];
        $failed = [];
        foreach ($ids as $id) {
            try {
                $t = Policy::trainerTrainee($id);
                $row = WalletService::tickShake($t, today(), self::tid());
                $ok[] = ['trainee_id' => $id, 'shake_id' => (int) $row['id'], 'balance_after' => money($row['balance_after'])];
            } catch (ApiException $e) {
                $failed[] = ['trainee_id' => $id, 'code' => $e->errorCode, 'message' => $e->getMessage()];
            }
        }
        Response::ok(['ticked' => $ok, 'failed' => $failed], count($ok) . ' shakes ticked.');
    }

    /** DELETE /trainer/shakes/{id} {reason?} */
    public static function shakeUndo(array $p): void
    {
        Auth::requireTrainerWritable();
        $s = Policy::trainerRow('shake_logs', $p['id'], 'Shake');
        $reason = Request::input('reason');
        Response::ok(WalletService::undoShake($s, self::tid(), $reason ? (string) $reason : null), 'Shake undone. Amount returned to the package.');
    }

    // ------------------------------------------------------------------
    // Income / expenses
    // ------------------------------------------------------------------

    private static function rangeFilter(string $col, array &$where, array &$args): void
    {
        $period = Request::query('period');
        $from = Request::query('from');
        $to = Request::query('to');
        switch ($period) {
            case 'today':
                $from = $to = today();
                break;
            case 'week':
                $from = date('Y-m-d', strtotime('monday this week'));
                $to = today();
                break;
            case 'month':
                $from = date('Y-m-01');
                $to = today();
                break;
        }
        if ($from) {
            $where[] = "$col >= ?";
            $args[] = $from;
        }
        if ($to) {
            $where[] = "$col <= ?";
            $args[] = $to;
        }
    }

    /** GET /trainer/income */
    public static function income(): void
    {
        [$page, $per, $off] = Request::page();
        $where = ['i.trainer_id = ?', 'i.deleted_at IS NULL'];
        $args = [self::tid()];
        self::rangeFilter('i.received_on', $where, $args);
        foreach (['category', 'mode'] as $f) {
            if ($v = Request::query($f)) {
                $where[] = "i.$f = ?";
                $args[] = $v;
            }
        }
        if ($tr = (int) Request::query('trainee_id', 0)) {
            $where[] = 'i.trainee_id = ?';
            $args[] = $tr;
        }
        $w = implode(' AND ', $where);
        $total = (int) DB::val("SELECT COUNT(*) FROM trainer_income i WHERE $w", $args);
        $sum = (float) DB::val("SELECT COALESCE(SUM(i.amount),0) FROM trainer_income i WHERE $w", $args);
        $rows = DB::all("SELECT i.*, t.name trainee_name FROM trainer_income i LEFT JOIN trainees t ON t.id = i.trainee_id WHERE $w ORDER BY i.received_on DESC, i.id DESC LIMIT $per OFFSET $off", $args);
        $items = array_map(static fn($r) => [
            'id' => (int) $r['id'], 'trainee_id' => $r['trainee_id'] ? (int) $r['trainee_id'] : null, 'trainee_name' => $r['trainee_name'],
            'category' => $r['category'], 'amount' => money($r['amount']), 'mode' => $r['mode'], 'received_on' => $r['received_on'],
            'note' => $r['note'], 'locked' => $r['package_id'] !== null,
        ], $rows);
        Response::ok($items, 'OK', ['page' => $page, 'per_page' => $per, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $per)), 'sum' => money($sum)]);
    }

    private static function incomeRules(): array
    {
        return [
            'trainee_id'  => 'nullable|int',
            'category'    => 'required|string|in:package_fee,renewal,topup,product_sale,other',
            'amount'      => 'required|numeric|min:1|max:1000000',
            'mode'        => 'nullable|string|in:cash,upi,card,bank,other',
            'received_on' => 'nullable|date',
            'note'        => 'nullable|string|max:255',
        ];
    }

    /** POST /trainer/income */
    public static function incomeCreate(): void
    {
        Auth::requireTrainerWritable();
        $d = Validator::make(Request::body(), self::incomeRules());
        if (!empty($d['trainee_id'])) {
            Policy::trainerTrainee((int) $d['trainee_id']);
        }
        $id = DB::insert('trainer_income', [
            'trainer_id' => self::tid(), 'trainee_id' => $d['trainee_id'] ?? null, 'category' => $d['category'],
            'amount' => money($d['amount']), 'mode' => $d['mode'] ?? 'cash', 'received_on' => $d['received_on'] ?? today(), 'note' => $d['note'] ?? null,
        ]);
        Response::ok(['id' => $id], 'Income added.');
    }

    /** PUT /trainer/income/{id} - package-linked entries change through the package ledger only */
    public static function incomeUpdate(array $p): void
    {
        Auth::requireTrainerWritable();
        $row = Policy::trainerRow('trainer_income', $p['id'], 'Income');
        if ($row['package_id']) {
            throw new ApiException('FORBIDDEN', 'This entry is linked to a package. Change it from the package (top-up / refund / adjust).', 403);
        }
        $d = Validator::make(Request::body(), self::incomeRules());
        DB::update('trainer_income', [
            'trainee_id' => $d['trainee_id'] ?? null, 'category' => $d['category'], 'amount' => money($d['amount']),
            'mode' => $d['mode'] ?? 'cash', 'received_on' => $d['received_on'] ?? $row['received_on'], 'note' => $d['note'] ?? null,
        ], 'id = :id', ['id' => $row['id']]);
        Response::ok(null, 'Income updated.');
    }

    /** DELETE /trainer/income/{id} */
    public static function incomeDelete(array $p): void
    {
        Auth::requireTrainerWritable();
        $row = Policy::trainerRow('trainer_income', $p['id'], 'Income');
        if ($row['package_id']) {
            throw new ApiException('FORBIDDEN', 'This entry is linked to a package. Use a package refund instead.', 403);
        }
        DB::update('trainer_income', ['deleted_at' => now()], 'id = :id', ['id' => $row['id']]);
        Response::ok(null, 'Income deleted.');
    }

    /** GET /trainer/expenses */
    public static function expenses(): void
    {
        [$page, $per, $off] = Request::page();
        $where = ['trainer_id = ?', 'deleted_at IS NULL'];
        $args = [self::tid()];
        self::rangeFilter('spent_on', $where, $args);
        if ($c = Request::query('category')) {
            $where[] = 'category = ?';
            $args[] = $c;
        }
        $w = implode(' AND ', $where);
        $total = (int) DB::val("SELECT COUNT(*) FROM trainer_expenses WHERE $w", $args);
        $sum = (float) DB::val("SELECT COALESCE(SUM(amount),0) FROM trainer_expenses WHERE $w", $args);
        $rows = DB::all("SELECT id, category, amount, spent_on, note FROM trainer_expenses WHERE $w ORDER BY spent_on DESC, id DESC LIMIT $per OFFSET $off", $args);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['amount'] = money($r['amount']);
        }
        Response::ok($rows, 'OK', ['page' => $page, 'per_page' => $per, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $per)), 'sum' => money($sum)]);
    }

    private static function expenseRules(): array
    {
        return [
            'category' => 'required|string|in:rent,products,salary,utilities,marketing,other',
            'amount'   => 'required|numeric|min:1|max:1000000',
            'spent_on' => 'nullable|date',
            'note'     => 'nullable|string|max:255',
        ];
    }

    public static function expenseCreate(): void
    {
        Auth::requireTrainerWritable();
        $d = Validator::make(Request::body(), self::expenseRules());
        $id = DB::insert('trainer_expenses', ['trainer_id' => self::tid(), 'category' => $d['category'], 'amount' => money($d['amount']), 'spent_on' => $d['spent_on'] ?? today(), 'note' => $d['note'] ?? null]);
        Response::ok(['id' => $id], 'Expense added.');
    }

    public static function expenseUpdate(array $p): void
    {
        Auth::requireTrainerWritable();
        $row = Policy::trainerRow('trainer_expenses', $p['id'], 'Expense');
        $d = Validator::make(Request::body(), self::expenseRules());
        DB::update('trainer_expenses', ['category' => $d['category'], 'amount' => money($d['amount']), 'spent_on' => $d['spent_on'] ?? $row['spent_on'], 'note' => $d['note'] ?? null], 'id = :id', ['id' => $row['id']]);
        Response::ok(null, 'Expense updated.');
    }

    public static function expenseDelete(array $p): void
    {
        Auth::requireTrainerWritable();
        $row = Policy::trainerRow('trainer_expenses', $p['id'], 'Expense');
        DB::update('trainer_expenses', ['deleted_at' => now()], 'id = :id', ['id' => $row['id']]);
        Response::ok(null, 'Expense deleted.');
    }

    /** GET /trainer/reports/income?from&to&group=day|week|month */
    public static function incomeReport(): void
    {
        $from = (string) Request::query('from', date('Y-m-d', strtotime('-29 days')));
        $to = (string) Request::query('to', today());
        $group = Request::query('group', 'day');
        $fmt = match ($group) { 'month' => '%Y-%m', 'week' => '%x-W%v', default => '%Y-%m-%d' };
        $inc = DB::all("SELECT DATE_FORMAT(received_on, '$fmt') k, SUM(amount) v FROM trainer_income WHERE trainer_id = ? AND deleted_at IS NULL AND received_on BETWEEN ? AND ? GROUP BY k ORDER BY k", [self::tid(), $from, $to]);
        $exp = DB::all("SELECT DATE_FORMAT(spent_on, '$fmt') k, SUM(amount) v FROM trainer_expenses WHERE trainer_id = ? AND deleted_at IS NULL AND spent_on BETWEEN ? AND ? GROUP BY k ORDER BY k", [self::tid(), $from, $to]);
        $keys = array_unique(array_merge(array_column($inc, 'k'), array_column($exp, 'k')));
        sort($keys);
        $im = array_column($inc, 'v', 'k');
        $em = array_column($exp, 'v', 'k');
        $series = array_map(static fn($k) => ['key' => $k, 'income' => money($im[$k] ?? 0), 'expense' => money($em[$k] ?? 0)], $keys);
        $byCat = DB::all('SELECT category, SUM(amount) total FROM trainer_income WHERE trainer_id = ? AND deleted_at IS NULL AND received_on BETWEEN ? AND ? GROUP BY category', [self::tid(), $from, $to]);
        $byMode = DB::all('SELECT mode, SUM(amount) total FROM trainer_income WHERE trainer_id = ? AND deleted_at IS NULL AND received_on BETWEEN ? AND ? GROUP BY mode', [self::tid(), $from, $to]);
        Response::ok([
            'from' => $from, 'to' => $to, 'group' => $group, 'series' => $series,
            'by_category' => array_map(static fn($r) => ['category' => $r['category'], 'total' => money($r['total'])], $byCat),
            'by_mode' => array_map(static fn($r) => ['mode' => $r['mode'], 'total' => money($r['total'])], $byMode),
            'totals' => ['income' => money(array_sum($im)), 'expense' => money(array_sum($em)), 'net' => money(array_sum($im) - array_sum($em))],
        ]);
    }

    // ------------------------------------------------------------------
    // Videos (YouTube links)
    // ------------------------------------------------------------------

    public static function youtubeId(string $url): ?string
    {
        if (preg_match('~(?:youtu\.be/|youtube\.com/(?:watch\?v=|embed/|shorts/|live/))([A-Za-z0-9_-]{11})~', $url, $m)) {
            return $m[1];
        }
        return null;
    }

    public static function videos(): void
    {
        $rows = DB::all(
            "SELECT v.*, (SELECT COUNT(*) FROM video_views vv WHERE vv.video_id = v.id) views FROM videos v
             WHERE v.trainer_id = ? AND v.deleted_at IS NULL ORDER BY v.id DESC",
            [self::tid()]
        );
        Response::ok(array_map(static fn($r) => [
            'id' => (int) $r['id'], 'title' => $r['title'], 'description' => $r['description'], 'category' => $r['category'],
            'youtube_id' => $r['youtube_id'], 'thumbnail' => $r['youtube_id'] ? 'https://i.ytimg.com/vi/' . $r['youtube_id'] . '/hqdefault.jpg' : null,
            'assign_all' => (bool) $r['assign_all'], 'status' => $r['status'], 'views' => (int) $r['views'], 'created_at' => $r['created_at'],
            'source' => $r['source'] ?? 'link', 'upload_status' => $r['upload_status'] ?? null, 'duration_sec' => $r['duration_sec'] !== null ? (int) $r['duration_sec'] : null,
            'published' => (bool) ($r['published'] ?? 0), 'admin_hidden' => (bool) ($r['admin_hidden'] ?? 0),
            'removal_requested' => !empty($r['removal_requested_at']),
        ], $rows));
    }

    public static function videoCreate(): void
    {
        Auth::requireTrainerWritable();
        $d = Validator::make(Request::body(), [
            'title' => 'required|string|min:3|max:150', 'youtube_url' => 'required|string|max:255',
            'category' => 'nullable|string|in:diet,exercise,shake,lifestyle,other', 'description' => 'nullable|string|max:2000',
            'assign_all' => 'nullable|bool',
        ]);
        $yid = self::youtubeId($d['youtube_url']);
        if (!$yid) {
            throw ApiException::validation(['youtube_url' => 'Paste a valid YouTube link (use Unlisted, not Private).']);
        }
        $plan = PlanService::planOf(Auth::$trainer);
        if (!(int) $plan['tutorials_enabled']) {
            throw new ApiException('FORBIDDEN', 'Tutorials are not included in your plan.', 403);
        }
        $count = (int) DB::val('SELECT COUNT(*) FROM videos WHERE trainer_id = ? AND deleted_at IS NULL', [self::tid()]);
        if ($count >= (int) $plan['video_limit']) {
            throw new ApiException('PLAN_LIMIT_REACHED', 'Video limit reached for your plan.', 402);
        }
        $assignAll = !isset($d['assign_all']) || $d['assign_all'] ? 1 : 0;
        $id = DB::insert('videos', [
            'trainer_id' => self::tid(), 'title' => $d['title'], 'description' => $d['description'] ?? null,
            'category' => $d['category'] ?? 'other', 'youtube_url' => $d['youtube_url'], 'youtube_id' => $yid, 'assign_all' => $assignAll,
        ]);
        $ids = array_map('intval', (array) Request::input('trainee_ids', []));
        if (!$assignAll) {
            foreach ($ids as $tid) {
                Policy::trainerTrainee($tid);
                DB::run('INSERT IGNORE INTO video_assignments (video_id, trainee_id) VALUES (?,?)', [$id, $tid]);
            }
        }
        $targets = $assignAll
            ? DB::all("SELECT user_id FROM trainees WHERE trainer_id = ? AND status = 'active' AND deleted_at IS NULL", [self::tid()])
            : ($ids ? DB::all('SELECT user_id FROM trainees WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) : []);
        foreach ($targets as $t) {
            NotifyService::send((int) $t['user_id'], 'trainee', 'New tutorial', 'Your trainer shared a new video.', 'tutorial', ['video_id' => $id]);
        }
        Response::ok(['id' => $id], 'Video added.');
    }

    public static function videoUpdate(array $p): void
    {
        Auth::requireTrainerWritable();
        $v = Policy::trainerRow('videos', $p['id'], 'Video');
        $d = Validator::make(Request::body(), [
            'title' => 'nullable|string|min:3|max:150', 'category' => 'nullable|string|in:diet,exercise,shake,lifestyle,other',
            'description' => 'nullable|string|max:2000', 'status' => 'nullable|string|in:live,hidden',
        ]);
        $d = array_filter($d, static fn($x) => $x !== null);
        if (($d['status'] ?? null) === 'live' && ($v['source'] ?? 'link') === 'upload'
            && ($v['upload_status'] !== 'ready' || (int) $v['admin_hidden'] === 1 || $v['removal_requested_at'] !== null)) {
            throw new ApiException('FORBIDDEN', 'This video cannot be shown right now.', 403);
        }
        if ($d) {
            DB::update('videos', $d, 'id = :id', ['id' => $v['id']]);
        }
        Response::ok(null, 'Video updated.');
    }

    public static function videoDelete(array $p): void
    {
        Auth::requireTrainerWritable();
        $v = Policy::trainerRow('videos', $p['id'], 'Video');
        if (($v['source'] ?? 'link') === 'upload' && $v['youtube_id']) {
            // Recorded videos live on FitSmart's YouTube channel: hide from trainees now, admin decides on YouTube.
            DB::update('videos', ['status' => 'hidden', 'removal_requested_at' => now(), 'removal_reason' => mb_substr((string) Request::input('reason', ''), 0, 255) ?: null], 'id = :id', ['id' => $v['id']]);
            Response::ok(null, 'Removed from your trainees.');
            return;
        }
        if (($v['source'] ?? 'link') === 'upload' && $v['file_path']) {
            @unlink(STORAGE_PATH . '/' . $v['file_path']);
        }
        DB::update('videos', ['deleted_at' => now(), 'file_path' => null], 'id = :id', ['id' => $v['id']]);
        Response::ok(null, 'Video removed.');
    }

    public static function videoViews(array $p): void
    {
        $v = Policy::trainerRow('videos', $p['id'], 'Video');
        Response::ok(DB::all(
            'SELECT t.id trainee_id, t.name, vv.progress_percent, vv.watched_at FROM video_views vv JOIN trainees t ON t.id = vv.trainee_id
             WHERE vv.video_id = ? ORDER BY vv.watched_at DESC',
            [$v['id']]
        ));
    }

    // ------------------------------------------------------------------
    // Leads
    // ------------------------------------------------------------------

    public static function leads(): void
    {
        $where = ['trainer_id = ?', 'deleted_at IS NULL'];
        $args = [self::tid()];
        if ($s = Request::query('stage')) {
            $where[] = 'stage = ?';
            $args[] = $s;
        }
        if (Request::query('due') === '1') {
            $where[] = 'follow_up_on <= CURDATE() AND stage IN ("new","trial")';
        }
        $rows = DB::all('SELECT * FROM leads WHERE ' . implode(' AND ', $where) . ' ORDER BY COALESCE(follow_up_on, "9999-12-31"), id DESC LIMIT 300', $args);
        $counts = DB::all('SELECT stage, COUNT(*) c FROM leads WHERE trainer_id = ? AND deleted_at IS NULL GROUP BY stage', [self::tid()]);
        Response::ok(['items' => array_map(static fn($r) => [
            'id' => (int) $r['id'], 'name' => $r['name'], 'phone' => $r['phone'], 'source' => $r['source'], 'stage' => $r['stage'],
            'trial_days' => $r['trial_days'] !== null ? (int) $r['trial_days'] : null, 'follow_up_on' => $r['follow_up_on'], 'note' => $r['note'],
            'whatsapp_url' => 'https://wa.me/91' . $r['phone'],
        ], $rows), 'counts' => array_column($counts, 'c', 'stage')]);
    }

    private static function leadRules(): array
    {
        return [
            'name' => 'required|string|min:2|max:100', 'phone' => 'required|phone', 'source' => 'nullable|string|max:40',
            'stage' => 'nullable|string|in:new,trial,converted,lost', 'trial_days' => 'nullable|int|min:1|max:60',
            'follow_up_on' => 'nullable|date', 'note' => 'nullable|string|max:255',
        ];
    }

    public static function leadCreate(): void
    {
        Auth::requireTrainerWritable();
        $d = Validator::make(Request::body(), self::leadRules());
        $id = DB::insert('leads', ['trainer_id' => self::tid(), 'stage' => $d['stage'] ?? 'new'] + array_diff_key($d, ['stage' => 1]));
        Response::ok(['id' => $id], 'Lead added.');
    }

    public static function leadUpdate(array $p): void
    {
        Auth::requireTrainerWritable();
        $l = Policy::trainerRow('leads', $p['id'], 'Lead');
        $d = Validator::make(Request::body(), self::leadRules());
        DB::update('leads', $d + ['stage' => $d['stage'] ?? $l['stage']], 'id = :id', ['id' => $l['id']]);
        Response::ok(null, 'Lead updated.');
    }

    public static function leadDelete(array $p): void
    {
        Auth::requireTrainerWritable();
        $l = Policy::trainerRow('leads', $p['id'], 'Lead');
        DB::update('leads', ['deleted_at' => now()], 'id = :id', ['id' => $l['id']]);
        Response::ok(null, 'Lead removed.');
    }

    /** POST /trainer/leads/{id}/convert - creates the trainee (same rules as add trainee) */
    public static function leadConvert(array $p): void
    {
        Auth::requireTrainerWritable();
        $l = Policy::trainerRow('leads', $p['id'], 'Lead');
        if ($l['stage'] === 'converted' && $l['converted_trainee_id']) {
            throw new ApiException('DUPLICATE', 'This lead is already a trainee.', 409);
        }
        $newId = self::createTrainee(['name' => $l['name'], 'phone' => $l['phone']]);
        DB::update('leads', ['stage' => 'converted', 'converted_trainee_id' => $newId], 'id = :id', ['id' => $l['id']]);
        activity('trainer', self::tid(), 'lead_converted', 'leads', (int) $l['id']);
        Response::ok(['id' => $newId, 'invite' => self::inviteFor($newId)], 'Lead converted to trainee.');
    }

    // ------------------------------------------------------------------
    // Challenges
    // ------------------------------------------------------------------

    public static function challenges(): void
    {
        DB::run("UPDATE challenges SET status = CASE WHEN CURDATE() < start_date THEN 'upcoming' WHEN CURDATE() > end_date THEN 'finished' ELSE 'running' END WHERE trainer_id = ?", [self::tid()]);
        $rows = DB::all('SELECT c.*, (SELECT COUNT(*) FROM challenge_members m WHERE m.challenge_id = c.id) members FROM challenges c WHERE trainer_id = ? ORDER BY start_date DESC', [self::tid()]);
        Response::ok(array_map(static fn($r) => [
            'id' => (int) $r['id'], 'title' => $r['title'], 'start_date' => $r['start_date'], 'end_date' => $r['end_date'],
            'metric' => $r['metric'], 'status' => $r['status'], 'members' => (int) $r['members'],
        ], $rows));
    }

    public static function challengeCreate(): void
    {
        Auth::requireTrainerWritable();
        $d = Validator::make(Request::body(), [
            'title' => 'required|string|min:3|max:120', 'start_date' => 'required|date', 'end_date' => 'required|date',
            'metric' => 'nullable|string|in:weight_loss_pct,weight_loss_kg,logging_streak',
        ]);
        if ($d['end_date'] < $d['start_date']) {
            throw ApiException::validation(['end_date' => 'End date must be after start date.']);
        }
        $id = DB::insert('challenges', ['trainer_id' => self::tid(), 'title' => $d['title'], 'start_date' => $d['start_date'], 'end_date' => $d['end_date'], 'metric' => $d['metric'] ?? 'weight_loss_pct']);
        $ids = array_map('intval', (array) Request::input('trainee_ids', []));
        self::addMembers($id, $ids);
        Response::ok(['id' => $id], 'Challenge created.');
    }

    private static function addMembers(int $challengeId, array $ids): void
    {
        foreach ($ids as $tid) {
            $t = Policy::trainerTrainee($tid);
            $w = DB::val('SELECT weight FROM body_metrics WHERE trainee_id = ? AND weight IS NOT NULL ORDER BY measured_on DESC, id DESC LIMIT 1', [$t['id']]) ?? $t['start_weight'];
            DB::run('INSERT IGNORE INTO challenge_members (challenge_id, trainee_id, start_weight) VALUES (?,?,?)', [$challengeId, $t['id'], $w]);
        }
    }

    public static function challengeMembers(array $p): void
    {
        Auth::requireTrainerWritable();
        $c = Policy::trainerRow('challenges', $p['id'], 'Challenge');
        self::addMembers((int) $c['id'], array_map('intval', (array) Request::input('trainee_ids', [])));
        Response::ok(null, 'Members added.');
    }

    public static function leaderboard(int $challengeId): array
    {
        $c = DB::one('SELECT * FROM challenges WHERE id = ?', [$challengeId]);
        $rows = DB::all(
            "SELECT t.id, t.name, m.start_weight,
                    (SELECT weight FROM body_metrics b WHERE b.trainee_id = t.id AND b.weight IS NOT NULL AND b.measured_on <= ? ORDER BY b.measured_on DESC, b.id DESC LIMIT 1) cur,
                    (SELECT COUNT(*) FROM trainee_daily_summary s WHERE s.trainee_id = t.id AND s.meals_count > 0 AND s.sum_date BETWEEN ? AND ?) logged_days
             FROM challenge_members m JOIN trainees t ON t.id = m.trainee_id WHERE m.challenge_id = ?",
            [$c['end_date'], $c['start_date'], $c['end_date'], $challengeId]
        );
        $board = [];
        foreach ($rows as $r) {
            $sw = (float) $r['start_weight'];
            $cw = $r['cur'] !== null ? (float) $r['cur'] : $sw;
            $score = match ($c['metric']) {
                'weight_loss_kg' => round($sw - $cw, 2),
                'logging_streak' => (int) $r['logged_days'],
                default          => $sw > 0 ? round(($sw - $cw) * 100 / $sw, 2) : 0,
            };
            $board[] = ['trainee_id' => (int) $r['id'], 'name' => $r['name'], 'score' => $score];
        }
        usort($board, static fn($a, $b) => $b['score'] <=> $a['score']);
        foreach ($board as $i => &$b) {
            $b['rank'] = $i + 1;
        }
        return ['challenge' => ['id' => (int) $c['id'], 'title' => $c['title'], 'metric' => $c['metric'], 'start_date' => $c['start_date'], 'end_date' => $c['end_date']], 'leaderboard' => $board];
    }

    public static function challengeShow(array $p): void
    {
        $c = Policy::trainerRow('challenges', $p['id'], 'Challenge');
        Response::ok(self::leaderboard((int) $c['id']));
    }

    // ------------------------------------------------------------------
    // Meal plans
    // ------------------------------------------------------------------

    public static function mealPlans(): void
    {
        $rows = DB::all('SELECT * FROM meal_plan_templates WHERE (trainer_id IS NULL OR trainer_id = ?) AND deleted_at IS NULL ORDER BY trainer_id IS NULL, kcal', [self::tid()]);
        Response::ok(array_map(static fn($r) => [
            'id' => (int) $r['id'], 'title' => $r['title'], 'diet_type' => $r['diet_type'], 'kcal' => (int) $r['kcal'],
            'plan' => json_decode($r['plan'], true), 'is_global' => $r['trainer_id'] === null,
        ], $rows));
    }

    public static function mealPlanCreate(): void
    {
        Auth::requireTrainerWritable();
        $d = Validator::make(Request::body(), ['title' => 'required|string|min:3|max:120', 'diet_type' => 'required|string|in:veg,nonveg,egg', 'kcal' => 'required|int|min:800|max:5000']);
        $plan = (array) Request::input('plan', []);
        $clean = [];
        foreach ($plan as $meal) {
            $type = (string) ($meal['meal_type'] ?? '');
            if (!in_array($type, ['breakfast', 'lunch', 'tea', 'snacks', 'dinner'], true)) {
                continue;
            }
            $clean[] = ['meal_type' => $type, 'items' => array_values(array_slice(array_map(static fn($i) => mb_substr(strip_tags((string) $i), 0, 80), (array) ($meal['items'] ?? [])), 0, 12))];
        }
        if (!$clean) {
            throw ApiException::validation(['plan' => 'Add at least one meal with items.']);
        }
        $id = DB::insert('meal_plan_templates', ['trainer_id' => self::tid(), 'title' => $d['title'], 'diet_type' => $d['diet_type'], 'kcal' => $d['kcal'], 'plan' => json_encode($clean)]);
        Response::ok(['id' => $id], 'Meal plan saved.');
    }

    /** POST /trainer/trainees/{id}/meal-plan {template_id} */
    public static function mealPlanAssign(array $p): void
    {
        Auth::requireTrainerWritable();
        $t = Policy::trainerTrainee($p['id']);
        $d = Validator::make(Request::body(), ['template_id' => 'required|int']);
        $tpl = DB::one('SELECT id FROM meal_plan_templates WHERE id = ? AND (trainer_id IS NULL OR trainer_id = ?) AND deleted_at IS NULL', [$d['template_id'], self::tid()]);
        if (!$tpl) {
            throw ApiException::notFound('Meal plan');
        }
        DB::run('UPDATE trainee_meal_plans SET is_active = 0 WHERE trainee_id = ?', [$t['id']]);
        DB::insert('trainee_meal_plans', ['trainee_id' => $t['id'], 'template_id' => $tpl['id'], 'assigned_on' => today()]);
        NotifyService::send((int) $t['user_id'], 'trainee', 'Meal plan', 'Your trainer assigned you a meal plan.', 'plan');
        Response::ok(null, 'Meal plan assigned.');
    }

    // ------------------------------------------------------------------
    // Plan, invoices, profile, referral
    // ------------------------------------------------------------------

    public static function plan(): void
    {
        Response::ok(self::planState(Auth::$trainer));
    }

    public static function invoices(): void
    {
        Response::ok(DB::all('SELECT id, invoice_no, description, total, issued_at FROM invoices WHERE trainer_id = ? ORDER BY id DESC', [self::tid()]));
    }

    public static function profile(): void
    {
        $t = Auth::$trainer;
        Response::ok([
            'name' => $t['name'], 'center_name' => $t['center_name'], 'email' => $t['email'], 'address' => $t['address'],
            'city' => $t['city'], 'state_code' => $t['state_code'], 'pincode' => $t['pincode'], 'gstin' => $t['gstin'],
            'default_shake_price' => money($t['default_shake_price']), 'logo_url' => ImageService::url($t['logo_path']),
            'phone' => Auth::$user['phone'], 'referral_code' => $t['referral_code'],
        ]);
    }

    public static function profileUpdate(): void
    {
        $d = Validator::make(Request::body(), [
            'name' => 'nullable|string|min:2|max:100', 'center_name' => 'nullable|string|min:2|max:150', 'email' => 'nullable|email',
            'address' => 'nullable|string|max:255', 'city' => 'nullable|string|max:80', 'state_code' => 'nullable|string|min:2|max:2',
            'pincode' => 'nullable|string|max:10', 'gstin' => 'nullable|string|min:15|max:15', 'default_shake_price' => 'nullable|numeric|min:1|max:5000',
        ]);
        $d = array_filter($d, static fn($v) => $v !== null);
        if (isset($d['gstin']) && !preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', strtoupper($d['gstin']))) {
            throw ApiException::validation(['gstin' => 'Enter a valid 15-character GSTIN.']);
        }
        if (isset($d['gstin'])) {
            $d['gstin'] = strtoupper($d['gstin']);
            $d['state_code'] = substr($d['gstin'], 0, 2);
        }
        if ($d) {
            DB::update('trainers', $d, 'id = :id', ['id' => self::tid()]);
        }
        Auth::$trainer = DB::one('SELECT * FROM trainers WHERE id = ?', [self::tid()]);
        self::profile();
    }

    public static function profileLogo(): void
    {
        $f = Request::file('logo');
        if (!$f) {
            throw ApiException::validation(['logo' => 'Please choose an image.']);
        }
        $stored = ImageService::store($f, 'logos', 512, false);
        ImageService::delete(Auth::$trainer['logo_path']);
        DB::update('trainers', ['logo_path' => $stored['path']], 'id = :id', ['id' => self::tid()]);
        Response::ok(['logo_url' => ImageService::url($stored['path'])], 'Logo updated.');
    }

    /** GET /trainer/club-code - the code members type in the app to join this club. */
    public static function clubCode(): void
    {
        $code = ClubService::codeFor(Auth::$trainer);
        $t = Auth::$trainer;
        $link = app_url('get-app.php') . '?club=' . rawurlencode($code);
        $text = sprintf(
            "Join %s on the FitSmart app. Download: %s\nLog in with your mobile number and enter club code %s.",
            $t['center_name'],
            $link,
            $code
        );
        Response::ok([
            'code' => $code, 'link' => $link, 'share_text' => $text,
            'whatsapp_url' => 'https://wa.me/?text=' . rawurlencode($text),
        ]);
    }

    public static function referral(): void
    {
        $code = Auth::$trainer['referral_code'];
        $link = app_url('trial.php') . '?ref=' . rawurlencode($code);
        $count = (int) DB::val('SELECT COUNT(*) FROM referrals WHERE referrer_trainer_id = ?', [self::tid()]);
        $rewarded = (int) DB::val("SELECT COUNT(*) FROM referrals WHERE referrer_trainer_id = ? AND status = 'rewarded'", [self::tid()]);
        $text = "I manage my wellness centre with FitSmart. Start your free trial with my code $code: $link";
        Response::ok([
            'code' => $code, 'link' => $link, 'referred' => $count, 'rewarded' => $rewarded,
            'share_text' => $text, 'whatsapp_url' => 'https://wa.me/?text=' . rawurlencode($text),
            'reward' => 'You both get 1 month free when they make their first payment.',
        ]);
    }
}
