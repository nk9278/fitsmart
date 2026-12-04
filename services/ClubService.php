<?php
declare(strict_types=1);

/**
 * Nutrition clubs: every coach (trainer) has a short club code.
 * A member who enters it in the app is added to that coach's trainee list.
 */
final class ClubService
{
    /** No 0/O, 1/I/L, so codes are easy to read out on the phone. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** The trainer's club code, created the first time it is needed. */
    public static function codeFor(array $trainer): string
    {
        if (!empty($trainer['club_code'])) {
            return (string) $trainer['club_code'];
        }
        for ($i = 0; $i < 10; $i++) {
            $code = '';
            for ($j = 0; $j < 6; $j++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            if (!DB::val('SELECT id FROM trainers WHERE club_code = ?', [$code])) {
                DB::run('UPDATE trainers SET club_code = ? WHERE id = ? AND club_code IS NULL', [$code, $trainer['id']]);
                return (string) DB::val('SELECT club_code FROM trainers WHERE id = ?', [$trainer['id']]);
            }
        }
        throw new ApiException('SERVER_ERROR', 'Could not create a club code. Please try again.', 503);
    }

    public static function normalize(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    /** Active club for a code, or a validation error on the "club_code" field. */
    public static function find(string $code): array
    {
        $code = self::normalize($code);
        $t = strlen($code) >= 4 && strlen($code) <= 8
            ? DB::one("SELECT * FROM trainers WHERE club_code = ? AND deleted_at IS NULL AND sub_status <> 'blocked'", [$code])
            : null;
        if (!$t) {
            throw ApiException::validation(['club_code' => 'This club code is not valid. Please check it with your coach.']);
        }
        return $t;
    }

    public static function publicInfo(array $t): array
    {
        return [
            'code'        => (string) $t['club_code'],
            'club_name'   => $t['center_name'],
            'coach_name'  => $t['name'],
            'city'        => $t['city'],
            'logo_url'    => $t['logo_path'] ? ImageService::url($t['logo_path']) : null,
        ];
    }

    /**
     * Adds the member to the coach's club as a trainee and returns the trainee id.
     * Profile details the member already gave (name, height, weight) are copied over.
     */
    public static function join(array $trainer, array $user, array $member): int
    {
        return DB::tx(static function () use ($trainer, $user, $member) {
            $uid = (int) $user['id'];
            $exists = DB::one('SELECT id, status, deleted_at FROM trainees WHERE trainer_id = ? AND user_id = ?', [$trainer['id'], $uid]);
            if ($exists && $exists['deleted_at'] === null && $exists['status'] !== 'left') {
                return (int) $exists['id']; // already in this club
            }
            try {
                PlanService::assertCanAddTrainee($trainer);
            } catch (ApiException $e) {
                if ($e->errorCode === 'PLAN_LIMIT_REACHED') {
                    throw ApiException::validation(['club_code' => 'This club cannot add new members right now. Please contact your coach.']);
                }
                throw $e;
            }
            $weight = $member['weight_kg'] !== null ? (float) $member['weight_kg'] : null;
            $row = [
                'name'           => $member['name'] ?: 'Member',
                'gender'         => $member['gender'],
                'dob'            => $member['dob'],
                'height_cm'      => $member['height_cm'],
                'start_weight'   => $weight,
                'goal'           => match ($member['goal']) { 'muscle_gain' => 'muscle_gain', 'maintain' => 'healthy_life', default => 'weight_loss' },
                'activity_level' => $member['activity_level'] ?: 'light',
                'status'         => 'active',
                'joined_on'      => today(),
                'deleted_at'     => null,
            ];
            if ($exists) {
                DB::update('trainees', $row, 'id = :id', ['id' => $exists['id']]);
                $id = (int) $exists['id'];
            } else {
                $colors = ['#4DA3FF', '#FF7A45', '#7C5CFF', '#22C55E', '#F5A524', '#FF5C8A', '#14B8A6'];
                $id = DB::insert('trainees', $row + ['user_id' => $uid, 'trainer_id' => $trainer['id'], 'avatar_color' => $colors[array_rand($colors)]]);
            }
            if ($weight !== null) {
                DB::insert('body_metrics', ['trainer_id' => $trainer['id'], 'trainee_id' => $id, 'measured_on' => today(), 'weight' => $weight, 'entered_by' => 'trainee']);
            }
            PlanService::updatePeak((int) $trainer['id']);
            activity('member', (int) $member['id'], 'club_joined', 'trainees', $id);
            try {
                NotifyService::send((int) $trainer['user_id'], 'trainer', 'New club member',
                    sprintf('%s joined your club with your club code.', $row['name']), 'club_join', ['trainee_id' => $id]);
            } catch (Throwable $e) {
                error_log('FitSmart club notify: ' . $e->getMessage());
            }
            return $id;
        });
    }
}
