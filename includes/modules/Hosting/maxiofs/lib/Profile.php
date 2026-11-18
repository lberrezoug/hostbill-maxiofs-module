<?php
declare(strict_types=1);

namespace Maxiofs;

/** Product profile of a service: web console customer or S3 credentials only. No business rule. */
final class Profile
{
    public const CONSOLE = 'console';
    public const CREDENTIALS = 'credentials';

    private function __construct(public readonly string $value)
    {
    }

    /** Empty or null means console; case and surrounding spaces are ignored. The entered value is never echoed. */
    public static function parse(?string $raw): self
    {
        $v = strtolower(trim((string) $raw));
        return match ($v) {
            '', self::CONSOLE => new self(self::CONSOLE),
            self::CREDENTIALS => new self(self::CREDENTIALS),
            default => throw new \InvalidArgumentException('Profile must be console or credentials'),
        };
    }

    public function isCredentials(): bool
    {
        return $this->value === self::CREDENTIALS;
    }
}
