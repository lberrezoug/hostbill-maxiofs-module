<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\ClientProfile;
use Maxiofs\Config;
use Maxiofs\ConsoleClient;
use Maxiofs\DesiredState;
use Maxiofs\LockMode;
use Maxiofs\MaxiofsError;
use Maxiofs\ModuleLogger;
use Maxiofs\Names;
use Maxiofs\NullLogger;
use Maxiofs\Roles;
use Maxiofs\ServiceLock;
use Maxiofs\ServiceManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTransport;

/** ServiceManager v2: global roles, managed buckets created by the global admin, no technical account. */
final class ServiceManagerV2Test extends TestCase
{
    private const PASSWORD = 'Hb-0123456789abcdef0123456789abcdefa9!';

    private Config $c;
    private FakeTransport $adminT;
    private ServiceManager $m;
    /** @var list<array{0:string,1:array<mixed>}> */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->c = new Config(prefix: 'hb');
        $this->adminT = new FakeTransport();
        $this->adminT->queue(200, ['access_token' => 'A', 'expires_in' => 900]);
        $this->logs = [];
        $log = new class($this->logs) implements ModuleLogger {
            public function __construct(private array &$logs) {}
            public function log(string $action, array $context = []): void { $this->logs[] = [$action, $context]; }
        };
        $nap = static function (int $s): void {};
        $admin = new ConsoleClient($this->adminT, 'http://x', 'svc', 'pw', $log, 0, $nap);
        $this->m = new ServiceManager($admin, $this->c, $log, null, 60, new ClientProfile(clientId: '1201'));
    }

    private static function ok(mixed $data = []): array
    {
        return ['success' => true, 'data' => $data];
    }

    private function state(string $lock = '0', array $more = []): DesiredState
    {
        return DesiredState::fromOptions(['buckets' => '5', 'keys' => '2', 'objectlock' => $lock] + $more, $this->c);
    }

    private function tenantRow(DesiredState $s, int $buckets = 0): array
    {
        $q = $s->quotaPayload();
        return ['id' => 't1', 'name' => Names::tenant($this->c, '1201', '1'), 'display_name' => 'hb-1',
            'description' => 'HostBill service 1', 'status' => 'active',
            'max_storage_bytes' => $q['maxStorageBytes'], 'max_buckets' => $q['maxBuckets'], 'max_access_keys' => $q['maxAccessKeys'], 'max_bandwidth_bytes_per_sec' => $q['maxBandwidthBytesPerSec'],
            'current_storage_bytes' => 0, 'current_buckets' => $buckets, 'current_access_keys' => 0];
    }

    private static function user(array $roles, string $tenant = 't1'): array
    {
        return ['id' => 'hb-1', 'username' => 'hb-1', 'tenantId' => $tenant, 'roles' => $roles, 'status' => 'active'];
    }

    /** @param array<string,mixed>|null $retention null = Object Lock disabled; [] = enabled without default retention */
    private static function bucket(string $name, ?array $retention = null, string $tenant = 't1'): array
    {
        $lock = $retention === null ? ['objectLockEnabled' => false]
            : ['objectLockEnabled' => true] + ($retention === [] ? [] : ['rule' => ['defaultRetention' => $retention]]);
        return ['name' => $name, 'tenant_id' => $tenant, 'objectLock' => $lock];
    }

    private function queueRoles(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->adminT->queue(200, self::ok());
        }
    }

    /** @return list<string> "METHOD /path" without the login */
    private function calls(): array
    {
        $out = [];
        foreach ($this->adminT->requests as $r) {
            $path = substr((string) parse_url($r['url'], PHP_URL_PATH), strlen('/api/v1'));
            if ($path !== '/auth/login') {
                $out[] = $r['method'] . ' ' . $path;
            }
        }
        return $out;
    }

    /** @return list<array{method:string,url:string,headers:array<string,string>,body:?array}> */
    private function find(string $method, string $path): array
    {
        return array_values(array_filter($this->adminT->requests,
            static fn (array $r) => $r['method'] === $method && parse_url($r['url'], PHP_URL_PATH) === '/api/v1' . $path));
    }

    /** @return list<string> */
    private function writes(): array
    {
        return array_values(array_filter($this->calls(), static fn (string $c) => !str_starts_with($c, 'GET ')));
    }

    // ---- global roles ----

    public function testEnsureRolesPostsThreeSharedRolesInOrder(): void
    {
        $this->queueRoles();
        $this->m->ensureRoles();
        $posts = $this->find('POST', '/iam/roles');
        self::assertCount(3, $posts);
        foreach (['console', 'credentials-archive', 'credentials-app'] as $i => $key) {
            $b = $posts[$i]['body'];
            self::assertSame(['name', 'description', 'permissions'], array_keys($b));
            self::assertSame("hb-$key", $b['name']);
            self::assertSame("Role managed by the HostBill module ($key)", $b['description']);
            self::assertIsString($b['permissions']);
            $doc = json_decode($b['permissions'], true);
            self::assertSame('2012-10-17', $doc['Version']);
            self::assertSame('Allow', $doc['Statement'][0]['Effect']);
            self::assertSame('*', $doc['Statement'][0]['Resource']);
            $a = $doc['Statement'][0]['Action'];
            $sorted = $a;
            sort($sorted);
            self::assertSame($sorted, $a);
        }
    }

    public function testEnsureRolesOnlyOncePerInstance(): void
    {
        $this->queueRoles();
        $this->m->ensureRoles();
        $n = count($this->adminT->requests);
        $this->m->ensureRoles();
        self::assertCount($n, $this->adminT->requests);
    }

    // ---- provision ----

    /** New tenant, first bucket $name created by the global admin, then synchronization without differences. */
    private function provisionNew(DesiredState $s, array $roles, ?array $retention, string $name = '12-sauvegardes'): array
    {
        $this->adminT->queue(200, self::ok([]))                                  // GET /tenants: absent
            ->queue(200, self::ok([]))                                           // GET /buckets: free name
            ->queue(201, self::ok($this->tenantRow($s)));                        // POST /tenants
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([]))                                  // GET /tenants/t1/users: absent
            ->queue(200, self::ok([]))                                           // GET /users: name free
            ->queue(201, self::ok())                                             // POST /users
            ->queue(200, self::ok([]))                                           // GET /buckets
            ->queue(201, self::ok())                                             // POST /buckets
            // sync
            ->queue(200, self::ok([$this->tenantRow($s)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))
            ->queue(200, self::ok([self::bucket($name, $retention)]));         // the created user is known: not read again
        $r = $this->m->provision('1', $s, $name, self::PASSWORD);
        self::assertSame(0, $this->adminT->remaining());
        return $r;
    }

    public function testProvisionGovernanceCreatesTenantRolesUserAndManagedBucketInOrder(): void
    {
        $s = $this->state('GOVERNANCE:30');
        $r = $this->provisionNew($s, ['hb-console'], ['mode' => 'GOVERNANCE', 'days' => 30]);
        self::assertSame(['tenantId' => 't1', 'user' => 'hb-1', 'bucket' => '12-sauvegardes', 'created' => true], $r);
        self::assertSame([
            'GET /tenants', 'GET /buckets', 'POST /tenants',
            'POST /iam/roles', 'POST /iam/roles', 'POST /iam/roles',
            'GET /tenants/t1/users', 'GET /users', 'POST /users', 'GET /buckets', 'POST /buckets',
            'GET /tenants', 'GET /tenants/t1', 'GET /buckets',
        ], $this->calls());
        $tenant = $this->find('POST', '/tenants')[0]['body'];
        self::assertSame('hb-1201-1', $tenant['displayName']);
        self::assertSame('hb-1201-1', $tenant['name']);
        self::assertSame('HostBill service 1', $tenant['description']);
        $user = $this->find('POST', '/users')[0]['body'];
        self::assertSame(['hb-console'], $user['roles']);
        self::assertSame(self::PASSWORD, $user['password']);
        self::assertSame('active', $user['status']);
        self::assertSame('t1', $user['tenantId']);
        self::assertSame(['name' => '12-sauvegardes', 'ownerType' => 'tenant', 'ownerId' => 't1',
            'versioning' => ['Status' => 'Enabled'], 'objectLock' => ['enabled' => true, 'mode' => 'GOVERNANCE', 'days' => 30]],
            $this->find('POST', '/buckets')[0]['body']);
        foreach ($this->calls() as $call) {
            self::assertStringNotContainsString('permissions', $call);
            self::assertStringNotContainsString('-ops', $call);
        }
    }

    public function testProvisionWithoutLockCreatesPlainBucket(): void
    {
        $this->provisionNew($this->state('0'), ['hb-console'], null);
        self::assertSame(['name' => '12-sauvegardes', 'ownerType' => 'tenant', 'ownerId' => 't1'],
            $this->find('POST', '/buckets')[0]['body']);
    }

    public function testProvisionWithoutFirstBucketCreatesNone(): void
    {
        $s = $this->state('GOVERNANCE:30');
        $this->adminT->queue(200, self::ok([]))
            ->queue(201, self::ok($this->tenantRow($s)));
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([]))->queue(200, self::ok([]))
            ->queue(201, self::ok())
            ->queue(200, self::ok([$this->tenantRow($s)]))
            ->queue(200, self::ok($this->tenantRow($s)))
            ->queue(200, self::ok([]));
        $r = $this->m->provision('1', $s, null, self::PASSWORD);
        self::assertNull($r['bucket']);
        self::assertTrue($r['created']);
        self::assertSame([], $this->find('POST', '/buckets'));
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testProvisionReplayWritesOnlyRolesAndNeverSendsPassword(): void
    {
        $s = $this->state('GOVERNANCE:30');
        $b = self::bucket('12-sauvegardes', ['mode' => 'GOVERNANCE', 'days' => 30]);
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 1)]))          // GET /tenants
            ->queue(200, self::ok($this->tenantRow($s, 1)))                      // quota safeguard
            ->queue(200, self::ok([$b]));                                        // name: replay in our tenant
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([self::user(['hb-console'])]))              // user already there
            ->queue(200, self::ok([$b]))                                         // bucket already there
            ->queue(200, self::ok([$this->tenantRow($s, 1)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))
            ->queue(200, self::ok([self::user(['hb-console'])]))
            ->queue(200, self::ok([$b]));
        $r = $this->m->provision('1', $s, '12-sauvegardes', self::PASSWORD);
        self::assertFalse($r['created']);
        self::assertSame('12-sauvegardes', $r['bucket']);
        self::assertSame(array_fill(0, 3, 'POST /iam/roles'), $this->writes());
        self::assertStringNotContainsString(self::PASSWORD, json_encode(array_column($this->adminT->requests, 'body')));
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testPasswordNeverReachesTheLog(): void
    {
        $this->provisionNew($this->state('GOVERNANCE:30'), ['hb-console'], ['mode' => 'GOVERNANCE', 'days' => 30]);
        self::assertNotSame([], $this->logs);
        self::assertStringNotContainsString(self::PASSWORD, json_encode($this->logs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function testCreateManagedBucketLogsLockLabel(): void
    {
        $this->adminT->queue(201, self::ok());
        $this->m->createManagedBucket('t1', '12-a', LockMode::parse('GOVERNANCE:7'));
        self::assertContains(['bucket.created', ['bucket' => '12-a', 'lock' => 'GOVERNANCE 7 d']], $this->logs);
    }

    public function testManagedBucket409InsideTenantIsAReplay(): void
    {
        $this->adminT->queue(409, ['error' => 'bucket already exists'])
            ->queue(200, self::ok([self::bucket('12-a', null, 't1')]));
        $this->m->createManagedBucket('t1', '12-a', LockMode::parse('0'));
        self::assertSame(['POST /buckets', 'GET /buckets'], $this->calls());
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testManagedBucket409InAnotherTenantIsAConflict(): void
    {
        $this->adminT->queue(409, ['error' => 'bucket already exists'])
            ->queue(200, self::ok([self::bucket('12-a', null, 'autre')]));
        try {
            $this->m->createManagedBucket('t1', '12-a', LockMode::parse('0'));
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::CONFLICT, $e->type);
            self::assertSame('Bucket name 12-a is already taken', $e->getMessage());
        }
    }

    // ---- sync ----

    /** Reads at the start of a synchronization: tenant, quotas, user (read before any write), 3 roles. */
    private function queueSyncHead(DesiredState $s, array $userRoles, int $usedBuckets = 1): void
    {
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, $usedBuckets)]))
            ->queue(200, self::ok($this->tenantRow($s, $usedBuckets)))
            ->queue(200, self::ok([self::user($userRoles)]));
        $this->queueRoles();
    }

    public function testSyncRepairsUserRolesAndAlerts(): void
    {
        $s = $this->state('0');
        // Role of a previous module version: replaced by the single wanted role.
        $this->queueSyncHead($s, ['hb-std', 'hb-cors']);
        $this->adminT->queue(200, self::ok())                                    // PUT /users/hb-1
            ->queue(200, self::ok([]));
        $alerts = $this->m->sync('1', $s);
        self::assertSame([['roles' => ['hb-console']]], array_column($this->find('PUT', '/users/hb-1'), 'body'));
        self::assertCount(1, $alerts);
        self::assertStringContainsString('hb-1', $alerts[0]);
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testSyncKeepsTheConsoleRole(): void
    {
        $s = $this->state('0');
        $this->queueSyncHead($s, ['hb-console']);
        $this->adminT->queue(200, self::ok([]));
        self::assertSame([], $this->m->sync('1', $s));
        self::assertSame(array_fill(0, 3, 'POST /iam/roles'), $this->writes());
    }

    public function testSyncOfConsoleTenantWithObjectLockAndNoBucketCreatesNone(): void
    {
        $s = $this->state('GOVERNANCE:7');
        $this->queueSyncHead($s, ['hb-console']);
        $this->adminT->queue(200, self::ok([]));
        self::assertSame([], $this->m->sync('1', $s));
        self::assertSame(array_fill(0, 3, 'POST /iam/roles'), $this->writes());
        self::assertSame([], $this->find('POST', '/buckets'));
    }

    public function testSyncCreatesNoManagedBucketWithoutLockOffer(): void
    {
        $s = $this->state('0');
        $this->queueSyncHead($s, ['hb-console']);
        $this->adminT->queue(200, self::ok([]));
        self::assertSame([], $this->m->sync('1', $s));
        self::assertSame(array_fill(0, 3, 'POST /iam/roles'), $this->writes());
    }

    public function testSyncRepairsDescriptionWhenDifferent(): void
    {
        $s = $this->state('0');
        $row = ['description' => 'ancienne'] + $this->tenantRow($s, 1);
        $this->adminT->queue(200, self::ok([$row]))
            ->queue(200, self::ok($row))
            ->queue(200, self::ok([self::user(['hb-console'])]))
            ->queue(200, self::ok());                                            // PUT /tenants/t1
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([]));
        $this->m->sync('1', $s);
        self::assertSame(['description' => 'HostBill service 1'], $this->find('PUT', '/tenants/t1')[0]['body']);
        self::assertContains(['tenant.description', ['service' => '1']], $this->logs);
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testSyncRepairsDescriptionToConfiguredTemplate(): void
    {
        $profile = ClientProfile::fromHostbill(['companyname' => 'Example Corp'], ['id' => '1', 'client_id' => '1201'], '', '',
            'Client {client_id} - {service_id} - {company}');
        $m = $this->managerWith($profile);
        $s = $this->state('0');
        $row = ['display_name' => 'Example Corp'] + $this->tenantRow($s, 1);
        $this->adminT->queue(200, self::ok([$row]))
            ->queue(200, self::ok($row))
            ->queue(200, self::ok([self::user(['hb-console'])]))
            ->queue(200, self::ok());                                            // PUT /tenants/t1
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([]));
        $m->sync('1', $s);
        self::assertSame(['description' => 'Client 1201 - 1 - Example Corp'], $this->find('PUT', '/tenants/t1')[0]['body']);
    }

    public function testProvisionSendsConfiguredDescription(): void
    {
        $profile = ClientProfile::fromHostbill([], ['id' => '1', 'client_id' => '1201'], '', '', 'Client {client_id} / {service_id}');
        $m = $this->managerWith($profile);
        $s = $this->state('0');
        $this->adminT->queue(200, self::ok([]))
            ->queue(201, self::ok($this->tenantRow($s)));
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([]))->queue(200, self::ok([]))
            ->queue(201, self::ok())
            ->queue(200, self::ok([['description' => 'Client 1201 / 1'] + $this->tenantRow($s)]))
            ->queue(200, self::ok(['description' => 'Client 1201 / 1'] + $this->tenantRow($s)))
            ->queue(200, self::ok([self::user(['hb-console'])]))
            ->queue(200, self::ok([]));
        $m->provision('1', $s, null, self::PASSWORD);
        self::assertSame('Client 1201 / 1', $this->find('POST', '/tenants')[0]['body']['description']);
    }

    public function testNonNumericClientIdSendsNoRequest(): void
    {
        foreach (['', 'x1'] as $bad) {
            $m = $this->managerWith(new ClientProfile(clientId: $bad));
            foreach ([fn () => $m->provision('1', $this->state(), null, self::PASSWORD), fn () => $m->sync('1', $this->state()),
                fn () => $m->findTenant('1')] as $call) {
                try {
                    $call();
                    self::fail('InvalidArgumentException expected');
                } catch (\InvalidArgumentException) {
                    self::assertTrue(true);
                }
            }
        }
        self::assertSame([], $this->adminT->requests);
    }

    public function testTenantSearchUsesClientIdInTheName(): void
    {
        $s = $this->state();
        $this->adminT->queue(200, self::ok([['id' => 'x', 'name' => 'hb-1'], ['id' => 'y', 'name' => 'hb-1202-1'],
            $this->tenantRow($s)]));
        self::assertSame('t1', $this->m->findTenant('1')['id']);
    }

    private function managerWith(ClientProfile $p): ServiceManager
    {
        $log = new class implements ModuleLogger {
            public function log(string $action, array $context = []): void {}
        };
        return new ServiceManager(new ConsoleClient($this->adminT, 'http://x', 'svc', 'pw', $log, 0, static function (int $s): void {}),
            $this->c, $log, null, 60, $p);
    }

    public function testSyncLeavesSameDescriptionUntouched(): void
    {
        $s = $this->state('0');
        $this->queueSyncHead($s, ['hb-console']);
        $this->adminT->queue(200, self::ok([]));
        $this->m->sync('1', $s);
        self::assertSame([], $this->find('PUT', '/tenants/t1'));
    }

    public function testConsoleSyncRaisesNoLockClassAlertForClientBuckets(): void
    {
        $s = $this->state('0');
        $this->queueSyncHead($s, ['hb-console']);
        $this->adminT->queue(200, self::ok([self::bucket('12-client', ['mode' => 'GOVERNANCE', 'days' => 7])]));
        self::assertSame([], $this->m->sync('1', $s));
    }

    public function testSyncRefusesQuotaDecreaseBelowUsageWithoutWriting(): void
    {
        $s = DesiredState::fromOptions(['buckets' => '1', 'keys' => '1'], $this->c);
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 3)]))
            ->queue(200, self::ok($this->tenantRow($s, 3)));
        try {
            $this->m->sync('1', $s);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::QUOTA, $e->type);
        }
        self::assertSame([], $this->writes());
    }

    // ---- suspension, reactivation, termination, password ----

    private function userRow(string $name, string $status = 'active', string $tenant = 't1'): array
    {
        return ['id' => 'id-' . $name, 'username' => $name, 'status' => $status, 'tenantId' => $tenant, 'roles' => ['hb-console']];
    }

    private function queueTenant(): void
    {
        $this->adminT->queue(200, self::ok([$this->tenantRow($this->state())]));            // GET /tenants
    }

    public function testSuspendDisablesEveryActiveUserOfTheTenantThenTheTenant(): void
    {
        $this->queueTenant();
        $this->adminT->queue(200, self::ok([$this->userRow('u1'), $this->userRow('u2', 'ACTIVE'), $this->userRow('u3', 'inactive'),
            $this->userRow('x9', 'active', 'autre')]))
            ->queue(200, self::ok())->queue(200, self::ok())->queue(200, self::ok());
        self::assertSame(['u1', 'u2'], $this->m->suspend('1'));
        self::assertSame(['GET /tenants', 'GET /tenants/t1/users', 'PUT /users/id-u1', 'PUT /users/id-u2', 'PUT /tenants/t1'], $this->calls());
        self::assertSame(['status' => 'inactive'], $this->find('PUT', '/users/id-u1')[0]['body']);
        self::assertSame(['status' => 'inactive'], $this->find('PUT', '/tenants/t1')[0]['body']);
        self::assertSame([], $this->find('PUT', '/users/u3'));
        self::assertSame([], $this->find('PUT', '/users/x9'));
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testSuspendPartialFailureLogsDisabledUsersAndRethrowsWithoutTouchingTenant(): void
    {
        $this->queueTenant();
        $this->adminT->queue(200, self::ok([$this->userRow('u1'), $this->userRow('u2')]))
            ->queue(200, self::ok())->queue(500, ['error' => 'boom']);
        $seen = [];
        try {
            $this->m->suspend('1', static function (string $u) use (&$seen): void { $seen[] = $u; });
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::UNAVAILABLE, $e->type);
        }
        self::assertSame(['u1'], $seen, 'each disabled user is reported before the failure');
        self::assertContains(['service.suspend_partial', ['service' => '1', 'users' => ['u1']]], $this->logs);
        self::assertSame([], $this->find('PUT', '/tenants/t1'));
    }

    public function testUnsuspendWithListReactivatesTenantFirstAndSkipsUnknownUser(): void
    {
        $this->queueTenant();
        $this->adminT->queue(200, self::ok([$this->userRow('u1', 'inactive'), $this->userRow('u2', 'inactive')]))
            ->queue(200, self::ok())->queue(200, self::ok())->queue(200, self::ok());
        $this->m->unsuspend('1', ['u1', 'ghost', 'u2']);
        self::assertSame(['GET /tenants', 'GET /tenants/t1/users', 'PUT /tenants/t1', 'PUT /users/id-u1', 'PUT /users/id-u2'], $this->calls());
        self::assertSame(['status' => 'active'], $this->find('PUT', '/tenants/t1')[0]['body']);
        self::assertSame(['status' => 'active'], $this->find('PUT', '/users/id-u2')[0]['body']);
        self::assertContains(['user.unsuspend_skipped', ['user' => 'ghost']], $this->logs);
    }

    public function testUnsuspendWithEmptyListReactivatesVerifiedClientUserOnly(): void
    {
        $this->queueTenant();
        $this->adminT->queue(200, self::ok([self::user(['hb-console'])]))->queue(200, self::ok())->queue(200, self::ok());
        $this->m->unsuspend('1', []);
        self::assertSame(['GET /tenants', 'GET /tenants/t1/users', 'PUT /tenants/t1', 'PUT /users/hb-1'], $this->calls());
    }

    public function testTerminateOfMissingTenantWritesNothing(): void
    {
        $this->adminT->queue(200, self::ok([]));
        self::assertSame(['deleted' => true, 'report' => 'Tenant already absent'], $this->m->terminate('1'));
        self::assertSame([], $this->writes());
    }

    public function testTerminateRefusesWhenOnlyALegacyTenantExists(): void
    {
        $this->adminT->queue(200, self::ok([['id' => 'old', 'name' => 'hb-1', 'status' => 'active'],
            ['id' => 'x', 'name' => 'hb-99', 'status' => 'active']]));
        $r = $this->m->terminate('1');
        self::assertFalse($r['deleted']);
        self::assertSame('Legacy tenant hb-1 found: delete it manually in the MaxIOFS console', $r['report']);
        self::assertSame(['GET /tenants'], $this->calls());
        self::assertContains(['service.terminate_refused', ['service' => '1', 'report' => $r['report']]], $this->logs);
    }

    public function testTerminateIgnoresOtherTenantsWhenNeitherNameExists(): void
    {
        $this->adminT->queue(200, self::ok([['id' => 'x', 'name' => 'hb-11', 'status' => 'active'],
            ['id' => 'y', 'name' => 'hb-1201-11', 'status' => 'active']]));
        self::assertSame(['deleted' => true, 'report' => 'Tenant already absent'], $this->m->terminate('1'));
        self::assertSame(['GET /tenants'], $this->calls());
    }

    /** Start of a termination: tenant, suspension (u1), bucket list. No per-bucket read. */
    private function queueTerminateHead(array $buckets): void
    {
        $this->queueTenant();                                                                // GET /tenants
        $this->adminT->queue(200, self::ok([$this->userRow('u1')]))                          // GET users
            ->queue(200, self::ok())->queue(200, self::ok())                                 // PUT user, PUT tenant
            ->queue(200, self::ok(['buckets' => $buckets]));                                 // GET /buckets
    }

    public function testTerminateForcesDeletionWithoutReadingAnyBucket(): void
    {
        $this->queueTerminateHead([self::bucket('archives', ['mode' => 'COMPLIANCE', 'days' => 30]),
            self::bucket('gouv', ['mode' => 'GOVERNANCE', 'days' => 1]), self::bucket('<b>x', ['mode' => 'compliance', 'days' => 7]),
            self::bucket('app', []), self::bucket('plain'), ['name' => 'unknown', 'tenant_id' => 't1']]);
        $this->adminT->queue(204, '');
        $r = $this->m->terminate('1');
        self::assertSame(['deleted' => true, 'report' => 'Tenant deleted'], $r);
        foreach ($this->adminT->requests as $q) {
            self::assertDoesNotMatchRegularExpression('#/buckets/#', $q['url']);
        }
        $del = array_values(array_filter($this->adminT->requests, static fn (array $q) => $q['method'] === 'DELETE'));
        self::assertCount(1, $del);
        self::assertSame('http://x/api/v1/tenants/t1?force=true', $del[0]['url']);
        self::assertContains('PUT /tenants/t1', $this->calls());                             // suspended first
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testTerminateLogsBucketAndLockedBucketCounts(): void
    {
        $this->queueTerminateHead([self::bucket('a', ['mode' => 'COMPLIANCE', 'days' => 3]), self::bucket('b', []),
            self::bucket('c'), ['name' => 'd', 'tenant_id' => 't1', 'object_lock' => ['objectLockEnabled' => true]],
            ['name' => 'e', 'tenant_id' => 't1']]);
        $this->adminT->queue(204, '');
        self::assertTrue($this->m->terminate('1')['deleted']);
        self::assertContains(['service.terminated', ['service' => '1', 'tenant' => 't1', 'force' => true,
            'buckets' => 5, 'lockedBuckets' => 3]], $this->logs);
        self::assertStringNotContainsString('hunter2', json_encode($this->logs));
    }

    public function testTerminateReportsEachDisabledUserThroughTheCallback(): void
    {
        $this->queueTerminateHead([self::bucket('archives', ['mode' => 'COMPLIANCE', 'days' => 30])]);
        $this->adminT->queue(204, '');
        $seen = [];
        $r = $this->m->terminate('1', static function (string $u) use (&$seen): void { $seen[] = $u; });
        self::assertTrue($r['deleted']);
        self::assertSame(['u1'], $seen);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('deleteFailures')]
    public function testTerminateKeepsTenantSuspendedWhenMaxiofsRefusesDelete(int $status): void
    {
        $this->queueTerminateHead([]);
        $this->adminT->queue($status, ['error' => 'boom {"password":"hunter2"}']);
        $r = $this->m->terminate('1');
        self::assertFalse($r['deleted']);
        self::assertStringContainsString('boom', $r['report']);
        self::assertStringNotContainsString('hunter2', $r['report']);
        self::assertSame('service.terminate_refused', end($this->logs)[0]);
        self::assertSame(['status' => 'inactive'], $this->find('PUT', '/tenants/t1')[0]['body']);
        self::assertCount(1, $this->find('PUT', '/tenants/t1'));                             // never reactivated
    }

    /** @return iterable<string,array{int}> */
    public static function deleteFailures(): iterable
    {
        yield '409' => [409];
        yield '500' => [500];
    }

    public function testTerminateNetworkErrorOnDeleteReportsUnknownStateNotRefusal(): void
    {
        $this->queueTerminateHead([]);
        $this->adminT->queueException(new \Maxiofs\Http\TransportException('read timeout'));
        $r = $this->m->terminate('1');
        self::assertFalse($r['deleted']);
        self::assertSame('Deletion state unknown (network error), tenant may be deleted: check manually', $r['report']);
        self::assertStringNotContainsString('refused', $r['report']);
        self::assertSame('service.terminate_refused', end($this->logs)[0]);
    }

    public function testTerminateProceedsWhenBucketListFailsAndLogsNullCounts(): void
    {
        $this->queueTenant();
        $this->adminT->queue(200, self::ok([$this->userRow('u1')]))
            ->queue(200, self::ok())->queue(200, self::ok())
            ->queue(500, ['error' => 'boom'])
            ->queue(204, '');
        $r = $this->m->terminate('1');
        self::assertSame(['deleted' => true, 'report' => 'Tenant deleted'], $r);
        self::assertContains(['service.terminated', ['service' => '1', 'tenant' => 't1', 'force' => true,
            'buckets' => null, 'lockedBuckets' => null]], $this->logs);
    }

    public function testChangePasswordPutsNewPasswordForVerifiedClientUserWithoutLoggingIt(): void
    {
        $this->queueTenant();
        $this->adminT->queue(200, self::ok([self::user(['hb-console'])]))->queue(200, self::ok());
        $this->m->changePassword('1', self::PASSWORD);
        self::assertSame(['GET /tenants', 'GET /tenants/t1/users', 'PUT /users/hb-1/password'], $this->calls());
        self::assertSame(['newPassword' => self::PASSWORD], $this->find('PUT', '/users/hb-1/password')[0]['body']);
        self::assertStringNotContainsString(self::PASSWORD, json_encode($this->logs));
    }

    // ---- synchronization: customer user recreated ----

    public function testSyncRecreatesMissingUserWithGivenPasswordAndTenantStatus(): void
    {
        foreach (['active' => 'active', 'inactive' => 'inactive'] as $tenantStatus => $userStatus) {
            $this->setUp();
            $s = $this->state('0');
            $row = ['status' => $tenantStatus] + $this->tenantRow($s);
            $this->adminT->queue(200, self::ok([$row]))->queue(200, self::ok($row))
                ->queue(200, self::ok([]))->queue(200, self::ok([]));
            $this->queueRoles();
            $this->adminT->queue(201, self::ok())->queue(200, self::ok([]));
            $alerts = $this->m->sync('1', $s, self::PASSWORD);
            $post = $this->find('POST', '/users')[0]['body'];
            self::assertSame(self::PASSWORD, $post['password'], $tenantStatus);
            self::assertSame($userStatus, $post['status'], $tenantStatus);
            self::assertSame(['Customer user hb-1 missing: recreated with the stored console password'], $alerts);
            self::assertStringNotContainsString(self::PASSWORD, json_encode($this->logs));
            self::assertSame(0, $this->adminT->remaining());
        }
    }

    public function testSyncRecreatesMissingUserWithRandomPasswordWhenNoneGiven(): void
    {
        $s = $this->state('0');
        $row = ['status' => 'inactive'] + $this->tenantRow($s);
        $this->adminT->queue(200, self::ok([$row]))->queue(200, self::ok($row))
            ->queue(200, self::ok([]))->queue(200, self::ok([]));
        $this->queueRoles();
        $this->adminT->queue(201, self::ok())->queue(200, self::ok([]));
        $alerts = $this->m->sync('1', $s);
        $post = $this->find('POST', '/users')[0]['body'];
        self::assertMatchesRegularExpression('/^Hb-[0-9a-f]{32}a9!$/', $post['password']);
        self::assertSame('inactive', $post['status']);
        self::assertStringContainsString('unknown console password, to be reset', $alerts[0]);
    }

    public function testSyncPasswordParameterIsSensitive(): void
    {
        $p = (new \ReflectionMethod(ServiceManager::class, 'sync'))->getParameters()[2];
        self::assertSame('password', $p->getName());
        self::assertTrue($p->allowsNull());
        self::assertCount(1, $p->getAttributes(\SensitiveParameter::class));
    }

    public function testChangePasswordRejectsShortPasswordWithoutRequest(): void
    {
        try {
            $this->m->changePassword('1', 'court');
            self::fail('exception expected');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $this->adminT->requests);
        }
    }

    public function testChangePasswordRefusesUserOfAnotherTenant(): void
    {
        $this->queueTenant();
        $this->adminT->queue(200, self::ok([]))
            ->queue(200, self::ok([self::user(['hb-console'], 'autre')]));
        try {
            $this->m->changePassword('1', self::PASSWORD);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::CONFLICT, $e->type);
        }
        self::assertSame([], $this->writes());
    }

    // ---- lock ----

    public function testEveryServiceActionUsesTenantNamedLockInConstructorDirectory(): void
    {
        $dir = sys_get_temp_dir() . '/maxiofs-smdir-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $t = new FakeTransport();
        $admin = new ConsoleClient($t, 'http://x', 'svc', 'pw', new NullLogger(), 0, static function (int $s): void {});
        $m = new ServiceManager($admin, $this->c, new NullLogger(), $dir, 0, new ClientProfile(clientId: '1201'));
        $h = fopen(ServiceLock::path(Names::tenant($this->c, '1201', '1'), $dir), 'c');
        flock($h, LOCK_EX);
        try {
            $ops = [
                'sync' => fn () => $m->sync('1', $this->state()),
                'provision' => fn () => $m->provision('1', $this->state(), null, self::PASSWORD),
                'suspend' => fn () => $m->suspend('1'),
                'unsuspend' => fn () => $m->unsuspend('1', []),
                'terminate' => fn () => $m->terminate('1'),
                'changePassword' => fn () => $m->changePassword('1', self::PASSWORD),
                'deleteAllKeys' => fn () => $m->deleteAllKeys('1'),
            ];
            foreach ($ops as $name => $op) {
                try {
                    $op();
                    self::fail("exception expected: $name");
                } catch (MaxiofsError $e) {
                    self::assertSame(MaxiofsError::UNAVAILABLE, $e->type, $name);
                }
            }
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
            @unlink(ServiceLock::path(Names::tenant($this->c, '1201', '1'), $dir));
            @rmdir($dir);
        }
        self::assertSame([], $t->requests);
    }
}
