<?php
declare(strict_types=1);

/**
 * Error with a stable machine code. Codes used by the app:
 * VALIDATION_FAILED, AUTH_REQUIRED, AUTH_EXPIRED, FORBIDDEN, NOT_FOUND, DUPLICATE,
 * PIN_LOCKED, PIN_INVALID, OTP_INVALID, OTP_EXPIRED, RATE_LIMITED, PLAN_EXPIRED,
 * PLAN_LIMIT_REACHED, PHOTO_CAP, AI_FAILED, AI_DISABLED, INSUFFICIENT_BALANCE,
 * PACKAGE_EXPIRED, CONSENT_REQUIRED, SERVER_ERROR
 */
final class ApiException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 400,
        public readonly array $fields = [],
        public readonly array $extra = []
    ) {
        parent::__construct($message);
    }

    public static function validation(array $fields, string $message = 'Please check the highlighted fields.'): self
    {
        return new self('VALIDATION_FAILED', $message, 422, $fields);
    }

    public static function notFound(string $what = 'Record'): self
    {
        return new self('NOT_FOUND', "$what not found.", 404);
    }

    public static function forbidden(string $message = 'You do not have access to this.'): self
    {
        return new self('FORBIDDEN', $message, 403);
    }
}
