<?php
declare(strict_types=1);

namespace Maxiofs;

use Maxiofs\Http\HttpResponse;

final class MaxiofsError extends \RuntimeException
{
    public const QUOTA = 'QuotaExceeded';
    public const ACCESS_DENIED = 'AccessDenied';
    public const UNAVAILABLE = 'ServiceUnavailable';
    public const CONFLICT = 'Conflict';
    public const NOT_FOUND = 'NotFound';
    public const INVALID = 'InvalidRequest';
    public const AUTH = 'AuthenticationFailed';
    public const NETWORK = 'NetworkError';

    public function __construct(
        public readonly string $type,
        string $message,
        public readonly int $httpStatus = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct((string) Redactor::redact($message), 0, $previous);
    }

    public static function fromResponse(HttpResponse $r, string $context): self
    {
        $err = (string) ($r->json()['error'] ?? $r->json()['message'] ?? ('HTTP ' . $r->status));
        $low = strtolower($err);
        $type = match (true) {
            str_contains($low, 'quota') => self::QUOTA,
            $r->status === 401 => self::AUTH,
            $r->status === 403 => self::ACCESS_DENIED,
            $r->status === 404 => self::NOT_FOUND,
            $r->status === 409 => self::CONFLICT,
            $r->status === 429, $r->status >= 500 => self::UNAVAILABLE,
            default => self::INVALID,
        };
        return new self($type, sprintf('%s: %s (HTTP %d)', $context, $err, $r->status), $r->status);
    }

    public function userMessage(): string
    {
        $prefix = match ($this->type) {
            self::QUOTA => 'MaxIOFS quota reached',
            self::ACCESS_DENIED => 'Access denied by MaxIOFS',
            self::UNAVAILABLE => 'MaxIOFS is temporarily unavailable, try again later',
            self::CONFLICT => 'MaxIOFS conflict',
            self::NOT_FOUND => 'Item not found in MaxIOFS',
            self::AUTH => 'MaxIOFS authentication refused',
            self::NETWORK => 'MaxIOFS unreachable',
            default => 'Request refused by MaxIOFS',
        };
        return $prefix . ' — ' . $this->getMessage();
    }
}
