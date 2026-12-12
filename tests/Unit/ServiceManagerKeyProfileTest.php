<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\ClientProfile;
use Maxiofs\Config;
use Maxiofs\ConsoleClient;
use Maxiofs\DesiredState;
use Maxiofs\MaxiofsError;
use Maxiofs\ModuleLogger;
use Maxiofs\Names;
use Maxiofs\NullLogger;
use Maxiofs\ServiceLock;
use Maxiofs\ServiceManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTransport;

/** ServiceManager, key profile: description, +sid e-mail, single bucket, kept key. */
final class ServiceManagerKeyProfileTest extends TestCase
{
    private const SID = '42';
    private const PARAM_PASSWORD = 'Hb-ffffffffffffffffffffffffffffffffa9!';
    private const SECRET = 'S3cr3t-K3y-Never-Logged-0123456789abcd';

    private Config $c;
    private FakeTransport $adminT;
    /** @var list<array{0:string,1:array<mixed>}> */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->c = new Config(prefix: 'hb');
        $this->adminT = new FakeTransport();
        $this->adminT->queue(200, ['access_token' => 'A', 'expires_in' => 900]);
        $this->logs = [];
    }

    private function manager(ClientProfile $p = new ClientProfile(displayName: 'Example - S3 Archive', email: 'a@b.example')): ServiceManager
    {
        $nap = static function (int $s): void {};
        $log = new class($this->logs) implements ModuleLogger {
            public function __construct(private array &$logs) {}
            public function log(string $action, array $context = []): void { $this->logs[] = [$action, $context]; }
        };
        $admin = new ConsoleClient($this->adminT, 'http://x', 'svc', 'pw', $log, 0, $nap);
        // Tenant name needs the client id: added when the test does not set one.
        $p = new ClientProfile($p->displayName, $p->hostbillUser, $p->storedUser, $p->email, $p->clientId ?: '1201', $p->description);
        return new ServiceManager($admin, $this->c, $log, null, 60, $p);
    }

    private static function ok(mixed $data = []): array
    {
        return ['success' => true, 'data' => $data];
    }

    private function keyState(string $lock = 'GOVERNANCE:1', string $bandwidth = ''): DesiredState
    {
        // buckets/keys options deliberately different: the key profile forces 1/1.
        return DesiredState::fromOptions(['profile' => 'credentials', 'objectlock' => $lock, 'buckets' => '9', 'keys' => '9', 'bandwidth' => $bandwidth], $this->c);
    }

    private function tenantRow(DesiredState $s, int $buckets = 0, string $display = 'Example - S3 Archive',
        string $description = 'HostBill service 42'): array
    {
        $q = $s->quotaPayload();
        return ['id' => 't1', 'name' => 'hb-1201-42', 'display_name' => $display, 'description' => $description, 'status' => 'active',
            'max_storage_bytes' => $q['maxStorageBytes'], 'max_buckets' => $q['maxBuckets'], 'max_access_keys' => $q['maxAccessKeys'],
            'max_bandwidth_bytes_per_sec' => $q['maxBandwidthBytesPerSec'],
            'current_storage_bytes' => 0, 'current_buckets' => $buckets, 'current_access_keys' => 0];
    }

    private static function user(array $roles): array
    {
        return ['id' => 'hb-42', 'username' => 'hb-42', 'tenantId' => 't1', 'roles' => $roles, 'status' => 'active'];
    }

    private static function lockedBucket(string $name, string $mode = 'GOVERNANCE', int $days = 1): array
    {
        return ['name' => $name, 'tenant_id' => 't1',
            'objectLock' => ['objectLockEnabled' => true, 'rule' => ['defaultRetention' => ['mode' => $mode, 'days' => $days]]]];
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

    /** @return list<string> */
    private function writes(): array
    {
        return array_values(array_filter($this->calls(), static fn (string $c) => !str_starts_with($c, 'GET ')));
    }

    private function find(string $method, string $path): array
    {
        return array_values(array_filter($this->adminT->requests,
            static fn (array $r) => $r['method'] === $method && parse_url($r['url'], PHP_URL_PATH) === '/api/v1' . $path));
    }

    private function logText(): string
    {
        return json_encode($this->logs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // ---- provision ----

    /** New key-profile service, no first bucket given: tenant, 5 roles, user, bucket 1201-archive, then sync without differences. */
    private function provisionNew(DesiredState $s, array $roles, ServiceManager $m): array
    {
        $bucket = $s->lock->mode === 'APP' ? ['name' => '1201-archive', 'tenant_id' => 't1', 'objectLock' => ['objectLockEnabled' => true]]
            : self::lockedBucket('1201-archive');
        $this->adminT->queue(200, self::ok([]))                                  // GET /tenants: absent
            ->queue(200, self::ok([]))                                           // GET /buckets: free name
            ->queue(200, self::ok([]))->queue(201, self::ok($this->tenantRow($s)));                        // POST /tenants
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([]))                                  // GET /tenants/t1/users: absent
            ->queue(200, self::ok([]))                                           // GET /users: name free
            ->queue(201, self::ok())                                             // POST /users
            ->queue(200, self::ok([]))                                           // GET /buckets
            ->queue(201, self::ok())                                             // POST /buckets
            // sync
            ->queue(200, self::ok([$this->tenantRow($s)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))
            ->queue(200, self::ok([$bucket]));                                   // the created user is known: not read again
        $r = $m->provision(self::SID, $s, '1201-archive', self::PARAM_PASSWORD);
        self::assertSame(0, $this->adminT->remaining());
        return $r;
    }

    public function testProvisionCreatesTenantWithDescriptionPlusEmailAndSingleBucket(): void
    {
        $s = $this->keyState(bandwidth: '100');
        $r = $this->provisionNew($s, ['hb-credentials-archive'], $this->manager());
        self::assertSame(['tenantId' => 't1', 'user' => 'hb-42', 'bucket' => '1201-archive', 'created' => true], $r);
        self::assertSame([
            'GET /tenants', 'GET /buckets', 'GET /users', 'POST /tenants',
            'POST /iam/roles', 'POST /iam/roles', 'POST /iam/roles',
            'GET /tenants/t1/users', 'GET /users', 'POST /users', 'GET /buckets', 'POST /buckets',
            'GET /tenants', 'GET /tenants/t1', 'GET /buckets',
        ], $this->calls());
        $tenant = $this->find('POST', '/tenants')[0]['body'];
        self::assertSame('hb-1201-42', $tenant['name']);
        self::assertSame('Example - S3 Archive', $tenant['displayName']);
        self::assertSame('HostBill service 42', $tenant['description']);
        self::assertSame(1, $tenant['maxBuckets']);
        self::assertSame(1, $tenant['maxAccessKeys']);
        self::assertSame(12_500_000, $tenant['maxBandwidthBytesPerSec']);
        $user = $this->find('POST', '/users')[0]['body'];
        self::assertSame('a+42@b.example', $user['email']);
        self::assertSame(['hb-credentials-archive'], $user['roles']);
        self::assertIsString($user['password']);
        self::assertGreaterThanOrEqual(8, strlen($user['password']));
        self::assertSame(self::PARAM_PASSWORD, $user['password'], 'credentials + retention: the console password is given to the user');
        self::assertSame(['name' => '1201-archive', 'ownerType' => 'tenant', 'ownerId' => 't1',
            'versioning' => ['Status' => 'Enabled'], 'objectLock' => ['enabled' => true, 'mode' => 'GOVERNANCE', 'days' => 1]],
            $this->find('POST', '/buckets')[0]['body']);
        // The password is neither returned nor logged.
        self::assertStringNotContainsString($user['password'], json_encode($r));
        self::assertStringNotContainsString($user['password'], $this->logText());
        self::assertStringNotContainsString('a+42@b.example', $this->logText());
        self::assertContains(['user.created', ['user' => 'hb-42', 'tenant' => 't1', 'email' => 'client+service']], $this->logs);
    }

    public function testProvisionAppGivesTheSingleAppRole(): void
    {
        $this->provisionNew($this->keyState('APP'), ['hb-credentials-app'], $this->manager());
        $user = $this->find('POST', '/users')[0]['body'];
        self::assertSame(['hb-credentials-app'], $user['roles']);
        self::assertNotSame(self::PARAM_PASSWORD, $user['password'], 'APP has no console: random password, never the parameter');
    }

    public function testProvisionWithoutValidEmailUsesClientInvalid(): void
    {
        $this->provisionNew($this->keyState(), ['hb-credentials-archive'], $this->manager(new ClientProfile(displayName: 'Example - S3 Archive')));
        self::assertSame('hb-42@client.invalid', $this->find('POST', '/users')[0]['body']['email']);
    }

    public function testProvisionEmailTakenIsAClearConflictWithoutOtherFallback(): void
    {
        $s = $this->keyState();
        $this->adminT->queue(200, self::ok([]))
            ->queue(200, self::ok([]))
            ->queue(200, self::ok([]))->queue(201, self::ok($this->tenantRow($s)));
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([]))->queue(200, self::ok([]))
            ->queue(409, ['error' => 'the email belongs to another user']);
        try {
            $this->manager()->provision(self::SID, $s, '1201-archive', '');
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::CONFLICT, $e->type);
            self::assertStringContainsString('+42', $e->getMessage());
            self::assertStringNotContainsString('a+42@b.example', $e->getMessage());
        }
        self::assertCount(1, $this->find('POST', '/users'));
        self::assertSame([], $this->find('POST', '/buckets'));
    }

    public function testProvisionWithoutBucketNameCreatesNoBucket(): void
    {
        $s = $this->keyState();
        $this->adminT->queue(200, self::ok([]))                                  // GET /tenants: absent
            ->queue(200, self::ok([]))->queue(201, self::ok($this->tenantRow($s)));                        // POST /tenants
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([]))->queue(200, self::ok([]))
            ->queue(201, self::ok())
            ->queue(200, self::ok([$this->tenantRow($s)]))
            ->queue(200, self::ok($this->tenantRow($s)))
            ->queue(200, self::ok([]));                                          // GET /buckets: none
        $r = $this->manager()->provision(self::SID, $s, null, '');
        self::assertNull($r['bucket']);
        self::assertSame([], $this->find('POST', '/buckets'));
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testProvisionReplayDoesNotCreateASecondBucket(): void
    {
        $s = $this->keyState();
        $b = self::lockedBucket('1201-archive');
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 1)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))                      // quota safeguard
            ->queue(200, self::ok([$b]));                                        // tenant buckets: already has its bucket
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([self::user(['hb-credentials-archive'])]))
            ->queue(200, self::ok([$this->tenantRow($s, 1)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))
            ->queue(200, self::ok([self::user(['hb-credentials-archive'])]))
            ->queue(200, self::ok([$b]));
        $r = $this->manager()->provision(self::SID, $s, null, '');
        self::assertFalse($r['created']);
        self::assertSame('1201-archive', $r['bucket']);
        self::assertSame(array_fill(0, 3, 'POST /iam/roles'), $this->writes());
        self::assertSame(0, $this->adminT->remaining());
    }

    /** Replay of a key-profile service whose tenant already holds a bucket under another name. */
    private function replayWithExistingBucket(?string $requested, array $buckets): array
    {
        $s = $this->keyState();
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 1)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))                      // quota safeguard
            ->queue(200, self::ok($buckets));                                    // tenant buckets
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([self::user(['hb-credentials-archive'])]))
            ->queue(200, self::ok([$this->tenantRow($s, 1)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))
            ->queue(200, self::ok([self::user(['hb-credentials-archive'])]))
            ->queue(200, self::ok($buckets));
        $r = $this->manager()->provision(self::SID, $s, $requested, '');
        self::assertSame([], $this->find('POST', '/buckets'));
        self::assertSame(array_fill(0, 3, 'POST /iam/roles'), $this->writes());
        self::assertSame(0, $this->adminT->remaining());
        return $r;
    }

    public function testProvisionReplayKeepsTheExistingBucketUnderAnotherName(): void
    {
        $r = $this->replayWithExistingBucket(null, [self::lockedBucket('hb-42-old')]);
        self::assertSame('hb-42-old', $r['bucket']);
    }

    public function testProvisionReplayDoesNotFailWhenRequestedNameIsTakenElsewhere(): void
    {
        $elsewhere = ['name' => '12-archive', 'tenant_id' => 't9', 'objectLock' => ['objectLockEnabled' => false]];
        $r = $this->replayWithExistingBucket('12-archive', [self::lockedBucket('hb-42-old'), $elsewhere]);
        self::assertSame('hb-42-old', $r['bucket']);
    }

    public function testProvisionInvalidEmailTakenIsAConflictWithoutPlusSid(): void
    {
        $s = $this->keyState();
        $this->adminT->queue(200, self::ok([]))
            ->queue(200, self::ok([]))
            ->queue(200, self::ok([]))->queue(201, self::ok($this->tenantRow($s)));
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([]))->queue(200, self::ok([]))
            ->queue(409, ['error' => 'the email belongs to another user']);
        try {
            $this->manager(new ClientProfile(displayName: 'Example'))->provision(self::SID, $s, '1201-archive', '');
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::CONFLICT, $e->type);
            self::assertStringNotContainsString('+42', $e->getMessage());
            self::assertStringNotContainsString('client.invalid', $e->getMessage());
            self::assertStringContainsString('hb-42 not created', $e->getMessage());
        }
        self::assertContains(['user.email_in_use', ['user' => 'hb-42', 'attempt' => 1, 'email' => 'invalid']], $this->logs);
    }

    // ---- sync ----

    public function testSyncWithoutBucketAlertsAndWritesNoBucket(): void
    {
        $s = $this->keyState();
        $this->adminT->queue(200, self::ok([$this->tenantRow($s)]))
            ->queue(200, self::ok($this->tenantRow($s)))
            ->queue(200, self::ok([self::user(['hb-credentials-archive'])]));
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([]));                                 // GET /buckets: none
        $alerts = $this->manager()->sync(self::SID, $s);
        self::assertContains('No bucket', $alerts);
        self::assertSame(array_fill(0, 3, 'POST /iam/roles'), $this->writes());
        self::assertSame(0, $this->adminT->remaining());
    }

    /** @param list<array<string,mixed>> $buckets @return list<string> */
    private function syncKeyWithBuckets(DesiredState $s, array $buckets): array
    {
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 1)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))
            ->queue(200, self::ok([self::user(['hb-credentials-archive'])]));
        $this->queueRoles();
        $this->adminT->queue(200, self::ok($buckets));
        return $this->manager()->sync(self::SID, $s);
    }

    /** @return iterable<string,array{string,string,int}> */
    public static function lockClassMismatch(): iterable
    {
        yield 'duration' => ['GOVERNANCE:30', 'GOVERNANCE', 7];
        yield 'mode' => ['GOVERNANCE:30', 'COMPLIANCE', 30];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lockClassMismatch')]
    public function testSyncAlertsOnLockClassMismatchWithoutWriting(string $offer, string $mode, int $days): void
    {
        $alerts = $this->syncKeyWithBuckets($this->keyState($offer), [self::lockedBucket('b1', $mode, $days)]);
        self::assertCount(1, $alerts);
        self::assertStringContainsString('applied to new buckets only', $alerts[0]);
        self::assertSame(array_fill(0, 3, 'POST /iam/roles'), $this->writes());
    }

    public function testSyncAcceptsMatchingLockClass(): void
    {
        self::assertSame([], $this->syncKeyWithBuckets($this->keyState('GOVERNANCE:1'), [self::lockedBucket('b1')]));
    }

    public function testSyncWritesTheTenantWhenBandwidthDiffers(): void
    {
        $s = $this->keyState(bandwidth: '100');
        $stale = ['max_bandwidth_bytes_per_sec' => 0] + $this->tenantRow($s);
        $this->adminT->queue(200, self::ok([$stale]))
            ->queue(200, self::ok($stale))
            ->queue(200, self::ok([self::user(['hb-credentials-archive'])]))   // GET user
            ->queue(200, self::ok());                                        // PUT tenant
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([self::lockedBucket('b1')]));
        $this->manager()->sync(self::SID, $s);
        self::assertSame(12_500_000, $this->find('PUT', '/tenants/t1')[0]['body']['maxBandwidthBytesPerSec']);
        self::assertContains('PUT /tenants/t1', $this->writes());
    }

    public function testSyncWritesNoTenantWhenBandwidthMatches(): void
    {
        $s = $this->keyState(bandwidth: '100');
        $this->adminT->queue(200, self::ok([$this->tenantRow($s)]))
            ->queue(200, self::ok($this->tenantRow($s)))
            ->queue(200, self::ok([self::user(['hb-credentials-archive'])]));
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([self::lockedBucket('b1')]));
        $this->manager()->sync(self::SID, $s);
        self::assertNotContains('PUT /tenants/t1', $this->writes());
    }

    public function testSyncAlertIsLoggedWithServiceAndMessage(): void
    {
        $s = $this->keyState();
        $this->adminT->queue(200, self::ok([$this->tenantRow($s)]))
            ->queue(200, self::ok($this->tenantRow($s)))
            ->queue(200, self::ok([self::user(['hb-credentials-archive'])]));
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([]));
        $this->manager()->sync(self::SID, $s);
        self::assertContains(['alert', ['service' => self::SID, 'message' => 'No bucket']], $this->logs);
    }

    public function testSyncNeverCreatesALockBucketForKeyProfile(): void
    {
        $s = $this->keyState();
        // Existing bucket without Object Lock: a console service would get a managed "-lock" bucket.
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 1)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))
            ->queue(200, self::ok([self::user(['hb-credentials-archive'])]));
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([['name' => '1201-archive', 'tenant_id' => 't1', 'objectLock' => ['objectLockEnabled' => false]]]));
        $this->manager()->sync(self::SID, $s);
        self::assertSame([], $this->find('POST', '/buckets'));
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testSyncRecreatedUserWithRetentionReusesStoredPassword(): void
    {
        $s = $this->keyState();
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 1)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))
            ->queue(200, self::ok([]))->queue(200, self::ok([]));
        $this->queueRoles();
        $this->adminT->queue(201, self::ok())
            ->queue(200, self::ok([self::lockedBucket('1201-archive')]));
        $alerts = $this->manager()->sync(self::SID, $s, self::PARAM_PASSWORD);
        $user = $this->find('POST', '/users')[0]['body'];
        self::assertSame('a+42@b.example', $user['email']);
        self::assertSame(self::PARAM_PASSWORD, $user['password']);
        self::assertSame(['Customer user hb-42 missing: recreated with the stored console password, S3 key to regenerate'], $alerts);
        self::assertStringNotContainsString(self::PARAM_PASSWORD, $this->logText());
    }

    public function testSyncRecreatedUserWithRetentionAndNoStoredPasswordGetsARandomOne(): void
    {
        $s = $this->keyState();
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 1)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))
            ->queue(200, self::ok([]))->queue(200, self::ok([]));
        $this->queueRoles();
        $this->adminT->queue(201, self::ok())
            ->queue(200, self::ok([self::lockedBucket('1201-archive')]));
        $alerts = $this->manager()->sync(self::SID, $s);
        $user = $this->find('POST', '/users')[0]['body'];
        self::assertGreaterThanOrEqual(8, strlen($user['password']));
        self::assertSame(['Customer user hb-42 missing: recreated with an unknown console password, to be reset, S3 key to regenerate'], $alerts);
    }

    public function testSyncRecreatedAppUserGetsPlusEmailAndRandomPassword(): void
    {
        $s = $this->keyState('APP');
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 1)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))
            ->queue(200, self::ok([]))->queue(200, self::ok([]));
        $this->queueRoles();
        $this->adminT->queue(201, self::ok())
            ->queue(200, self::ok([['name' => '1201-archive', 'tenant_id' => 't1', 'objectLock' => ['objectLockEnabled' => true]]]));
        $alerts = $this->manager()->sync(self::SID, $s, self::PARAM_PASSWORD);
        $user = $this->find('POST', '/users')[0]['body'];
        self::assertSame('a+42@b.example', $user['email']);
        self::assertNotSame(self::PARAM_PASSWORD, $user['password']);
        self::assertSame(['Customer user hb-42 missing: recreated, S3 key to regenerate'], $alerts);
    }

    // ---- console/key profile change (refused, Archive/Veeam are sold as new services) ----

    /** @return iterable<string,array{string,list<string>}> wanted profile, roles of the existing customer user */
    public static function profileChanges(): iterable
    {
        yield 'console to key' => ['credentials', ['hb-console']];
        yield 'key to console' => ['console', ['hb-credentials-archive']];
        yield 'app vers console' => ['console', ['hb-credentials-app']];
        yield 'old credentials to console' => ['console', ['hb-credentials']];
        yield 'old retention to console' => ['console', ['hb-credentials', 'hb-retention']];
        yield 'old std to key' => ['credentials', ['hb-std']];
        yield 'old std cors versions to key' => ['credentials', ['hb-cors', 'hb-std', 'hb-versions']];
        yield 'adjusted console to key' => ['credentials', ['hb-console-1a2b3c4d']];
        yield 'adjusted archive to console' => ['console', ['hb-credentials-archive-0f0f0f0f']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('profileChanges')]
    public function testSyncRefusesProfileChangeBeforeAnyWrite(string $profile, array $roles): void
    {
        $s = DesiredState::fromOptions(['profile' => $profile, 'objectlock' => 'GOVERNANCE:1'], $this->c);
        // Displayed name and description differ: without the refusal, the tenant would be written first.
        $row = $this->tenantRow($s, 1, 'Former name', 'ancienne');
        $this->adminT->queue(200, self::ok([$row]))
            ->queue(200, self::ok($row))
            ->queue(200, self::ok([self::user($roles)]));
        try {
            $this->manager()->sync(self::SID, $s);
            self::fail('exception expected');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Changing between the console and credentials profiles is not supported: a profile change is a new service', $e->getMessage());
        }
        self::assertSame([], $this->writes());
        self::assertSame(['GET /tenants', 'GET /tenants/t1', 'GET /tenants/t1/users'], $this->calls());
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testProvisionReplayRefusesProfileChangeBeforeWritingTheUser(): void
    {
        $s = $this->keyState();
        $b = self::lockedBucket('1201-archive');
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 1)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))
            ->queue(200, self::ok([$b]));
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([self::user(['hb-console'])]));
        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->manager()->provision(self::SID, $s, null, '');
        } finally {
            self::assertSame(array_fill(0, 3, 'POST /iam/roles'), $this->writes(), 'only the shared global roles');
        }
    }

    public function testSyncKeepsSameProfileUserWithoutRefusal(): void
    {
        $s = DesiredState::fromOptions(['profile' => 'credentials', 'objectlock' => 'APP'], $this->c);
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 1)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))
            ->queue(200, self::ok([self::user(['hb-credentials-archive'])]));                      // archive role instead of app: repaired
        $this->queueRoles();
        $this->adminT->queue(200, self::ok())
            ->queue(200, self::ok([['name' => '1201-archive', 'tenant_id' => 't1', 'objectLock' => ['objectLockEnabled' => true]]]));
        $alerts = $this->manager()->sync(self::SID, $s);
        self::assertSame(["Roles of customer user hb-42 fixed"], $alerts);
        self::assertSame([['roles' => ['hb-credentials-app']]], array_column($this->find('PUT', '/users/hb-42'), 'body'));
    }

    public function testSyncReplacesSupersededCredentialsRolesByTheWantedOne(): void
    {
        $s = DesiredState::fromOptions(['profile' => 'credentials', 'objectlock' => 'APP'], $this->c);
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 1)]))
            ->queue(200, self::ok($this->tenantRow($s, 1)))
            ->queue(200, self::ok([self::user(['hb-credentials', 'hb-retention'])]));                      // roles of a previous module version: replaced
        $this->queueRoles();
        $this->adminT->queue(200, self::ok())
            ->queue(200, self::ok([['name' => '1201-archive', 'tenant_id' => 't1', 'objectLock' => ['objectLockEnabled' => true]]]));
        $alerts = $this->manager()->sync(self::SID, $s);
        self::assertSame(["Roles of customer user hb-42 fixed"], $alerts);
        self::assertSame([['roles' => ['hb-credentials-app']]], array_column($this->find('PUT', '/users/hb-42'), 'body'));
    }

    // ---- ensureKey ----

    /** Queues the reads of ensureKey before the key list: GET /tenants, GET /users/hb-42 (tenant check). */
    private function queueKeyUser(): void
    {
        $this->adminT->queue(200, self::ok([$this->tenantRow($this->keyState(), 1)]))
            ->queue(200, self::ok([self::user(['hb-credentials-archive'])]));
    }

    private static function created(string $id = 'AK2'): array
    {
        return self::ok(['id' => $id, 'accessKey' => $id, 'secretKey' => self::SECRET, 'userId' => 'u', 'status' => 'active']);
    }

    public function testEnsureKeyCreatesOneWhenNone(): void
    {
        $this->queueKeyUser();
        $this->adminT->queue(200, self::ok([]))
            ->queue(201, self::created());
        $r = $this->manager()->ensureKey(self::SID, null, false);
        self::assertSame(['accessKey' => 'AK2', 'secretKey' => self::SECRET], $r);
        self::assertSame(['GET /tenants', 'GET /tenants/t1/users', 'GET /users/hb-42/access-keys', 'POST /users/hb-42/access-keys'],
            $this->calls());
        self::assertStringNotContainsString(self::SECRET, $this->logText());
        self::assertContains(['key.created', ['service' => '42', 'accessKey' => 'AK2']], $this->logs);
    }

    public function testEnsureKeyKeepsStoredValidKey(): void
    {
        $this->queueKeyUser();
        $this->adminT->queue(200, self::ok([['id' => 'AK1', 'userId' => 'u', 'status' => 'active']]));
        self::assertNull($this->manager()->ensureKey(self::SID, 'AK1', true));
        self::assertSame([], $this->writes());
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testEnsureKeyKeepsStoredKeyAndDeletesOnlyTheOthers(): void
    {
        $this->queueKeyUser();
        $this->adminT->queue(200, self::ok([['id' => 'AK1'], ['id' => 'AK9']]))
            ->queue(204, '');
        self::assertNull($this->manager()->ensureKey(self::SID, 'AK1', true));
        self::assertSame(['DELETE /users/hb-42/access-keys/AK9'], $this->writes());
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testEnsureKeyReplacesKeyWhenSecretNotStored(): void
    {
        $this->queueKeyUser();
        $this->adminT->queue(200, self::ok([['id' => 'AK1', 'userId' => 'u', 'status' => 'active']]))
            ->queue(204, '')
            ->queue(201, self::created());
        $r = $this->manager()->ensureKey(self::SID, 'AK1', false);
        self::assertSame(['accessKey' => 'AK2', 'secretKey' => self::SECRET], $r);
        self::assertSame(['DELETE /users/hb-42/access-keys/AK1', 'POST /users/hb-42/access-keys'], $this->writes());
        self::assertStringNotContainsString(self::SECRET, $this->logText());
    }

    public function testEnsureKeyReplacesEveryKeyWhenStoredIdDiffers(): void
    {
        $this->queueKeyUser();
        $this->adminT->queue(200, self::ok([['id' => 'AK1'], ['id' => 'AK9']]))
            ->queue(204, '')
            ->queue(204, '')
            ->queue(201, self::created());
        $r = $this->manager()->ensureKey(self::SID, 'AK0', true);
        self::assertSame('AK2', $r['accessKey']);
        self::assertSame(['DELETE /users/hb-42/access-keys/AK1', 'DELETE /users/hb-42/access-keys/AK9',
            'POST /users/hb-42/access-keys'], $this->writes());
    }

    public function testEnsureKeyWithoutSecretInResponseFails(): void
    {
        $this->queueKeyUser();
        $this->adminT->queue(200, self::ok([]))
            ->queue(201, self::ok(['id' => 'AK2', 'accessKey' => 'AK2']));
        try {
            $this->manager()->ensureKey(self::SID, null, false);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::INVALID, $e->type);
            self::assertStringContainsString('secret', $e->getMessage());
        }
    }

    public function testEnsureKeyRefusesUserOfAnotherTenant(): void
    {
        $this->adminT->queue(200, self::ok([$this->tenantRow($this->keyState(), 1)]))
            ->queue(200, self::ok([]))                                           // GET /tenants/t1/users: absent
            ->queue(200, self::ok([['id' => 'u9', 'username' => 'hb-42', 'tenantId' => 'other', 'roles' => [], 'status' => 'active']]));
        try {
            $this->manager()->ensureKey(self::SID, null, false);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::CONFLICT, $e->type);
        }
        self::assertSame([], $this->writes());
    }

    // ---- regenerateKey ----

    public function testRegenerateKeyDeletesAllThenCreatesOne(): void
    {
        $this->queueKeyUser();
        $this->adminT->queue(200, self::ok([['id' => 'AK1']]))
            ->queue(204, '')
            ->queue(201, self::created());
        $r = $this->manager()->regenerateKey(self::SID);
        self::assertSame(['accessKey' => 'AK2', 'secretKey' => self::SECRET], $r);
        self::assertSame(['DELETE /users/hb-42/access-keys/AK1', 'POST /users/hb-42/access-keys'], $this->writes());
        self::assertStringNotContainsString(self::SECRET, $this->logText());
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testRegenerateKeyWaitsForServiceLockThenGivesUpWithoutAnyRequest(): void
    {
        $this->assertLockedOut(fn (ServiceManager $m) => $m->regenerateKey(self::SID));
    }

    public function testEnsureKeyWaitsForServiceLockThenGivesUpWithoutAnyRequest(): void
    {
        $this->assertLockedOut(fn (ServiceManager $m) => $m->ensureKey(self::SID, null, false));
    }

    // ---- space ----

    public function testSpaceReadsPurchasedAndUsedBytesAndNeverNegativeFree(): void
    {
        $row = ['id' => 't1', 'name' => 'hb-1201-42', 'max_storage_bytes' => 50000000000, 'current_storage_bytes' => 1500000000];
        $this->adminT->queue(200, self::ok([$row]))->queue(200, self::ok($row));
        self::assertSame(['total' => 50000000000, 'used' => 1500000000, 'free' => 48500000000], $this->manager()->space(self::SID));
        self::assertSame(['GET /tenants', 'GET /tenants/t1'], $this->calls());

        $over = ['id' => 't1', 'name' => 'hb-1201-42', 'max_storage_bytes' => 100, 'current_storage_bytes' => 150];
        $this->adminT->queue(200, ['access_token' => 'A', 'expires_in' => 900])->queue(200, self::ok([$over]))->queue(200, self::ok($over));
        self::assertSame(['total' => 100, 'used' => 150, 'free' => 0], $this->manager()->space(self::SID));
    }

    public function testSpaceUnlimitedHasZeroFree(): void
    {
        $row = ['id' => 't1', 'name' => 'hb-1201-42', 'max_storage_bytes' => 0, 'current_storage_bytes' => 7];
        $this->adminT->queue(200, self::ok([$row]))->queue(200, self::ok($row));
        self::assertSame(['total' => 0, 'used' => 7, 'free' => 0], $this->manager()->space(self::SID));
    }

    /** @param callable(ServiceManager):mixed $call */
    private function assertLockedOut(callable $call): void
    {
        $t = new FakeTransport();
        $admin = new ConsoleClient($t, 'http://x', 'svc', 'pw', new NullLogger(), 0, static function (int $s): void {});
        $m = new ServiceManager($admin, $this->c, new NullLogger(), null, 0, new ClientProfile(clientId: '1201'));
        $h = fopen(ServiceLock::path(Names::tenant($this->c, '1201', self::SID)), 'c');
        flock($h, LOCK_EX);
        try {
            $call($m);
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
