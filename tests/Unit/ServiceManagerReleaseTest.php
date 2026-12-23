<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\ClientProfile;
use Maxiofs\Config;
use Maxiofs\ConsoleClient;
use Maxiofs\Names;
use Maxiofs\NullLogger;
use Maxiofs\Roles;
use Maxiofs\ServiceManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTransport;

/** Console operations behind "Release legal holds". */
final class ServiceManagerReleaseTest extends TestCase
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

    private static function row(string $id, string $name, string $status = 'active'): array
    {
        return ['id' => $id, 'username' => $name, 'status' => $status, 'tenantId' => 't1', 'roles' => ['hb-console']];
    }

    /** @return list<string> */
    private function writes(): array
    {
        $out = [];
        foreach (array_slice($this->t->requests, 1) as $r) {
            if ($r['method'] !== 'GET') {
                $out[] = $r['method'] . ' ' . substr($r['url'], strlen('http://x/api/v1'));
            }
        }
        return $out;
    }

    public function testCutCustomerAccessDeletesKeysChangesPasswordAndDisablesOthers(): void
    {
        $cust = Names::clientUser($this->c, '1');
        $this->t->queue(200, self::ok([self::row('u1', $cust), self::row('u2', 'other'), self::row('u3', 'off', 'inactive')]))
            ->queue(200, self::ok([['id' => 'K1']]))->queue(204, '')
            ->queue(200, self::ok([]))
            ->queue(200, self::ok([['accessKey' => 'K2']]))->queue(204, '')
            ->queue(200, self::ok())
            ->queue(200, self::ok());
        $this->m->cutCustomerAccess('1', 't1');
        self::assertSame(['DELETE /users/u1/access-keys/K1', 'DELETE /users/u3/access-keys/K2', 'PUT /users/u1/password',
            'PUT /users/u2'], $this->writes());
        $requests = $this->t->requests;
        $password = $requests[count($requests) - 2]['body']['newPassword'];
        self::assertMatchesRegularExpression('/^Hb-[0-9a-f]{32}a9!\z/', $password);
        self::assertSame(['status' => 'inactive'], end($requests)['body']);
        self::assertSame(0, $this->t->remaining());
    }

    public function testCustomerRoleActionsFollowTheModuleRole(): void
    {
        $row = ['roles' => [Roles::name($this->c, Roles::CREDENTIALS_ARCHIVE)]];
        self::assertContains('s3:putobjectlegalhold', $this->m->customerRoleActions($row));
        self::assertSame([], $this->m->customerRoleActions(['roles' => ['tenant-admin']]));
    }

    public function testServiceKeyBelongsToTheServiceAccount(): void
    {
        $this->t->queue(200, self::ok(['id' => 'svc-id']))
            ->queue(200, self::ok(['accessKey' => 'AKS', 'secretKey' => 'never-logged']))
            ->queue(204, '');
        self::assertSame(['accessKey' => 'AKS', 'secretKey' => 'never-logged'], $this->m->createServiceKey());
        $this->m->deleteServiceKey('AKS');
        self::assertSame(['POST /users/svc-id/access-keys', 'DELETE /users/svc-id/access-keys/AKS'], $this->writes());
    }

    public function testSetTenantActive(): void
    {
        $this->t->queue(200, self::ok())->queue(200, self::ok());
        $this->m->setTenantActive('t1', true);
        $this->m->setTenantActive('t1', false);
        self::assertSame(['PUT /tenants/t1', 'PUT /tenants/t1'], $this->writes());
        self::assertSame(['status' => 'inactive'], end($this->t->requests)['body']);
    }
}
