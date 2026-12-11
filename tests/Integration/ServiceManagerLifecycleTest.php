<?php
declare(strict_types=1);

namespace Tests\Integration;

use Maxiofs\Config;
use Maxiofs\DesiredState;
use Maxiofs\MaxiofsError;
use Maxiofs\Names;
use Maxiofs\Roles;
use PHPUnit\Framework\TestCase;
use Tests\Support\LabEnv;

/**
 * Full v2 cycle on the LAB (tenant hbtest-<client id>-<sid>): provision GOVERNANCE:1 → customer console access → key created
 * by the customer → S3 upload → ChangePackage → password → suspension (including a 2nd customer user)
 * → reactivation → forced termination (object under GOVERNANCE retention included).
 */
final class ServiceManagerLifecycleTest extends TestCase
{
    public function testFullLifecycle(): void
    {
        LabEnv::skipIfNoLab($this);
        $c = new Config(prefix: 'hbtest');
        $m = LabEnv::manager($c);
        $admin = LabEnv::adminClient();
        $sid = LabEnv::uniqueServiceId();
        $bucket = "hbtest-$sid-1";
        $pw = Names::consolePassword();
        $s = DesiredState::fromOptions(['storage' => '1', 'buckets' => '3', 'keys' => '2', 'objectlock' => 'GOVERNANCE:1'], $c);
        $user = null;
        $second = "hbtest-$sid-b";
        $terminated = null;
        try {
            $r = $m->provision($sid, $s, $bucket, $pw);
            $user = $r['user'];
            self::assertTrue($r['created']);
            self::assertSame($bucket, $r['bucket']);
            $b = $admin->request('GET', '/buckets/' . rawurlencode($bucket) . '?tenantId=' . rawurlencode($r['tenantId']));
            $ret = ($b['objectLock'] ?? $b['object_lock'] ?? [])['rule']['defaultRetention'] ?? [];
            self::assertSame(['GOVERNANCE', 1], [strtoupper((string) ($ret['mode'] ?? '')), (int) ($ret['days'] ?? 0)]);
            self::assertSame(1, $m->usage($sid)['buckets']);

            // The customer logs in to the console with the generated password and creates their own key.
            $client = LabEnv::console($user, $pw);
            $me = $client->request('GET', '/auth/me');
            self::assertSame($user, $me['username']);
            self::assertSame([Roles::name($c, Roles::CONSOLE)], $me['roles']);
            $k = $client->request('POST', '/users/' . rawurlencode($user) . '/access-keys');
            $ak = (string) ($k['accessKey'] ?? $k['access_key'] ?? $k['id'] ?? '');
            $sk = (string) ($k['secretKey'] ?? $k['secret_key'] ?? '');
            self::assertNotSame('', $ak);
            self::assertNotSame('', $sk);
            self::assertSame(1, $m->usage($sid)['keys']);

            [$st] = LabEnv::s3($ak, $sk, 'PUT', "/$bucket/a.txt", [], [], 'cycle v2');
            self::assertSame(200, $st, 'customer S3 upload');

            // ChangePackage: options added, the single console role is kept.
            $m->sync($sid, DesiredState::fromOptions(['storage' => '1', 'buckets' => '3', 'keys' => '2',
                'objectlock' => 'GOVERNANCE:1'], $c));
            $roles = $admin->request('GET', '/users/' . rawurlencode($user))['roles'];
            sort($roles);
            self::assertSame(['hbtest-console'], $roles);

            // Password: the old one is refused, the new one accepted.
            $pw2 = Names::consolePassword();
            $m->changePassword($sid, $pw2);
            self::assertSame(MaxiofsError::AUTH, LabEnv::loginRefusal($user, $pw), 'old password');
            $client = LabEnv::console($user, $pw2);
            $client->login();

            // The customer creates a 2nd user in their tenant (a role they hold).
            $pw3 = Names::consolePassword();
            $client->request('POST', '/users', ['username' => $second, 'password' => $pw3,
                'email' => "$second@lab.invalid", 'roles' => [Roles::name($c, Roles::CONSOLE)]]);
            LabEnv::console($second, $pw3)->login();

            // Suspension: all active users of the tenant, S3 refused, login refused.
            $off = $m->suspend($sid);
            sort($off);
            $want = [$user, $second];
            sort($want);
            self::assertSame($want, $off);
            self::assertSame(403, LabEnv::waitStatus(fn () => LabEnv::s3($ak, $sk, 'GET', "/$bucket/a.txt")[0], 403),
                'S3 after suspension');
            foreach ([[$user, $pw2], [$second, $pw3]] as [$u, $p]) {
                self::assertContains(LabEnv::loginRefusal($u, $p), [MaxiofsError::AUTH, MaxiofsError::ACCESS_DENIED],
                    "login de $u pendant la suspension");
            }

            // Reactivation of the users disabled by the suspension.
            $m->unsuspend($sid, $off);
            self::assertSame(200, LabEnv::waitStatus(fn () => LabEnv::s3($ak, $sk, 'GET', "/$bucket/a.txt")[0], 200),
                'S3 after reactivation');
            LabEnv::console($user, $pw2)->login();
            LabEnv::console($second, $pw3)->login();
        } finally {
            // Always cleaned up, even on failure: also exercises the forced deletion (object under GOVERNANCE 1 d).
            $terminated = $m->terminate($sid);
        }

        self::assertTrue($terminated['deleted'], $terminated['report']);
        self::assertNull($m->findTenant($sid));
        $all = $admin->request('GET', '/buckets');
        self::assertNotContains($bucket, array_column(array_filter($all['buckets'] ?? $all, 'is_array'), 'name'));
        foreach ([$user, $second] as $u) {
            try {
                $admin->request('GET', '/users/' . rawurlencode((string) $u));
                self::fail("user $u still present after termination");
            } catch (MaxiofsError $e) {
                self::assertSame(MaxiofsError::NOT_FOUND, $e->type);
            }
        }
    }
}
