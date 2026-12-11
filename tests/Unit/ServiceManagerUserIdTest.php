<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\ClientProfile;
use Maxiofs\Config;
use Maxiofs\ConsoleClient;
use Maxiofs\DesiredState;
use Maxiofs\MaxiofsError;
use Maxiofs\Names;
use Maxiofs\NullLogger;
use Maxiofs\ServiceManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTransport;

/** MaxIOFS addresses users by ID, which may differ from the username: every /users/{...} path uses the ID. */
final class ServiceManagerUserIdTest extends TestCase
{
    private Config $c;
    private FakeTransport $t;
    private ServiceManager $m;

    protected function setUp(): void
    {
        $this->c = new Config(prefix: 'hb');
        $this->t = new FakeTransport();
        $this->t->queue(200, ['access_token' => 'A', 'expires_in' => 900]);
        $admin = new ConsoleClient($this->t, 'http://x', 'svc', 'pw', new NullLogger(), 0, static function (int $s): void {});
        $this->m = new ServiceManager($admin, $this->c, new NullLogger(), null, 60, new ClientProfile(clientId: '1201'));
    }

    private static function ok(mixed $data = []): array
    {
        return ['success' => true, 'data' => $data];
    }

    private function state(): DesiredState
    {
        return DesiredState::fromOptions([], $this->c);
    }

    private function tenantRow(): array
    {
        $q = $this->state()->quotaPayload();
        return ['id' => 't1', 'name' => Names::tenant($this->c, '1201', '1'), 'description' => 'HostBill service 1', 'status' => 'active',
            'max_storage_bytes' => $q['maxStorageBytes'], 'max_buckets' => $q['maxBuckets'], 'max_access_keys' => $q['maxAccessKeys'],
            'max_bandwidth_bytes_per_sec' => $q['maxBandwidthBytesPerSec'], 'current_storage_bytes' => 0, 'current_buckets' => 0,
            'current_access_keys' => 0];
    }

    private static function userRow(string $id, array $roles = ['hb-console'], string $tenant = 't1'): array
    {
        return ['id' => $id, 'username' => 'hb-1', 'status' => 'active', 'tenantId' => $tenant, 'roles' => $roles];
    }

    /** @return list<string> "METHOD path" of every request after the login */
    private function calls(): array
    {
        return array_map(static fn (array $r): string => $r['method'] . ' ' . substr($r['url'], strlen('http://x/api/v1')),
            array_slice($this->t->requests, 1));
    }

    private function queueRoles(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->t->queue(200, self::ok());
        }
    }

    private function syncWithUser(array $row): void
    {
        $this->t->queue(200, self::ok([$this->tenantRow()]))                 // GET /tenants
            ->queue(200, self::ok($this->tenantRow()))                       // GET /tenants/t1
            ->queue(200, self::ok([$row]));                                  // GET /tenants/t1/users
        $this->queueRoles();
    }

    public function testRoleRepairUsesTheUserId(): void
    {
        $this->syncWithUser(self::userRow('user-1111', ['old']));
        $this->t->queue(200, self::ok())->queue(200, self::ok([]));           // PUT user, GET /buckets
        $this->m->sync('1', $this->state());
        self::assertContains('PUT /users/user-1111', $this->calls());
        $put = array_values(array_filter($this->t->requests, static fn (array $r): bool => $r['method'] === 'PUT'));
        self::assertSame(['hb-console'], $put[0]['body']['roles']);
    }

    public function testUserWhoseIdIsItsNameStillWorks(): void
    {
        $this->syncWithUser(self::userRow('hb-1', ['old']));
        $this->t->queue(200, self::ok())->queue(200, self::ok([]));
        $this->m->sync('1', $this->state());
        self::assertContains('PUT /users/hb-1', $this->calls());
    }

    public function testPasswordChangeUsesTheUserId(): void
    {
        $this->t->queue(200, self::ok([$this->tenantRow()]))
            ->queue(200, self::ok([self::userRow('user-1111')]))
            ->queue(200, self::ok());
        $this->m->changePassword('1', 'Long-Password-123');
        self::assertSame(['GET /tenants', 'GET /tenants/t1/users', 'PUT /users/user-1111/password'], $this->calls());
    }

    public function testKeysUseTheUserId(): void
    {
        $this->t->queue(200, self::ok([$this->tenantRow()]))
            ->queue(200, self::ok([self::userRow('user-1111')]))
            ->queue(200, self::ok([['id' => 'AK1', 'userId' => 'user-1111', 'status' => 'active']]))
            ->queue(200, self::ok(['message' => 'deleted']))
            ->queue(200, self::ok(['id' => 'AK2', 'accessKey' => 'AK2', 'secretKey' => 'S', 'userId' => 'user-1111']));
        $pair = $this->m->regenerateKey('1');
        self::assertSame('AK2', $pair['accessKey']);
        self::assertSame(['GET /tenants', 'GET /tenants/t1/users', 'GET /users/user-1111/access-keys',
            'DELETE /users/user-1111/access-keys/AK1', 'POST /users/user-1111/access-keys'], $this->calls());
    }

    private function queueNewTenantAndRoles(): void
    {
        $this->t->queue(200, self::ok([]))                                   // GET /tenants: absent
            ->queue(200, self::ok([]))                                       // GET /users: name free
            ->queue(201, self::ok($this->tenantRow()));                      // POST /tenants
        $this->queueRoles();
        $this->t->queue(200, self::ok([]))                                   // GET /tenants/t1/users: absent
            ->queue(200, self::ok([]));                                      // GET /users: name free
    }

    private function queueSyncAfterProvision(): void
    {
        $this->t->queue(200, self::ok([$this->tenantRow()]))                 // GET /tenants
            ->queue(200, self::ok($this->tenantRow()))                       // GET /tenants/t1
            ->queue(200, self::ok([]));                                      // GET /buckets
    }

    public function testProvisionReadsNoUserAgainAfterItsCreation(): void
    {
        $this->queueNewTenantAndRoles();
        $this->t->queue(200, self::ok(self::userRow('user-1111')));          // POST /users
        $this->queueSyncAfterProvision();
        $r = $this->m->provision('1', $this->state(), null, 'Long-Password-123');
        self::assertTrue($r['created']);
        $calls = $this->calls();
        self::assertSame(1, count(array_keys($calls, 'POST /users', true)));
        self::assertSame(1, count(array_keys($calls, 'GET /tenants/t1/users', true)));
        self::assertSame(0, $this->t->remaining());
    }

    public function testUserChangedAfterItsCreationIsReadAgain(): void
    {
        $this->queueNewTenantAndRoles();
        $this->t->queue(200, self::ok(self::userRow('user-1111')));          // POST /users
        $this->queueSyncAfterProvision();                                    // first read after creation: known
        $this->syncWithUserNoRoles(self::userRow('user-1111', ['changed']));  // later sync: read again
        $this->t->queue(200, self::ok())->queue(200, self::ok([]));           // PUT user, GET /buckets
        $this->m->provision('1', $this->state(), null, 'Long-Password-123');
        $alerts = $this->m->sync('1', $this->state());
        self::assertContains('PUT /users/user-1111', $this->calls());
        self::assertSame(['Roles of customer user hb-1 fixed'], $alerts);
        self::assertSame(0, $this->t->remaining());
    }

    private function syncWithUserNoRoles(array $row): void
    {
        $this->t->queue(200, self::ok([$this->tenantRow()]))
            ->queue(200, self::ok($this->tenantRow()))
            ->queue(200, self::ok([$row]));
    }

    public function testCreatedUserWithoutIdIsAddressedByItsName(): void
    {
        $this->queueNewTenantAndRoles();
        $this->t->queue(200, self::ok());                                    // POST /users: no body
        $this->queueSyncAfterProvision();
        $this->t->queue(200, self::ok());                                    // PUT password
        $this->m->provision('1', $this->state(), null, 'Long-Password-123');
        $this->m->changePassword('1', 'Other-Password-123');
        $calls = $this->calls();
        self::assertSame(1, count(array_keys($calls, 'GET /tenants/t1/users', true)));
        self::assertSame('PUT /users/hb-1/password', end($calls));
        self::assertSame(0, $this->t->remaining());
    }

    public function testUsernameOfAnotherTenantIsRefusedBeforeAnyWrite(): void
    {
        $this->t->queue(200, self::ok([$this->tenantRow()]))
            ->queue(200, self::ok($this->tenantRow()))
            ->queue(200, self::ok([]))                                       // GET /tenants/t1/users: absent
            ->queue(200, self::ok([self::userRow('user-9', ['x'], 't9')])); // GET /users: name taken in t9
        try {
            $this->m->sync('1', $this->state());
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::CONFLICT, $e->type);
            self::assertStringContainsString('belongs to another tenant', $e->getMessage());
        }
        foreach ($this->calls() as $call) {
            self::assertStringStartsWith('GET ', $call);
        }
    }

    public function testNewServiceWithAUsernameTakenElsewhereWritesNothing(): void
    {
        $this->t->queue(200, self::ok([]))                                   // GET /tenants: absent
            ->queue(200, self::ok([self::userRow('user-9', ['x'], 't9')])); // GET /users: hb-1 taken in t9
        try {
            $this->m->provision('1', $this->state(), null, 'Long-Password-123');
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::CONFLICT, $e->type);
        }
        self::assertSame(['GET /tenants', 'GET /users'], $this->calls());
    }
}
