<?php
declare(strict_types=1);

/** Keeps trainee_daily_summary up to date. Dashboards, rings and streaks read only from it. */
final class SummaryService
{
    public static function recompute(int $traineeId, string $date): array
    {
        $t = DB::one('SELECT trainer_id FROM trainees WHERE id = ?', [$traineeId]);
        if (!$t) {
            return [];
        }
        $m = DB::one(
            "SELECT COALESCE(SUM(kcal),0) kcal, COALESCE(SUM(protein_g),0) p, COALESCE(SUM(carbs_g),0) c, COALESCE(SUM(fat_g),0) f, COUNT(*) n
             FROM meal_logs WHERE trainee_id = ? AND log_date = ? AND deleted_at IS NULL AND status IN ('confirmed','manual')",
            [$traineeId, $date]
        );
        $water = (int) DB::val('SELECT COALESCE(SUM(ml),0) FROM water_logs WHERE trainee_id = ? AND log_date = ?', [$traineeId, $date]);
        $shake = (int) DB::val('SELECT COUNT(*) FROM shake_logs WHERE trainee_id = ? AND log_date = ? AND active_key = 1', [$traineeId, $date]);
        $target = NutritionService::targetFor($traineeId, $date);
        $targetKcal = $target ? (int) $target['kcal'] : null;
        $tol = (float) setting('target_tolerance_pct', '10');
        $over = $targetKcal && (int) $m['kcal'] > $targetKcal * (1 + $tol / 100) ? 1 : 0;

        $row = [
            'trainee_id'  => $traineeId,
            'sum_date'    => $date,
            'trainer_id'  => (int) $t['trainer_id'],
            'kcal'        => (int) $m['kcal'],
            'protein_g'   => round((float) $m['p'], 1),
            'carbs_g'     => round((float) $m['c'], 1),
            'fat_g'       => round((float) $m['f'], 1),
            'water_ml'    => max(0, min(65535, $water)),
            'meals_count' => (int) $m['n'],
            'shake_taken' => $shake > 0 ? 1 : 0,
            'target_kcal' => $targetKcal,
            'over_target' => $over,
        ];
        DB::run(
            'INSERT INTO trainee_daily_summary (trainee_id, sum_date, trainer_id, kcal, protein_g, carbs_g, fat_g, water_ml, meals_count, shake_taken, target_kcal, over_target)
             VALUES (:trainee_id, :sum_date, :trainer_id, :kcal, :protein_g, :carbs_g, :fat_g, :water_ml, :meals_count, :shake_taken, :target_kcal, :over_target)
             ON DUPLICATE KEY UPDATE kcal = VALUES(kcal), protein_g = VALUES(protein_g), carbs_g = VALUES(carbs_g), fat_g = VALUES(fat_g),
             water_ml = VALUES(water_ml), meals_count = VALUES(meals_count), shake_taken = VALUES(shake_taken),
             target_kcal = VALUES(target_kcal), over_target = VALUES(over_target)',
            $row
        );
        return $row;
    }

    /** Consecutive days (ending today or yesterday) with at least one logged meal. */
    public static function streak(int $traineeId): int
    {
        $dates = DB::all(
            'SELECT sum_date FROM trainee_daily_summary WHERE trainee_id = ? AND meals_count > 0 AND sum_date <= CURDATE()
             ORDER BY sum_date DESC LIMIT 400',
            [$traineeId]
        );
        $streak = 0;
        $expect = today();
        foreach ($dates as $i => $r) {
            if ($i === 0 && $r['sum_date'] !== $expect) {
                $expect = date('Y-m-d', strtotime('-1 day'));
            }
            if ($r['sum_date'] !== $expect) {
                break;
            }
            $streak++;
            $expect = date('Y-m-d', strtotime($expect . ' -1 day'));
        }
        return $streak;
    }
}
