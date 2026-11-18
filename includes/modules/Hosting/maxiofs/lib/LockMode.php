<?php
declare(strict_types=1);

namespace Maxiofs;

/** Object Lock mode wanted for the buckets of a service. No business rule. */
final class LockMode
{
    public const NONE = 'none';
    public const GOVERNANCE = 'GOVERNANCE';
    public const COMPLIANCE = 'COMPLIANCE';
    public const APP = 'APP';

    private function __construct(public readonly string $mode, public readonly int $days)
    {
    }

    public static function parse(string|int|null $raw): self
    {
        $v = strtoupper((string) preg_replace('/\s+/', '', (string) ($raw ?? '')));
        if ($v === '' || $v === '0') {
            return new self(self::NONE, 0);
        }
        if ($v === 'APP') {
            return new self(self::APP, 0);
        }
        if (preg_match('/^(?:(GOVERNANCE|COMPLIANCE):)?([0-9]{1,5})\z/', $v, $m) !== 1) {
            throw new \InvalidArgumentException('Object Lock value must be 0, N, GOVERNANCE:N, COMPLIANCE:N or APP (N from 1 to 36500)');
        }
        $days = (int) $m[2];
        if ($days < 1 || $days > 36500) {
            throw new \InvalidArgumentException('Object Lock duration must be from 1 to 36500 days');
        }
        return new self($m[1] === '' ? self::GOVERNANCE : $m[1], $days);
    }

    public function enabled(): bool
    {
        return $this->mode !== self::NONE;
    }

    /** @return array<string,mixed> fields to add to POST /buckets ([] if NONE) */
    public function bucketPayload(): array
    {
        return match ($this->mode) {
            self::NONE => [],
            self::APP => ['versioning' => ['Status' => 'Enabled'], 'objectLock' => ['enabled' => true]],
            default => ['versioning' => ['Status' => 'Enabled'],
                'objectLock' => ['enabled' => true, 'mode' => $this->mode, 'days' => $this->days]],
        };
    }

    public function label(): string
    {
        return match ($this->mode) {
            self::NONE => 'disabled',
            self::APP => 'APP',
            default => $this->mode . ' ' . $this->days . ' d',
        };
    }
}
