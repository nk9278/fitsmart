<?php
declare(strict_types=1);

/**
 * Tenant isolation guard. Every {id} resource is loaded through here,
 * scoped to the logged-in trainer or trainee, so no one can read another centre's data.
 */
final class Policy
{
    public static function trainerTrainee(int $traineeId): array
    {
        $row = DB::one(
            'SELECT * FROM trainees WHERE id = ? AND trainer_id = ? AND deleted_at IS NULL',
            [$traineeId, Auth::$trainer['id']]
        );
        if (!$row) {
            throw ApiException::notFound('Trainee');
        }
        return $row;
    }

    public static function trainerPackage(int $packageId): array
    {
        $row = DB::one(
            'SELECT * FROM trainee_packages WHERE id = ? AND trainer_id = ? AND deleted_at IS NULL',
            [$packageId, Auth::$trainer['id']]
        );
        if (!$row) {
            throw ApiException::notFound('Package');
        }
        return $row;
    }

    public static function trainerMeal(int $mealId): array
    {
        $row = DB::one('SELECT * FROM meal_logs WHERE id = ? AND trainer_id = ? AND deleted_at IS NULL', [$mealId, Auth::$trainer['id']]);
        if (!$row) {
            throw ApiException::notFound('Meal');
        }
        return $row;
    }

    public static function trainerRow(string $table, int $id, string $label): array
    {
        $allowed = ['trainer_income', 'trainer_expenses', 'videos', 'leads', 'challenges', 'shake_logs', 'meal_plan_templates'];
        if (!in_array($table, $allowed, true)) {
            throw new LogicException('Table not allowed in Policy::trainerRow');
        }
        $soft = in_array($table, ['trainer_income', 'trainer_expenses', 'videos', 'leads', 'meal_plan_templates'], true) ? ' AND deleted_at IS NULL' : '';
        $row = DB::one("SELECT * FROM `$table` WHERE id = ? AND trainer_id = ?$soft", [$id, Auth::$trainer['id']]);
        if (!$row) {
            throw ApiException::notFound($label);
        }
        return $row;
    }

    public static function traineeMeal(int $mealId): array
    {
        $row = DB::one('SELECT * FROM meal_logs WHERE id = ? AND trainee_id = ? AND deleted_at IS NULL', [$mealId, Auth::$trainee['id']]);
        if (!$row) {
            throw ApiException::notFound('Meal');
        }
        return $row;
    }
}
