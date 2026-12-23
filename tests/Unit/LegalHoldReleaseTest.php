<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\Http\HttpResponse;
use Maxiofs\Http\HttpTransport;
use Maxiofs\LegalHoldRelease;
use Maxiofs\MaxiofsError;
use Maxiofs\NullLogger;
use Maxiofs\ReleaseTarget;
use Maxiofs\S3Client;
use PHPUnit\Framework\TestCase;

/** Algorithm of the "Release legal holds" command, with a fake tenant and a fake S3 endpoint. */
final class LegalHoldReleaseTest extends TestCase
{
    /** @var list<string> */
    public array $calls = [];
    public ?array $customer = ['id' => 'u1', 'username' => 'cust', 'roles' => ['hb-credentials-archive']];
    /** @var list<string> */
    public array $roleActions = ['s3:putobjectlegalhold', 's3:getobjectversion', 's3:listbucketversions'];
    /** @var array<string,bool> bucket => object lock enabled */
    public array $buckets = ['b1' => true];
    /** @var array<string,list<array{key:string,vid:string,hold:bool,mode?:string,until?:string}>> */
    public array $objects = [];
    public int $failPutAt = 0;
    public bool $failCustomerKey = false;
    private int $puts = 0;
    private float $clock = 0.0;
    public float $tick = 0.0;

    private function target(): ReleaseTarget
    {
        $t = $this;
        return new class ($t) implements ReleaseTarget {
            public function __construct(private LegalHoldReleaseTest $t)
            {
            }
            public function tenantIdOf(string $sid): string { return 't1'; }
            public function customerUserRow(string $sid): ?array { return $this->t->customer; }
            public function customerRoleActions(array $userRow): array { return $this->t->roleActions; }
            public function bucketNames(string $tid): array { return array_keys($this->t->buckets); }
            public function cutCustomerAccess(string $sid, string $tid): void { $this->t->calls[] = 'cut'; }
            public function setTenantActive(string $tid, bool $active): void { $this->t->calls[] = $active ? 'active' : 'inactive'; }
            public function createServiceKey(): array { $this->t->calls[] = 'svcKey+'; return ['accessKey' => 'AKSVC', 'secretKey' => 'svc-secret']; }
            public function deleteServiceKey(string $accessKey): void { $this->t->calls[] = 'svcKey-'; }
            public function createCustomerKey(string $sid): array { if ($this->t->failCustomerKey) { throw new \RuntimeException('key refused'); } $this->t->calls[] = 'custKey+'; return ['accessKey' => 'AKCUST', 'secretKey' => 'cust-secret']; }
            public function deleteCustomerKey(string $sid, string $accessKey): void { $this->t->calls[] = 'custKey-'; }
        };
    }

    /** Fake S3: answers from $objects, records the PUTs in $calls. */
    private function s3(): \Closure
    {
        $t = $this;
        $transport = new class ($t) implements HttpTransport {
            public function __construct(private LegalHoldReleaseTest $t)
            {
            }
            public function send(string $method, string $url, array $headers, ?string $body): HttpResponse
            {
                return $this->t->answer($method, $url, $body, $headers);
            }
        };
        return static fn (string $ak, string $sk): S3Client => new S3Client($transport, 'http://s3.test', $ak, $sk);
    }

    public function answer(string $method, string $url, ?string $body, array $headers): HttpResponse
    {
        $u = parse_url($url);
        parse_str($u['query'] ?? '', $q);
        $parts = explode('/', ltrim($u['path'], '/'), 2);
        $bucket = $parts[0];
        $key = isset($parts[1]) ? rawurldecode($parts[1]) : null;
        $ak = preg_match('/Credential=(\w+)\//', $headers['Authorization'], $m) ? $m[1] : '';
        if ($key === null && array_key_exists('object-lock', $q)) {
            return $this->buckets[$bucket]
                ? new HttpResponse(200, [], '<ObjectLockConfiguration><ObjectLockEnabled>Enabled</ObjectLockEnabled></ObjectLockConfiguration>')
                : new HttpResponse(404, [], '<Error><Code>ObjectLockConfigurationNotFoundError</Code></Error>');
        }
        if ($key === null && array_key_exists('versions', $q)) {
            $all = $this->objects[$bucket] ?? [];
            $start = 0;
            if (isset($q['key-marker'])) {
                foreach ($all as $i => $o) {
                    if ($o['key'] === $q['key-marker'] && $o['vid'] === ($q['version-id-marker'] ?? '')) {
                        $start = $i + 1;
                    }
                }
            }
            $page = array_slice($all, $start, (int) $q['max-keys']);
            $xml = '<ListVersionsResult>';
            foreach ($page as $o) {
                $xml .= '<Version><Key>' . htmlspecialchars($o['key']) . '</Key><VersionId>' . $o['vid'] . '</VersionId></Version>';
            }
            $more = $start + count($page) < count($all);
            $last = end($page);
            $xml .= '<IsTruncated>' . ($more ? 'true' : 'false') . '</IsTruncated>'
                . ($more ? '<NextKeyMarker>' . $last['key'] . '</NextKeyMarker><NextVersionIdMarker>' . $last['vid'] . '</NextVersionIdMarker>' : '')
                . '</ListVersionsResult>';
            return new HttpResponse(200, [], $xml);
        }
        foreach ($this->objects[$bucket] ?? [] as $i => $o) {
            if ($o['key'] !== $key || $o['vid'] !== ($q['versionId'] ?? '')) {
                continue;
            }
            if ($method === 'GET' && array_key_exists('legal-hold', $q)) {
                $this->clock += $this->tick;
                return new HttpResponse(200, [], '<LegalHold><Status>' . ($o['hold'] ? 'ON' : 'OFF') . '</Status></LegalHold>');
            }
            if ($method === 'GET' && array_key_exists('retention', $q)) {
                return isset($o['mode'])
                    ? new HttpResponse(200, [], "<Retention><Mode>{$o['mode']}</Mode><RetainUntilDate>{$o['until']}</RetainUntilDate></Retention>")
                    : new HttpResponse(404, [], '<Error><Code>NoSuchObjectLockConfiguration</Code></Error>');
            }
            if ($method === 'PUT') {
                $this->puts++;
                if ($this->puts === $this->failPutAt) {
                    return new HttpResponse(403, [], '<Error><Code>AccessDenied</Code></Error>');
                }
                $this->calls[] = "OFF $ak $bucket/$key@{$o['vid']}";
                $this->objects[$bucket][$i]['hold'] = false;
                return new HttpResponse(200, [], '');
            }
        }
        return new HttpResponse(404, [], '<Error><Code>NoSuchKey</Code></Error>');
    }

    private function release(float $budget = 20.0): LegalHoldRelease
    {
        return new LegalHoldRelease($this->target(), $this->s3(), new NullLogger(), fn (): float => $this->clock, $budget);
    }

    private static function obj(string $key, string $vid, bool $hold, ?string $mode = null, ?string $until = null): array
    {
        return ['key' => $key, 'vid' => $vid, 'hold' => $hold] + ($mode === null ? [] : ['mode' => $mode, 'until' => $until]);
    }

    public function testNoHoldCutsNothing(): void
    {
        $this->objects['b1'] = [self::obj('a', 'v1', false), self::obj('a', 'v2', false), self::obj('b', 'v3', false)];
        $r = $this->release()->run('1', null);
        $this->assertFalse($r['cut']);
        $this->assertTrue($r['done']);
        $this->assertSame(0, $r['released']);
        $this->assertSame(3, $r['checked']);
        $this->assertSame(['svcKey+', 'svcKey-'], $this->calls);
    }

    public function testHoldsAreReleasedInsideOneWindow(): void
    {
        $this->objects['b1'] = [self::obj('a', 'v1', true), self::obj('a', 'v2', false), self::obj('dir/x y', 'v3', true)];
        $r = $this->release()->run('1', null);
        $this->assertSame(['svcKey+', 'svcKey-', 'cut', 'active', 'custKey+', 'OFF AKCUST b1/a@v1', 'OFF AKCUST b1/dir/x y@v3',
            'inactive', 'custKey-'], $this->calls);
        $this->assertSame(2, $r['released']);
        $this->assertTrue($r['cut']);
        $this->assertTrue($r['done']);
    }

    public function testRoleWithoutReleaseRightsIsRefusedBeforeAnyWrite(): void
    {
        $this->objects['b1'] = [self::obj('a', 'v1', true)];
        $this->roleActions = ['s3:getobjectversion', 's3:listbucketversions'];
        try {
            $this->release()->run('1', null);
            $this->fail('expected a refusal');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('The customer role cannot release legal holds (s3:PutObjectLegalHold, s3:GetObjectVersion, '
                . 's3:ListBucketVersions): check RoleRemove, run Synchronize, then run Release legal holds again', $e->getMessage());
        }
        $this->assertSame(['svcKey+', 'svcKey-'], $this->calls);
    }

    public function testMissingCustomerUserChangesNothing(): void
    {
        $this->customer = null;
        $this->expectExceptionMessage('Customer user not found in the tenant: nothing was changed');
        try {
            $this->release()->run('1', null);
        } finally {
            $this->assertSame([], $this->calls);
        }
    }

    public function testTenantIsSuspendedAgainWhenAReleaseFails(): void
    {
        $this->objects['b1'] = [self::obj('a', 'v1', true), self::obj('b', 'v2', true)];
        $this->failPutAt = 2;
        try {
            $this->release()->run('1', null);
            $this->fail('expected an error');
        } catch (MaxiofsError $e) {
            $this->assertSame(MaxiofsError::ACCESS_DENIED, $e->type);
        }
        $this->assertSame(['inactive', 'custKey-'], array_slice($this->calls, -2));
    }

    public function testBudgetStopsAndResumes(): void
    {
        $this->objects['b1'] = [self::obj('a', 'v1', true), self::obj('b', 'v2', false), self::obj('c', 'v3', true)];
        $this->tick = 12.0;
        $r = $this->release()->run('1', null);
        $this->assertFalse($r['done']);
        $this->assertSame(1, $r['released']);
        $this->assertSame(['b1', 'b', 'v2'], [$r['state']['bucket'], $r['state']['keyMarker'], $r['state']['versionIdMarker']]);
        $this->calls = [];
        $this->tick = 0.0;
        $r2 = $this->release()->run('1', $r['state']);
        $this->assertTrue($r2['done']);
        $this->assertSame(2, $r2['released']);
        $this->assertNotContains('cut', $this->calls);
        $this->assertContains('OFF AKCUST b1/c@v3', $this->calls);
    }

    public function testFinishedStateRestartsInventory(): void
    {
        $this->objects['b1'] = [self::obj('a', 'v1', true)];
        $this->assertTrue($this->release()->run('1', null)['done']);
        $this->calls = [];
        $r = $this->release()->run('1', null);
        $this->assertFalse($r['cut']);
        $this->assertSame(1, $r['checked']);
        $this->assertSame(['svcKey+', 'svcKey-'], $this->calls);
    }

    public function testBucketWithoutObjectLockIsSkipped(): void
    {
        $this->buckets = ['b0' => false, 'b1' => true];
        $this->objects['b0'] = [self::obj('z', 'v9', true)];
        $this->objects['b1'] = [self::obj('a', 'v1', false)];
        $r = $this->release()->run('1', null);
        $this->assertSame(1, $r['checked']);
        $this->assertFalse($r['cut']);
    }

    public function testComplianceIsCountedWithLatestDate(): void
    {
        $this->objects['b1'] = [
            self::obj('a', 'v1', false, 'COMPLIANCE', '2031-03-14T00:00:00Z'),
            self::obj('b', 'v2', false, 'COMPLIANCE', '2029-01-01T00:00:00Z'),
            self::obj('c', 'v3', false, 'GOVERNANCE', '2035-01-01T00:00:00Z'),
            self::obj('d', 'v4', false, 'COMPLIANCE', '2001-01-01T00:00:00Z'),
        ];
        $r = $this->release()->run('1', null);
        $this->assertSame(['count' => 2, 'until' => '2031-03-14T00:00:00Z'], $r['compliance']);
    }

    public function testTenantIsSuspendedAgainWhenTheCustomerKeyCannotBeCreated(): void
    {
        $this->objects['b1'] = [self::obj('a', 'v1', true)];
        $this->failCustomerKey = true;
        try {
            $this->release()->run('1', null);
            $this->fail('expected an error');
        } catch (\RuntimeException $e) {
            $this->assertSame('key refused', $e->getMessage());
        }
        $this->assertSame(['cut', 'active', 'inactive'], array_slice($this->calls, 2));
    }

    public function testInactiveCustomerUserIsRefusedBeforeAnyWrite(): void
    {
        $this->objects['b1'] = [self::obj('a', 'v1', true)];
        $this->customer['status'] = 'inactive';
        try {
            $this->release()->run('1', null);
            $this->fail('expected a refusal');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('The customer user is disabled (suspended by an earlier module version): run Unsuspend, '
                . 'then Suspend, then Release legal holds again', $e->getMessage());
        }
        $this->assertSame(['svcKey+', 'svcKey-'], $this->calls);
    }
}
