<?php
declare(strict_types=1);

namespace Tests\Integration;

use Maxiofs\ClientProfile;
use Maxiofs\Config;
use Maxiofs\DesiredState;
use Maxiofs\NullLogger;
use Maxiofs\ServiceManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\LabEnv;

/**
 * credentials-archive service (GOVERNANCE:1) on the LAB, tenant hbtest-<client>-<sid>: Legal Hold ON, deletion of the held
 * version refused, Legal Hold OFF; lifecycle rule for a versioned bucket (current version expires after N days, previous
 * versions one day later, orphan delete markers cleaned up in a separate rule) put, read back, deleted; tenant bandwidth
 * set then read back; Legal Hold ON again, then Terminate: tenant absent. Never COMPLIANCE.
 */
final class ObjectLockOffersTest extends TestCase
{
    private const NS = ' xmlns="http://s3.amazonaws.com/doc/2006-03-01/"';

    /** Lifecycle rules of the customer-facing article, with N = 1. */
    public static function lifecycleXml(int $days): string
    {
        return '<LifecycleConfiguration' . self::NS . '>'
            . '<Rule><ID>expire-current</ID><Filter><Prefix></Prefix></Filter><Status>Enabled</Status>'
            . "<Expiration><Days>$days</Days></Expiration>"
            . '<NoncurrentVersionExpiration><NoncurrentDays>1</NoncurrentDays></NoncurrentVersionExpiration></Rule>'
            . '<Rule><ID>clean-delete-markers</ID><Filter><Prefix></Prefix></Filter><Status>Enabled</Status>'
            . '<Expiration><ExpiredObjectDeleteMarker>true</ExpiredObjectDeleteMarker></Expiration></Rule>'
            . '</LifecycleConfiguration>';
    }

    public function testArchiveLegalHoldLifecycleBandwidthAndTerminate(): void
    {
        LabEnv::skipIfNoLab($this);
        $c = new Config(prefix: 'hbtest');
        $admin = LabEnv::adminClient();
        $sid = LabEnv::uniqueServiceId();
        $m = new ServiceManager($admin, $c, new NullLogger(), null, 60, ClientProfile::fromHostbill(
            ['companyname' => 'Labo Test', 'email' => 'labo@lab.invalid'], ['id' => $sid, 'client_id' => LabEnv::CLIENT_ID], '', 'S3 Archive'));
        $s = DesiredState::fromOptions(['storage' => '1', 'objectlock' => 'GOVERNANCE:1', 'profile' => 'credentials',
            'bandwidth' => '8'], $c);
        try {
            $bucket = "hbtest-$sid-1";
            $r = $m->provision($sid, $s, $bucket, '');

            // Bandwidth: 8 Mbit/s = 1 000 000 bytes/s on the tenant.
            $tenant = $admin->request('GET', '/tenants/' . rawurlencode($r['tenantId']));
            self::assertSame(1_000_000, (int) ($tenant['max_bandwidth_bytes_per_sec'] ?? -1), 'bandwidth set');

            $key = $m->ensureKey($sid, null, false);
            self::assertNotNull($key);
            [$ak, $sk] = [$key['accessKey'], $key['secretKey']];

            [$st, , $h] = LabEnv::s3($ak, $sk, 'PUT', "/$bucket/a.txt", [], [], 'archive');
            self::assertSame(200, $st, 'put-object');
            $vid = (string) ($h['x-amz-version-id'] ?? '');
            self::assertNotSame('', $vid);

            // Legal Hold ON: the held version cannot be deleted.
            $hold = static fn (string $status): array => LabEnv::s3($ak, $sk, 'PUT', "/$bucket/a.txt", ['legal-hold' => ''], [],
                '<LegalHold' . self::NS . "><Status>$status</Status></LegalHold>");
            self::assertSame(200, $hold('ON')[0], 'legal hold ON');
            [$st, $body] = LabEnv::s3($ak, $sk, 'GET', "/$bucket/a.txt", ['legal-hold' => '']);
            self::assertSame(200, $st);
            self::assertStringContainsString('<Status>ON</Status>', $body);
            [$st, $body] = LabEnv::s3($ak, $sk, 'DELETE', "/$bucket/a.txt", ['versionId' => $vid]);
            self::assertSame(403, $st, 'deletion of the held version');
            // The version also carries the default GOVERNANCE retention: the message tells which protection refuses.
            self::assertStringContainsString('under legal hold', LabEnv::s3Error($body));
            self::assertSame(200, $hold('OFF')[0], 'legal hold OFF');
            [$st, $body] = LabEnv::s3($ak, $sk, 'DELETE', "/$bucket/a.txt", ['versionId' => $vid]);
            self::assertSame(403, $st, 'deletion with hold OFF: the default retention still protects');
            self::assertStringContainsString('protected by GOVERNANCE', LabEnv::s3Error($body));
            [$st, $body] = LabEnv::s3($ak, $sk, 'GET', "/$bucket/a.txt", ['legal-hold' => '']);
            self::assertStringContainsString('<Status>OFF</Status>', $body);

            // Lifecycle: put, read back, delete.
            $rules = self::lifecycleXml(1);
            [$st, $body] = LabEnv::s3($ak, $sk, 'PUT', "/$bucket", ['lifecycle' => ''], [], $rules);
            self::assertSame(200, $st, 'put-bucket-lifecycle : ' . LabEnv::s3Error($body));
            [$st, $body] = LabEnv::s3($ak, $sk, 'GET', "/$bucket", ['lifecycle' => '']);
            self::assertSame(200, $st);
            foreach (['<ID>expire-current</ID>', '<Days>1</Days>', '<NoncurrentDays>1</NoncurrentDays>',
                '<ExpiredObjectDeleteMarker>true</ExpiredObjectDeleteMarker>', '<ID>clean-delete-markers</ID>'] as $needle) {
                self::assertStringContainsString($needle, $body, 'get-bucket-lifecycle');
            }
            [$st, $body] = LabEnv::s3($ak, $sk, 'DELETE', "/$bucket", ['lifecycle' => '']);
            self::assertContains($st, [200, 204], 'delete-bucket-lifecycle : ' . LabEnv::s3Error($body));
            self::assertSame(404, LabEnv::s3($ak, $sk, 'GET', "/$bucket", ['lifecycle' => ''])[0], 'rule deleted');

            // Legal Hold back ON: MaxIOFS refuses the termination and the tenant stays suspended.
            self::assertSame(200, $hold('ON')[0], 'legal hold ON before Terminate');
            $refused = $m->terminate($sid);
            self::assertFalse($refused['deleted']);
            self::assertStringStartsWith('Nothing was deleted and the tenant is suspended', $refused['report']);
            // The procedure: reactivate, the customer lifts the hold, terminate again.
            $m->unsuspend($sid, []);
            self::assertSame(200, LabEnv::waitStatus(fn () => $hold('OFF')[0], 200), 'legal hold OFF after reactivation');
        } finally {
            // Always cleaned up; a termination failure must not hide the original test error.
            try {
                $terminated = $m->terminate($sid);
            } catch (\Throwable $e) {
                $failure = $e;
            }
        }
        self::assertNull($failure ?? null, 'terminate: ' . ($failure?->getMessage() ?? ''));
        self::assertTrue($terminated['deleted'], $terminated['report']);
        self::assertNull($m->findTenant($sid));
    }
}
