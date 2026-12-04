<?php
declare(strict_types=1);

/**
 * OTP generation / verification. SMS is sent through a driver (mock, msg91 or 2ndcode).
 * Nothing about SMS is shown in the Owner panel or the app.
 */
final class OtpService
{
    public const EXPIRY_SECONDS = 300;
    public const MAX_VERIFY_ATTEMPTS = 5;

    public static function send(string $phone, string $purpose = 'login'): void
    {
        RateLimiter::enforce("otp:phone:$phone", 3, 900, 'Too many OTP requests. Please wait 15 minutes.');
        RateLimiter::enforce('otp:ip:' . client_ip(), 10, 3600, 'Too many OTP requests from this network. Try again later.');
        RateLimiter::enforce('otp:global:' . today(), 5000, 86400, 'OTP service is busy. Please try again later.');

        $user = DB::one('SELECT is_reviewer FROM users WHERE phone = ?', [$phone]);
        $isReviewer = $user && (int) $user['is_reviewer'] === 1;
        $otp = $isReviewer
            ? (string) setting('reviewer_otp', '123456')
            : str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::insert('otp_requests', [
            'phone'      => $phone,
            'otp_hash'   => password_hash($otp, PASSWORD_DEFAULT),
            'purpose'    => $purpose,
            'expires_at' => date('Y-m-d H:i:s', time() + self::EXPIRY_SECONDS),
            'ip'         => client_ip(),
        ]);

        if ($isReviewer) {
            return; // store reviewers use the fixed OTP; no SMS is sent
        }
        try {
            self::driver()->sendOtp($phone, $otp);
        } catch (Throwable $e) {
            // Do not leave a usable row behind when the SMS was not sent.
            DB::run('UPDATE otp_requests SET expires_at = NOW() WHERE phone = ? AND verified_at IS NULL', [$phone]);
            throw $e;
        }
    }

    public static function verify(string $phone, string $code, string $purpose = 'login'): bool
    {
        $row = DB::one(
            'SELECT * FROM otp_requests WHERE phone = ? AND purpose = ? AND verified_at IS NULL
             ORDER BY id DESC LIMIT 1',
            [$phone, $purpose]
        );
        if (!$row) {
            throw new ApiException('OTP_INVALID', 'Please request a new OTP.', 422);
        }
        if (strtotime($row['expires_at']) < time()) {
            throw new ApiException('OTP_EXPIRED', 'OTP has expired. Please request a new one.', 422);
        }
        if ((int) $row['attempts'] >= self::MAX_VERIFY_ATTEMPTS) {
            throw new ApiException('OTP_INVALID', 'Too many wrong attempts. Please request a new OTP.', 422);
        }
        DB::run('UPDATE otp_requests SET attempts = attempts + 1 WHERE id = ?', [$row['id']]);
        if (!preg_match('/^\d{4,8}$/', $code) || !self::matches($phone, $code, $row)) {
            throw new ApiException('OTP_INVALID', 'Incorrect OTP. Please try again.', 422);
        }
        DB::run('UPDATE otp_requests SET verified_at = NOW() WHERE id = ?', [$row['id']]);
        return true;
    }

    /**
     * Providers that make their own OTP (2nd Code) are asked to verify it.
     * Reviewer accounts always use the local fixed OTP.
     */
    private static function matches(string $phone, string $code, array $row): bool
    {
        $driver = self::driver();
        if (method_exists($driver, 'verifyOtp')) {
            $user = DB::one('SELECT is_reviewer FROM users WHERE phone = ?', [$phone]);
            if (!($user && (int) $user['is_reviewer'] === 1)) {
                return $driver->verifyOtp($phone, $code);
            }
        }
        return password_verify($code, $row['otp_hash']);
    }

    private static function driver(): SmsDriver
    {
        return match (Env::get('SMS_DRIVER', 'mock')) {
            '2ndcode' => new SmsSecondCode(),
            'msg91' => new SmsMsg91(),
            default => new SmsMock(),
        };
    }
}
