<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\Config;
use Maxiofs\DesiredState;
use Maxiofs\MaxiofsError;
use Maxiofs\ServiceManager;
use PHPUnit\Framework\TestCase;

final class ServiceManagerQuotaGuardTest extends TestCase
{
    private function tenant(int $storage, int $buckets, int $keys): array
    {
        return ['current_storage_bytes' => $storage, 'current_buckets' => $buckets, 'current_access_keys' => $keys];
    }

    public function testRefusesStorageBelowUsageWithClearMessage(): void
    {
        $s = DesiredState::fromOptions(['storage' => '100', 'buckets' => '5', 'keys' => '5'], new Config());
        try {
            ServiceManager::checkQuotaDowngrade($this->tenant(120_000_000_000, 1, 1), $s, 1_000_000_000);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::QUOTA, $e->type);
            self::assertStringContainsString('storage used 120 GB > new quota 100 GB', $e->getMessage());
        }
    }

    public function testRefusesBucketsAndKeysBelowUsage(): void
    {
        $s = DesiredState::fromOptions(['buckets' => '1', 'keys' => '1'], new Config());
        $this->expectException(MaxiofsError::class);
        $this->expectExceptionMessage('buckets used 2 > new quota 1');
        ServiceManager::checkQuotaDowngrade($this->tenant(0, 2, 1), $s, 1_000_000_000);
    }

    public function testRefusesKeysBelowUsage(): void
    {
        $s = DesiredState::fromOptions(['buckets' => '5', 'keys' => '1'], new Config());
        $this->expectException(MaxiofsError::class);
        $this->expectExceptionMessage('keys used 2 > new quota 1');
        ServiceManager::checkQuotaDowngrade($this->tenant(0, 1, 2), $s, 1_000_000_000);
    }

    public function testUnlimitedStorageNeverRefused(): void
    {
        $s = DesiredState::fromOptions(['storage' => '0', 'buckets' => '9', 'keys' => '9'], new Config());
        try {
            ServiceManager::checkQuotaDowngrade($this->tenant(PHP_INT_MAX, 1, 1), $s, 1_000_000_000);
        } catch (MaxiofsError $e) {
            self::fail('unlimited storage refused: ' . $e->getMessage());
        }
        $this->addToAssertionCount(1);
    }
}
