<?php
declare(strict_types=1);

/**
 * Calorie target suggestion (never auto-applied; trainer confirms).
 * BMR: Mifflin-St Jeor. TDEE = BMR x activity factor.
 * Weight loss: up to 500 kcal deficit, never below floor (1200 F / 1500 M).
 * Macros default 30% protein / 40% carbs / 30% fat.
 */
final class NutritionService
{
    private const ACTIVITY = [
        'sedentary'   => 1.2,
        'light'       => 1.375,
        'moderate'    => 1.55,
        'active'      => 1.725,
        'very_active' => 1.9,
    ];

    public static function floorFor(?string $gender): int
    {
        return $gender === 'male'
            ? (int) setting('calorie_floor_male', '1500')
            : (int) setting('calorie_floor_female', '1200');
    }

    public static function suggest(array $trainee, ?float $weight = null): array
    {
        $w = $weight ?? (float) ($trainee['start_weight'] ?: 70);
        $h = (float) ($trainee['height_cm'] ?: 160);
        $age = age_from_dob($trainee['dob']) ?? 30;
        $gender = $trainee['gender'] ?? 'female';
        $s = match ($gender) { 'male' => 5, 'female' => -161, default => -78 };
        $bmr = 10 * $w + 6.25 * $h - 5 * $age + $s;
        $tdee = $bmr * (self::ACTIVITY[$trainee['activity_level'] ?? 'light'] ?? 1.375);

        $kcal = match ($trainee['goal'] ?? 'weight_loss') {
            'weight_loss'                => $tdee - 500,
            'weight_gain', 'muscle_gain' => $tdee + 300,
            default                      => $tdee,
        };
        $kcal = (int) (round(max($kcal, self::floorFor($gender)) / 10) * 10);

        return [
            'bmr'       => (int) round($bmr),
            'tdee'      => (int) round($tdee),
            'kcal'      => $kcal,
            'protein_g' => (int) round($kcal * 0.30 / 4),
            'carbs_g'   => (int) round($kcal * 0.40 / 4),
            'fat_g'     => (int) round($kcal * 0.30 / 9),
            'water_ml'  => (int) max(2000, round($w * 35 / 250) * 250),
            'floor'     => self::floorFor($gender),
        ];
    }

    public static function targetFor(int $traineeId, ?string $date = null): ?array
    {
        return DB::one(
            'SELECT kcal, protein_g, carbs_g, fat_g, water_ml, effective_from FROM nutrition_targets
             WHERE trainee_id = ? AND effective_from <= ? ORDER BY effective_from DESC, id DESC LIMIT 1',
            [$traineeId, $date ?? today()]
        );
    }

    /** Meal type from IST time of day. */
    public static function mealTypeNow(): string
    {
        $h = (int) date('G');
        return match (true) {
            $h < 11  => 'breakfast',
            $h < 16  => 'lunch',
            $h < 18  => 'tea',
            $h < 20  => 'snacks',
            default  => 'dinner',
        };
    }

    public static function bmi(?float $weight, ?float $heightCm): ?float
    {
        if (!$weight || !$heightCm) {
            return null;
        }
        $m = $heightCm / 100;
        return round($weight / ($m * $m), 1);
    }
}
