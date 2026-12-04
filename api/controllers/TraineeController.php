<?php
declare(strict_types=1);

final class TraineeController
{
    private static function me(): array
    {
        return Auth::$trainee;
    }

    private static function requireConsent(): void
    {
        $state = CommonController::consentState((int) Auth::$user['id'], 'trainee');
        if (!$state['complete']) {
            throw new ApiException('CONSENT_REQUIRED', 'Please review and accept the privacy notice first.', 403, [], ['consent' => $state]);
        }
    }

    private static function centreActive(): bool
    {
        return CommonController::centreStatus(Auth::$trainer) !== 'paused';
    }

    /** GET /trainee/home */
    public static function home(): void
    {
        $t = self::me();
        $tid = (int) $t['id'];
        $today = today();
        $sum = DB::one('SELECT * FROM trainee_daily_summary WHERE trainee_id = ? AND sum_date = ?', [$tid, $today])
            ?? SummaryService::recompute($tid, $today);
        $target = NutritionService::targetFor($tid);
        $kcal = (int) ($sum['kcal'] ?? 0);
        $tk = $target ? (int) $target['kcal'] : null;
        $latest = DB::one('SELECT weight FROM body_metrics WHERE trainee_id = ? AND weight IS NOT NULL AND deleted_at IS NULL ORDER BY measured_on DESC, id DESC LIMIT 1', [$tid]);
        $spark = DB::all('SELECT measured_on d, weight w FROM body_metrics WHERE trainee_id = ? AND weight IS NOT NULL AND deleted_at IS NULL ORDER BY measured_on DESC, id DESC LIMIT 10', [$tid]);
        $video = DB::one(
            "SELECT v.id, v.title, v.youtube_id FROM videos v WHERE v.trainer_id = ? AND v.status = 'live' AND v.deleted_at IS NULL
             AND (v.assign_all = 1 OR EXISTS (SELECT 1 FROM video_assignments a WHERE a.video_id = v.id AND a.trainee_id = ?))
             AND NOT EXISTS (SELECT 1 FROM video_views vv WHERE vv.video_id = v.id AND vv.trainee_id = ?)
             ORDER BY v.id DESC LIMIT 1",
            [$t['trainer_id'], $tid, $tid]
        );
        $plan = PlanService::planOf(Auth::$trainer);
        $tol = (float) setting('target_tolerance_pct', '10');
        $w = $latest ? (float) $latest['weight'] : ($t['start_weight'] ? (float) $t['start_weight'] : null);

        Response::ok([
            'name'          => $t['name'],
            'date'          => $today,
            'centre'        => [
                'name'   => Auth::$trainer['center_name'],
                'trainer'=> Auth::$trainer['name'],
                'phone'  => DB::val('SELECT phone FROM users WHERE id = ?', [Auth::$trainer['user_id']]),
                'status' => CommonController::centreStatus(Auth::$trainer),
                'logo_url' => ImageService::url(Auth::$trainer['logo_path']),
            ],
            'calories'      => [
                'eaten'     => $kcal,
                'target'    => $tk,
                'remaining' => $tk !== null ? max(0, $tk - $kcal) : null,
                'state'     => $tk === null ? 'no_target' : ($kcal >= $tk * (1 + $tol / 100) ? 'over' : ($kcal >= $tk ? 'reached' : 'under')),
            ],
            'macros'        => [
                'protein' => ['eaten' => (float) ($sum['protein_g'] ?? 0), 'target' => $target ? (int) $target['protein_g'] : null],
                'carbs'   => ['eaten' => (float) ($sum['carbs_g'] ?? 0), 'target' => $target ? (int) $target['carbs_g'] : null],
                'fat'     => ['eaten' => (float) ($sum['fat_g'] ?? 0), 'target' => $target ? (int) $target['fat_g'] : null],
            ],
            'water'         => ['ml' => (int) ($sum['water_ml'] ?? 0), 'target_ml' => $target ? (int) $target['water_ml'] : 3000],
            'shake_taken'   => (bool) ($sum['shake_taken'] ?? false),
            'streak'        => SummaryService::streak($tid),
            'package'       => WalletService::packageView(WalletService::activePackage($tid)),
            'weight'        => [
                'current' => $w,
                'start'   => $t['start_weight'] !== null ? (float) $t['start_weight'] : null,
                'target'  => $t['target_weight'] !== null ? (float) $t['target_weight'] : null,
                'lost'    => ($t['start_weight'] && $w) ? round((float) $t['start_weight'] - $w, 1) : 0.0,
                'spark'   => array_reverse(array_map(static fn($r) => ['date' => $r['d'], 'value' => (float) $r['w']], $spark)),
            ],
            'photos'        => [
                'used'      => AiService::usedToday($tid),
                'limit'     => (int) $plan['ai_photos_per_day'],
                'ai_enabled'=> setting('ai_enabled', '1') === '1' && self::centreActive(),
            ],
            'latest_video'  => $video ? ['id' => (int) $video['id'], 'title' => $video['title'], 'thumbnail' => 'https://i.ytimg.com/vi/' . $video['youtube_id'] . '/hqdefault.jpg'] : null,
            'consent'       => CommonController::consentState((int) Auth::$user['id'], 'trainee'),
            'disclaimer'    => 'Calories are AI estimates, not medical advice.',
        ]);
    }

    // ------------------------------------------------------------------
    // Meals
    // ------------------------------------------------------------------

    public static function mealView(array $m): array
    {
        return [
            'id'             => (int) $m['id'],
            'log_date'       => $m['log_date'],
            'meal_type'      => $m['meal_type'],
            'status'         => $m['status'],
            'photo_url'      => ImageService::url($m['photo_path']),
            'thumb_url'      => ImageService::url($m['thumb_path']),
            'items'          => $m['items'] ? json_decode($m['items'], true) : [],
            'kcal'           => (int) $m['kcal'],
            'ai_kcal'        => $m['ai_kcal'] !== null ? (int) $m['ai_kcal'] : null,
            'protein_g'      => (float) $m['protein_g'],
            'carbs_g'        => (float) $m['carbs_g'],
            'fat_g'          => (float) $m['fat_g'],
            'confidence'     => $m['ai_confidence'] !== null ? (float) $m['ai_confidence'] : null,
            'source'         => $m['source'],
            'trainer_edited' => (bool) $m['trainer_edited'],
            'over_target'    => (bool) $m['over_target'],
            'note'           => $m['note'],
            'created_at'     => $m['created_at'],
        ];
    }

    public static function mealsFor(int $traineeId, string $date): array
    {
        $rows = DB::all(
            "SELECT * FROM meal_logs WHERE trainee_id = ? AND log_date = ? AND deleted_at IS NULL AND status IN ('confirmed','manual','analysed','failed')
             ORDER BY FIELD(meal_type,'breakfast','lunch','tea','snacks','dinner'), id",
            [$traineeId, $date]
        );
        $sum = DB::one('SELECT kcal, protein_g, carbs_g, fat_g, water_ml FROM trainee_daily_summary WHERE trainee_id = ? AND sum_date = ?', [$traineeId, $date]);
        $target = NutritionService::targetFor($traineeId, $date);
        return [
            'date'    => $date,
            'meals'   => array_map([self::class, 'mealView'], $rows),
            'totals'  => [
                'kcal' => (int) ($sum['kcal'] ?? 0), 'protein_g' => (float) ($sum['protein_g'] ?? 0),
                'carbs_g' => (float) ($sum['carbs_g'] ?? 0), 'fat_g' => (float) ($sum['fat_g'] ?? 0), 'water_ml' => (int) ($sum['water_ml'] ?? 0),
            ],
            'target'  => $target ? (int) $target['kcal'] : null,
        ];
    }

    /** POST /trainee/meals/photo (multipart: photo, meal_type?) */
    public static function mealPhoto(): void
    {
        self::requireConsent();
        $t = self::me();
        if (!self::centreActive()) {
            throw new ApiException('PLAN_EXPIRED', "Photo analysis is paused because your centre's plan is paused. You can still add meals manually.", 402);
        }
        if (setting('ai_enabled', '1') !== '1') {
            throw new ApiException('AI_DISABLED', 'Photo analysis is turned off right now. Please add the meal manually.', 503);
        }
        $aiConsent = DB::val("SELECT id FROM consents WHERE user_id = ? AND purpose = 'ai_photos' AND withdrawn_at IS NULL", [Auth::$user['id']]);
        if (!$aiConsent) {
            throw new ApiException('CONSENT_REQUIRED', 'Allow meal photos to be analysed by our AI provider (Anthropic) to use this feature.', 403, [], ['purpose' => 'ai_photos']);
        }
        $plan = PlanService::planOf(Auth::$trainer);
        $used = AiService::usedToday((int) $t['id']);
        if ($used >= (int) $plan['ai_photos_per_day']) {
            throw new ApiException('PHOTO_CAP', 'You have used all ' . $plan['ai_photos_per_day'] . ' photo checks for today. Add more meals manually.', 429, [], ['used' => $used, 'limit' => (int) $plan['ai_photos_per_day']]);
        }
        $monthCost = (float) DB::val('SELECT COALESCE(SUM(cost_inr),0) FROM ai_requests WHERE trainer_id = ? AND created_at >= ?', [$t['trainer_id'], date('Y-m-01')]);
        if ($monthCost >= (float) setting('ai_monthly_cap_inr', '300')) {
            throw new ApiException('AI_DISABLED', 'Photo analysis limit reached for your centre this month. Please add meals manually.', 429);
        }
        RateLimiter::enforce('aiphoto:' . $t['id'], 20, 3600);

        $f = Request::file('photo');
        if (!$f) {
            throw ApiException::validation(['photo' => 'Please take or choose a photo.']);
        }
        $mealType = (string) Request::input('meal_type', NutritionService::mealTypeNow());
        if (!in_array($mealType, ['breakfast', 'lunch', 'tea', 'snacks', 'dinner'], true)) {
            $mealType = NutritionService::mealTypeNow();
        }
        $stored = ImageService::store($f, 'meals');
        $mealId = DB::insert('meal_logs', [
            'trainer_id' => $t['trainer_id'], 'trainee_id' => $t['id'], 'log_date' => today(), 'meal_type' => $mealType,
            'photo_path' => $stored['path'], 'thumb_path' => $stored['thumb'], 'status' => 'pending', 'source' => 'ai',
        ]);

        $res = AiService::analyse(STORAGE_PATH . '/' . $stored['path'], $mealType, $t, $mealId);
        if (!$res['ok']) {
            DB::update('meal_logs', ['status' => 'failed'], 'id = :id', ['id' => $mealId]);
            throw new ApiException('AI_FAILED', "Couldn't read this photo. Enter the meal manually or try again. This did not use a photo check.", 422, [], ['meal_id' => $mealId]);
        }
        if (!$res['is_food'] || $res['confidence'] < 0.3) {
            DB::update('meal_logs', ['status' => 'failed', 'ai_confidence' => $res['confidence']], 'id = :id', ['id' => $mealId]);
            DB::run('UPDATE ai_requests SET counts_to_cap = 0 WHERE meal_log_id = ?', [$mealId]);
            throw new ApiException('AI_FAILED', "This doesn't look like food, or the photo is unclear. Please retake it or add the meal manually.", 422, [], ['meal_id' => $mealId]);
        }
        DB::update('meal_logs', [
            'status' => 'analysed', 'items' => json_encode($res['items'], JSON_UNESCAPED_UNICODE),
            'ai_kcal' => $res['kcal'], 'ai_confidence' => $res['confidence'],
            'kcal' => $res['kcal'], 'protein_g' => $res['protein_g'], 'carbs_g' => $res['carbs_g'], 'fat_g' => $res['fat_g'],
        ], 'id = :id', ['id' => $mealId]);
        $m = DB::one('SELECT * FROM meal_logs WHERE id = ?', [$mealId]);
        Response::ok(self::mealView($m) + [
            'photos_used' => $used + 1, 'photos_limit' => (int) $plan['ai_photos_per_day'],
            'disclaimer' => 'AI estimate, approx. Check and save.',
        ], 'Here is the estimate. Check it and tap Save.');
    }

    /** POST /trainee/meals/{id}/confirm {items?, kcal?, protein_g?, carbs_g?, fat_g?, meal_type?} */
    public static function mealConfirm(array $p): void
    {
        $m = Policy::traineeMeal($p['id']);
        if (!in_array($m['status'], ['analysed', 'confirmed'], true)) {
            throw new ApiException('VALIDATION_FAILED', 'This meal cannot be confirmed.', 422);
        }
        if ($m['log_date'] !== today()) {
            throw new ApiException('FORBIDDEN', 'Only today\'s meals can be changed.', 403);
        }
        $d = Validator::make(Request::body(), [
            'kcal' => 'nullable|int|min:0|max:5000', 'protein_g' => 'nullable|numeric|min:0|max:500',
            'carbs_g' => 'nullable|numeric|min:0|max:900', 'fat_g' => 'nullable|numeric|min:0|max:400',
            'meal_type' => 'nullable|string|in:breakfast,lunch,tea,snacks,dinner',
        ]);
        $upd = ['status' => 'confirmed'];
        $items = Request::input('items');
        if (is_array($items)) {
            $clean = [];
            $sum = ['kcal' => 0, 'protein_g' => 0.0, 'carbs_g' => 0.0, 'fat_g' => 0.0];
            foreach (array_slice($items, 0, 15) as $it) {
                $row = [
                    'name' => mb_substr(strip_tags((string) ($it['name'] ?? 'Food')), 0, 60),
                    'portion' => mb_substr(strip_tags((string) ($it['portion'] ?? '')), 0, 40),
                    'kcal' => max(0, min(3000, (int) ($it['kcal'] ?? 0))),
                    'protein_g' => max(0, (float) ($it['protein_g'] ?? 0)), 'carbs_g' => max(0, (float) ($it['carbs_g'] ?? 0)), 'fat_g' => max(0, (float) ($it['fat_g'] ?? 0)),
                ];
                $clean[] = $row;
                foreach ($sum as $k => $_) {
                    $sum[$k] += $row[$k];
                }
            }
            $upd['items'] = json_encode($clean, JSON_UNESCAPED_UNICODE);
            $upd += $sum;
        }
        foreach (['kcal', 'protein_g', 'carbs_g', 'fat_g', 'meal_type'] as $k) {
            if (isset($d[$k])) {
                $upd[$k] = $d[$k];
            }
        }
        DB::update('meal_logs', $upd, 'id = :id', ['id' => $m['id']]);
        $sum = SummaryService::recompute((int) $m['trainee_id'], $m['log_date']);
        if ($sum['over_target']) {
            DB::update('meal_logs', ['over_target' => 1], 'id = :id', ['id' => $m['id']]);
        }
        Response::ok(['meal' => self::mealView(DB::one('SELECT * FROM meal_logs WHERE id = ?', [$m['id']]))] + self::targetFeedback($sum), 'Meal saved.');
    }

    /** Calm, non-medical feedback after a save. Never "stop eating". */
    private static function targetFeedback(array $sum): array
    {
        $tk = $sum['target_kcal'];
        if (!$tk) {
            return ['target_state' => 'no_target', 'target_message' => null];
        }
        $tol = (float) setting('target_tolerance_pct', '10');
        if ($sum['kcal'] >= $tk * (1 + $tol / 100)) {
            return ['target_state' => 'over', 'target_message' => "You're above today's calorie target. Talk to your trainer if you're still hungry - water or a salad can help."];
        }
        if ($sum['kcal'] >= $tk) {
            return ['target_state' => 'reached', 'target_message' => "You've reached today's calorie target. Great job staying on track."];
        }
        return ['target_state' => 'under', 'target_message' => null];
    }

    public static function createManualMeal(array $data): array
    {
        $d = Validator::make($data, [
            'meal_type' => 'required|string|in:breakfast,lunch,tea,snacks,dinner',
            'name'      => 'required|string|min:2|max:60',
            'portion'   => 'nullable|string|max:40',
            'kcal'      => 'required|int|min:0|max:5000',
            'protein_g' => 'nullable|numeric|min:0|max:500',
            'carbs_g'   => 'nullable|numeric|min:0|max:900',
            'fat_g'     => 'nullable|numeric|min:0|max:400',
        ]);
        $t = self::me();
        $item = ['name' => $d['name'], 'portion' => $d['portion'] ?? '', 'kcal' => $d['kcal'], 'protein_g' => $d['protein_g'] ?? 0, 'carbs_g' => $d['carbs_g'] ?? 0, 'fat_g' => $d['fat_g'] ?? 0];
        $id = DB::insert('meal_logs', [
            'trainer_id' => $t['trainer_id'], 'trainee_id' => $t['id'], 'log_date' => today(), 'meal_type' => $d['meal_type'],
            'status' => 'manual', 'source' => 'manual', 'items' => json_encode([$item], JSON_UNESCAPED_UNICODE),
            'kcal' => $d['kcal'], 'protein_g' => $d['protein_g'] ?? 0, 'carbs_g' => $d['carbs_g'] ?? 0, 'fat_g' => $d['fat_g'] ?? 0,
        ]);
        $sum = SummaryService::recompute((int) $t['id'], today());
        if ($sum['over_target']) {
            DB::update('meal_logs', ['over_target' => 1], 'id = :id', ['id' => $id]);
        }
        return ['meal' => self::mealView(DB::one('SELECT * FROM meal_logs WHERE id = ?', [$id]))] + self::targetFeedback($sum);
    }

    /** POST /trainee/meals/manual */
    public static function mealManual(): void
    {
        self::requireConsent();
        Response::ok(self::createManualMeal(Request::body()), 'Meal saved.');
    }

    /** GET /trainee/meals?date= */
    public static function meals(): void
    {
        $date = (string) Request::query('date', today());
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = today();
        }
        Response::ok(self::mealsFor((int) self::me()['id'], $date));
    }

    /** DELETE /trainee/meals/{id} - same day only */
    public static function mealDelete(array $p): void
    {
        $m = Policy::traineeMeal($p['id']);
        if ($m['log_date'] !== today()) {
            throw new ApiException('FORBIDDEN', 'You can delete only today\'s meals. Ask your trainer to fix older entries.', 403);
        }
        DB::update('meal_logs', ['deleted_at' => now()], 'id = :id', ['id' => $m['id']]);
        SummaryService::recompute((int) $m['trainee_id'], $m['log_date']);
        Response::ok(null, 'Meal removed. Photo checks already used today are not returned.');
    }

    public static function addWater(int $ml): array
    {
        if ($ml === 0 || $ml < -1000 || $ml > 2000) {
            throw ApiException::validation(['ml' => 'Enter between 50 and 2000 ml.']);
        }
        $t = self::me();
        DB::insert('water_logs', ['trainer_id' => $t['trainer_id'], 'trainee_id' => $t['id'], 'log_date' => today(), 'ml' => $ml]);
        $sum = SummaryService::recompute((int) $t['id'], today());
        return ['water_ml' => $sum['water_ml']];
    }

    /** POST /trainee/water {ml} (negative to undo a glass) */
    public static function water(): void
    {
        $d = Validator::make(Request::body(), ['ml' => 'required|int|min:-1000|max:2000']);
        Response::ok(self::addWater((int) $d['ml']), 'Water updated.');
    }

    // ------------------------------------------------------------------
    // Progress
    // ------------------------------------------------------------------

    public static function progressFor(array $t, string $range): array
    {
        $tid = (int) $t['id'];
        $days = match ($range) { '7d' => 7, '90d' => 90, 'all' => 3650, default => 30 };
        $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));

        $weights = DB::all('SELECT measured_on d, weight w FROM body_metrics WHERE trainee_id = ? AND weight IS NOT NULL AND deleted_at IS NULL AND measured_on >= ? ORDER BY measured_on, id', [$tid, $from]);
        // Downsample to at most 90 points for smooth charts.
        if (count($weights) > 90) {
            $step = count($weights) / 90;
            $sample = [];
            for ($i = 0; $i < 90; $i++) {
                $sample[] = $weights[(int) floor($i * $step)];
            }
            $sample[] = end($weights);
            $weights = $sample;
        }
        $daily = DB::all('SELECT sum_date d, kcal, target_kcal, protein_g, carbs_g, fat_g, meals_count, shake_taken, over_target FROM trainee_daily_summary WHERE trainee_id = ? AND sum_date >= ? ORDER BY sum_date', [$tid, max($from, date('Y-m-d', strtotime('-89 days')))]);
        $loggedDays = array_filter($daily, static fn($r) => (int) $r['meals_count'] > 0);
        $within = array_filter($loggedDays, static fn($r) => $r['target_kcal'] && !(int) $r['over_target']);
        $n = max(1, count($loggedDays));
        $p = array_sum(array_column($loggedDays, 'protein_g'));
        $c = array_sum(array_column($loggedDays, 'carbs_g'));
        $f = array_sum(array_column($loggedDays, 'fat_g'));
        $macroKcal = max(1, $p * 4 + $c * 4 + $f * 9);
        $metrics = DB::all(
            'SELECT measured_on, weight, waist, chest, hip, arm, body_fat, visceral_fat, muscle_pct, metabolic_age, bmr
             FROM body_metrics WHERE trainee_id = ? AND deleted_at IS NULL AND body_photo_path IS NULL ORDER BY measured_on DESC, id DESC LIMIT 20',
            [$tid]
        );
        $first = $weights[0]['w'] ?? null;
        $last = $weights ? end($weights)['w'] : null;
        $latestW = DB::val('SELECT weight FROM body_metrics WHERE trainee_id = ? AND weight IS NOT NULL AND deleted_at IS NULL ORDER BY measured_on DESC, id DESC LIMIT 1', [$tid]);
        $summaryText = ($first !== null && $last !== null && count($weights) > 1)
            ? sprintf('%s %.1f kg in this period', (float) $last <= (float) $first ? 'Down' : 'Up', abs((float) $last - (float) $first))
            : 'Add a weight entry to start your chart';

        return [
            'range'        => $range,
            'summary_text' => $summaryText,
            'weight'       => [
                'points' => array_map(static fn($r) => ['date' => $r['d'], 'value' => (float) $r['w']], $weights),
                'target' => $t['target_weight'] !== null ? (float) $t['target_weight'] : null,
                'start'  => $t['start_weight'] !== null ? (float) $t['start_weight'] : null,
                'empty'  => count($weights) < 2,
            ],
            'calories'     => [
                'points'          => array_map(static fn($r) => ['date' => $r['d'], 'value' => (int) $r['kcal'], 'target' => $r['target_kcal'] !== null ? (int) $r['target_kcal'] : null], $daily),
                'days_on_track_pct' => (int) round(count($within) * 100 / $n),
                'empty'           => !$loggedDays,
            ],
            'macros'       => [
                'protein_pct' => (int) round($p * 4 * 100 / $macroKcal),
                'carbs_pct'   => (int) round($c * 4 * 100 / $macroKcal),
                'fat_pct'     => (int) round($f * 9 * 100 / $macroKcal),
                'avg_protein_g' => round($p / $n, 1),
            ],
            'consistency'  => array_map(static fn($r) => ['date' => $r['d'], 'logged' => (int) $r['meals_count'] > 0, 'shake' => (bool) $r['shake_taken']], $daily),
            'bmi'          => NutritionService::bmi($latestW !== null ? (float) $latestW : null, $t['height_cm'] ? (float) $t['height_cm'] : null),
            'measurements' => $metrics,
        ];
    }

    /** GET /trainee/progress?range=7d|30d|90d|all */
    public static function progress(): void
    {
        Response::ok(self::progressFor(self::me(), (string) Request::query('range', '30d')));
    }

    /** POST /trainee/metrics {weight} */
    public static function metrics(): void
    {
        $t = self::me();
        if (!(int) $t['allow_self_weight']) {
            throw new ApiException('FORBIDDEN', 'Your trainer records your weight at the centre.', 403);
        }
        $d = Validator::make(Request::body(), ['weight' => 'required|numeric|min:25|max:300']);
        $already = DB::val("SELECT id FROM body_metrics WHERE trainee_id = ? AND measured_on = CURDATE() AND entered_by = 'trainee' AND weight IS NOT NULL", [$t['id']]);
        if ($already) {
            DB::update('body_metrics', ['weight' => $d['weight']], 'id = :id', ['id' => $already]);
        } else {
            DB::insert('body_metrics', ['trainer_id' => $t['trainer_id'], 'trainee_id' => $t['id'], 'measured_on' => today(), 'weight' => $d['weight'], 'entered_by' => 'trainee']);
        }
        Response::ok(null, 'Weight saved.');
    }

    // ------------------------------------------------------------------
    // Wallet, videos, plans, challenges, profile
    // ------------------------------------------------------------------

    /** GET /trainee/wallet */
    public static function wallet(): void
    {
        $tid = (int) self::me()['id'];
        $pkg = WalletService::activePackage($tid);
        $shakes = DB::all('SELECT log_date FROM shake_logs WHERE trainee_id = ? AND active_key = 1 AND log_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY) ORDER BY log_date', [$tid]);
        $history = DB::all(
            "SELECT p.package_name, p.amount, p.start_date, p.end_date, p.status,
                    (SELECT COUNT(*) FROM shake_logs s WHERE s.package_id = p.id AND s.active_key = 1) shakes
             FROM trainee_packages p WHERE p.trainee_id = ? AND p.deleted_at IS NULL ORDER BY p.id DESC LIMIT 20",
            [$tid]
        );
        Response::ok([
            'package'     => WalletService::packageView($pkg),
            'shake_dates' => array_column($shakes, 'log_date'),
            'history'     => array_map(static fn($r) => [
                'package_name' => $r['package_name'], 'amount' => money($r['amount']), 'start_date' => $r['start_date'],
                'end_date' => $r['end_date'], 'status' => $r['status'], 'shakes' => (int) $r['shakes'],
            ], $history),
        ]);
    }

    /** GET /trainee/videos */
    public static function videos(): void
    {
        $t = self::me();
        $rows = DB::all(
            "SELECT v.id, v.title, v.description, v.category, v.youtube_id, vv.progress_percent, vv.watched_at
             FROM videos v LEFT JOIN video_views vv ON vv.video_id = v.id AND vv.trainee_id = ?
             WHERE v.trainer_id = ? AND v.status = 'live' AND v.deleted_at IS NULL
             AND (v.assign_all = 1 OR EXISTS (SELECT 1 FROM video_assignments a WHERE a.video_id = v.id AND a.trainee_id = ?))
             ORDER BY v.id DESC",
            [$t['id'], $t['trainer_id'], $t['id']]
        );
        Response::ok(array_map(static fn($r) => [
            'id' => (int) $r['id'], 'title' => $r['title'], 'description' => $r['description'], 'category' => $r['category'],
            'youtube_id' => $r['youtube_id'], 'thumbnail' => 'https://i.ytimg.com/vi/' . $r['youtube_id'] . '/hqdefault.jpg',
            'watched' => $r['watched_at'] !== null, 'progress_percent' => (int) ($r['progress_percent'] ?? 0),
        ], $rows));
    }

    /** POST /trainee/videos/{id}/watched {progress_percent} */
    public static function videoWatched(array $p): void
    {
        $t = self::me();
        $v = DB::one(
            "SELECT id FROM videos v WHERE id = ? AND trainer_id = ? AND deleted_at IS NULL
             AND (assign_all = 1 OR EXISTS (SELECT 1 FROM video_assignments a WHERE a.video_id = v.id AND a.trainee_id = ?))",
            [$p['id'], $t['trainer_id'], $t['id']]
        );
        if (!$v) {
            throw ApiException::notFound('Video');
        }
        $pct = max(0, min(100, (int) Request::input('progress_percent', 100)));
        DB::run(
            'INSERT INTO video_views (video_id, trainee_id, progress_percent) VALUES (?,?,?)
             ON DUPLICATE KEY UPDATE progress_percent = GREATEST(progress_percent, VALUES(progress_percent)), watched_at = NOW()',
            [$v['id'], $t['id'], $pct]
        );
        Response::ok(null, 'Saved.');
    }

    /** GET /trainee/meal-plan */
    public static function mealPlan(): void
    {
        $row = DB::one(
            'SELECT m.title, m.diet_type, m.kcal, m.plan, tm.assigned_on FROM trainee_meal_plans tm JOIN meal_plan_templates m ON m.id = tm.template_id
             WHERE tm.trainee_id = ? AND tm.is_active = 1 ORDER BY tm.id DESC LIMIT 1',
            [self::me()['id']]
        );
        Response::ok($row ? [
            'title' => $row['title'], 'diet_type' => $row['diet_type'], 'kcal' => (int) $row['kcal'],
            'plan' => json_decode($row['plan'], true), 'assigned_on' => $row['assigned_on'],
        ] : null);
    }

    /** GET /trainee/challenges */
    public static function challenges(): void
    {
        $t = self::me();
        $ids = DB::all('SELECT c.id FROM challenge_members m JOIN challenges c ON c.id = m.challenge_id WHERE m.trainee_id = ? ORDER BY c.end_date DESC LIMIT 5', [$t['id']]);
        $out = [];
        foreach ($ids as $r) {
            $lb = TrainerController::leaderboard((int) $r['id']);
            $mine = array_values(array_filter($lb['leaderboard'], static fn($x) => $x['trainee_id'] === (int) $t['id']))[0] ?? null;
            // Other members are shown by first name only.
            $lb['leaderboard'] = array_map(static fn($x) => ['rank' => $x['rank'], 'name' => explode(' ', $x['name'])[0], 'score' => $x['score'], 'is_me' => $x['trainee_id'] === (int) $t['id']], array_slice($lb['leaderboard'], 0, 10));
            $out[] = $lb + ['my_rank' => $mine['rank'] ?? null, 'my_score' => $mine['score'] ?? null];
        }
        Response::ok($out);
    }

    /** GET /trainee/profile */
    public static function profile(): void
    {
        $t = self::me();
        Response::ok(TrainerController::traineeDetail($t) + ['allow_self_weight' => (bool) $t['allow_self_weight']]);
    }

    /** POST /trainee/profile/photo (multipart: photo) */
    public static function profilePhoto(): void
    {
        $f = Request::file('photo');
        if (!$f) {
            throw ApiException::validation(['photo' => 'Please choose a photo.']);
        }
        $stored = ImageService::store($f, 'avatars', 512, false);
        ImageService::delete(self::me()['photo_path']);
        DB::update('trainees', ['photo_path' => $stored['path']], 'id = :id', ['id' => self::me()['id']]);
        Response::ok(['photo_url' => ImageService::url($stored['path'])], 'Photo updated.');
    }
}
