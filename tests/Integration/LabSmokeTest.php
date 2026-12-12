<?php
declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LabEnv;

final class LabSmokeTest extends TestCase
{
    public function testServiceAccountIsGlobalAdminWithout2fa(): void
    {
        LabEnv::skipIfNoLab($this);
        $me = LabEnv::adminClient()->request('GET', '/auth/me');
        self::assertContains('admin', $me['roles']);
        self::assertArrayNotHasKey('tenantId', $me);
        self::assertFalse($me['twoFactorEnabled']);
    }
}
