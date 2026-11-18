<?php
declare(strict_types=1);

namespace Maxiofs;

/** Target state computed from the final values of the HostBill options. No business rule. */
final class DesiredState
{
    private function __construct(
        public readonly int $storageBytes,
        public readonly int $maxBuckets,
        public readonly int $maxAccessKeys,
        public readonly bool $cors,
        public readonly bool $versioning,
        public readonly LockMode $lock,
        public readonly Profile $profile,
    ) {
    }

    /** @param array<string,string|int|null> $values values by internal key (profile, storage, buckets, keys, cors, versioning, objectlock) */
    public static function fromOptions(array $values, Config $c): self
    {
        $get = static function (string $k) use ($values, $c): int {
            $v = $values[$k] ?? null;
            if ($v === null || $v === '') {
                return (int) $c->defaults[$k];
            }
            if (!is_numeric($v) || (int) $v < 0 || (string) (int) $v !== trim((string) $v)) {
                throw new \InvalidArgumentException("Option $k must be a positive integer");
            }
            return (int) $v;
        };
        $rawProfile = $values['profile'] ?? null;
        $profile = Profile::parse($rawProfile === null ? null : (string) $rawProfile);
        if ($profile->isCredentials()) {
            // Credentials profile: exactly one bucket and one access key; the buckets/keys options are ignored.
            $buckets = 1;
            $keys = 1;
        } else {
            $buckets = $get('buckets');
            $keys = $get('keys');
            if ($buckets < 1 || $keys < 1) {
                throw new \InvalidArgumentException('The number of buckets and keys must be at least 1');
            }
        }
        $storage = $get('storage');
        if ($storage > intdiv(PHP_INT_MAX, $c->unitBytes)) {
            throw new \InvalidArgumentException('Storage too large');
        }
        $rawLock = $values['objectlock'] ?? null;
        $lock = LockMode::parse($rawLock === null || trim((string) $rawLock) === '' ? $c->defaults['objectlock'] : $rawLock);
        if (!$profile->isCredentials() && $lock->mode === LockMode::APP) {
            throw new \InvalidArgumentException('APP requires the credentials profile');
        }
        if ($profile->isCredentials() && !$lock->enabled()) {
            throw new \InvalidArgumentException("The credentials profile requires Object Lock to be enabled (N, GOVERNANCE:N, COMPLIANCE:N or APP)");
        }
        return new self($storage * $c->unitBytes, $buckets, $keys,
            $get('cors') > 0, $get('versioning') > 0, $lock, $profile);
    }

    /** @return array{maxStorageBytes:int,maxBuckets:int,maxAccessKeys:int} */
    public function quotaPayload(): array
    {
        return ['maxStorageBytes' => $this->storageBytes, 'maxBuckets' => $this->maxBuckets, 'maxAccessKeys' => $this->maxAccessKeys];
    }
}
