<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\ClientProfile;
use Maxiofs\Config;
use Maxiofs\ConsoleClient;
use Maxiofs\DesiredState;
use Maxiofs\MaxiofsError;
use Maxiofs\ModuleLogger;
use Maxiofs\ServiceManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTransport;

/** Displayed tenant name, customer identifier and e-mail (fixes after the real trial of 2026-11-15). */
final class ServiceManagerClientTest extends TestCase
{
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

    private function manager(ClientProfile $p): ServiceManager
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

    private function tenantRow(DesiredState $s, string $display = 'hb-1'): array
    {
        $q = $s->quotaPayload();
        return ['id' => 't1', 'name' => 'hb-1201-1', 'display_name' => $display, 'description' => 'HostBill service 1', 'status' => 'active',
            'max_storage_bytes' => $q['maxStorageBytes'], 'max_buckets' => $q['maxBuckets'], 'max_access_keys' => $q['maxAccessKeys'], 'max_bandwidth_bytes_per_sec' => $q['maxBandwidthBytesPerSec'],
            'current_storage_bytes' => 0, 'current_buckets' => 0, 'current_access_keys' => 0];
    }

    private function queueRoles(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->adminT->queue(200, self::ok());                                                // POST /iam/roles
        }
    }

    /** Customer user read right after the tenant reads, before any write. */
    private function queueUser(): void
    {
        $this->adminT->queue(200, self::ok([['id' => 'hb-1', 'username' => 'hb-1', 'tenantId' => 't1', 'roles' => ['hb-console'],
            'status' => 'active']]));                                                              // GET /tenants/t1/users
    }

    /** Queue of a synchronization without differences, after the tenant write (if any). */
    private function queueSyncTail(): void
    {
        $this->queueRoles();
        $this->adminT->queue(200, self::ok([]));                                                  // GET /buckets
    }

    private function find(string $method, string $path): array
    {
        return array_values(array_filter($this->adminT->requests,
            static fn (array $r) => $r['method'] === $method && parse_url($r['url'], PHP_URL_PATH) === '/api/v1' . $path));
    }

    // ---- 4. Tenant displayed name ----

    public function testProvisionCreatesTenantWithClientDisplayName(): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, self::ok([]))                                                   // findTenant: absent
            ->queue(200, self::ok([]))                                                            // GET /users: name free
            ->queue(500, ['error' => 'test stopped after the tenant creation']);               // POST /tenants
        try {
            $this->manager(new ClientProfile(displayName: 'Example Corp'))->provision('1', $s, null, 'Hb-x');
        } catch (\Maxiofs\MaxiofsError) {
        }
        self::assertSame('Example Corp', $this->find('POST', '/tenants')[0]['body']['displayName']);
        self::assertSame('hb-1201-1', $this->find('POST', '/tenants')[0]['body']['name']);
    }

    public function testProvisionWithoutClientNameUsesTenantName(): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, self::ok([]))->queue(200, self::ok([]))->queue(500, ['error' => 'stop']);
        try {
            $this->manager(new ClientProfile())->provision('1', $s, null, 'Hb-x');
        } catch (\Maxiofs\MaxiofsError) {
        }
        self::assertSame('hb-1201-1', $this->find('POST', '/tenants')[0]['body']['displayName']);
    }

    public function testSyncCorrectsDisplayNameInOneTenantWrite(): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, self::ok([$this->tenantRow($s)]))
            ->queue(200, self::ok($this->tenantRow($s, 'hb-1')));
        $this->queueUser();
        $this->adminT->queue(200, self::ok());                                                    // PUT /tenants/t1
        $this->queueSyncTail();
        $this->manager(new ClientProfile(displayName: 'Example Corp'))->sync('1', $s);
        $puts = $this->find('PUT', '/tenants/t1');
        self::assertCount(1, $puts);
        self::assertSame(['displayName' => 'Example Corp'], $puts[0]['body']);
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testSyncMergesDisplayNameWithQuotaChange(): void
    {
        $s = DesiredState::fromOptions(['buckets' => '5'], $this->c);
        $row = ['max_buckets' => 1] + $this->tenantRow($s, 'Former name');
        $this->adminT->queue(200, self::ok([$row]))->queue(200, self::ok($row));
        $this->queueUser();
        $this->adminT->queue(200, self::ok());
        $this->queueSyncTail();
        $this->manager(new ClientProfile(displayName: 'Example Corp'))->sync('1', $s);
        $puts = $this->find('PUT', '/tenants/t1');
        self::assertCount(1, $puts);
        self::assertSame('Example Corp', $puts[0]['body']['displayName']);
        self::assertSame(5, $puts[0]['body']['maxBuckets']);
    }

    public function testSyncLeavesDisplayNameAloneWhenEqualOrUnknown(): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 'Example Corp')]))
            ->queue(200, self::ok($this->tenantRow($s, 'Example Corp')));
        $this->queueUser();
        $this->queueSyncTail();
        $this->manager(new ClientProfile(displayName: 'Example Corp'))->sync('1', $s);
        self::assertSame([], $this->find('PUT', '/tenants/t1'));

        // Unknown customer name (empty client_data): the existing displayed name is not replaced.
        $this->setUp();
        $this->adminT->queue(200, self::ok([$this->tenantRow($s, 'Example Corp')]))
            ->queue(200, self::ok($this->tenantRow($s, 'Example Corp')));
        $this->queueUser();
        $this->queueSyncTail();
        $this->manager(new ClientProfile())->sync('1', $s);
        self::assertSame([], $this->find('PUT', '/tenants/t1'));
    }

    // ---- 5. Customer identifier ----

    /** @return list<string> paths of the PUT /users/... */
    private function userPuts(): array
    {
        $out = [];
        foreach ($this->adminT->requests as $r) {
            $path = (string) parse_url($r['url'], PHP_URL_PATH);
            if ($r['method'] === 'PUT' && str_starts_with($path, '/api/v1/users/')) {
                $out[] = substr($path, strlen('/api/v1'));
            }
        }
        return $out;
    }

    /** Inactive user row of GET /tenants/{t}/users; the ID equals the name, as for users created before MaxIOFS 1.12. */
    private static function row(string $name, string $tenant = 't1'): array
    {
        return ['id' => $name, 'username' => $name, 'tenantId' => $tenant, 'roles' => [], 'status' => 'inactive'];
    }

    /** Queues GET /tenants, then one GET /tenants/t1/users per list, then the PUT tenant and PUT user of unsuspend. */
    private function queueUnsuspend(array ...$lists): void
    {
        $this->adminT->queue(200, self::ok([$this->tenantRow(DesiredState::fromOptions([], $this->c))]));
        foreach ($lists as $rows) {
            $this->adminT->queue(200, self::ok($rows));
        }
        $this->adminT->queue(200, self::ok())->queue(200, self::ok());
    }

    public function testStoredUserWinsOverHostbillUsername(): void
    {
        $this->queueUnsuspend([self::row('jdoe')], [self::row('jdoe')]);   // hb-1 absent, then jdoe verified
        $this->manager(new ClientProfile(hostbillUser: 'autre1', storedUser: 'jdoe'))->unsuspend('1', []);
        self::assertSame(['/users/jdoe'], $this->userPuts());
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testLegacyUserWinsOverStoredUser(): void
    {
        // option1 pre-filled by HostBill with its identifier, service created earlier with hb-<sid>: no renaming.
        $this->queueUnsuspend([self::row('hb-1'), self::row('jdoe')], [self::row('hb-1'), self::row('jdoe')]);
        $this->manager(new ClientProfile(hostbillUser: 'jdoe', storedUser: 'jdoe'))->unsuspend('1', []);
        self::assertSame(['/users/hb-1'], $this->userPuts());
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testStoredLegacyNameNeedsNoLookup(): void
    {
        $this->queueUnsuspend([self::row('hb-1')]);                       // only the tenant verification
        $this->manager(new ClientProfile(hostbillUser: 'jdoe', storedUser: 'hb-1'))->unsuspend('1', []);
        self::assertSame(['/users/hb-1'], $this->userPuts());
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testLegacyUserInServiceTenantIsKept(): void
    {
        $this->queueUnsuspend([self::row('hb-1')], [self::row('hb-1')]);   // legacy name found, then read for its status
        $this->manager(new ClientProfile(hostbillUser: 'jdoe'))->unsuspend('1', []);
        self::assertSame(['/users/hb-1'], $this->userPuts());
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testHostbillUsernameIsUsedWhenNoLegacyUser(): void
    {
        $this->queueUnsuspend([self::row('jdoe')], [self::row('jdoe')]);
        $this->manager(new ClientProfile(hostbillUser: 'jdoe'))->unsuspend('1', []);
        self::assertSame(['/users/jdoe'], $this->userPuts());
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testLegacyNameInAnotherTenantDoesNotCount(): void
    {
        $this->queueUnsuspend([self::row('hb-1', 'autre'), self::row('jdoe')], [self::row('jdoe')]);
        $this->manager(new ClientProfile(hostbillUser: 'jdoe'))->unsuspend('1', []);
        self::assertSame(['/users/jdoe'], $this->userPuts());
        self::assertSame(0, $this->adminT->remaining());
    }

    /** @return iterable<string,array{string}> */
    public static function clientUserOps(): iterable
    {
        foreach (['listKeys', 'deleteAllKeys'] as $op) {
            yield $op => [$op];
        }
    }

    /** Resolved user (HostBill name or hb-<sid>) living in another tenant: CONFLICT refusal, no write. */
    #[\PHPUnit\Framework\Attributes\DataProvider('clientUserOps')]
    public function testOpsRefuseClientUserOfAnotherTenant(string $op): void
    {
        foreach ([
            'HostBill name' => [new ClientProfile(hostbillUser: 'jdoe'), 'jdoe', 2],   // hb-1 looked up first
            'hb-<sid> name' => [new ClientProfile(hostbillUser: 'hb-7'), 'hb-1', 1],
        ] as $label => [$profile, $resolved, $tenantReads]) {
            $this->setUp();
            $this->adminT->queue(200, self::ok([$this->tenantRow(DesiredState::fromOptions([], $this->c))]));
            for ($i = 0; $i < $tenantReads; $i++) {
                $this->adminT->queue(200, self::ok([]));                                       // GET /tenants/t1/users
            }
            $this->adminT->queue(200, self::ok([self::row($resolved, 'autre')]));             // GET /users
            try {
                $m = $this->manager($profile);
                match ($op) {
                    'listKeys' => $m->listKeys('1'),
                    'deleteAllKeys' => $m->deleteAllKeys('1'),
                };
                self::fail("$label: exception expected");
            } catch (MaxiofsError $e) {
                self::assertSame(MaxiofsError::CONFLICT, $e->type, $label);
                self::assertStringContainsString('another tenant', $e->getMessage(), $label);
            }
            $writes = array_filter($this->adminT->requests, static fn (array $r) => in_array($r['method'], ['PUT', 'POST', 'DELETE'], true)
                && !str_ends_with(parse_url($r['url'], PHP_URL_PATH), '/auth/login'));
            self::assertSame([], array_values($writes), "$label: no write");
        }
    }

    public function testInvalidHostbillUsernameFallsBackWithoutLookup(): void
    {
        foreach (['Jean.Dupont@example.com', 'hb-7', ''] as $name) {
            $this->setUp();
            $this->queueUnsuspend([self::row('hb-1')]);                   // only the tenant verification
            $this->manager(new ClientProfile(hostbillUser: $name, storedUser: 'X Y'))->unsuspend('1', []);
            self::assertSame(['/users/hb-1'], $this->userPuts(), $name);
            self::assertSame(0, $this->adminT->remaining(), $name);
        }
    }

    public function testSyncCreatesClientUserWithHostbillUsername(): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, self::ok([$this->tenantRow($s)]))
            ->queue(200, self::ok($this->tenantRow($s)))
            ->queue(200, self::ok([]))                                                            // tenant users: no hb-1
            ->queue(200, self::ok([]))                                                            // tenant users: no jdoe
            ->queue(200, self::ok([]));                                                           // GET /users: jdoe free
        $this->queueRoles();
        $this->adminT->queue(201, self::ok())                                                     // POST /users
            ->queue(200, self::ok([]));                                                           // GET /buckets
        $this->manager(new ClientProfile(hostbillUser: 'jdoe'))->sync('1', $s);
        $post = $this->find('POST', '/users')[0]['body'];
        self::assertSame('jdoe', $post['username']);
        self::assertSame(['hb-console'], $post['roles']);
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testHostbillUsernameOfAnotherTenantIsAConflict(): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, self::ok([$this->tenantRow($s)]))
            ->queue(200, self::ok($this->tenantRow($s)))
            ->queue(200, self::ok([]))                                                            // tenant users: no hb-1
            ->queue(200, self::ok([]))                                                            // tenant users: no jdoe
            ->queue(200, self::ok([self::row('jdoe', 'autre')]));                                 // jdoe elsewhere
        try {
            $this->manager(new ClientProfile(hostbillUser: 'jdoe'))->sync('1', $s);
            self::fail('exception expected');
        } catch (\Maxiofs\MaxiofsError $e) {
            self::assertSame(\Maxiofs\MaxiofsError::CONFLICT, $e->type);
        }
        self::assertSame([], $this->find('POST', '/users'));
    }

    // ---- 6. E-mails ----

    /** Synchronization where the customer user is absent: up to POST /users (responses $posts). */
    private function syncCreatingUser(ClientProfile $p, array $posts): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, self::ok([$this->tenantRow($s)]))
            ->queue(200, self::ok($this->tenantRow($s)))
            ->queue(200, self::ok([]))                                                            // GET /tenants/t1/users
            ->queue(200, self::ok([]));                                                           // GET /users
        $this->queueRoles();
        foreach ($posts as [$status, $body]) {
            $this->adminT->queue($status, $body);
        }
        if ($posts[array_key_last($posts)][0] < 400) {
            $this->adminT->queue(200, self::ok([]));                                              // GET /buckets
        }
        $this->manager($p)->sync('1', $s);
    }

    public function testClientUserGetsHostbillEmail(): void
    {
        $this->syncCreatingUser(new ClientProfile(email: 'ali@example.com'), [[201, self::ok()]]);
        self::assertSame('ali@example.com', $this->find('POST', '/users')[0]['body']['email']);
        self::assertSame(0, $this->adminT->remaining());
    }

    public function testClientUserWithoutEmailGetsInvalidDomain(): void
    {
        $this->syncCreatingUser(new ClientProfile(), [[201, self::ok()]]);
        self::assertSame('hb-1@client.invalid', $this->find('POST', '/users')[0]['body']['email']);
    }

    public function testEmailInUseIsRetriedWithPlusServiceId(): void
    {
        // Exact status and message of MaxIOFS: 409, "the email belongs to another user: <address>"
        // (types.go:13, sqlite.go:189, console_api.go:2670).
        $this->syncCreatingUser(new ClientProfile(email: 'ali@example.com'), [
            [409, ['success' => false, 'error' => 'the email belongs to another user: ali@example.com']],
            [201, self::ok()],
        ]);
        $posts = $this->find('POST', '/users');
        self::assertCount(2, $posts);
        self::assertSame('ali+1@example.com', $posts[1]['body']['email']);
        self::assertSame('hb-1', $posts[1]['body']['username']);
        self::assertSame(0, $this->adminT->remaining());
        self::assertStringNotContainsString('ali', json_encode($this->logs));
    }

    public function testEmailStillInUseIsAConflictWithoutTheAddress(): void
    {
        try {
            $this->syncCreatingUser(new ClientProfile(email: 'ali@example.com'), [
                [409, ['success' => false, 'error' => 'the email belongs to another user: ali@example.com']],
                [409, ['success' => false, 'error' => 'the email belongs to another user: ali+1@example.com']],
            ]);
            self::fail('exception expected');
        } catch (\Maxiofs\MaxiofsError $e) {
            self::assertSame(\Maxiofs\MaxiofsError::CONFLICT, $e->type);
            self::assertStringContainsString('e-mail', $e->getMessage());
            self::assertStringNotContainsString('ali', $e->getMessage());
        }
        self::assertStringNotContainsString('ali', json_encode($this->logs));
    }

    public function testEmailInUseWithoutUsablePlusAddressIsNotRetriedAndMessageHasNoPlusSid(): void
    {
        // Local part of 63 characters: "+1" would exceed 64, so no second attempt.
        $email = str_repeat('a', 63) . '@example.com';
        try {
            $this->syncCreatingUser(new ClientProfile(email: $email), [
                [409, ['success' => false, 'error' => 'the email belongs to another user: ' . $email]],
            ]);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::CONFLICT, $e->type);
            self::assertStringNotContainsString('+1', $e->getMessage());
            self::assertStringNotContainsString('aaaa', $e->getMessage());
            self::assertStringContainsString("The customer e-mail address is already used", $e->getMessage());
        }
        $posts = $this->find('POST', '/users');
        self::assertCount(1, $posts);
        self::assertSame($email, $posts[0]['body']['email']);
    }

    public function testTechnicalAddressInUseMessageHasNoPlusSid(): void
    {
        try {
            $this->syncCreatingUser(new ClientProfile(), [
                [409, ['success' => false, 'error' => 'the email belongs to another user: hb-1@client.invalid']],
            ]);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertStringNotContainsString('+1', $e->getMessage());
            self::assertStringContainsString('technical address', $e->getMessage());
        }
    }

    public function testOtherUserCreationErrorNeverQuotesTheAddresses(): void
    {
        try {
            $this->syncCreatingUser(new ClientProfile(email: 'ali@example.com'), [
                [409, ['success' => false, 'error' => 'the email belongs to another user: ali@example.com']],
                [400, ['success' => false, 'error' => 'invalid email ali+1@example.com (ali@example.com)']],
            ]);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::INVALID, $e->type);
            self::assertSame(400, $e->httpStatus);
            self::assertStringNotContainsString('ali@', $e->getMessage());
            self::assertStringNotContainsString('ali+', $e->getMessage());
            self::assertStringContainsString('<e-mail>', $e->getMessage());
            self::assertNull($e->getPrevious(), "the original exception quotes the address");
        }
    }

    public function testSyncNeverWritesEmailOfExistingUsers(): void
    {
        $s = DesiredState::fromOptions([], $this->c);
        $this->adminT->queue(200, self::ok([$this->tenantRow($s)]))->queue(200, self::ok($this->tenantRow($s)));
        $this->queueUser();
        $this->queueSyncTail();
        $this->manager(new ClientProfile(email: 'ali@example.com'))->sync('1', $s);
        foreach ($this->adminT->requests as $r) {
            self::assertArrayNotHasKey('email', (array) $r['body']);
        }
    }
}
