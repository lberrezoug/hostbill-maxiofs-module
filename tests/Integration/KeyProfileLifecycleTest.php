<?php
declare(strict_types=1);

namespace Tests\Integration;

use Maxiofs\ClientProfile;
use Maxiofs\Config;
use Maxiofs\DesiredState;
use Maxiofs\MaxiofsError;
use Maxiofs\Names;
use Maxiofs\NullLogger;
use Maxiofs\ServiceManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LabEnv;

/**
 * Key profile on the LAB, tenant hbtest-<sid>: Archive (GOVERNANCE:1) and Veeam (APP) services.
 * Create (description, suffixed displayed name, single bucket, kept key) -> console login accepted in Archive, refused in Veeam -> S3 with the key:
 * objects allowed; bucket creation/deletion, Object Lock configuration and GOVERNANCE bypass refused; object retention
 * refused in Archive, accepted in Veeam; Legal Hold accepted in both -> regenerateKey -> forced termination (retention and Legal Hold
 * included). Never COMPLIANCE; GOVERNANCE retentions under one day.
 */
final class KeyProfileLifecycleTest extends TestCase
{
    private const NS = ' xmlns="http://s3.amazonaws.com/doc/2006-03-01/"';

    /** @return array<string,array{string,string}> */
    public static function services(): array
    {
        return ['archive' => ['GOVERNANCE:1', 'S3 Archive'], 'retention' => ['APP', 'Backup Veeam']];
    }

    #[DataProvider('services')]
    public function testKeyServiceLifecycle(string $lock, string $suffix): void
    {
        LabEnv::skipIfNoLab($this);
        $retention = $lock === 'APP';
        $c = new Config(prefix: 'hbtest');
        $admin = LabEnv::adminClient();
        $sid = LabEnv::uniqueServiceId();
        $profile = ClientProfile::fromHostbill(['companyname' => 'Labo Test', 'email' => 'labo@lab.invalid'],
            ['id' => $sid, 'client_id' => LabEnv::CLIENT_ID], '', $suffix);
        $m = new ServiceManager($admin, $c, new NullLogger(), null, 60, $profile);
        $s = DesiredState::fromOptions(['storage' => '1', 'objectlock' => $lock, 'profile' => 'credentials'], $c);
        $terminated = null;
        try {
            // Create: tenant described and named, single bucket created because a name is given, one key.
            $pw = Names::consolePassword();
            $r = $m->provision($sid, $s, "hbtest-$sid-1", $retention ? '' : $pw);
            $bucket = (string) $r['bucket'];
            self::assertSame("hbtest-$sid-1", $bucket);
            $tenant = $admin->request('GET', '/tenants/' . rawurlencode($r['tenantId']));
            self::assertSame('hbtest-' . LabEnv::CLIENT_ID . "-$sid", $tenant['name'] ?? null);
            self::assertSame("Labo Test - $suffix", $tenant['display_name'] ?? null);
            self::assertSame("HostBill service $sid", $tenant['description'] ?? null);
            self::assertSame([1, 1], [(int) ($tenant['max_buckets'] ?? 0), (int) ($tenant['max_access_keys'] ?? 0)]);
            $u = $admin->request('GET', '/users/' . rawurlencode((string) LabEnv::userId($r['user'])));
            self::assertSame("labo+$sid@lab.invalid", $u['email'] ?? null);
            $key = $m->ensureKey($sid, null, false);
            self::assertNotNull($key);
            [$ak, $sk] = [$key['accessKey'], $key['secretKey']];

            // Console: Archive (GOVERNANCE default) has console:Access and the password given at creation works; Veeam (APP)
            // has none, even with a known password set by the admin for this test (console_api.go:830-833 -> 403).
            if ($retention) {
                $m->changePassword($sid, $pw);
                self::assertSame(MaxiofsError::ACCESS_DENIED, LabEnv::loginRefusal($r['user'], $pw), 'connexion console APP');
            } else {
                self::assertNotSame('', LabEnv::consoleToken($r['user'], $pw), 'connexion console archive');
            }

            // Objects with the key.
            [$st, , $h] = LabEnv::s3($ak, $sk, 'PUT', "/$bucket/a.txt", [], [], 'key profile');
            self::assertSame(200, $st, 'put-object');
            $vid = (string) ($h['x-amz-version-id'] ?? '');
            self::assertSame([200, 'key profile'], array_slice(LabEnv::s3($ak, $sk, 'GET', "/$bucket/a.txt"), 0, 2), 'get-object');
            [$st, $body] = LabEnv::s3($ak, $sk, 'GET', "/$bucket", ['list-type' => '2']);
            self::assertSame(200, $st, 'list-objects-v2');
            self::assertStringContainsString('<Key>a.txt</Key>', $body);

            // Buckets: neither creation nor deletion.
            $this->assertDenied(LabEnv::s3($ak, $sk, 'PUT', "/hbtest-$sid-n"), 'create-bucket');
            $this->assertDenied(LabEnv::s3($ak, $sk, 'DELETE', "/$bucket"), 'delete-bucket');

            // Object retention (GOVERNANCE, less than a day): Veeam only. Legal Hold: both roles.
            $until = gmdate('Y-m-d\TH:i:s\Z', time() + 86000);
            $ret = LabEnv::s3($ak, $sk, 'PUT', "/$bucket/a.txt", ['retention' => ''], [],
                '<Retention' . self::NS . "><Mode>GOVERNANCE</Mode><RetainUntilDate>$until</RetainUntilDate></Retention>");
            $hold = LabEnv::s3($ak, $sk, 'PUT', "/$bucket/a.txt", ['legal-hold' => ''], [],
                '<LegalHold' . self::NS . '><Status>ON</Status></LegalHold>');
            if ($retention) {
                self::assertSame(200, $ret[0], 'put-object-retention : ' . LabEnv::s3Error($ret[1]));
            } else {
                $this->assertDenied($ret, 'put-object-retention');
            }
            // Legal Hold: both credentials roles.
            self::assertSame(200, $hold[0], 'put-object-legal-hold : ' . LabEnv::s3Error($hold[1]));

            // Object Lock configuration and GOVERNANCE bypass: always refused.
            $this->assertDenied(LabEnv::s3($ak, $sk, 'PUT', "/$bucket", ['object-lock' => ''], [],
                '<ObjectLockConfiguration' . self::NS . '><ObjectLockEnabled>Enabled</ObjectLockEnabled><Rule><DefaultRetention>'
                . '<Mode>GOVERNANCE</Mode><Days>1</Days></DefaultRetention></Rule></ObjectLockConfiguration>'),
                'put-object-lock-configuration');
            self::assertNotSame('', $vid, 'VersionId missing from the put-object response');
            [$st, $body] = LabEnv::s3($ak, $sk, 'DELETE', "/$bucket/a.txt", ['versionId' => $vid],
                ['x-amz-bypass-governance-retention' => 'true']);
            self::assertSame(403, $st, 'bypass GOVERNANCE');
            // With s3:DeleteObjectVersion (key role), the refusal comes from the bypass right (handler.go:2869-2871).
            self::assertStringContainsString('permission to bypass governance', LabEnv::s3Error($body));

            // Regeneration: the old key is refused, the new one accepted.
            $new = $m->regenerateKey($sid);
            self::assertNotSame($ak, $new['accessKey']);
            self::assertSame(403, LabEnv::waitStatus(fn () => LabEnv::s3($ak, $sk, 'GET', "/$bucket/a.txt")[0], 403),
                'old key');
            self::assertSame(200, LabEnv::waitStatus(
                fn () => LabEnv::s3($new['accessKey'], $new['secretKey'], 'GET', "/$bucket/a.txt")[0], 200), 'new key');
            // Legal Hold still ON: MaxIOFS refuses the termination, nothing is deleted.
            $refused = $m->terminate($sid);
            self::assertFalse($refused['deleted']);
            self::assertStringStartsWith('Nothing was deleted and the tenant is suspended', $refused['report']);
            $m->unsuspend($sid, []);
            self::assertSame(200, LabEnv::waitStatus(fn () => LabEnv::s3($new['accessKey'], $new['secretKey'], 'PUT', "/$bucket/a.txt",
                ['legal-hold' => ''], [], '<LegalHold' . self::NS . '><Status>OFF</Status></LegalHold>')[0], 200), 'legal hold OFF');
        } finally {
            // Always cleaned up: forced deletion, objects under GOVERNANCE retention included.
            $terminated = $m->terminate($sid);
        }

        self::assertTrue($terminated['deleted'], $terminated['report']);
        self::assertNull($m->findTenant($sid));
    }

    /** @param array{0:int,1:string,2:array<string,string>} $res */
    private function assertDenied(array $res, string $what): void
    {
        self::assertSame([403, 'AccessDenied'], [$res[0], explode(' : ', LabEnv::s3Error($res[1]))[0]], $what);
    }
}
