<?php
declare(strict_types=1);

namespace Tests\Integration;

use Maxiofs\Config;
use Maxiofs\DesiredState;
use Maxiofs\LockMode;
use Maxiofs\MaxiofsError;
use Maxiofs\Names;
use PHPUnit\Framework\TestCase;
use Tests\Support\LabEnv;

/** v2 synchronization on the LAB (tenants hbtest-<sid>, always terminated at the end of the test). */
final class ServiceManagerSyncTest extends TestCase
{
    /** @return list<string> */
    private static function roles(string $user): array
    {
        $r = LabEnv::adminClient()->request('GET', '/users/' . rawurlencode((string) LabEnv::userId($user)))['roles'];
        sort($r);
        return $r;
    }

    private static function cleanup(\Maxiofs\ServiceManager $m, string $sid): void
    {
        $t = $m->terminate($sid);
        self::assertTrue($t['deleted'], $t['report']);
        self::assertNull($m->findTenant($sid));
    }

    public function testProvisionIsIdempotentAndRoleIsRepaired(): void
    {
        LabEnv::skipIfNoLab($this);
        $c = new Config(prefix: 'hbtest');
        $m = LabEnv::manager($c);
        $sid = LabEnv::uniqueServiceId();
        $bucket = "hbtest-$sid-1";
        $s = DesiredState::fromOptions(['storage' => '1', 'buckets' => '2', 'keys' => '1'], $c);
        try {
            $r1 = $m->provision($sid, $s, $bucket, Names::consolePassword());
            self::assertTrue($r1['created']);
            $r2 = $m->provision($sid, $s, $bucket, Names::consolePassword());   // replay: nothing duplicated
            self::assertFalse($r2['created']);
            self::assertSame($r1['tenantId'], $r2['tenantId']);
            self::assertSame(1, $m->usage($sid)['buckets']);
            self::assertSame(['hbtest-console'], self::roles($r1['user']));

            // ChangePackage: the role does not depend on the options.
            $m->sync($sid, DesiredState::fromOptions(['storage' => '1', 'buckets' => '2', 'keys' => '1',
                'objectlock' => '0'], $c));
            self::assertSame(['hbtest-console'], self::roles($r1['user']));

            // Roles modified by hand (an extra role: MaxIOFS keeps a tenant's last administrator): the synchronization repairs them.
            LabEnv::adminClient()->request('PUT', '/users/' . rawurlencode((string) LabEnv::userId($r1['user'])),
                ['roles' => ['hbtest-console', 'read']]);
            $alerts = $m->sync($sid, DesiredState::fromOptions(['storage' => '1', 'buckets' => '2', 'keys' => '1',
                'objectlock' => '0'], $c));
            self::assertSame(['hbtest-console'], self::roles($r1['user']));
            self::assertNotEmpty(array_filter($alerts, static fn (string $a) => str_contains($a, 'fixed')));

            // Decrease to 1 bucket while 1 bucket is in use: accepted.
            $m->sync($sid, DesiredState::fromOptions(['storage' => '1', 'buckets' => '1', 'keys' => '1'], $c));
            self::assertSame(1, LabEnv::adminClient()->request('GET', "/tenants/{$r1['tenantId']}")['max_buckets']);
        } finally {
            self::cleanup($m, $sid);
        }
    }

    public function testDowngradeBelowUsageChangesNothing(): void
    {
        LabEnv::skipIfNoLab($this);
        $c = new Config(prefix: 'hbtest');
        $m = LabEnv::manager($c);
        $sid = LabEnv::uniqueServiceId();
        $s = DesiredState::fromOptions(['buckets' => '3', 'keys' => '2'], $c);
        try {
            $r = $m->provision($sid, $s, "hbtest-$sid-1", Names::consolePassword());
            $m->createManagedBucket($r['tenantId'], "hbtest-$sid-2", LockMode::parse('0'));
            self::assertSame(2, $m->usage($sid)['buckets']);
            try {
                $m->sync($sid, DesiredState::fromOptions(['buckets' => '1', 'keys' => '2'], $c));
                self::fail('decrease wrongly accepted');
            } catch (MaxiofsError $e) {
                self::assertSame(MaxiofsError::QUOTA, $e->type);
            }
            self::assertSame(3, LabEnv::adminClient()->request('GET', "/tenants/{$r['tenantId']}")['max_buckets']);
        } finally {
            self::cleanup($m, $sid);
        }
    }

    /** Switch from 0 to GOVERNANCE:1: the synchronization creates no bucket any more. */
    public function testSwitchToGovernanceCreatesNoBucket(): void
    {
        LabEnv::skipIfNoLab($this);
        $c = new Config(prefix: 'hbtest');
        $m = LabEnv::manager($c);
        $sid = LabEnv::uniqueServiceId();
        try {
            $m->provision($sid, DesiredState::fromOptions(['buckets' => '2', 'keys' => '1'], $c), "hbtest-$sid-1", Names::consolePassword());
            self::assertSame(1, $m->usage($sid)['buckets']);

            $gov = DesiredState::fromOptions(['buckets' => '2', 'keys' => '1', 'objectlock' => 'GOVERNANCE:1'], $c);
            $m->sync($sid, $gov);
            self::assertSame(1, $m->usage($sid)['buckets']);
        } finally {
            self::cleanup($m, $sid);
        }
    }

    /** Console tenant without a bucket (nothing entered at order time): provision creates none, sync neither. */
    public function testProvisionWithoutBucketNameCreatesNone(): void
    {
        LabEnv::skipIfNoLab($this);
        $c = new Config(prefix: 'hbtest');
        $m = LabEnv::manager($c);
        $sid = LabEnv::uniqueServiceId();
        try {
            $r = $m->provision($sid, DesiredState::fromOptions(['buckets' => '2', 'keys' => '1', 'objectlock' => 'GOVERNANCE:1'], $c), null,
                Names::consolePassword());
            self::assertNull($r['bucket']);
            self::assertSame(0, $m->usage($sid)['buckets']);
        } finally {
            self::cleanup($m, $sid);
        }
    }
}
