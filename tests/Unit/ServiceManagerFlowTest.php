<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\Config;
use Maxiofs\ConsoleClient;
use Maxiofs\DesiredState;
use Maxiofs\MaxiofsError;
use Maxiofs\Names;
use Maxiofs\NullLogger;
use Maxiofs\ServiceManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTransport;

final class ServiceManagerFlowTest extends TestCase
{
    private Config $c;
    private FakeTransport $adminT;
    private ServiceManager $m;

    protected function setUp(): void
    {
        $this->c = new Config(prefix: 'hb');
        $this->adminT = new FakeTransport();
        $this->adminT->queue(200, ['access_token' => 'A', 'expires_in' => 900]);
        $nap = static function (int $s): void {};
        $admin = new ConsoleClient($this->adminT, 'http://x', 'svc', 'pw', new NullLogger(), 0, $nap);
        $this->m = new ServiceManager($admin, $this->c, new NullLogger(), null, 60, new \Maxiofs\ClientProfile(clientId: '1201'));
    }

    private function ok(mixed $data = []): array
    {
        return ['success' => true, 'data' => $data];
    }

    private function tenantRow(DesiredState $s, int $buckets = 0, int $keys = 0): array
    {
        $q = $s->quotaPayload();
        return ['id' => 't1', 'name' => Names::tenant($this->c, '1201', '1'), 'description' => 'HostBill service 1', 'status' => 'active', 'max_storage_bytes' => $q['maxStorageBytes'],
            'max_buckets' => $q['maxBuckets'], 'max_access_keys' => $q['maxAccessKeys'], 'max_bandwidth_bytes_per_sec' => $q['maxBandwidthBytesPerSec'],
            'current_storage_bytes' => 0, 'current_buckets' => $buckets, 'current_access_keys' => $keys];
    }

    private function userRow(array $roles, string $status = 'active'): array
    {
        return ['id' => 'hb-1', 'username' => 'hb-1', 'tenantId' => 't1', 'roles' => $roles, 'status' => $status];
    }

    private function methods(): array
    {
        return array_map(static fn (array $r) => $r['method'], $this->adminT->requests);
    }

    public function testProvisionOnExistingTenantChecksQuotasBeforeAnyWrite(): void
    {
        $s = DesiredState::fromOptions(['buckets' => '1', 'keys' => '2'], $this->c);
        $this->adminT->queue(200, $this->ok([$this->tenantRow($s)]))                 // GET /tenants
            ->queue(200, $this->ok($this->tenantRow($s, 3, 0)));                     // GET /tenants/t1: 3 buckets used
        try {
            $this->m->provision('1', $s, null, 'Hb-x');
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::QUOTA, $e->type);
        }
        self::assertSame(['POST', 'GET', 'GET'], $this->methods()); // login + 2 reads, no write
    }

    private function queueRoles(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->adminT->queue(200, $this->ok());
        }
    }

    public function testSyncRecreatesClientUserAndRaisesAlert(): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, $this->ok([$this->tenantRow($s)]))
            ->queue(200, $this->ok($this->tenantRow($s)))
            ->queue(200, $this->ok([]))                                              // GET /tenants/t1/users, before any write
            ->queue(200, $this->ok([]));                                             // GET /users: name free
        $this->queueRoles();
        $this->adminT->queue(201, $this->ok())                                       // POST customer user
            ->queue(200, $this->ok([['name' => 'b1', 'tenant_id' => 't1', 'objectLock' => ['objectLockEnabled' => false]]]));
        $alerts = $this->m->sync('1', $s);
        self::assertCount(1, $alerts);
        self::assertStringContainsString('Customer user hb-1 missing', $alerts[0]);
        $post = $this->adminT->requests[8];   // login, 2 tenant reads, 2 user reads, 3 roles, then POST
        self::assertSame('POST', $post['method']);
        self::assertSame(['hb-console'], $post['body']['roles']);
        self::assertMatchesRegularExpression('/^Hb-[0-9a-f]{32}a9!$/', $post['body']['password']);
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testProvisionTreats409AsExistsThenVerifies(): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, $this->ok([]))                                     // findTenant: absent
            ->queue(200, $this->ok([]))                                              // GET /users: name free
            ->queue(409, ['error' => 'exists'])                                      // POST /tenants
            ->queue(200, $this->ok([$this->tenantRow($s)]));                         // findTenant: present
        $this->queueRoles();
        $this->adminT->queue(200, $this->ok([]))                                     // GET /tenants/t1/users
            ->queue(200, $this->ok([]))                                              // GET /users
            ->queue(409, ['error' => 'exists'])                                      // POST user
            ->queue(200, $this->ok([$this->userRow(['autre'])]))                     // tenant users re-read
            ->queue(200, $this->ok())                                                // PUT user repair
            // sync
            ->queue(200, $this->ok([$this->tenantRow($s)]))
            ->queue(200, $this->ok($this->tenantRow($s)))
            ->queue(200, $this->ok([$this->userRow(['hb-console'])]))
            ->queue(200, $this->ok([]));
        $r = $this->m->provision('1', $s, null, 'Hb-x');
        self::assertSame('t1', $r['tenantId']);
        self::assertFalse($r['created']);
        self::assertSame(0, $this->adminT->remaining());
        foreach ($this->adminT->requests as $req) {
            self::assertStringNotContainsString('access-keys', $req['url']);
        }
    }

    public function testProvisionRejectsInvalidBucketNameBeforeAnyWrite(): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, $this->ok([]));                                    // findTenant
        try {
            $this->m->provision('1', $s, 'Bad_Name<script>', 'Hb-x');
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::INVALID, $e->type);
            self::assertStringContainsString('Invalid bucket name: 3 to 63 characters', $e->getMessage());
            self::assertStringNotContainsString('Bad_Name', $e->getMessage());
            self::assertStringNotContainsString('<script>', $e->getMessage());
        }
        self::assertSame(['POST', 'GET'], $this->methods());                          // login + findTenant, nothing written
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testProvisionRejectsBucketNameTakenByAnotherTenantBeforeAnyWrite(): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, $this->ok([]))
            ->queue(200, $this->ok([['name' => 'mes-donnees', 'tenant_id' => 'autre']]));
        try {
            $this->m->provision('1', $s, 'mes-donnees', 'Hb-x');
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::CONFLICT, $e->type);
            self::assertStringContainsString('Bucket name mes-donnees is already taken: choose another one', $e->getMessage());
        }
        self::assertSame(['POST', 'GET', 'GET'], $this->methods());
    }

    public function testAssertBucketNameAvailableAcceptsReplayInSameTenant(): void
    {
        $this->adminT->queue(200, $this->ok([['name' => 'mes-donnees', 'tenant_id' => 't1']]));
        $this->m->assertBucketNameAvailable('mes-donnees', 't1');
        self::assertSame(['POST', 'GET'], $this->methods());                          // login + GET /buckets, no write
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testTerminateNeverReportsDeletedOnUnreadableTenantList(): void
    {
        $this->adminT->queue(200, '<html>passerelle</html>');
        try {
            $r = $this->m->terminate('1');
            self::fail('exception expected, got ' . json_encode($r));
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::INVALID, $e->type);
        }
    }

    public function testFindTenantIgnoresNonArrayEntries(): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, $this->ok(['x', 3, $this->tenantRow($s)]));
        self::assertSame('t1', $this->m->findTenant('1')['id']);
    }

    public function testExistingClientUserOfAnotherTenantIsAConflict(): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, $this->ok([$this->tenantRow($s)]))
            ->queue(200, $this->ok($this->tenantRow($s)))
            ->queue(200, $this->ok([]))
            ->queue(200, $this->ok([['id' => 'u9', 'username' => 'hb-1', 'tenantId' => 'autre', 'roles' => ['hb-console'], 'status' => 'active']]));
        try {
            $this->m->sync('1', $s);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::CONFLICT, $e->type);
            self::assertStringContainsString('another tenant', $e->getMessage());
        }
        self::assertSame(['POST', 'GET', 'GET', 'GET', 'GET'], $this->methods());   // login + 4 reads: refused before any write
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testSyncWaitsForServiceLockThenGivesUpWithoutAnyRequest(): void
    {
        $nap = static function (int $s): void {};
        $t = new FakeTransport();
        $admin = new ConsoleClient($t, 'http://x', 'svc', 'pw', new NullLogger(), 0, $nap);
        $m = new ServiceManager($admin, $this->c, new NullLogger(), null, 0, new \Maxiofs\ClientProfile(clientId: '1201'));
        $h = fopen(\Maxiofs\ServiceLock::path(Names::tenant($this->c, '1201', '1')), 'c');
        flock($h, LOCK_EX);
        try {
            $m->sync('1', DesiredState::fromOptions([], $this->c));
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::UNAVAILABLE, $e->type);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        self::assertSame([], $t->requests);
    }
}
