<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\ClientProfile;
use Maxiofs\Config;
use Maxiofs\ConsoleClient;
use Maxiofs\MaxiofsError;
use Maxiofs\Names;
use Maxiofs\NullLogger;
use Maxiofs\ServiceManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTransport;

/** Suspension through the tenant status, which MaxIOFS enforces for every user of the tenant. */
final class ServiceManagerSuspendTest extends TestCase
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

    private function tenantRow(string $status = 'active'): array
    {
        return ['id' => 't1', 'name' => Names::tenant($this->c, '1201', '1'), 'status' => $status];
    }

    private static function row(string $name, string $status = 'active'): array
    {
        return ['id' => 'id-' . $name, 'username' => $name, 'status' => $status, 'tenantId' => 't1', 'roles' => ['hb-console']];
    }

    /** @return list<string> */
    private function calls(): array
    {
        return array_map(static fn (array $r): string => $r['method'] . ' ' . substr($r['url'], strlen('http://x/api/v1')),
            array_slice($this->t->requests, 1));
    }

    /** @return list<string> */
    private function writes(): array
    {
        return array_values(array_filter($this->calls(), static fn (string $c): bool => !str_starts_with($c, 'GET ')));
    }

    public function testSuspendOnlySetsTheTenantInactive(): void
    {
        $this->t->queue(200, self::ok(['version' => '1.12.0']))
            ->queue(200, self::ok([$this->tenantRow()]))
            ->queue(200, self::ok($this->tenantRow('inactive')));
        $this->m->suspend('1');
        self::assertSame(['PUT /tenants/t1'], $this->writes());
        self::assertSame(['status' => 'inactive'], end($this->t->requests)['body']);
        self::assertSame(0, $this->t->remaining());
    }

    /** @return iterable<string,array{string}> */
    public static function olderServers(): iterable
    {
        yield '1.10.0' => ['1.10.0'];
        yield '1.11.0' => ['1.11.0'];
        yield 'nightly before 1.12' => ['1.11.1-nightly-abc1234'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('olderServers')]
    public function testSuspendRefusesAnOlderServer(string $version): void
    {
        $this->t->queue(200, self::ok(['version' => $version]));
        try {
            $this->m->suspend('1');
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::INVALID, $e->type);
            self::assertStringContainsString("MaxIOFS 1.12.0 or later is required (found $version)", $e->getMessage());
        }
        self::assertSame([], $this->writes());
    }

    public function testNightlyOfASupportedVersionIsAccepted(): void
    {
        $this->t->queue(200, self::ok(['version' => '1.12.1-nightly-abc1234']))
            ->queue(200, self::ok([$this->tenantRow()]))
            ->queue(200, self::ok());
        $this->m->suspend('1');
        self::assertSame(['PUT /tenants/t1'], $this->writes());
    }

    public function testTerminateSuspendsThroughTheTenantOnly(): void
    {
        $this->t->queue(200, self::ok(['version' => '1.12.0']))
            ->queue(200, self::ok([$this->tenantRow()]))                     // GET /tenants
            ->queue(200, self::ok())                                         // PUT /tenants/t1 inactive
            ->queue(200, self::ok([]))                                       // GET /buckets (log counts)
            ->queue(204, '');                                                // DELETE /tenants/t1?force=true
        $r = $this->m->terminate('1');
        self::assertTrue($r['deleted']);
        self::assertSame(['PUT /tenants/t1', 'DELETE /tenants/t1?force=true'], $this->writes());
    }

    public function testUnsuspendRestoresUsersDisabledByPreviousVersions(): void
    {
        $this->t->queue(200, self::ok([$this->tenantRow('inactive')]))
            ->queue(200, self::ok([self::row('hb-1', 'inactive'), self::row('u2', 'inactive')]))
            ->queue(200, self::ok())->queue(200, self::ok())->queue(200, self::ok());
        $this->m->unsuspend('1', ['hb-1', 'u2']);
        self::assertSame(['PUT /tenants/t1', 'PUT /users/id-hb-1', 'PUT /users/id-u2'], $this->writes());
        self::assertSame(0, $this->t->remaining());
    }

    public function testUnsuspendWithoutStoredUsersReactivatesAnInactiveCustomer(): void
    {
        $this->t->queue(200, self::ok([$this->tenantRow('inactive')]))
            ->queue(200, self::ok([self::row('hb-1', 'inactive')]))
            ->queue(200, self::ok())->queue(200, self::ok());
        $this->m->unsuspend('1', []);
        self::assertSame(['PUT /tenants/t1', 'PUT /users/id-hb-1'], $this->writes());
    }

    public function testUnsuspendWithoutStoredUsersWritesNoActiveUser(): void
    {
        $this->t->queue(200, self::ok([$this->tenantRow('inactive')]))
            ->queue(200, self::ok([self::row('hb-1')]))
            ->queue(200, self::ok());
        $this->m->unsuspend('1', []);
        self::assertSame(['PUT /tenants/t1'], $this->writes());
        self::assertSame(0, $this->t->remaining());
    }

    public function testTerminateExplainsProtectedObjects(): void
    {
        $this->t->queue(200, self::ok(['version' => '1.12.0']))
            ->queue(200, self::ok([$this->tenantRow()]))->queue(200, self::ok())->queue(200, self::ok([]))
            ->queue(409, ['error' => 'Cannot delete tenant: objects of bucket b1 are protected by active COMPLIANCE retention or legal hold.']);
        $r = $this->m->terminate('1');
        self::assertFalse($r['deleted']);
        self::assertStringStartsWith('Nothing was deleted and the tenant is suspended: lift the legal holds or wait for the end of '
            . 'the COMPLIANCE retention, then run Terminate again', $r['report']);
        self::assertStringContainsString('objects of bucket b1 are protected', $r['report']);
    }

    public function testOtherTerminateRefusalKeepsTheGenericReport(): void
    {
        $this->t->queue(200, self::ok(['version' => '1.12.0']))
            ->queue(200, self::ok([$this->tenantRow()]))->queue(200, self::ok())->queue(200, self::ok([]))
            ->queue(409, ['error' => 'busy']);
        $r = $this->m->terminate('1');
        self::assertStringStartsWith('Deletion refused by MaxIOFS, tenant left suspended: ', $r['report']);
    }

    public function testPasswordOver72BytesIsRefused(): void
    {
        try {
            $this->m->changePassword('1', str_repeat("\u{e9}", 37));   // 37 characters, 74 bytes
            self::fail('exception expected');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('The password must be at most 72 bytes long', $e->getMessage());
        }
        self::assertCount(0, $this->calls());
    }

    public function testUnsuspendReactivatesTheTenantWhenTheCustomerUserIsGone(): void
    {
        $this->t->queue(200, self::ok([$this->tenantRow('inactive')]))
            ->queue(200, self::ok([self::row('own-admin')]))                // the module's user was deleted by the customer
            ->queue(200, self::ok());
        $this->m->unsuspend('1', []);
        self::assertSame(['PUT /tenants/t1'], $this->writes());
        self::assertSame(0, $this->t->remaining());
    }

    public function testUnsuspendReadsTheUserStatusAgain(): void
    {
        // A sync on the same instance verified the user as active; the user is inactive by the time of unsuspend.
        $this->t->queue(200, self::ok([$this->tenantRow()]))->queue(200, self::ok([self::row('hb-1')]))->queue(200, self::ok());
        $this->m->changePassword('1', 'Long-Password-123');
        $this->t->queue(200, self::ok([$this->tenantRow('inactive')]))
            ->queue(200, self::ok([self::row('hb-1', 'inactive')]))
            ->queue(200, self::ok())->queue(200, self::ok());
        $this->m->unsuspend('1', []);
        self::assertSame(['PUT /users/id-hb-1/password', 'PUT /tenants/t1', 'PUT /users/id-hb-1'], $this->writes());
    }

    public function testServerWithoutVersionRouteIsRefusedAsUnknown(): void
    {
        $this->t->queue(404, ['error' => 'Not found']);
        try {
            $this->m->suspend('1');
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::INVALID, $e->type);
            self::assertStringContainsString('MaxIOFS 1.12.0 or later is required (found unknown version)', $e->getMessage());
        }
    }
}
