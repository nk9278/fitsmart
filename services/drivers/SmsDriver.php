<?php
declare(strict_types=1);

interface SmsDriver
{
    public function sendOtp(string $phone, string $otp): void;
}
