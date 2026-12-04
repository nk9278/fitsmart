<?php
declare(strict_types=1);

/**
 * 2nd Code SMS OTP driver (https://sms.2ndcode.com/api).
 * The provider generates, sends and verifies the OTP itself.
 * The API key is read from .env only and never reaches the app or browser.
 *
 * .env:  SMS_DRIVER=2ndcode
 *        SMS2ND_API_URL=https://sms.2ndcode.com/api
 *        SMS2ND_API_KEY=xxxxxxxx
 */
final class SmsSecondCode implements SmsDriver
{
    /** The provider makes its own OTP, so the $otp argument is not used. */
    public function sendOtp(string $phone, string $otp): void
    {
        $res = $this->call('/request-login.php', ['mobile' => '91' . $phone]);
        $this->log($phone, 'otp', $res);
        if (!$res['ok']) {
            throw new ApiException('SERVER_ERROR', 'Could not send OTP right now. Please try again.', 503);
        }
    }

    public function verifyOtp(string $phone, string $otp): bool
    {
        $res = $this->call('/verify-login.php', ['mobile' => '91' . $phone, 'otp' => $otp]);
        if ($res['http'] === 0 || $res['http'] >= 500) {
            $this->log($phone, 'otp_verify', $res);
            throw new ApiException('SERVER_ERROR', 'Could not verify OTP right now. Please try again.', 503);
        }
        return $res['ok'];
    }

    /** @return array{ok:bool,http:int,body:string} */
    private function call(string $path, array $payload): array
    {
        $base = rtrim((string) Env::get('SMS2ND_API_URL', 'https://sms.2ndcode.com/api'), '/');
        $payload = ['api_key' => (string) Env::get('SMS2ND_API_KEY', '')] + $payload;

        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS     => json_encode($payload),
        ]);
        $body = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($body === false) {
            $body = 'curl: ' . curl_error($ch);
            $http = 0;
        }
        curl_close($ch);

        $json = json_decode((string) $body, true);
        $ok = $http >= 200 && $http < 300 && is_array($json) && !empty($json['status']);
        return ['ok' => $ok, 'http' => $http, 'body' => (string) $body];
    }

    private function log(string $phone, string $template, array $res): void
    {
        try {
            DB::insert('sms_logs', [
                'phone'             => $phone,
                'template'          => $template,
                'status'            => $res['ok'] ? 'sent' : 'failed',
                'provider_response' => substr($res['body'], 0, 500),
            ]);
        } catch (Throwable $e) {
            error_log('FitSmart sms_logs: ' . $e->getMessage());
        }
    }
}
