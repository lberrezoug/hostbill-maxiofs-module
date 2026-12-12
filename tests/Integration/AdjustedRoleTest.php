<?php
declare(strict_types=1);

namespace Tests\Integration;

use Maxiofs\ClientProfile;
use Maxiofs\Config;
use Maxiofs\DesiredState;
use Maxiofs\Names;
use Maxiofs\NullLogger;
use Maxiofs\ServiceManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\LabEnv;

/**
 * A console product whose RoleRemove takes Object Lock away: the customer cannot lock anything, on a bucket they
 * create or on one that exists, through the console or S3; versioning, CORS and objects keep working.
 */
final class AdjustedRoleTest extends TestCase
{
    private const NS = ' xmlns="http://s3.amazonaws.com/doc/2006-03-01/"';

    public function testConsoleWithoutObjectLock(): void
    {
        LabEnv::skipIfNoLab($this);
        $c = new Config(prefix: 'hbtest', roleRemove: ['s3:PutBucketObjectLockConfiguration', 's3:PutObjectRetention',
            's3:PutObjectLegalHold', 's3:BypassGovernanceRetention']);
        $m = new ServiceManager(LabEnv::adminClient(), $c, new NullLogger(), null, 60, new ClientProfile(clientId: LabEnv::CLIENT_ID));
        $sid = LabEnv::uniqueServiceId();
        $pw = Names::consolePassword();
        $s = DesiredState::fromOptions(['storage' => '1', 'buckets' => '3', 'keys' => '1'], $c);
        try {
            $r = $m->provision($sid, $s, null, $pw);
            $role = $c->prefix . '-console-' . substr(\Maxiofs\Roles::name($c, \Maxiofs\Roles::CONSOLE), -8);
            self::assertSame([$role], LabEnv::adminClient()->request('GET', '/users/' . rawurlencode((string) LabEnv::userId($r['user'])))['roles']);

            $token = LabEnv::consoleToken($r['user'], $pw);
            $id = rawurlencode((string) LabEnv::userId($r['user']));
            [$st, $body] = LabEnv::consoleCall($token, 'POST', "/users/$id/access-keys");
            self::assertSame(200, $st, 'own key');
            $k = json_decode($body, true)['data'];
            [$ak, $sk] = [(string) $k['accessKey'], (string) $k['secretKey']];

            // Console: a bucket with Object Lock is refused, a versioned one is accepted.
            $locked = "hbtest-$sid-l";
            [$st] = LabEnv::consoleCall($token, 'POST', '/buckets', (string) json_encode(['name' => $locked,
                'versioning' => ['Status' => 'Enabled'], 'objectLock' => ['enabled' => true, 'mode' => 'GOVERNANCE', 'days' => 1]]));
            self::assertSame(403, $st, 'console bucket with Object Lock');
            $plain = "hbtest-$sid-v";
            [$st] = LabEnv::consoleCall($token, 'POST', '/buckets', (string) json_encode(['name' => $plain,
                'versioning' => ['Status' => 'Enabled']]));
            self::assertSame(200, $st, 'console versioned bucket');

            // S3: Object Lock at creation and on the existing versioned bucket are refused.
            $res = LabEnv::s3($ak, $sk, 'PUT', "/hbtest-$sid-s", [], ['x-amz-bucket-object-lock-enabled' => 'true']);
            self::assertSame([403, 'AccessDenied'], [$res[0], explode(' : ', LabEnv::s3Error($res[1]))[0]], 'S3 bucket with Object Lock');
            $res = LabEnv::s3($ak, $sk, 'PUT', "/$plain", ['object-lock' => ''], [],
                '<ObjectLockConfiguration' . self::NS . '><ObjectLockEnabled>Enabled</ObjectLockEnabled><Rule><DefaultRetention>'
                . '<Mode>GOVERNANCE</Mode><Days>1</Days></DefaultRetention></Rule></ObjectLockConfiguration>');
            self::assertSame([403, 'AccessDenied'], [$res[0], explode(' : ', LabEnv::s3Error($res[1]))[0]], 'S3 Object Lock on an existing bucket');
            [$st] = LabEnv::consoleCall($token, 'PUT', "/buckets/$plain/object-lock", (string) json_encode(['mode' => 'GOVERNANCE', 'days' => 1]));
            self::assertSame(403, $st, 'console Object Lock on an existing bucket');

            // Still allowed: objects, versioning, CORS.
            self::assertSame(200, LabEnv::s3($ak, $sk, 'PUT', "/$plain/a.txt", [], [], 'data')[0], 'put-object');
            self::assertSame(200, LabEnv::s3($ak, $sk, 'PUT', "/$plain", ['versioning' => ''], [],
                '<VersioningConfiguration' . self::NS . '><Status>Suspended</Status></VersioningConfiguration>')[0], 'versioning');
            self::assertSame(200, LabEnv::s3($ak, $sk, 'PUT', "/$plain", ['cors' => ''], [],
                '<CORSConfiguration' . self::NS . '><CORSRule><AllowedMethod>GET</AllowedMethod><AllowedOrigin>*</AllowedOrigin>'
                . '</CORSRule></CORSConfiguration>')[0], 'cors');
        } finally {
            $t = $m->terminate($sid);
            self::assertTrue($t['deleted'], $t['report']);
        }
    }
}
