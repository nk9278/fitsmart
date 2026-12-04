<?php
declare(strict_types=1);

/** Development only: writes the OTP to storage/logs/otp.log on the server. */
final class SmsMock implements SmsDriver
{
    public function sendOtp(string $phone, string $otp): void
    {
        $line = sprintf("[%s] %s OTP %s\n", now(), $phone, $otp);
        @file_put_contents(STORAGE_PATH . '/logs/otp.log', $line, FILE_APPEND | LOCK_EX);
        DB::insert('sms_logs', ['phone' => $phone, 'template' => 'otp', 'status' => 'mock', 'provider_response' => null]);
    }
}
