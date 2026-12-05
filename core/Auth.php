<?php
declare(strict_types=1);

/**
 * App authentication with opaque bearer tokens (stored hashed).
 * Roles: temp (after OTP, can only set PIN), trainer, trainee, member (self sign-up in the general app).
 */
final class Auth
{
    public static ?array $user = null;
    public static ?array $token = null;
    public static ?array $trainer = null;
    public static ?array $trainee = null;
    public static ?array $member = null;
    public static ?string $role = null;

    /** App sessions stay logged in until the user logs out (renewed on every use). */
    public const TOKEN_DAYS = 3650;
    public const TEMP_MINUTES = 10;

    public static function issue(int $userId, string $role, ?int $profileId, array $device = []): string
    {
        $plain = random_token(32);
        $expires = $role === 'temp'
            ? date('Y-m-d H:i:s', time() + self::TEMP_MINUTES * 60)
            : date('Y-m-d H:i:s', time() + self::TOKEN_DAYS * 86400);
        $tokenId = DB::insert('auth_tokens', [
            'user_id'     => $userId,
            'active_role' => $role,
            'profile_id'  => $profileId,
            'token_hash'  => hash('sha256', $plain),
            'device_name' => isset($device['device_name']) ? substr((string) $device['device_name'], 0, 120) : null,
            'platform'    => in_array($device['platform'] ?? null, ['android', 'ios', 'web'], true) ? $device['platform'] : null,
            'expires_at'  => $expires,
        ]);
        // A database without the latest migration silently stores an empty role, and every later
        // request is then refused. Stop here with a clear log line instead.
        if (DB::val('SELECT active_role FROM auth_tokens WHERE id = ?', [$tokenId]) !== $role) {
            DB::run('UPDATE auth_tokens SET revoked_at = NOW() WHERE id = ?', [$tokenId]);
            error_log("FitSmart: auth_tokens.active_role cannot store '$role'. Run database/migrations/004_member_login_fix_and_club_code.sql");
            throw new ApiException('SERVER_ERROR', 'Login is being updated. Please try again in a few minutes.', 503);
        }
        return $plain;
    }

    public static function revokeAll(int $userId, ?int $exceptTokenId = null): void
    {
        DB::run(
            'UPDATE auth_tokens SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL' . ($exceptTokenId ? ' AND id <> ?' : ''),
            $exceptTokenId ? [$userId, $exceptTokenId] : [$userId]
        );
    }

    /** Resolve the bearer token once per request. */
    public static function resolve(): void
    {
        if (self::$token !== null) {
            return;
        }
        $plain = Request::bearer();
        if (!$plain) {
            throw new ApiException('AUTH_REQUIRED', 'Please log in.', 401);
        }
        $tok = DB::one(
            'SELECT t.*, u.phone, u.status AS user_status, u.is_reviewer, u.locked_until
             FROM auth_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = ? LIMIT 1',
            [hash('sha256', $plain)]
        );
        if (!$tok || $tok['revoked_at'] !== null || strtotime($tok['expires_at']) < time()) {
            throw new ApiException('AUTH_EXPIRED', 'Your session has expired. Please log in again.', 401);
        }
        if ($tok['user_status'] !== 'active') {
            throw new ApiException('AUTH_EXPIRED', 'This account is not active.', 401);
        }
        self::$token = $tok;
        self::$role = $tok['active_role'];
        self::$user = DB::one('SELECT * FROM users WHERE id = ?', [$tok['user_id']]);

        // Touch at most once per 5 minutes to save writes on shared hosting.
        if (!$tok['last_used_at'] || strtotime($tok['last_used_at']) < time() - 300) {
            // Sliding session: every use pushes the end date forward, so active users are never logged out.
            // Web dashboard sessions end after 1 day without use (a laptop can be shared); the app never logs out.
            $renew = $tok['active_role'] === 'temp' ? '' : ', expires_at = DATE_ADD(NOW(), INTERVAL ' . (($tok['platform'] ?? '') === 'web' ? 1 : self::TOKEN_DAYS) . ' DAY)';
            DB::run('UPDATE auth_tokens SET last_used_at = NOW()' . $renew . ' WHERE id = ?', [$tok['id']]);
            DB::run('UPDATE users SET last_active_at = NOW() WHERE id = ?', [$tok['user_id']]);
        }
    }

    /** @param string $role trainer|trainee|temp|any */
    public static function requireRole(string $role): void
    {
        self::resolve();
        if ($role === 'any') {
            if (self::$role === 'temp') {
                throw new ApiException('FORBIDDEN', 'Please set your PIN first.', 403);
            }
            self::loadProfile();
            return;
        }
        if (self::$role !== $role) {
            throw ApiException::forbidden();
        }
        self::loadProfile();
    }

    private static function loadProfile(): void
    {
        $pid = (int) self::$token['profile_id'];
        if (self::$role === 'trainer') {
            self::$trainer = DB::one('SELECT * FROM trainers WHERE id = ? AND user_id = ? AND deleted_at IS NULL', [$pid, self::$user['id']]);
            if (!self::$trainer) {
                throw new ApiException('AUTH_EXPIRED', 'Trainer account not found.', 401);
            }
            PlanService::refreshStatus(self::$trainer);
            if (!self::$trainer['last_active_at'] || strtotime(self::$trainer['last_active_at']) < time() - 300) {
                DB::run('UPDATE trainers SET last_active_at = NOW() WHERE id = ?', [$pid]);
            }
        } elseif (self::$role === 'trainee') {
            self::$trainee = DB::one(
                'SELECT * FROM trainees WHERE id = ? AND user_id = ? AND deleted_at IS NULL AND status <> "left"',
                [$pid, self::$user['id']]
            );
            if (!self::$trainee) {
                throw new ApiException('AUTH_EXPIRED', 'Your trainee account is not active.', 401);
            }
            self::$trainer = DB::one('SELECT * FROM trainers WHERE id = ?', [self::$trainee['trainer_id']]);
            if (self::$trainer) {
                PlanService::refreshStatus(self::$trainer);
            }
        } elseif (self::$role === 'member') {
            self::$member = DB::one('SELECT * FROM members WHERE id = ? AND user_id = ? AND deleted_at IS NULL', [$pid, self::$user['id']]);
            if (!self::$member) {
                throw new ApiException('AUTH_EXPIRED', 'Your account is not active. Please log in again.', 401);
            }
        }
    }

    /** Trainer writes are blocked once the plan is expired or blocked (read-only mode). */
    public static function requireTrainerWritable(): void
    {
        $s = self::$trainer['sub_status'] ?? 'expired';
        if (in_array($s, ['expired', 'blocked'], true)) {
            throw new ApiException('PLAN_EXPIRED', 'Your plan has expired. Renew on the web to continue adding data.', 402, [], [
                'billing_url' => app_url('billing/'),
            ]);
        }
    }

    /** Memberships of a user: trainer profile + trainee memberships + own (member) profile. */
    public static function memberships(int $userId): array
    {
        $out = [];
        $t = DB::one('SELECT id, name, center_name, sub_status FROM trainers WHERE user_id = ? AND deleted_at IS NULL', [$userId]);
        if ($t) {
            $out[] = ['role' => 'trainer', 'profile_id' => (int) $t['id'], 'title' => $t['center_name'], 'subtitle' => 'Trainer'];
        }
        $rows = DB::all(
            'SELECT te.id, te.name, tr.center_name FROM trainees te JOIN trainers tr ON tr.id = te.trainer_id
             WHERE te.user_id = ? AND te.deleted_at IS NULL AND te.status <> "left" AND tr.deleted_at IS NULL',
            [$userId]
        );
        foreach ($rows as $r) {
            $out[] = ['role' => 'trainee', 'profile_id' => (int) $r['id'], 'title' => $r['center_name'], 'subtitle' => 'Trainee - ' . $r['name']];
        }
        $m = DB::one('SELECT id, name FROM members WHERE user_id = ? AND deleted_at IS NULL', [$userId]);
        if ($m) {
            $out[] = ['role' => 'member', 'profile_id' => (int) $m['id'], 'title' => $m['name'] ?: 'My FitSmart', 'subtitle' => 'Personal'];
        }
        return $out;
    }

    /** Self sign-up: give a user with no account their own member profile. Returns the member id. */
    public static function ensureMember(int $userId): int
    {
        $id = DB::val('SELECT id FROM members WHERE user_id = ? AND deleted_at IS NULL', [$userId]);
        if ($id) {
            return (int) $id;
        }
        DB::run('INSERT IGNORE INTO members (user_id) VALUES (?)', [$userId]);
        return (int) DB::val('SELECT id FROM members WHERE user_id = ?', [$userId]);
    }
}
