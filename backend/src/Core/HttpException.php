<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Domain error carrying an HTTP status + stable machine readable code.
 * Every API error is rendered through this class so the wire format is uniform.
 */
class HttpException extends \RuntimeException
{
    /** @param array<string,mixed> $details */
    public function __construct(
        private int $status,
        private string $errorCode,
        string $message,
        private array $details = []
    ) {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /** @return array<string,mixed> */
    public function details(): array
    {
        return $this->details;
    }

    public static function badRequest(string $message, array $details = []): self
    {
        return new self(400, 'BAD_REQUEST', $message, $details);
    }

    public static function validation(array $errors, string $message = 'The given data was invalid.'): self
    {
        return new self(422, 'VALIDATION_ERROR', $message, ['fields' => $errors]);
    }

    public static function unauthorized(string $message = 'Authentication required.'): self
    {
        return new self(401, 'UNAUTHENTICATED', $message);
    }

    public static function forbidden(string $message = 'You are not allowed to perform this action.', array $details = []): self
    {
        return new self(403, 'FORBIDDEN', $message, $details);
    }

    public static function notFound(string $message = 'Resource not found.'): self
    {
        return new self(404, 'NOT_FOUND', $message);
    }

    public static function conflict(string $message = 'The request conflicts with the current state.', array $details = []): self
    {
        return new self(409, 'CONFLICT', $message, $details);
    }

    public static function tooManyRequests(string $message = 'Too many requests.', int $retryAfter = 60): self
    {
        return new self(429, 'RATE_LIMITED', $message, ['retry_after' => $retryAfter]);
    }

    public static function payloadTooLarge(string $message = 'The uploaded payload is too large.'): self
    {
        return new self(413, 'PAYLOAD_TOO_LARGE', $message);
    }

    public static function locked(string $message = 'This content is locked.', array $details = []): self
    {
        return new self(423, 'CONTENT_LOCKED', $message, $details);
    }

    public static function featureDisabled(string $feature, string $message = ''): self

    {
        return new self(403, 'FEATURE_DISABLED', $message !== '' ? $message : 'This feature is not available on your account.', [
            'feature' => $feature,
        ]);
    }

    public static function internal(string $message = 'Something went wrong.'): self
    {
        return new self(500, 'INTERNAL_ERROR', $message);
    }

    public static function serviceUnavailable(string $message = 'The service is not available right now.'): self
    {
        return new self(503, 'SERVICE_UNAVAILABLE', $message);
    }
}
