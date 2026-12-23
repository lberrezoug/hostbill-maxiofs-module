<?php
declare(strict_types=1);

namespace Tests\Integration;

use Maxiofs\ClientProfile;
use Maxiofs\Config;
use Maxiofs\DesiredState;
use Maxiofs\Http\CurlTransport;
use Maxiofs\Names;
use Maxiofs\NullLogger;
use Maxiofs\S3Client;
use Maxiofs\ServiceManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\LabEnv;

/**
 * "Release legal holds" on the LAB: an Archive service (GOVERNANCE:1, never COMPLIANCE) with legal holds on several
 * versions of an object and on an object whose name needs encoding; the service is suspended, the holds are released,
 * the tenant ends suspended without any key left, and Terminate deletes it.
 */
final class LegalHoldReleaseTest extends TestCase
{
    private const HOLD = '<LegalHold xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Status>ON</Status></LegalHold>';

    /** @return array{ServiceManager, string, string, array{accessKey:string,secretKey:string}} */
    private function service(): array
    {
        LabEnv::skipIfNoLab($this);
        $c = new Config(prefix: 'hbtest');
        $sid = LabEnv::uniqueServiceId();
        $m = new ServiceManager(LabEnv::adminClient(), $c, new NullLogger(), null, 60,
            ClientProfile::fromHostbill(['companyname' => 'Labo Test', 'email' => 'labo@lab.invalid'],
                ['id' => $sid, 'client_id' => LabEnv::CLIENT_ID], '', 'Archive'));
        $m->provision($sid, DesiredState::fromOptions(['storage' => '1', 'objectlock' => 'GOVERNANCE:1', 'profile' => 'credentials'], $c),
            "hbtest-$sid-1", Names::consolePassword());
        return [$m, $sid, "hbtest-$sid-1", $m->ensureKey($sid, null, false)];
    }

    private static function s3(): \Closure
    {
        return static fn (string $ak, string $sk): S3Client => new S3Client(new CurlTransport(20, false), 'http://' . LabEnv::s3Host(), $ak, $sk);
    }

    public function testHoldsOnEveryVersionAreReleasedThenTerminateDeletes(): void
    {
        [$m, $sid, $bucket, $key] = $this->service();
        $deleted = false;
        try {
            $objects = [];
            foreach (['f.txt', 'f.txt', 'f.txt', 'dir/a b+c-é.txt'] as $i => $name) {
                $path = '/' . $bucket . '/' . str_replace('%2F', '/', rawurlencode($name));
                $put = LabEnv::s3($key['accessKey'], $key['secretKey'], 'PUT', $path, [], [], "v$i");
                $vid = $put[2]['x-amz-version-id'] ?? '';
                self::assertNotSame('', $vid, "version id of $name");
                $hold = LabEnv::s3($key['accessKey'], $key['secretKey'], 'PUT', $path, ['legal-hold' => '', 'versionId' => $vid],
                    ['content-md5' => base64_encode(md5(self::HOLD, true))], self::HOLD);
                self::assertSame(200, $hold[0], "hold on $name");
                $objects[] = [$name, $vid];
            }
            $m->suspend($sid);
            self::assertFalse($m->terminate($sid)['deleted'], 'Terminate is refused while holds remain');

            $r = $m->releaseLegalHolds($sid, null, self::s3());
            self::assertSame([4, true, true], [$r['released'], $r['done'], $r['cut']]);
            self::assertSame(0, $r['compliance']['count']);

            $admin = LabEnv::adminClient();
            $tenant = $m->findTenant($sid);
            self::assertSame('inactive', $tenant['status'] ?? null);
            self::assertSame([], $m->listKeys($sid), 'no customer key left');
            $me = $admin->request('GET', '/auth/me');
            self::assertSame([], array_values($admin->request('GET', '/users/' . rawurlencode((string) $me['id']) . '/access-keys')),
                'no service account key left');

            $t = $m->terminate($sid);
            self::assertTrue($t['deleted'], $t['report']);
            $deleted = true;
        } finally {
            if (!$deleted) {
                $m->terminate($sid);
            }
        }
    }

    public function testNoHoldCutsNothing(): void
    {
        [$m, $sid, $bucket, $key] = $this->service();
        try {
            LabEnv::s3($key['accessKey'], $key['secretKey'], 'PUT', "/$bucket/plain.txt", [], [], 'x');
            $m->suspend($sid);
            $r = $m->releaseLegalHolds($sid, null, self::s3());
            self::assertSame([0, true, false, 1], [$r['released'], $r['done'], $r['cut'], $r['checked']]);
            self::assertTrue($m->hasKey($sid, $key['accessKey']), 'the customer key is kept');
        } finally {
            $m->terminate($sid);
        }
    }
}
