<?php
declare(strict_types=1);

namespace Tests\Integration;

use Maxiofs\Http\CurlTransport;
use PHPUnit\Framework\TestCase;
use Tests\Support\LabEnv;

require_once __DIR__ . '/../Support/HostingModuleStub.php';
require_once __DIR__ . '/../../includes/modules/Hosting/maxiofs/class.maxiofs.php';

/**
 * Archive service (credentials profile, GOVERNANCE:1) through the HostBill adapter, on the LAB, tenant hbtest-<client>-<sid>.
 * Create keeps the console password (option2) and the key (option5/option7) -> the customer logs in to the console with that
 * password and deletes their own S3 key (the console allows it) -> S3 refuses the old key -> "Regenerate key"
 * (adminRegenerateKey) -> the new key works in S3 and is what the adapter stores. Terminate in finally.
 */
final class ConsoleArchiveTest extends TestCase
{
    private string $log = '';

    protected function tearDown(): void
    {
        if ($this->log !== '' && is_file($this->log)) {
            unlink($this->log);
        }
    }

    private function adapter(string $sid): \maxiofs
    {
        $this->log = sys_get_temp_dir() . '/maxiofs-lab-' . bin2hex(random_bytes(4)) . '.log';
        $m = new class($this->log) extends \maxiofs {
            public function __construct(string $path)
            {
                $this->options['LogFile']['value'] = $path;
                $this->options['Prefix']['value'] = 'hbtest';
                $this->options['Profile']['value'] = 'credentials';
            }

            public function detail(string $k): string
            {
                return (string) $this->details[$k]['value'];
            }
        };
        $m->connect(['host' => LabEnv::consoleUrl(), 'username' => 'svc-hostbill', 'password' => (string) LabEnv::secrets()['svc_password']]);
        $m->useTransport(new CurlTransport(20, false));
        $m->account_details = ['id' => $sid, 'client_id' => LabEnv::CLIENT_ID, 'status' => 'Active'];
        $m->account_config = ['maxiofs_storage' => ['value' => '1', 'type' => 'input'],
            'maxiofs_objectlock' => ['value' => 'GOVERNANCE:1', 'type' => 'input'],
            'maxiofs_bucket_name' => ['value' => 'arch', 'type' => 'input']];
        return $m;
    }

    public function testClientDeletesOwnKeyThenRegenerateKeyRestoresS3(): void
    {
        LabEnv::skipIfNoLab($this);
        $sid = LabEnv::uniqueServiceId();
        $m = $this->adapter($sid);
        $created = false;
        $terminateFailed = false;
        try {
            self::assertTrue($m->Create(), implode(' | ', $m->errors));
            $created = true;
            [$user, $pw, $bucket] = [$m->detail('option1'), $m->detail('option2'), $m->detail('option8')];
            [$ak, $sk] = [$m->detail('option5'), $m->detail('option7')];
            self::assertNotSame('', $pw, 'console password kept in option2');
            self::assertNotSame('', $ak);
            self::assertSame(200, LabEnv::s3($ak, $sk, 'GET', "/$bucket", ['list-type' => '2'])[0], 'initial key');

            // The customer logs in to the console with the stored password and deletes their own key.
            $token = LabEnv::consoleToken($user, $pw);
            [$st, $body] = LabEnv::consoleCall($token, 'GET', '/users/' . rawurlencode((string) LabEnv::userId($user)) . '/access-keys');
            self::assertSame(200, $st);
            $list = json_decode($body, true);
            $keys = $list['data'] ?? $list;
            self::assertCount(1, $keys);
            $id = (string) ($keys[0]['id'] ?? $keys[0]['accessKey'] ?? '');
            self::assertTrue($ak === $id, 'listed key is not the stored key');
            [$st] = LabEnv::consoleCall($token, 'DELETE', '/users/' . rawurlencode((string) LabEnv::userId($user)) . '/access-keys/' . rawurlencode($id));
            self::assertSame(200, $st, 'own key deleted through the console');
            self::assertSame(403, LabEnv::waitStatus(fn () => LabEnv::s3($ak, $sk, 'GET', "/$bucket")[0], 403), 'old key refused');

            // "Regenerate key": new key, working in S3, stored by the adapter; no secret in the messages.
            $m->infos = [];
            self::assertTrue($m->adminRegenerateKey(), implode(' | ', $m->errors));
            [$ak2, $sk2] = [$m->detail('option5'), $m->detail('option7')];
            self::assertFalse(hash_equals($ak, $ak2), 'access key unchanged after regeneration');
            self::assertFalse(hash_equals($sk, $sk2), 'secret unchanged after regeneration');
            self::assertSame(200, LabEnv::waitStatus(fn () => LabEnv::s3($ak2, $sk2, 'GET', "/$bucket")[0], 200), 'new key');
            $shown = implode("\n", array_merge($m->infos, $m->errors, $m->accountLogs)) . (string) file_get_contents($this->log);
            self::assertFalse(str_contains($shown, $sk2), 'new secret leaked in messages or log');
            self::assertFalse(str_contains($shown, $pw), 'console password leaked in messages or log');
            // The console password is unchanged by the regeneration.
            self::assertTrue(hash_equals($pw, $m->detail('option2')), 'console password changed');
            self::assertNotSame('', LabEnv::consoleToken($user, $pw));
            // The customer sees exactly one key, the new one.
            [$st, $body] = LabEnv::consoleCall(LabEnv::consoleToken($user, $pw), 'GET', '/users/' . rawurlencode((string) LabEnv::userId($user)) . '/access-keys');
            self::assertSame(200, $st);
            $l = json_decode($body, true);
            $ids = array_map(static fn ($k) => (string) ($k['id'] ?? $k['accessKey'] ?? ''), $l['data'] ?? $l);
            self::assertTrue($ids === [$ak2], 'the customer must list exactly the new key');
        } finally {
            try {
                $t = $m->Terminate();
                if ($created && !$t) {
                    fwrite(STDERR, 'Terminate failed: ' . implode(' | ', $m->errors) . "\n");
                    $terminateFailed = true;
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, 'Terminate exception: ' . get_class($e) . "\n");
            }
        }
        // Reached only if the test body passed: a failed cleanup must not stay silent, and never masks an earlier failure.
        self::assertFalse($terminateFailed, 'Terminate returned false: the LAB tenant was not cleaned up');
    }
}
