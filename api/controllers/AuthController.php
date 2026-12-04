<?php
declare(strict_types=1);

final class AuthController
{
    private const OTP_SENT_MSG = 'OTP sent. Please enter the 6-digit code.';

    /**
     * POST /auth/send-otp  {phone, purpose?}
     * Open sign-up: any valid number gets an OTP (log in or create an account).
     * Same reply for every number, so the endpoint does not reveal who is registered.
     * Limits per number, per network and globally are enforced in OtpService.
     */
    public static function sendOtp(): void
    {
        $d = Validator::make(Request::body(), ['phone' => 'required|phone', 'purpose' => 'nullable|string|in:login,reset_pin']);
        $phone = $d['phone'];
        $blocked = DB::val("SELECT id FROM users WHERE phone = ? AND status <> 'active'", [$phone]);
        if ($blocked) {
            RateLimiter::enforce('otp:ip:' . client_ip(), 10, 3600, 'Too many OTP requests from this network. Try again later.');
        } else {
            OtpService::send($phone, 'login');
        }
        Response::ok(['resend_after' => 30, 'expires_in' => OtpService::EXPIRY_SECONDS], self::OTP_SENT_MSG);
    }

    /** POST /auth/verify-otp {phone, otp, device_name?, platform?} -> temp token (set-pin only, 10 min) */
    public static function verifyOtp(): void
    {
        $d = Validator::make(Request::body(), [
            'phone'       => 'required|phone',
            'otp'         => 'required|string|min:4|max:8',
            'device_name' => 'nullable|string|max:120',
            'platform'    => 'nullable|string|in:android,ios,web',
        ]);
        RateLimiter::enforce('verify:ip:' . client_ip(), 30, 3600);
        $existing = DB::one('SELECT * FROM users WHERE phone = ?', [$d['phone']]);
        if ($existing && $existing['status'] !== 'active') {
            throw new ApiException('FORBIDDEN', 'This account is not active. Please contact support.', 403);
        }
        // The OTP is checked first; an account is only created for a verified number.
        OtpService::verify($d['phone'], (string) $d['otp'], 'login');
        $isNew = false;
        if (!$existing) {
            DB::run('INSERT IGNORE INTO users (phone) VALUES (?)', [$d['phone']]);
            $isNew = true;
        }
        $user = DB::one("SELECT * FROM users WHERE phone = ? AND status = 'active'", [$d['phone']]);
        if (!$user) {
            throw new ApiException('FORBIDDEN', 'This account is not active. Please contact support.', 403);
        }
        $memberships = Auth::memberships((int) $user['id']);
        if (!$memberships) {
            // General app: a number with no centre account gets its own personal profile.
            Auth::ensureMember((int) $user['id']);
            $memberships = Auth::memberships((int) $user['id']);
            if ($isNew) {
                activity('member', null, 'signed_up');
            }
        }
        // Logging in again cancels a pending account deletion.
        DB::run("UPDATE deletion_requests SET status = 'cancelled', note = 'Cancelled by login' WHERE user_id = ? AND status = 'pending'", [$user['id']]);
        DB::update('users', ['pin_failed_count' => 0, 'locked_until' => null], 'id = :id', ['id' => $user['id']]);

        $temp = Auth::issue((int) $user['id'], 'temp', null, $d);
        Response::ok([
            'temp_token'  => $temp,
            'expires_in'  => Auth::TEMP_MINUTES * 60,
            'pin_set'     => $user['pin_hash'] !== null,
            'is_new'      => $isNew,
            'memberships' => $memberships,
        ], 'OTP verified. Please set your 4-digit PIN.');
    }

    /** POST /auth/set-pin {pin, role?, profile_id?} (temp token) -> full token */
    public static function setPin(): void
    {
        Auth::requireRole('temp');
        $body = Request::body();
        $skip = filter_var($body['skip_pin'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $d = Validator::make($body, [
            'pin'        => ($skip ? 'nullable' : 'required') . '|string|min:4|max:4',
            'role'       => 'nullable|string|in:trainer,trainee,member',
            'profile_id' => 'nullable|int',
        ]);
        if ($skip) {
            // PIN is optional: the user can set one later in Settings to lock the app.
            $user = Auth::$user;
            $choice = self::pickMembership((int) $user['id'], $d['role'] ?? null, isset($d['profile_id']) ? (int) $d['profile_id'] : null);
            if (!$user['first_login_at']) {
                DB::update('users', ['first_login_at' => now()], 'id = :id', ['id' => $user['id']]);
            }
            self::markFirstLogin($choice);
            DB::run('UPDATE auth_tokens SET revoked_at = NOW() WHERE id = ?', [Auth::$token['id']]);
            $token = Auth::issue((int) $user['id'], $choice['role'], $choice['profile_id'], [
                'device_name' => Auth::$token['device_name'],
                'platform'    => Auth::$token['platform'],
            ]);
            Response::ok(self::sessionPayload($token, $choice, (int) $user['id']), 'Welcome to FitSmart.');
            return;
        }
        if (!preg_match('/^\d{4}$/', $d['pin'])) {
            throw ApiException::validation(['pin' => 'PIN must be 4 digits.']);
        }
        if (in_array($d['pin'], ['0000', '1111', '1234', '4321', '2222', '9999'], true)) {
            throw ApiException::validation(['pin' => 'This PIN is too easy to guess. Choose another.']);
        }
        $user = Auth::$user;
        $choice = self::pickMembership((int) $user['id'], $d['role'] ?? null, isset($d['profile_id']) ? (int) $d['profile_id'] : null);

        DB::update('users', [
            'pin_hash'         => password_hash($d['pin'], PASSWORD_DEFAULT),
            'pin_failed_count' => 0,
            'pin_total_failed' => 0,
            'locked_until'     => null,
            'first_login_at'   => $user['first_login_at'] ?? now(),
        ], 'id = :id', ['id' => $user['id']]);
        Auth::revokeAll((int) $user['id']);   // PIN change logs out every other device
        self::markFirstLogin($choice);

        $token = Auth::issue((int) $user['id'], $choice['role'], $choice['profile_id'], [
            'device_name' => Auth::$token['device_name'],
            'platform'    => Auth::$token['platform'],
        ]);
        activity($choice['role'], $choice['profile_id'], 'pin_set');
        Response::ok(self::sessionPayload($token, $choice, (int) $user['id']), 'PIN set. Welcome to FitSmart.');
    }

    /** POST /auth/login-pin {phone, pin, device_name?, platform?} */
    public static function loginPin(): void
    {
        $d = Validator::make(Request::body(), [
            'phone'       => 'required|phone',
            'pin'         => 'required|string|min:4|max:4',
            'device_name' => 'nullable|string|max:120',
            'platform'    => 'nullable|string|in:android,ios,web',
            'role'        => 'nullable|string|in:trainer,trainee,member',
            'profile_id'  => 'nullable|int',
        ]);
        RateLimiter::enforce('pin:ip:' . client_ip(), 30, 900);
        $user = DB::one("SELECT * FROM users WHERE phone = ? AND status = 'active'", [$d['phone']]);
        if (!$user || $user['pin_hash'] === null) {
            throw new ApiException('PIN_INVALID', 'Incorrect number or PIN. If this is your first login, use OTP.', 422, [], ['otp_required' => true]);
        }
        if ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
            throw new ApiException('PIN_LOCKED', 'Too many wrong PINs. Try again after ' . date('h:i A', strtotime($user['locked_until'])) . ' or log in with OTP.', 423, [], [
                'locked_until' => $user['locked_until'],
            ]);
        }
        if (!password_verify($d['pin'], $user['pin_hash'])) {
            $failed = (int) $user['pin_failed_count'] + 1;
            $total = (int) $user['pin_total_failed'] + 1;
            $upd = ['pin_failed_count' => $failed, 'pin_total_failed' => $total];
            if ($total >= 10) {
                $upd['pin_hash'] = null; // force OTP reset
                $upd['pin_failed_count'] = 0;
            } elseif ($failed >= 5) {
                $upd['locked_until'] = date('Y-m-d H:i:s', time() + 900);
                $upd['pin_failed_count'] = 0;
            }
            DB::update('users', $upd, 'id = :id', ['id' => $user['id']]);
            if ($total >= 10) {
                throw new ApiException('PIN_INVALID', 'Too many wrong PINs. Please log in with OTP and set a new PIN.', 422, [], ['otp_required' => true]);
            }
            throw new ApiException('PIN_INVALID', 'Incorrect PIN. ' . max(0, 5 - $failed) . ' attempts left.', 422);
        }
        $choice = self::pickMembership((int) $user['id'], $d['role'] ?? null, isset($d['profile_id']) ? (int) $d['profile_id'] : null);
        DB::update('users', ['pin_failed_count' => 0, 'pin_total_failed' => 0, 'locked_until' => null], 'id = :id', ['id' => $user['id']]);
        DB::run("UPDATE deletion_requests SET status = 'cancelled', note = 'Cancelled by login' WHERE user_id = ? AND status = 'pending'", [$user['id']]);
        $token = Auth::issue((int) $user['id'], $choice['role'], $choice['profile_id'], $d);
        Response::ok(self::sessionPayload($token, $choice, (int) $user['id']), 'Welcome back.');
    }

    /** POST /auth/logout */
    public static function logout(): void
    {
        Auth::resolve();
        DB::run('UPDATE auth_tokens SET revoked_at = NOW() WHERE id = ?', [Auth::$token['id']]);
        Response::ok(null, 'Logged out.');
    }

    public static function pickMembership(int $userId, ?string $role, ?int $profileId): array
    {
        $list = Auth::memberships($userId);
        if (!$list) {
            throw new ApiException('FORBIDDEN', 'No account was found for this number. Please log in with OTP.', 403, [], ['otp_required' => true]);
        }
        if ($role && $profileId) {
            foreach ($list as $m) {
                if ($m['role'] === $role && $m['profile_id'] === $profileId) {
                    return $m;
                }
            }
            throw ApiException::forbidden('This account is not available for your number.');
        }
        // Default: most recently used membership, else trainer first.
        $last = DB::one(
            "SELECT active_role, profile_id FROM auth_tokens WHERE user_id = ? AND active_role IN ('trainer','trainee','member')
             ORDER BY id DESC LIMIT 1",
            [$userId]
        );
        if ($last) {
            foreach ($list as $m) {
                if ($m['role'] === $last['active_role'] && $m['profile_id'] === (int) $last['profile_id']) {
                    return $m;
                }
            }
        }
        return $list[0];
    }

    private static function markFirstLogin(array $m): void
    {
        if ($m['role'] === 'trainee') {
            DB::run('UPDATE trainees SET first_login_at = COALESCE(first_login_at, NOW()) WHERE id = ?', [$m['profile_id']]);
        }
    }

    public static function sessionPayload(string $token, array $choice, int $userId): array
    {
        return [
            'token'       => $token,
            'expires_in'  => Auth::TOKEN_DAYS * 86400,
            'role'        => $choice['role'],
            'profile_id'  => $choice['profile_id'],
            'memberships' => Auth::memberships($userId),
            'consent'     => CommonController::consentState($userId, $choice['role']),
            'pin_set'     => DB::val('SELECT pin_hash FROM users WHERE id = ?', [$userId]) !== null,
        ];
    }
}
