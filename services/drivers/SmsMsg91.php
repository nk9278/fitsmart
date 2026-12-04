<?php
declare(strict_types=1);

/**
 * MSG91 OTP driver. Fill MSG91_AUTH_KEY and MSG91_TEMPLATE_ID in .env and set SMS_DRIVER=msg91.
 * For Android auto-read, add the app hash at the end of the DLT template text.
 */
final class SmsMsg91 implements SmsDriver
{
    public function sendOtp(string $phone, string $otp): void
    {
        $url = 'https://control.msg91.com/api/v5/otp?' . http_build_query([
            'template_id' => Env::get('MSG91_TEMPLATE_ID'),
            'mobile'      => '91' . $phone,
            'otp'         => $otp,
        ]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => ['authkey: ' . Env::get('MSG91_AUTH_KEY'), 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => '{}',
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        DB::insert('sms_logs', [
            'phone'             => $phone,
            'template'          => 'otp',
            'status'            => $code === 200 ? 'sent' : 'failed',
            'provider_response' => substr((string) $resp, 0, 500),
        ]);
        if ($code !== 200) {
            throw new ApiException('SERVER_ERROR', 'Could not send OTP right now. Please try again.', 503);
        }
    }
}
