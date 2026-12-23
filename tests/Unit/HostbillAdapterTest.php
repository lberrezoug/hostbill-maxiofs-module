<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTransport;

require_once __DIR__ . '/../Support/HostingModuleStub.php';
require_once __DIR__ . '/../../includes/modules/Hosting/maxiofs/class.maxiofs.php';

final class HostbillAdapterTest extends TestCase
{
    private string $log;

    protected function setUp(): void
    {
        $this->log = sys_get_temp_dir() . '/maxiofs-adapter-' . bin2hex(random_bytes(4)) . '.log';
    }

    protected function tearDown(): void
    {
        if (is_file($this->log)) {
            unlink($this->log);
        }
    }

    private function module(?string $logPath = null): \maxiofs
    {
        $path = $logPath ?? $this->log;
        return new class($path) extends \maxiofs {
            public function __construct(string $path)
            {
                $this->options['LogFile']['value'] = $path;
            }

            public function detailValue(string $k)
            {
                return $this->details[$k]['value'];
            }

            public function setDetail(string $k, $v): void
            {
                $this->details[$k]['value'] = $v;
            }

            public function setOption(string $k, $v): void
            {
                $this->options[$k]['value'] = $v;
            }
        };
    }

    private function connected(): \maxiofs
    {
        $m = $this->module();
        $m->connect(['host' => 'https://c.example', 'username' => 'svc', 'password' => 'TOP-SECRET',
            'field1' => 'https://s3-console.example.com']);
        return $m;
    }

    public function testConnectionFailureNeverLeaksPassword(): void
    {
        $m = $this->connected();
        $t = (new FakeTransport())->queue(401, ['success' => false, 'error' => 'Invalid credentials']);
        self::assertFalse($m->testConnectionWith($t));
        $all = implode("\n", array_merge($m->errors, $m->infos, $m->accountLogs)) . file_get_contents($this->log);
        self::assertStringContainsString('MaxIOFS authentication refused', $all);
        self::assertStringNotContainsString('TOP-SECRET', $all);
    }

    public function testConnectionUsesHostKeyWithHostnameFallback(): void
    {
        $m = $this->module();
        $m->connect(['hostname' => 'https://old.example', 'username' => 'u', 'password' => 'p']);
        $t = (new FakeTransport())->queue(401, ['error' => 'x']);
        $m->testConnectionWith($t);
        self::assertStringStartsWith('https://old.example', $t->requests[0]['url']);

        $m2 = $this->module();
        $m2->connect(['host' => 'https://new.example', 'hostname' => 'https://old.example', 'username' => 'u', 'password' => 'p']);
        $t2 = (new FakeTransport())->queue(401, ['error' => 'x']);
        $m2->testConnectionWith($t2);
        self::assertStringStartsWith('https://new.example', $t2->requests[0]['url']);
    }

    public function testOptionComponentsUseMaxiofsPrefixedVariables(): void
    {
        $vars = [];
        foreach ((new \ReflectionClass(\maxiofs::class))->getDefaultProperties()['options'] as $o) {
            if (isset($o['variable'])) {
                $vars[] = $o['variable'];
            }
        }
        self::assertSame(['maxiofs_storage', 'maxiofs_buckets', 'maxiofs_keys',
            'maxiofs_bandwidth', 'maxiofs_objectlock', 'maxiofs_bucket_name'], $vars);
        $bw = (new \ReflectionClass(\maxiofs::class))->getDefaultProperties()['options']['Bandwidth'];
        self::assertSame('Mbit/s, 0 = unlimited', $bw['description']);
    }

    public function testCorsAndVersioningOptionsAreGone(): void
    {
        $options = (new \ReflectionClass(\maxiofs::class))->getDefaultProperties()['options'];
        self::assertArrayNotHasKey('CORS', $options);
        self::assertArrayNotHasKey('Versioning', $options);
    }

    public function testOptionValuesReadAccountConfigShapes(): void
    {
        $m = $this->module();
        $m->account_config = [
            'maxiofs_storage' => ['value' => '50', 'qty' => '1', 'value_name' => '', 'config_cat' => '1180',
                'cat_name' => 'Stockage', 'config_id' => '6413', 'variable_id' => '', 'default' => '', 'type' => 'input'],
            'maxiofs_objectlock' => [],
        ];
        self::assertSame(['storage' => '50', 'buckets' => null, 'keys' => null,
            'bandwidth' => null, 'objectlock' => 0, 'profile' => 'console'], $m->optionValues());
    }

    public function testValuesStillSentForRemovedOptionsAreIgnored(): void
    {
        $m = $this->module();
        $m->account_config = [
            'maxiofs_storage' => ['value' => '50', 'type' => 'input'],
            'maxiofs_cors' => [['value' => '1', 'type' => 'checkbox']],
            'maxiofs_versioning' => [['value' => '1', 'type' => 'checkbox']],
        ];
        $v = $m->optionValues();
        self::assertArrayNotHasKey('cors', $v);
        self::assertArrayNotHasKey('versioning', $v);
        self::assertSame('50', $v['storage']);
        $m->account_config = null;
        $m->resources = ['maxiofs_storage' => '10', 'maxiofs_cors' => [''], 'maxiofs_versioning' => ['1']];
        $v = $m->optionValues();
        self::assertSame(['storage' => '10', 'buckets' => null, 'keys' => null, 'bandwidth' => null, 'objectlock' => null, 'profile' => 'console'], $v);
        \Maxiofs\DesiredState::fromOptions($v, new \Maxiofs\Config());
    }

    public function testUncheckedCheckboxMissingKeyIsNullThenDefault(): void
    {
        $m = $this->module();
        $m->account_config = ['maxiofs_storage' => ['value' => '5', 'type' => 'input']];
        $v = $m->optionValues();
        self::assertNull($v['buckets']);
        self::assertSame('5', $v['storage']);
    }

    public function testOptionValuesFallBackToResourceWhenNoAccountConfig(): void
    {
        $m = $this->module();
        $m->account_config = null;
        $m->resources = ['maxiofs_storage' => '10', 'maxiofs_buckets' => ''];
        self::assertSame(['storage' => '10', 'buckets' => null, 'keys' => null,
            'bandwidth' => null, 'objectlock' => null, 'profile' => 'console'], $m->optionValues());
    }

    public function testChangeFormsFieldsMergesNewOverOldThenSyncs(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->account_config = [
            'maxiofs_storage' => ['value' => '50', 'type' => 'input'],
            'maxiofs_buckets' => ['value' => '3', 'type' => 'input'],
        ];
        $t = (new FakeTransport())->queue(401, ['error' => 'x']); // the sync fails early: only the context matters
        $m->useTransport($t);
        $m->changeFormsFields(['maxiofs_storage' => ['value' => '100', 'type' => 'input']]);
        self::assertSame('100', $m->account_config['maxiofs_storage']['value']);
        self::assertSame('3', $m->account_config['maxiofs_buckets']['value']);
        self::assertSame('100', $m->optionValues()['storage']);
        self::assertNotSame([], $m->errors); // authentication refused by the fake transport
    }

    public function testServiceIdIsRequired(): void
    {
        $m = $this->connected();
        self::assertFalse($m->Suspend());
        self::assertStringContainsString('HostBill service id', implode(' ', $m->errors));
    }

    public function testFailureWritesFileAndAccountLogWithoutSecret(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->useTransport((new FakeTransport())->queue(401, ['error' => 'Invalid credentials']));
        self::assertFalse($m->Suspend());
        $c = file_get_contents($this->log);
        self::assertStringContainsString('MaxIOFS.ERROR: Suspend', $c);
        self::assertStringContainsString('"account_id":"42"', $c);
        self::assertStringNotContainsString('TOP-SECRET', $c);
        self::assertNotSame([], $m->accountLogs);
        self::assertStringNotContainsString('TOP-SECRET', implode("\n", $m->accountLogs));
    }

    public function testAccountLogTextIsHtmlEscaped(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->useTransport((new FakeTransport())->queue(409, ['error' => '<img src=x onerror=alert(1)> & "q"']));
        self::assertFalse($m->Suspend());
        $log = implode("\n", $m->accountLogs);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; &amp; &quot;q&quot;', $log);
        self::assertStringNotContainsString('<img', $log);
    }

    public function testUnwritableJournalWarnsOnceViaAddInfo(): void
    {
        $m = $this->module('/nonexistent-dir/maxiofs.log');
        $m->connect(['host' => 'https://c.example', 'username' => 'u', 'password' => 'p']);
        $m->account_details = ['id' => '1'];
        $m->useTransport((new FakeTransport())->queue(401, ['error' => 'x'])->queue(401, ['error' => 'x']));
        $m->Suspend();
        $m->Suspend();
        $warn = array_filter($m->infos, fn ($i) => str_contains($i, 'MaxIOFS log not writable: /nonexistent-dir/maxiofs.log'));
        self::assertCount(1, $warn);
    }

    public function testFirstBucketNameIsReadAsTypedOrNull(): void
    {
        $m = $this->module();
        $m->account_config = ['maxiofs_bucket_name' => ['value' => '  Mon-Bucket ', 'type' => 'input']];
        self::assertSame('Mon-Bucket', $m->firstBucketName());
        $m->account_config = ['maxiofs_bucket_name' => ['value' => '', 'type' => 'input']];
        self::assertNull($m->firstBucketName());
        $m->account_config = [];
        self::assertNull($m->firstBucketName());
        $m->account_config = null;
        $m->resources = ['maxiofs_bucket_name' => 'via-resource'];
        self::assertSame('via-resource', $m->firstBucketName());
    }

    public function testCreateWithTakenBucketNameStopsBeforeWritingAndExplains(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->account_config = ['maxiofs_bucket_name' => ['value' => 'pris', 'type' => 'input']];
        $t = (new FakeTransport())->queue(200, ['access_token' => 'A', 'expires_in' => 900])
            ->queue(200, ['success' => true, 'data' => []])
            ->queue(200, ['success' => true, 'data' => [['name' => '7-pris', 'tenant_id' => 'autre']]]);
        $m->useTransport($t);
        self::assertFalse($m->Create());
        self::assertSame(['Bucket name 7-pris is already taken: choose another one'], $m->errors);
        self::assertSame(['POST', 'GET', 'GET'], array_column($t->requests, 'method'));
        self::assertStringContainsString('already taken', implode("\n", $m->accountLogs));
        self::assertStringContainsString('MaxIOFS service creation', implode("\n", $m->accountLogs));
    }

    public function testChangeFormsFieldsTreatsAbsentCheckboxAsUnchecked(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->account_config = [
            'maxiofs_storage' => ['value' => '50', 'type' => 'input'],
            'maxiofs_cors' => [['value' => '1', 'type' => 'checkbox']],
            'maxiofs_versioning' => [['value' => '1', 'type' => 'checkbox']],
        ];
        $m->useTransport((new FakeTransport())->queue(401, ['error' => 'x']));
        $m->changeFormsFields([
            'maxiofs_storage' => ['value' => '60', 'type' => 'input'],
            'maxiofs_versioning' => [['value' => '1', 'type' => 'checkbox']],
        ]);
        self::assertArrayNotHasKey('maxiofs_cors', $m->account_config);
        self::assertArrayNotHasKey('cors', $m->optionValues());
        self::assertSame('60', $m->optionValues()['storage']);
    }

    public function testGetSynchInfoRunsSyncThenReturnsUsageEvenIfSyncFails(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $tenant = ['id' => 't1', 'name' => 'hb-1201-42', 'current_storage_bytes' => 2097152, 'current_buckets' => 2, 'current_access_keys' => 1];
        $ok = fn ($d) => ['success' => true, 'data' => $d];
        $t = (new FakeTransport())->queue(200, ['access_token' => 'A', 'expires_in' => 900])
            ->queue(200, $ok([$tenant]))                       // sync: findTenant
            ->queue(404, ['error' => 'nf'])                    // sync: GET tenant -> captured failure
            ->queue(200, $ok([$tenant]))                       // usage: findTenant
            ->queue(200, $ok($tenant));                        // usage: GET tenant
        $m->useTransport($t);
        $r = $m->getSynchInfo();
        self::assertSame(['disk_usage' => 2, 'buckets' => 2, 'access_keys' => 1], $r);
        self::assertSame([], $m->errors);
        self::assertSame(0, $t->remaining());
        self::assertStringContainsString('getSynchInfo.sync', file_get_contents($this->log));
        self::assertStringContainsString('MaxIOFS synchronization not applied', implode("\n", $m->infos));
        self::assertStringContainsString('MaxIOFS periodic synchronization', implode("\n", $m->accountLogs));
    }

    private function keyRows(string ...$ids): array
    {
        $rows = [];
        foreach ($ids as $n => $id) {
            $rows[] = ['id' => $id, 'userId' => 'hb-42', 'status' => 'active', 'createdAt' => '2026-01-0' . ($n + 1)];
        }
        return $rows;
    }

    public function testInvalidBucketNameIsNeverEchoed(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->account_config = ['maxiofs_bucket_name' => ['value' => '<script>alert(1)</script>', 'type' => 'input']];
        $t = new FakeTransport();
        $m->useTransport($t);
        self::assertFalse($m->Create());
        self::assertSame([], $t->requests);
        $all = implode("\n", array_merge($m->errors, $m->infos, $m->accountLogs)) . file_get_contents($this->log);
        self::assertStringContainsString('Invalid bucket name: lowercase letters, digits, dots and hyphens, 61 characters at most', $all);
        self::assertStringNotContainsString('<script>', $all);
        self::assertStringNotContainsString('alert(1)', $all);
    }

    public function testCreateUsesClientIdDashTypedName(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->account_config = ['maxiofs_bucket_name' => ['value' => 'docs', 'type' => 'input']];
        $m->client_data = ['id' => '999'];
        $t = (new FakeTransport())->queue(200, ['access_token' => 'A', 'expires_in' => 900])
            ->queue(200, ['success' => true, 'data' => []])
            ->queue(200, ['success' => true, 'data' => [['name' => '7-docs', 'tenant_id' => 'autre']]]);
        $m->useTransport($t);
        self::assertFalse($m->Create());
        self::assertStringContainsString('7-docs', implode(' ', $m->errors)); // 7-docs taken: proof that the actual name is used
    }

    public function testClientIdFallsBackToClientDataAndMustBeNumeric(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42'];
        $m->account_config = ['maxiofs_bucket_name' => ['value' => 'docs', 'type' => 'input']];
        $m->client_data = ['id' => 'x1'];
        $m->useTransport(new FakeTransport());
        self::assertFalse($m->Create());
        self::assertSame(['Invalid configuration: Non-numeric or missing HostBill client id'], $m->errors);
        self::assertStringContainsString('client id', file_get_contents($this->log));
    }
    private function tenant42(string $clientId = '1201'): array
    {
        return ['id' => 't1', 'name' => 'hb-' . $clientId . '-42', 'status' => 'active', 'current_storage_bytes' => 0, 'current_buckets' => 1, 'current_access_keys' => 1];
    }

    private function okLogin(): FakeTransport
    {
        return (new FakeTransport())->queue(200, ['access_token' => 'A', 'expires_in' => 900]);
    }

    private static function ok(mixed $d = []): array
    {
        return ['success' => true, 'data' => $d];
    }

    public function testConnectionOkForGlobalAdminWithout2faNorPasswordChange(): void
    {
        $m = $this->connected();
        $t = $this->okLogin()->queue(200, self::ok(['roles' => ['admin'], 'twoFactorEnabled' => false]))
            ->queue(200, self::ok([]))->queue(200, self::ok(['version' => '1.12.0']));
        self::assertTrue($m->testConnectionWith($t));
        self::assertStringContainsString('MaxIOFS connection OK (MaxIOFS 1.12.0)', implode("\n", $m->infos));
    }

    public function testConnectionRefusesAnOlderServer(): void
    {
        $m = $this->connected();
        $t = $this->okLogin()->queue(200, self::ok(['roles' => ['admin'], 'twoFactorEnabled' => false]))
            ->queue(200, self::ok([]))->queue(200, self::ok(['version' => '1.11.0']));
        self::assertFalse($m->testConnectionWith($t));
        self::assertStringContainsString('MaxIOFS 1.12.0 or later is required (found 1.11.0)', implode("\n", $m->errors));
    }

    public function testConnectionRefusesAccountWith2fa(): void
    {
        $m = $this->connected();
        $t = $this->okLogin()->queue(200, self::ok(['roles' => ['admin'], 'twoFactorEnabled' => true]));
        self::assertFalse($m->testConnectionWith($t));
        self::assertStringContainsString('2FA', implode("\n", $m->errors));
        self::assertSame(0, $t->remaining());
    }

    public function testConnectionRefusesAccountThatMustChangePassword(): void
    {
        $m = $this->connected();
        $t = (new FakeTransport())->queue(200, ['access_token' => 'A', 'must_change_password' => true])
            ->queue(200, self::ok(['roles' => ['admin'], 'twoFactorEnabled' => false]));
        self::assertFalse($m->testConnectionWith($t));
        self::assertStringContainsString('must change its password', implode("\n", $m->errors));
    }

    public function testAdminErrorKeepsDetailButIsHtmlEscaped(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->useTransport($this->okLogin()->queue(400, ['error' => '<b>champ</b> invalide']));
        self::assertFalse($m->Suspend());
        $all = implode("\n", $m->errors);
        self::assertStringContainsString('&lt;b&gt;champ&lt;/b&gt; invalide', $all);
        self::assertStringNotContainsString('<b>', $all);
    }

    public function testCommandsExposeRevokeAndSynchronize(): void
    {
        $c = (new \ReflectionClass(\maxiofs::class))->getDefaultProperties()['commands'];
        self::assertSame(['adminRevokeKeys' => 'Revoke access keys', 'getSynchInfo' => 'Synchronize',
            'adminRegenerateKey' => 'Regenerate key', 'adminReleaseLegalHolds' => 'Release legal holds'], $c);
        foreach (array_keys($c) as $method) {
            self::assertTrue(method_exists(\maxiofs::class, $method), $method);
        }
        self::assertFalse(method_exists(\maxiofs::class, 'clientCreateKey'));
        foreach (['clientCreateBucket', 'clientDeleteBucket', 'clientNewKey', 'clientDeleteKey', 'clientOverview', 'lastCreatedBucket'] as $gone) {
            self::assertFalse(method_exists(\maxiofs::class, $gone), $gone);
        }
    }

    public function testRevokeKeysDeletesAllCreatesNoneAndShowsNoSecret(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $t = $this->okLogin()
            ->queue(200, self::ok([$this->tenant42()]))
            ->queue(200, self::ok([['id' => 'hb-42', 'username' => 'hb-42', 'tenantId' => 't1']]))
            ->queue(200, self::ok([['id' => 'AK1', 'status' => 'active'], ['id' => 'AK2', 'status' => 'active']]))
            ->queue(204, '')->queue(204, '');
        $m->useTransport($t);
        self::assertTrue($m->adminRevokeKeys());
        self::assertSame(['POST', 'GET', 'GET', 'GET', 'DELETE', 'DELETE'], array_column($t->requests, 'method'));
        self::assertStringEndsWith('/access-keys/AK2', $t->requests[5]['url']);
        self::assertSame(["2 key(s) revoked; the customer creates a new key in the MaxIOFS console"], $m->infos);
        self::assertStringContainsString("MaxIOFS access keys revocation: succeeded", implode("\n", $m->accountLogs));
    }

    public function testGetSynchInfoPassesSyncAlertsToAddInfoWithoutLockAlertForConsole(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $tenant = ['id' => 't1', 'name' => 'hb-1201-42', 'description' => 'HostBill service 42', 'status' => 'active', 'max_storage_bytes' => 0, 'max_bandwidth_bytes_per_sec' => 0, 'max_buckets' => 1,
            'max_access_keys' => 1, 'current_storage_bytes' => 0, 'current_buckets' => 0, 'current_access_keys' => 0];
        $t = $this->okLogin()
            ->queue(200, self::ok([$tenant]))->queue(200, self::ok($tenant))
            ->queue(200, self::ok([]))->queue(200, self::ok([]))   // customer user read before any write
            ->queue(200, self::ok())->queue(200, self::ok())
            ->queue(200, self::ok())   // 3 roles
            ->queue(201, self::ok())                   // customer user recreated
            ->queue(200, self::ok([['name' => '<x>', 'tenant_id' => 't1', 'objectLock' => ['objectLockEnabled' => true,
                'rule' => ['defaultRetention' => ['mode' => 'GOVERNANCE', 'days' => 1]]]]]));
        $t->queue(200, self::ok([$tenant]))->queue(200, self::ok($tenant));         // usage
        $m->useTransport($t);
        $m->getSynchInfo();
        $infos = implode("\n", $m->infos);
        self::assertStringContainsString('Customer user hb-42 missing', $infos);
        self::assertStringNotContainsString('Object Lock', $infos);
        self::assertSame(0, $t->remaining());
    }

    /** @return iterable<string,array{string}> */
    public static function badJournalPaths(): iterable
    {
        yield 'relatif' => ['maxiofs-relatif.log'];
        yield 'parent folder' => [sys_get_temp_dir() . '/../maxiofs-parent.log'];
        yield 'extension' => [sys_get_temp_dir() . '/maxiofs-journal.php'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badJournalPaths')]
    public function testJournalPathMustBeAbsoluteWithoutDotDotAndEndInLog(string $path): void
    {
        $m = $this->module($path);
        $m->connect(['host' => 'https://c.example', 'username' => 'u', 'password' => 'p']);
        $m->account_details = ['id' => '1'];
        $m->useTransport((new FakeTransport())->queue(401, ['error' => 'x'])->queue(401, ['error' => 'x']));
        $m->Suspend();
        $m->Suspend();
        $warn = array_filter($m->infos, fn ($i) => str_contains($i, 'Log path refused'));
        self::assertCount(1, $warn);
        self::assertStringContainsString(\Maxiofs\FileLogger::DEFAULT_PATH, implode("\n", $warn));
        self::assertFileDoesNotExist($path);
    }

    public function testChangePackageAndSynchInfoWithInvalidClientIdSendNoRequest(): void
    {
        foreach (['ChangePackage', 'getSynchInfo'] as $action) {
            $m = $this->connected();
            $m->account_details = ['id' => '42', 'client_id' => 'x1'];
            $m->client_data = ['id' => 'x1'];
            $t = new FakeTransport();
            $m->useTransport($t);
            $m->$action();
            self::assertSame([], $t->requests, $action . ' must not open an admin session');
            self::assertStringContainsString('client id', file_get_contents($this->log));
        }
    }

    public function testEmptyClientIdFallsBackToClientData(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => ''];
        $m->account_config = ['maxiofs_bucket_name' => ['value' => 'docs', 'type' => 'input']];
        $m->client_data = ['id' => '7'];
        $m->useTransport($this->okLogin()->queue(200, self::ok([]))
            ->queue(200, self::ok([['name' => '7-docs', 'tenant_id' => 'autre']])));
        self::assertFalse($m->Create());
        self::assertSame(['Bucket name 7-docs is already taken: choose another one'], $m->errors);
    }

    /** Queue of a Create on an existing tenant, customer user absent (created), bucket 7-docs already there. */
    private function createQueue(bool $userExists = false): FakeTransport
    {
        $tenant = ['id' => 't1', 'name' => 'hb-7-42', 'description' => 'HostBill service 42', 'status' => 'active', 'max_storage_bytes' => 0, 'max_bandwidth_bytes_per_sec' => 0, 'max_buckets' => 1,
            'max_access_keys' => 1, 'current_storage_bytes' => 0, 'current_buckets' => 1, 'current_access_keys' => 0];
        $bucket = ['name' => '7-docs', 'tenant_id' => 't1', 'objectLock' => ['objectLockEnabled' => false]];
        $user = self::ok([['id' => 'hb-42', 'username' => 'hb-42', 'tenantId' => 't1', 'roles' => ['hb-console'], 'status' => 'active']]);
        $t = $this->okLogin()
            ->queue(200, self::ok([$tenant]))->queue(200, self::ok($tenant))->queue(200, self::ok([$bucket]))
            ->queue(200, self::ok())->queue(200, self::ok())
            ->queue(200, self::ok());  // 3 roles
        if ($userExists) {
            $t->queue(200, $user);                                                     // replay: user already there
        } else {
            $t->queue(200, self::ok([]))->queue(200, self::ok([]))->queue(201, self::ok());     // customer user created
        }
        $t->queue(200, self::ok([$bucket]))
            // sync: a user created by this Create is not read again
            ->queue(200, self::ok([$tenant]))->queue(200, self::ok($tenant));
        if ($userExists) {
            $t->queue(200, $user);
        }
        return $t->queue(200, self::ok([$bucket]));
    }

    public function testCreateGeneratesConsolePasswordStoresItAndNeverShowsIt(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->account_config = ['maxiofs_bucket_name' => ['value' => 'docs', 'type' => 'input']];
        $t = $this->createQueue();
        $m->useTransport($t);
        self::assertTrue($m->Create());
        self::assertSame(0, $t->remaining());
        $pw = $m->detailValue('option2');
        self::assertMatchesRegularExpression('/^Hb-[0-9a-f]{32}a9!$/', $pw);
        $post = array_values(array_filter($t->requests, static fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/api/v1/users')));
        self::assertSame($pw, $post[0]['body']['password']);
        $shown = implode("\n", array_merge($m->infos, $m->errors, $m->accountLogs)) . file_get_contents($this->log);
        self::assertStringNotContainsString($pw, $shown);
        self::assertSame(['MaxIOFS console: https://s3-console.example.com; username: hb-42; bucket: 7-docs'], $m->infos);
        self::assertSame('hb-42', $m->detailValue('option1'));
        self::assertSame('t1', $m->detailValue('option4'));
        foreach ($t->requests as $r) {
            self::assertStringNotContainsString('access-keys', $r['url']);
        }
    }

    public function testCreateReusesStoredPassword(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->account_config = ['maxiofs_bucket_name' => ['value' => 'docs', 'type' => 'input']];
        $m->setDetail('option2', 'Hb-deja-choisi-a9!');
        $t = $this->createQueue();
        $m->useTransport($t);
        self::assertTrue($m->Create());
        $post = array_values(array_filter($t->requests, static fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/api/v1/users')));
        self::assertSame('Hb-deja-choisi-a9!', $post[0]['body']['password']);
        self::assertSame('Hb-deja-choisi-a9!', $m->detailValue('option2'));
    }

    public function testCreateReplayWithStoredPasswordSetsItAgain(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->account_config = ['maxiofs_bucket_name' => ['value' => 'docs', 'type' => 'input']];
        $m->setDetail('option2', 'Hb-deja-choisi-a9!');
        $t = $this->createQueue(true)->queue(200, self::ok());                       // PUT password: the user is already verified
        $m->useTransport($t);
        self::assertTrue($m->Create());
        self::assertSame(0, $t->remaining());
        foreach ($t->requests as $r) {
            self::assertFalse($r['method'] === 'POST' && str_ends_with($r['url'], '/api/v1/users'));
        }
        $last = end($t->requests);
        self::assertStringEndsWith('/api/v1/users/hb-42/password', $last['url']);
        self::assertSame(['newPassword' => 'Hb-deja-choisi-a9!'], $last['body']);
        self::assertSame('Hb-deja-choisi-a9!', $m->detailValue('option2'));
    }

    public function testCreateReplayAfterInterruptedCreateSetsTheNewlyGeneratedPassword(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->account_config = ['maxiofs_bucket_name' => ['value' => 'docs', 'type' => 'input']];
        $t = $this->createQueue(true)
            ->queue(200, self::ok());                                                  // PUT password: the user is already verified
        $m->useTransport($t);
        self::assertTrue($m->Create());
        self::assertSame(0, $t->remaining());
        $pw = $m->detailValue('option2');
        self::assertMatchesRegularExpression('/^Hb-[0-9a-f]{32}a9!\z/', $pw);
        $last = end($t->requests);
        self::assertSame('PUT', $last['method']);
        self::assertStringEndsWith('/api/v1/users/hb-42/password', $last['url']);
        self::assertSame(['newPassword' => $pw], $last['body']);
        $shown = implode("\n", array_merge($m->infos, $m->errors, $m->accountLogs)) . file_get_contents($this->log);
        self::assertStringNotContainsString($pw, $shown);
    }

    public function testCreateFailureEchoingThePasswordNeverShowsIt(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->setDetail('option2', 'Hb-echo-1234567-a9!');
        $tenant = ['id' => 't1', 'name' => 'hb-1201-42', 'description' => 'HostBill service 42', 'status' => 'active', 'max_storage_bytes' => 0, 'max_bandwidth_bytes_per_sec' => 0, 'max_buckets' => 1,
            'max_access_keys' => 1, 'current_storage_bytes' => 0, 'current_buckets' => 0, 'current_access_keys' => 0];
        $t = $this->okLogin()->queue(200, self::ok([$tenant]))->queue(200, self::ok($tenant))
            ->queue(200, self::ok())->queue(200, self::ok())
            ->queue(200, self::ok())                           // 3 roles
            ->queue(200, self::ok([]))->queue(200, self::ok([]))
            ->queue(400, ['error' => 'password Hb-echo-1234567-a9! refused']);
        $m->useTransport($t);
        self::assertFalse($m->Create());
        $shown = implode("\n", array_merge($m->infos, $m->errors, $m->accountLogs)) . file_get_contents($this->log);
        self::assertStringContainsString('refused', $shown);
        self::assertStringNotContainsString('Hb-echo-1234567-a9!', $shown);
    }

    public function testDetailsDeclarePasswordAndSuspendedUsersWithoutAccessKey(): void
    {
        $d = (new \ReflectionClass(\maxiofs::class))->getDefaultProperties()['details'];
        self::assertSame(['name' => 'password', 'value' => false, 'type' => 'hidden', 'default' => false], $d['option2']);
        self::assertSame(['name' => 'suspended_users', 'value' => false, 'type' => 'hidden', 'default' => false], $d['option6']);
        // Key profile: Access Key, Secret Key (hidden detail) and bucket name.
        self::assertSame(['name' => 'access_key', 'value' => false, 'type' => 'input', 'default' => false], $d['option5']);
        self::assertSame(['name' => 'secret_key', 'value' => false, 'type' => 'hidden', 'default' => false], $d['option7']);
        self::assertSame(['name' => 'bucket', 'value' => false, 'type' => 'input', 'default' => false], $d['option8']);
    }

    public function testModuleIdentityAndServerFieldsV2(): void
    {
        $p = (new \ReflectionClass(\maxiofs::class))->getDefaultProperties();
        self::assertSame('2.6.0', $p['version']);
        self::assertSame('MaxIOFS S3 object storage: tenant, quotas, console access, options by role', $p['description']);
        self::assertTrue($p['serverFields']['field1']);
        self::assertTrue($p['serverFields']['field2']);
        self::assertSame('Public S3 URL: shown to the customer (credentials profile), used by Release legal holds', $p['serverFieldsDescription']['field2']);
        self::assertSame('Web console URL shown to the customer', $p['serverFieldsDescription']['field1']);
        self::assertSame('0, N, GOVERNANCE:N, COMPLIANCE:N or APP (no default retention, managed by the application)',
            $p['options']['ObjectLock']['description']);
    }

    public function testConsoleAccessUsesField1ElseApiUrlAndHidesPasswordWhenInactive(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201', 'status' => 'Active'];
        $m->setDetail('option1', 'lotfi');
        $m->setDetail('option2', 'Hb-x-a9!');
        self::assertSame(['active' => true, 'consoleUrl' => 'https://s3-console.example.com', 'username' => 'lotfi',
            'password' => 'Hb-x-a9!'], $m->consoleAccess());
        $m->connect(['host' => 'https://api.example', 'username' => 'svc', 'password' => 'p', 'field1' => '']);
        self::assertSame('https://api.example', $m->consoleAccess()['consoleUrl']);
        foreach (['Suspended', 'Terminated', 'Pending', ''] as $status) {
            $m->account_details['status'] = $status;
            $a = $m->consoleAccess();
            self::assertFalse($a['active'], $status);
            self::assertArrayNotHasKey('password', $a);
        }
    }

    public function testChangePasswordUpdatesConsoleAndDetailWithoutShowingIt(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->setDetail('option2', 'Hb-former-a9!');
        $t = $this->okLogin()->queue(200, self::ok([$this->tenant42()]))->queue(200, self::ok([['id' => 'hb-42', 'username' => 'hb-42', 'tenantId' => 't1']]))
            ->queue(200, self::ok());
        $m->useTransport($t);
        self::assertTrue($m->ChangePassword('NewPassword-123'));
        $last = end($t->requests);
        self::assertSame(['PUT', ['newPassword' => 'NewPassword-123']], [$last['method'], $last['body']]);
        self::assertStringEndsWith('/api/v1/users/hb-42/password', $last['url']);
        self::assertSame('NewPassword-123', $m->detailValue('option2'));
        $shown = implode("\n", array_merge($m->infos, $m->errors, $m->accountLogs)) . file_get_contents($this->log);
        self::assertStringNotContainsString('NewPassword-123', $shown);
        self::assertStringContainsString('MaxIOFS console password change: succeeded', implode("\n", $m->accountLogs));
    }

    public function testChangePasswordErrorKeepsDetailAndNeverShowsPassword(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->setDetail('option2', 'Hb-former-a9!');
        $t = $this->okLogin()->queue(200, self::ok([$this->tenant42()]))->queue(200, self::ok([['id' => 'hb-42', 'username' => 'hb-42', 'tenantId' => 't1']]))
            ->queue(400, ['error' => 'NewPassword-123 trop faible']);
        $m->useTransport($t);
        self::assertFalse($m->ChangePassword('NewPassword-123'));
        self::assertSame('Hb-former-a9!', $m->detailValue('option2'));
        $shown = implode("\n", array_merge($m->infos, $m->errors, $m->accountLogs)) . file_get_contents($this->log);
        self::assertStringContainsString('trop faible', $shown);
        self::assertStringNotContainsString('NewPassword-123', $shown);
    }

    public function testChangePasswordParameterIsSensitive(): void
    {
        $p = (new \ReflectionMethod(\maxiofs::class, 'ChangePassword'))->getParameters()[0];
        self::assertCount(1, $p->getAttributes(\SensitiveParameter::class));
    }

    public function testConsoleUrlMustBeHttpOrHttpsElseApiUrl(): void
    {
        $m = $this->module();
        foreach (['javascript:alert(1)', 'JavaScript:alert(1)', 'data:text/html,x', 'ftp://x.example', '//x.example', 'console'] as $bad) {
            $m->connect(['host' => 'https://api.example', 'username' => 'u', 'password' => 'p', 'field1' => $bad]);
            self::assertSame('https://api.example', $m->consoleAccess()['consoleUrl'], $bad);
        }
        $m->connect(['host' => 'https://api.example', 'username' => 'u', 'password' => 'p', 'field1' => 'HTTP://console.example']);
        self::assertSame('HTTP://console.example', $m->consoleAccess()['consoleUrl']);
    }

    public function testConsoleUrlIsEmptyWhenNeitherField1NorApiUrlIsHttp(): void
    {
        $m = $this->module();
        foreach (['javascript:alert(1)', 'ftp://api.example', '', 'api.example'] as $api) {
            $m->connect(['host' => $api, 'username' => 'u', 'password' => 'p', 'field1' => 'data:text/html,x']);
            self::assertSame('', $m->consoleAccess()['consoleUrl'], $api);
        }
        $m->connect(['host' => 'HTTPS://api.example', 'username' => 'u', 'password' => 'p', 'field1' => '']);
        self::assertSame('HTTPS://api.example', $m->consoleAccess()['consoleUrl']);
    }

    public function testChangePasswordTooShortSendsNothing(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $t = new FakeTransport();
        $m->useTransport($t);
        self::assertFalse($m->ChangePassword('court'));
        self::assertSame([], $t->requests);
        self::assertSame(['Invalid password: The password must be at least 8 characters long'], $m->errors);
        self::assertStringNotContainsString('court', implode("\n", $m->errors) . file_get_contents($this->log));
    }

    private static function userRow(string $name, string $status = 'active'): array
    {
        return ['id' => 'id-' . $name, 'username' => $name, 'tenantId' => 't1', 'status' => $status];
    }

    /** @return list<string> paths of the PUT requests */
    private static function puts(FakeTransport $t): array
    {
        return array_values(array_map(static fn ($r) => (string) parse_url($r['url'], PHP_URL_PATH),
            array_filter($t->requests, static fn ($r) => $r['method'] === 'PUT')));
    }

    public function testSuspendSetsOnlyTheTenantInactiveAndStoresNoUser(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $t = $this->okLogin()->queue(200, self::ok(['version' => '1.12.0']))
            ->queue(200, self::ok([$this->tenant42()]))->queue(200, self::ok());
        $m->useTransport($t);
        $m->setDetail('option9', '{"bucket":"b","cut":true}');
        self::assertTrue($m->Suspend());
        self::assertSame(['/api/v1/tenants/t1'], self::puts($t));
        self::assertSame(['status' => 'inactive'], end($t->requests)['body']);
        self::assertEmpty($m->detailValue('option6'));
        self::assertSame('', $m->detailValue('option9'), 'a new suspension starts a new release');
        self::assertSame(0, $t->remaining());
    }

    public function testSuspendOnAnOlderServerWritesNothing(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $t = $this->okLogin()->queue(200, self::ok(['version' => '1.11.0']));
        $m->useTransport($t);
        self::assertFalse($m->Suspend());
        self::assertSame([], self::puts($t));
        self::assertStringContainsString('MaxIOFS 1.12.0 or later is required', implode("\n", $m->errors));
    }

    public function testUnsuspendRestoresUsersStoredByAnEarlierVersion(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->setDetail('option6', 'u1,u2');
        $m->setDetail('option9', '{"bucket":"b","cut":true}');
        $t = $this->okLogin()->queue(200, self::ok([$this->tenant42()]))
            ->queue(200, self::ok([self::userRow('u1', 'inactive'), self::userRow('u2', 'inactive'), self::userRow('u3', 'inactive')]))
            ->queue(200, self::ok())->queue(200, self::ok())->queue(200, self::ok());
        $m->useTransport($t);
        self::assertTrue($m->Unsuspend());
        self::assertSame(['/api/v1/tenants/t1', '/api/v1/users/id-u1', '/api/v1/users/id-u2'], self::puts($t));
        self::assertSame('', $m->detailValue('option6'));
        self::assertSame('', $m->detailValue('option9'), 'a reactivated service forgets the release in progress');
        self::assertSame(0, $t->remaining());
    }

    public function testUnsuspendWithoutStoredUsersReactivatesOnlyTheTenant(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $t = $this->okLogin()->queue(200, self::ok([$this->tenant42()]))
            ->queue(200, self::ok([self::userRow('hb-42')]))->queue(200, self::ok());
        $m->useTransport($t);
        self::assertTrue($m->Unsuspend());
        self::assertSame(['/api/v1/tenants/t1'], self::puts($t));
        self::assertSame(0, $t->remaining());
    }

    public function testUnsuspendFailureKeepsSuspendedUsers(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->setDetail('option6', 'u1,u2');
        $m->useTransport($this->okLogin()->queue(200, self::ok([$this->tenant42()]))->queue(500, ['error' => 'x']));
        self::assertFalse($m->Unsuspend());
        self::assertSame('u1,u2', $m->detailValue('option6'));
    }

    public function testTerminateRefusalByMaxiofsShowsReportEscapedOnce(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $bucket = ['name' => '<b>x', 'tenant_id' => 't1', 'objectLock' => ['objectLockEnabled' => true,
            'rule' => ['defaultRetention' => ['mode' => 'COMPLIANCE', 'days' => 7]]]];
        $t = $this->okLogin()->queue(200, self::ok(['version' => '1.12.0']))->queue(200, self::ok([$this->tenant42()]))
            ->queue(200, self::ok())->queue(200, self::ok([$bucket]))->queue(409, ['error' => 'Tenant <b>x busy']);
        $m->useTransport($t);
        self::assertFalse($m->Terminate());
        self::assertCount(1, $m->errors);
        self::assertStringStartsWith('Deletion refused by MaxIOFS, tenant left suspended: ', $m->errors[0]);
        self::assertStringContainsString('&lt;b&gt;x', $m->errors[0]);
        self::assertStringNotContainsString('<b>', $m->errors[0]);
    }

    public function testChangePackageRecreatesMissingUserWithStoredPasswordNeverShown(): void
    {
        foreach (['ChangePackage', 'getSynchInfo'] as $action) {
            $m = $this->connected();
            $m->account_details = ['id' => '42', 'client_id' => '1201'];
            $m->setDetail('option2', 'Hb-enregistre-0123-a9!');
            $t = $this->syncQueue();
            if ($action === 'getSynchInfo') {
                $t->queue(200, self::ok([$this->tenant42()]))->queue(200, self::ok($this->tenant42()));
            }
            $m->useTransport($t);
            $m->$action();
            self::assertSame(0, $t->remaining(), $action);
            $post = array_values(array_filter($t->requests, static fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/api/v1/users')));
            self::assertSame('Hb-enregistre-0123-a9!', $post[0]['body']['password'], $action);
            $shown = implode("\n", array_merge($m->infos, $m->errors, $m->accountLogs)) . file_get_contents($this->log);
            self::assertStringNotContainsString('Hb-enregistre-0123-a9!', $shown, $action);
            self::assertContains('Customer user hb-42 missing: recreated with the stored console password', $m->infos, $action);
        }
    }

    public function testObjectLockOptionIsReadFromAccountConfigAndInvalidValueStopsChangePackage(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->account_config = ['maxiofs_objectlock' => ['value' => 'COMPLIANCE:30', 'type' => 'input']];
        self::assertSame('COMPLIANCE:30', $m->optionValues()['objectlock']);
        $m->account_config = ['maxiofs_objectlock' => ['value' => 'FOREVER', 'type' => 'input']];
        $t = new FakeTransport();
        $m->useTransport($t);
        self::assertFalse($m->ChangePackage());
        self::assertStringContainsString('Invalid configuration', implode("\n", $m->errors));
        self::assertSame([], $t->requests);
    }

    /** Queue of a synchronization on a tenant without bucket, customer user recreated. */
    private function syncQueue(string $clientId = '1201'): FakeTransport
    {
        $tenant = ['id' => 't1', 'name' => 'hb-' . $clientId . '-42', 'display_name' => 'hb-' . $clientId . '-42', 'description' => 'HostBill service 42', 'status' => 'active', 'max_storage_bytes' => 0, 'max_bandwidth_bytes_per_sec' => 0,
            'max_buckets' => 1, 'max_access_keys' => 1, 'current_storage_bytes' => 0, 'current_buckets' => 0, 'current_access_keys' => 0];
        return $this->okLogin()->queue(200, self::ok([$tenant]))->queue(200, self::ok($tenant))
            ->queue(200, self::ok([]))->queue(200, self::ok([]))   // customer user read before any write
            ->queue(200, self::ok())->queue(200, self::ok())
            ->queue(200, self::ok())   // 3 roles
            ->queue(201, self::ok())
            ->queue(200, self::ok([]));
    }

    public function testRoleOptionsAreReadFromTheProduct(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->setOption('RoleRemove', 's3:PutBucketObjectLockConfiguration, s3:PutObjectRetention');
        $m->setOption('RoleAdd', '');
        $t = $this->syncQueue();
        $m->useTransport($t);
        self::assertTrue($m->ChangePackage());
        $roles = array_values(array_filter($t->requests, static fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/iam/roles')));
        $console = array_values(array_filter($roles, static fn ($r) => str_starts_with($r['body']['name'], 'hb-console')))[0]['body'];
        self::assertMatchesRegularExpression('/^hb-console-[0-9a-f]{8}\z/', $console['name']);
        self::assertStringNotContainsString('s3:PutObjectRetention', $console['permissions']);
        self::assertStringContainsString('s3:PutBucketVersioning', $console['permissions']);
        $user = array_values(array_filter($t->requests, static fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/api/v1/users')))[0];
        self::assertSame([$console['name']], $user['body']['roles']);
    }

    public function testRefusedRoleOptionIsAnInvalidConfigurationWithoutRequest(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->setOption('RoleAdd', 'iam:CreateUser');
        $t = $this->okLogin();
        $m->useTransport($t);
        self::assertFalse($m->ChangePackage());
        self::assertSame(['Invalid configuration: Action not allowed in a role: iam:CreateUser'], $m->errors);
        self::assertCount(0, $t->requests);
    }

    public function testRoleOptionsAreModuleOptions(): void
    {
        $o = (new \ReflectionClass(\maxiofs::class))->getDefaultProperties()['options'];
        foreach (['RoleAdd', 'RoleRemove'] as $k) {
            self::assertSame('input', $o[$k]['type'], $k);
            self::assertSame('', $o[$k]['default'], $k);
        }
    }

    public function testChangePackageNeverCreatesABucketEvenWithNameAndObjectLock(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->account_config = ['maxiofs_objectlock' => ['value' => 'GOVERNANCE:1', 'type' => 'input'],
            'maxiofs_bucket_name' => ['value' => 'docs', 'type' => 'input']];
        $t = $this->syncQueue('7');
        $m->useTransport($t);
        self::assertTrue($m->ChangePackage());
        self::assertSame(0, $t->remaining());
        self::assertSame([], array_filter($t->requests, static fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/api/v1/buckets')));
    }

    public function testCreateWithEmptyBucketNameCreatesNoBucket(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->account_config = ['maxiofs_bucket_name' => ['value' => '', 'type' => 'input']];
        $tenant = ['id' => 't1', 'name' => 'hb-7-42', 'display_name' => 'hb-7-42', 'description' => 'HostBill service 42', 'status' => 'active', 'max_storage_bytes' => 0, 'max_bandwidth_bytes_per_sec' => 0,
            'max_buckets' => 1, 'max_access_keys' => 1, 'current_storage_bytes' => 0, 'current_buckets' => 0, 'current_access_keys' => 0];
        $t = $this->okLogin()->queue(200, self::ok([]))->queue(200, self::ok([]))->queue(201, self::ok($tenant))                              // tenant search, POST /tenants
            ->queue(200, self::ok())->queue(200, self::ok())
            ->queue(200, self::ok())       // 3 roles
            ->queue(200, self::ok([]))->queue(200, self::ok([]))->queue(201, self::ok())                                     // customer user
            ->queue(200, self::ok([$tenant]))->queue(200, self::ok($tenant))                                        // sync
            ->queue(200, self::ok([]));
        $m->useTransport($t);
        self::assertTrue($m->Create());
        self::assertSame(0, $t->remaining());
        self::assertSame([], array_filter($t->requests, static fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/api/v1/buckets')));
        self::assertStringEndsWith('bucket: none', $m->infos[0]);
    }

    public function testCreateKeyProfileWithEmptyBucketNameCreatesNoBucket(): void
    {
        $m = $this->keyModule();
        $m->account_config['maxiofs_bucket_name'] = ['value' => '', 'type' => 'input'];
        $t = $this->okLogin()->queue(200, self::ok([]))->queue(200, self::ok([]))->queue(201, self::ok(self::keyTenant(0)));
        for ($i = 0; $i < 3; $i++) {
            $t->queue(200, self::ok());
        }
        $t->queue(200, self::ok([]))->queue(200, self::ok([]))->queue(201, self::ok())
            ->queue(200, self::ok([self::keyTenant(0)]))->queue(200, self::ok(self::keyTenant(0)))
            ->queue(200, self::ok([]))                                                    // sync: no bucket, alert only
            ->queue(200, self::ok(['accessKeys' => []]))->queue(201, self::ok(['accessKey' => 'AK1', 'secretKey' => 'SK1']));
        $m->useTransport($t);
        self::assertTrue($m->Create());
        self::assertSame(0, $t->remaining());
        self::assertSame([], array_filter($t->requests, static fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/api/v1/buckets')));
        self::assertSame('', $m->detailValue('option8'));
    }

    public function testCreateWithInvalidBucketNameFailsBeforeAnyRequest(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->account_config = ['maxiofs_bucket_name' => ['value' => 'Pas_Valide', 'type' => 'input']];
        $m->useTransport($t = new FakeTransport());
        self::assertFalse($m->Create());
        self::assertSame([], $t->requests);
        self::assertStringContainsString('Invalid bucket name', implode("\n", $m->errors));
        self::assertStringNotContainsString('Pas_Valide', file_get_contents($this->log));
    }

    public function testChangePackageIgnoresTheBucketNameEntirely(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->account_config = ['maxiofs_objectlock' => ['value' => 'GOVERNANCE:1', 'type' => 'input'],
            'maxiofs_bucket_name' => ['value' => 'Pas_Valide', 'type' => 'input']];
        $t = $this->syncQueue('7');
        $m->useTransport($t);
        self::assertTrue($m->ChangePackage());
        self::assertSame(0, $t->remaining());
        self::assertStringNotContainsString('Pas_Valide', file_get_contents($this->log));
    }

    public function testBaseActionsOptionIsAbsent(): void
    {
        self::assertArrayNotHasKey('BaseActions', (new \ReflectionClass(\maxiofs::class))->getDefaultProperties()['options']);
    }

    public function testGetSynchInfoNeverCreatesABucket(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->account_config = ['maxiofs_objectlock' => ['value' => 'GOVERNANCE:1', 'type' => 'input'],
            'maxiofs_bucket_name' => ['value' => 'docs', 'type' => 'input']];
        $tenant = ['id' => 't1', 'name' => 'hb-7-42', 'current_storage_bytes' => 0, 'current_buckets' => 1, 'current_access_keys' => 0];
        $t = $this->syncQueue('7')->queue(200, self::ok([$tenant]))->queue(200, self::ok($tenant));
        $m->useTransport($t);
        $m->getSynchInfo();
        self::assertSame(0, $t->remaining());
        self::assertSame([], array_filter($t->requests, static fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/api/v1/buckets')));
    }

    /** @return iterable<string,array{array<string,mixed>,array<string,mixed>}> */
    public static function badClientIds(): iterable
    {
        yield 'absent' => [['id' => '42'], []];
        yield 'empty' => [['id' => '42', 'client_id' => ''], ['id' => '']];
        yield 'not numeric' => [['id' => '42', 'client_id' => 'x1'], []];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badClientIds')]
    public function testCreateRefusesMissingOrNonNumericClientIdWithoutAnyRequest(array $details, array $clientData): void
    {
        $m = $this->connected();
        $m->account_details = $details;
        $m->client_data = $clientData;
        $m->useTransport($t = new FakeTransport());
        self::assertFalse($m->Create());
        self::assertSame([], $t->requests);
        self::assertStringContainsString('Invalid configuration: ', implode("\n", $m->errors));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badClientIds')]
    public function testCreateWithBucketNameAndBadClientIdIsInvalidConfigurationWithoutRequest(array $details, array $clientData): void
    {
        foreach ([false, true] as $credentials) {
            $m = $this->connected();
            if ($credentials) {
                $m->setOption('Profile', 'credentials');
            }
            $m->account_details = $details;
            $m->client_data = $clientData;
            $m->account_config = ['maxiofs_objectlock' => ['value' => 'GOVERNANCE:1', 'type' => 'input'],
                'maxiofs_bucket_name' => ['value' => 'docs', 'type' => 'input']];
            $m->useTransport($t = new FakeTransport());
            self::assertFalse($m->Create());
            self::assertSame([], $t->requests);
            self::assertSame(['Invalid configuration: Non-numeric or missing HostBill client id'], $m->errors);
        }
    }

    public function testCreateSendsClientIdTenantNameAndConfiguredDescription(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->client_data = ['id' => '7', 'companyname' => 'Example Corp'];
        $m->setOption('TenantDescription', 'Client {client_id} - {service_id} - {company}');
        $t = $this->okLogin()->queue(200, self::ok([]))->queue(200, self::ok([]))->queue(500, ['error' => 'stop']);   // tenant search, POST /tenants
        $m->useTransport($t);
        self::assertFalse($m->Create());
        $post = array_values(array_filter($t->requests, static fn ($r) => str_ends_with($r['url'], '/api/v1/tenants') && $r['method'] === 'POST'));
        self::assertSame('hb-7-42', $post[0]['body']['name']);
        self::assertSame('Client 7 - 42 - Example Corp', $post[0]['body']['description']);
    }

    public function testTenantDescriptionOptionIsDeclaredAsInput(): void
    {
        $o = (new \ReflectionClass(\maxiofs::class))->getDefaultProperties()['options']['TenantDescription'] ?? null;
        self::assertNotNull($o);
        self::assertSame('input', $o['type']);
    }

    public function testLockDirectoryIsJournalDirectory(): void
    {
        self::assertSame(dirname($this->log), $this->module()->lockDirectory());
        self::assertSame('/home/hostbill/templates_c', $this->module('relatif.log')->lockDirectory(),
            'log path refused: default log folder');
    }

    public function testCreateNamesTenantAfterClientCompany(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->client_data = ['id' => '7', 'companyname' => ' Example Corp ', 'firstname' => 'Alice', 'lastname' => 'Martin'];
        $t = $this->okLogin()->queue(200, self::ok([]))->queue(200, self::ok([]))->queue(500, ['error' => 'stop']);  // tenant search, POST
        $m->useTransport($t);
        self::assertFalse($m->Create());
        $post = array_values(array_filter($t->requests, static fn ($r) => str_ends_with($r['url'], '/api/v1/tenants') && $r['method'] === 'POST'));
        self::assertSame('Example Corp', $post[0]['body']['displayName']);
    }

    public function testStoredUsernameDetailWinsOverHostbillUsername(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201', 'username' => 'jdoe'];
        $m->setDetail('option1', 'client7');
        $t = $this->okLogin()->queue(200, self::ok([$this->tenant42()]))
            ->queue(200, self::ok([['id' => 'client7', 'username' => 'client7', 'tenantId' => 't1']]))->queue(200, self::ok([['id' => 'client7', 'username' => 'client7', 'tenantId' => 't1']]))        // no hb-42, then client7 verified
            ->queue(200, self::ok())->queue(200, self::ok());
        $m->useTransport($t);
        self::assertTrue($m->Unsuspend());
        self::assertStringEndsWith('/api/v1/users/client7', $t->requests[5]['url']);   // after PUT /tenants/t1
        self::assertSame(0, $t->remaining());
    }

    public function testHostbillUsernameIsUsedWhenNothingStored(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201', 'username' => 'jdoe'];
        $t = $this->okLogin()->queue(200, self::ok([$this->tenant42()]))
            ->queue(200, self::ok([['id' => 'jdoe', 'username' => 'jdoe', 'tenantId' => 't1']]))->queue(200, self::ok([['id' => 'jdoe', 'username' => 'jdoe', 'tenantId' => 't1']]))        // no hb-42, then jdoe verified
            ->queue(200, self::ok())->queue(200, self::ok());
        $m->useTransport($t);
        self::assertTrue($m->Unsuspend());
        self::assertStringEndsWith('/api/v1/tenants/t1/users', $t->requests[2]['url'], 'former name looked up first');
        self::assertStringEndsWith('/api/v1/tenants/t1/users', $t->requests[3]['url']);
        self::assertStringEndsWith('/api/v1/users/jdoe', $t->requests[5]['url']);   // after PUT /tenants/t1
    }

    public function testTechnicalEmailOptionIsGone(): void
    {
        self::assertArrayNotHasKey('EmailTechnique', (new \ReflectionClass(\maxiofs::class))->getDefaultProperties()['options']);
    }

    public function testChangePackagePassesClientEmail(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->client_data = ['email' => 'ali@example.com'];
        $tenant = ['id' => 't1', 'name' => 'hb-1201-42', 'display_name' => 'hb-1201-42', 'description' => 'HostBill service 42', 'status' => 'active', 'max_storage_bytes' => 0, 'max_bandwidth_bytes_per_sec' => 0,
            'max_buckets' => 1, 'max_access_keys' => 1, 'current_storage_bytes' => 0, 'current_buckets' => 0, 'current_access_keys' => 0];
        $t = $this->okLogin()->queue(200, self::ok([$tenant]))->queue(200, self::ok($tenant))
            ->queue(200, self::ok([]))->queue(200, self::ok([]))   // customer user read before any write
            ->queue(200, self::ok())->queue(200, self::ok())
            ->queue(200, self::ok())   // 3 roles
            ->queue(201, self::ok())                   // customer user
            ->queue(200, self::ok([]));
        $m->useTransport($t);
        self::assertTrue($m->ChangePackage());
        self::assertSame(0, $t->remaining());
        $posts = array_values(array_filter($t->requests, static fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/api/v1/users')));
        self::assertCount(1, $posts);
        self::assertSame('ali@example.com', $posts[0]['body']['email']);
        self::assertStringNotContainsString('ali@example.com', file_get_contents($this->log));
    }

    // ---- key profile ----

    private const SECRET = 'S3cr3t-K3y-Never-Shown-0123456789abcd';

    private function keyModule(string $lock = 'GOVERNANCE:1'): \maxiofs
    {
        $m = $this->connected();
        $m->setOption('Profile', 'credentials');
        $m->account_details = ['id' => '42', 'client_id' => '1201', 'status' => 'Active'];
        $m->account_config = ['maxiofs_objectlock' => ['value' => $lock, 'type' => 'input'],
            'maxiofs_bucket_name' => ['value' => 'archive', 'type' => 'input']];
        return $m;
    }

    private static function keyTenant(int $buckets = 1): array
    {
        return ['id' => 't1', 'name' => 'hb-1201-42', 'display_name' => 'hb-1201-42', 'description' => 'HostBill service 42', 'status' => 'active',
            'max_storage_bytes' => 0, 'max_bandwidth_bytes_per_sec' => 0, 'max_buckets' => 1, 'max_access_keys' => 1,
            'current_storage_bytes' => 0, 'current_buckets' => $buckets, 'current_access_keys' => 0];
    }

    private static function keyBucket(): array
    {
        return ['name' => '1201-archive', 'tenant_id' => 't1',
            'objectLock' => ['objectLockEnabled' => true, 'rule' => ['defaultRetention' => ['mode' => 'GOVERNANCE', 'days' => 1]]]];
    }

    private static function keyUser(string $role = 'hb-credentials-archive'): array
    {
        return self::ok([['id' => 'hb-42', 'username' => 'hb-42', 'tenantId' => 't1', 'roles' => [$role], 'status' => 'active']]);
    }

    /** Create of a new key-profile service up to the key list (excluded): tenant, 3 roles, user, bucket 1201-archive, sync, user check. */
    private function keyCreateQueue(string $role = 'hb-credentials-archive'): FakeTransport
    {
        $t = $this->okLogin()->queue(200, self::ok([]))->queue(200, self::ok([]))->queue(200, self::ok([]))->queue(201, self::ok(self::keyTenant(0)));
        for ($i = 0; $i < 3; $i++) {
            $t->queue(200, self::ok());
        }
        return $t->queue(200, self::ok([]))->queue(200, self::ok([]))->queue(201, self::ok())     // customer user created
            ->queue(200, self::ok([]))->queue(201, self::ok())                            // bucket 1201-archive created
            ->queue(200, self::ok([self::keyTenant()]))->queue(200, self::ok(self::keyTenant()))
            ->queue(200, self::ok([self::keyBucket()]));                                  // sync; the user is known for ensureKey
    }

    /** Replay of Create on a key-profile service that has its tenant, user and bucket, up to the key list (excluded). */
    private function keyReplayQueue(bool $console = true): FakeTransport
    {
        $t = $this->okLogin()->queue(200, self::ok([self::keyTenant()]))->queue(200, self::ok(self::keyTenant()))
            ->queue(200, self::ok([self::keyBucket()]));
        for ($i = 0; $i < 3; $i++) {
            $t->queue(200, self::ok());
        }
        $t->queue(200, self::keyUser())
            ->queue(200, self::ok([self::keyTenant()]))->queue(200, self::ok(self::keyTenant()))
            ->queue(200, self::keyUser())->queue(200, self::ok([self::keyBucket()]));      // sync
        if ($console) {
            // Existing user, verified by the provisioning: the console password is aligned with option2.
            return $t->queue(200, self::ok());
        }
        return $t;
    }

    private static function createdKey(string $id = 'AK2'): array
    {
        return self::ok(['id' => $id, 'accessKey' => $id, 'secretKey' => self::SECRET, 'status' => 'active']);
    }

    /** Everything the module showed or logged: addInfo, addError, accountLog and the file log. */
    private function shown(\maxiofs $m): string
    {
        return implode("\n", array_merge($m->infos, $m->errors, $m->accountLogs)) . (is_file($this->log) ? file_get_contents($this->log) : '');
    }

    /** @return list<string> "METHOD /path" of the writes on access keys */
    private static function keyWrites(FakeTransport $t): array
    {
        $out = [];
        foreach ($t->requests as $r) {
            if ($r['method'] !== 'GET' && str_contains($r['url'], '/access-keys')) {
                $out[] = $r['method'] . ' ' . substr((string) parse_url($r['url'], PHP_URL_PATH), strlen('/api/v1'));
            }
        }
        return $out;
    }

    public function testProfileAndSuffixOptionsAreProductOptions(): void
    {
        $o = (new \ReflectionClass(\maxiofs::class))->getDefaultProperties()['options'];
        self::assertSame(['value' => 'console', 'type' => 'select', 'default' => ['console', 'credentials'],
            'description' => 'console = web console access; credentials = one S3 key kept by the module, no console'], $o['Profile']);
        self::assertSame(['value' => '', 'type' => 'input', 'default' => '',
            'description' => 'Suffix of the tenant display name (e.g. S3 Storage)'], $o['NameSuffix']);
    }

    public function testOptionValuesCarryTheProductProfile(): void
    {
        $m = $this->module();
        $m->account_config = [];
        $m->setOption('Profile', 'credentials');
        self::assertSame('credentials', $m->optionValues()['profile']);
    }

    public function testCreateKeyProfileStoresKeyAndBucketAndNeverShowsSecretNorPassword(): void
    {
        $m = $this->keyModule();
        $t = $this->keyCreateQueue()->queue(200, self::ok([]))->queue(201, self::createdKey());
        $m->useTransport($t);
        self::assertTrue($m->Create());
        self::assertSame(0, $t->remaining());
        self::assertSame('AK2', $m->detailValue('option5'));
        self::assertSame(self::SECRET, $m->detailValue('option7'));
        self::assertSame('1201-archive', $m->detailValue('option8'));
        self::assertSame('hb-42', $m->detailValue('option1'));
        self::assertSame('t1', $m->detailValue('option4'));
        $users = array_values(array_filter($t->requests, static fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/api/v1/users')));
        $password = $users[0]['body']['password'];
        self::assertSame($password, $m->detailValue('option2'), 'credentials + retention: console password kept like the console profile');
        self::assertMatchesRegularExpression('/^Hb-[0-9a-f]{32}a9!$/', $password);
        self::assertSame(['hb-credentials-archive'], $users[0]['body']['roles']);
        $shown = $this->shown($m);
        self::assertStringNotContainsString(self::SECRET, $shown);
        self::assertStringNotContainsString($password, $shown);
        self::assertSame(['MaxIOFS service (credentials profile): username: hb-42; bucket: 1201-archive; Access Key: AK2'], $m->infos);
        self::assertStringContainsString('MaxIOFS service creation: succeeded', implode("\n", $m->accountLogs));
    }

    public function testCreateAppProfileStoresNoConsolePassword(): void
    {
        $m = $this->keyModule('APP');
        $t = $this->keyCreateQueue('hb-credentials-app')->queue(200, self::ok([]))->queue(201, self::createdKey());
        $m->useTransport($t);
        self::assertTrue($m->Create());
        self::assertEmpty($m->detailValue('option2'), 'APP has no console: no password kept');
        $users = array_values(array_filter($t->requests, static fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/api/v1/users')));
        self::assertSame(['hb-credentials-app'], $users[0]['body']['roles']);
        self::assertStringNotContainsString($users[0]['body']['password'], $this->shown($m));
    }

    public function testCreateKeyProfileWithRetentionReusesStoredConsolePassword(): void
    {
        $m = $this->keyModule();
        $m->setDetail('option2', 'Hb-deja-choisi-a9!');
        $t = $this->keyCreateQueue()->queue(200, self::ok([]))->queue(201, self::createdKey());
        $m->useTransport($t);
        self::assertTrue($m->Create());
        $users = array_values(array_filter($t->requests, static fn ($r) => $r['method'] === 'POST' && str_ends_with($r['url'], '/api/v1/users')));
        self::assertSame('Hb-deja-choisi-a9!', $users[0]['body']['password']);
        self::assertSame('Hb-deja-choisi-a9!', $m->detailValue('option2'));
        self::assertStringNotContainsString('Hb-deja-choisi-a9!', $this->shown($m));
    }

    public function testCreateKeyProfileReplayKeepsStoredValidKeyAndDetails(): void
    {
        $m = $this->keyModule();
        $m->setDetail('option5', 'AK1');
        $m->setDetail('option7', self::SECRET);
        $m->setDetail('option8', '1201-archive');
        $t = $this->keyReplayQueue()->queue(200, self::ok([['id' => 'AK1', 'status' => 'active']]));
        $m->useTransport($t);
        self::assertTrue($m->Create());
        self::assertSame(0, $t->remaining());
        self::assertSame([], self::keyWrites($t), 'key kept: neither deleted nor created');
        self::assertSame('AK1', $m->detailValue('option5'));
        self::assertSame(self::SECRET, $m->detailValue('option7'));
        self::assertSame('1201-archive', $m->detailValue('option8'));
        self::assertStringNotContainsString(self::SECRET, $this->shown($m));
    }

    public function testCreateKeyProfileReplayWithoutStoredSecretReplacesTheKey(): void
    {
        $m = $this->keyModule();
        $m->setDetail('option5', 'AK1');
        $t = $this->keyReplayQueue()->queue(200, self::ok([['id' => 'AK1', 'status' => 'active']]))
            ->queue(204, '')->queue(201, self::createdKey());
        $m->useTransport($t);
        self::assertTrue($m->Create());
        self::assertSame(['DELETE /users/hb-42/access-keys/AK1', 'POST /users/hb-42/access-keys'], self::keyWrites($t));
        self::assertSame('AK2', $m->detailValue('option5'));
        self::assertSame(self::SECRET, $m->detailValue('option7'));
        self::assertStringNotContainsString(self::SECRET, $this->shown($m));
    }

    public function testCreateKeyProfileWritesNoDetailWhenKeyFails(): void
    {
        $m = $this->keyModule();
        $t = $this->keyCreateQueue()->queue(200, self::ok([]))->queue(201, self::ok(['id' => 'AK2', 'accessKey' => 'AK2']));
        $m->useTransport($t);
        self::assertFalse($m->Create());
        foreach (['option1', 'option4', 'option5', 'option7', 'option8'] as $k) {
            self::assertEmpty($m->detailValue($k), $k);
        }
        // Console password kept as soon as it is generated, like the console profile (a retry reuses it).
        self::assertNotEmpty($m->detailValue('option2'));
        self::assertStringContainsString('regenerate the key', implode("\n", $m->errors));
    }

    public function testCreateKeyProfileErrorEchoingTheStoredSecretNeverShowsIt(): void
    {
        $m = $this->keyModule();
        $m->setDetail('option5', 'AK1');
        $m->setDetail('option7', self::SECRET);
        $t = $this->keyReplayQueue()->queue(403, ['error' => 'denied for ' . self::SECRET]);
        $m->useTransport($t);
        self::assertFalse($m->Create());
        $shown = $this->shown($m);
        self::assertStringContainsString('denied', $shown);
        self::assertStringNotContainsString(self::SECRET, $shown);
    }

    public function testCreateKeyProfileReplayMaxiofsErrorLeavesOption5AndOption7Unchanged(): void
    {
        $m = $this->keyModule();
        $m->setDetail('option5', 'AK1');
        $m->setDetail('option7', self::SECRET);
        $t = $this->keyReplayQueue()->queue(500, ['error' => 'boom']);
        $m->useTransport($t);
        self::assertFalse($m->Create());
        self::assertSame('AK1', $m->detailValue('option5'));
        self::assertSame(self::SECRET, $m->detailValue('option7'));
        self::assertSame([], self::keyWrites($t));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidBandwidthValues')]
    public function testInvalidBandwidthIsRefusedBeforeAnyRequest(string $value): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $m->account_config = ['maxiofs_bandwidth' => ['value' => $value, 'type' => 'input']];
        $t = new FakeTransport();
        $m->useTransport($t);
        self::assertFalse($m->Create());
        self::assertStringStartsWith('Invalid configuration: ', implode("\n", $m->errors));
        self::assertSame([], $t->requests);
    }

    public static function invalidBandwidthValues(): array
    {
        return [['-1'], ['abc']];
    }

    public function testChangePasswordWithInvalidProfileReportsConfigurationNotPassword(): void
    {
        $m = $this->connected();
        $m->setOption('Profile', 'autre');
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $t = new FakeTransport();
        $m->useTransport($t);
        self::assertFalse($m->ChangePassword('New-Password-123!'));
        self::assertSame(['Invalid configuration: Profile must be console or credentials'], $m->errors);
        self::assertSame([], $t->requests);
    }

    public function testRegenerateKeyUpdatesDetailsAndNeverShowsSecret(): void
    {
        $m = $this->keyModule();
        $m->setDetail('option5', 'AK1');
        $m->setDetail('option7', 'Old-S3cr3t-0123456789abcdef0123456789');
        $t = $this->okLogin()->queue(200, self::ok([self::keyTenant()]))->queue(200, self::keyUser())
            ->queue(200, self::ok([['id' => 'AK1']]))->queue(204, '')->queue(201, self::createdKey());
        $m->useTransport($t);
        self::assertTrue($m->adminRegenerateKey());
        self::assertSame(0, $t->remaining());
        self::assertSame(['DELETE /users/hb-42/access-keys/AK1', 'POST /users/hb-42/access-keys'], self::keyWrites($t));
        self::assertSame('AK2', $m->detailValue('option5'));
        self::assertSame(self::SECRET, $m->detailValue('option7'));
        self::assertSame(['Key regenerated: update the application configuration of the customer'], $m->infos);
        $shown = $this->shown($m);
        self::assertStringNotContainsString(self::SECRET, $shown);
        self::assertStringNotContainsString('Old-S3cr3t', $shown);
        self::assertStringContainsString("MaxIOFS access key regeneration: succeeded", implode("\n", $m->accountLogs));
    }

    public function testRegenerateKeyIsRefusedOnConsoleService(): void
    {
        $m = $this->connected();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        $t = new FakeTransport();
        $m->useTransport($t);
        self::assertFalse($m->adminRegenerateKey());
        self::assertSame(['Not applicable to this service'], $m->errors);
        self::assertSame([], $t->requests);
    }

    public function testRevokeKeysIsRefusedOnKeyService(): void
    {
        $m = $this->keyModule();
        $m->setDetail('option5', 'AK1');
        $t = new FakeTransport();
        $m->useTransport($t);
        self::assertFalse($m->adminRevokeKeys());
        self::assertSame(['Use Regenerate key'], $m->errors);
        self::assertSame([], $t->requests);
        self::assertSame('AK1', $m->detailValue('option5'));
    }

    public function testChangePasswordIsAcceptedOnKeyServiceWithRetention(): void
    {
        $m = $this->keyModule('COMPLIANCE:30');
        $t = $this->okLogin()->queue(200, self::ok([self::keyTenant()]))->queue(200, self::ok([['id' => 'hb-42', 'username' => 'hb-42', 'tenantId' => 't1']]))
            ->queue(200, self::ok());
        $m->useTransport($t);
        self::assertTrue($m->ChangePassword('New-Password-123!'));
        $last = end($t->requests);
        self::assertSame(['PUT', ['newPassword' => 'New-Password-123!']], [$last['method'], $last['body']]);
        self::assertSame('New-Password-123!', $m->detailValue('option2'));
        self::assertStringNotContainsString('New-Password-123!', $this->shown($m));
    }

    public function testConsoleAvailabilityFollowsTheProfileAndRetention(): void
    {
        self::assertTrue($this->keyModule('GOVERNANCE:1')->hasConsole());
        self::assertTrue($this->keyModule('7')->hasConsole());
        self::assertFalse($this->keyModule('APP')->hasConsole());
        $m = $this->connected();
        self::assertTrue($m->hasConsole());
    }

    public function testChangePasswordIsRefusedOnKeyServiceWithoutAnyRequest(): void
    {
        $m = $this->keyModule('APP');
        $t = new FakeTransport();
        $m->useTransport($t);
        self::assertFalse($m->ChangePassword('New-Password-123!'));
        self::assertSame(['Not applicable to this service (no console)'], $m->errors);
        self::assertSame([], $t->requests);
        self::assertEmpty($m->detailValue('option2'));
        self::assertStringNotContainsString('New-Password-123!', $this->shown($m));
    }

    public function testInvalidProfileStopsCreateBeforeAnyRequest(): void
    {
        $m = $this->connected();
        $m->setOption('Profile', 'autre');
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $t = new FakeTransport();
        $m->useTransport($t);
        self::assertFalse($m->Create());
        self::assertSame(['Invalid configuration: Profile must be console or credentials'], $m->errors);
        self::assertSame([], $t->requests);
    }

    public function testSuffixOptionNamesTenantCompanyDashSuffix(): void
    {
        $m = $this->connected();
        $m->setOption('NameSuffix', 'S3 Storage');
        $m->account_details = ['id' => '42', 'client_id' => '7'];
        $m->client_data = ['id' => '7', 'companyname' => 'Acme'];
        $t = $this->okLogin()->queue(200, self::ok([]))->queue(200, self::ok([]))->queue(500, ['error' => 'stop']);
        $m->useTransport($t);
        self::assertFalse($m->Create());
        $post = array_values(array_filter($t->requests, static fn ($r) => str_ends_with($r['url'], '/api/v1/tenants') && $r['method'] === 'POST'));
        self::assertSame('Acme - S3 Storage', $post[0]['body']['displayName']);
    }

    public function testKeyAccessS3UrlIsField2OnlyIfHttp(): void
    {
        $m = $this->keyModule();
        $m->account_details['status'] = 'Suspended';
        $m->connect(['host' => 'https://c.example', 'username' => 'svc', 'password' => 'p', 'field2' => ' https://s3.eu-west-1.example.com ']);
        self::assertSame('https://s3.eu-west-1.example.com', $m->keyAccess()['s3Url']);
        foreach (['javascript:x', 'ftp://s3.example', '', 's3.example'] as $bad) {
            $m->connect(['host' => 'https://c.example', 'username' => 'svc', 'password' => 'p', 'field2' => $bad]);
            self::assertSame('', $m->keyAccess()['s3Url'], $bad);
        }
    }

    public function testKeyAccessInactiveGivesNoSecretAndSendsNoRequest(): void
    {
        $m = $this->keyModule();
        $m->setDetail('option5', 'AK1');
        $m->setDetail('option7', self::SECRET);
        $m->setDetail('option8', '1201-archive');
        $t = new FakeTransport();
        $m->useTransport($t);
        foreach (['Suspended', 'Terminated', 'Pending', ''] as $status) {
            $m->account_details['status'] = $status;
            $a = $m->keyAccess();
            self::assertFalse($a['active'], $status);
            self::assertArrayNotHasKey('secretKey', $a);
            self::assertStringNotContainsString(self::SECRET, json_encode($a));
        }
        self::assertSame([], $t->requests);
    }

    // ---- final fix pass 2.1.0: key repaired, secrets cleared, profile change, service id ----

    /** Synchronization of the key-profile service without differences: tenant, user (read first), 3 roles, buckets. */
    private function keySyncQueue(): FakeTransport
    {
        $t = $this->okLogin()->queue(200, self::ok([self::keyTenant()]))->queue(200, self::ok(self::keyTenant()))
            ->queue(200, self::keyUser());
        for ($i = 0; $i < 3; $i++) {
            $t->queue(200, self::ok());
        }
        return $t->queue(200, self::ok([self::keyBucket()]));   // the user verified by the sync needs no other read
    }

    public function testSyncKeyProfileMissingKeyAlertsAndWritesNothing(): void
    {
        foreach (['ChangePackage', 'getSynchInfo'] as $action) {
            foreach (['AK1', ''] as $stored) {
                if ($stored === '' && $action === 'getSynchInfo') {
                    continue;
                }
                $m = $this->keyModule();
                $m->setDetail('option5', $stored);
                $m->setDetail('option7', self::SECRET);
                $t = $this->keySyncQueue();
                if ($stored !== '') {
                    $t->queue(200, self::ok([['id' => 'AK9']]));   // key list: no check at all when nothing is stored
                }
                if ($action === 'getSynchInfo') {
                    $t->queue(200, self::ok([self::keyTenant()]))->queue(200, self::ok(self::keyTenant()));   // usage
                }
                $m->useTransport($t);
                $m->$action();
                self::assertSame(0, $t->remaining(), $action);
                self::assertSame([], self::keyWrites($t), $action);
                self::assertSame($stored, $m->detailValue('option5'), $action);
                self::assertSame(self::SECRET, $m->detailValue('option7'), $action);
                self::assertContains('S3 access key missing: use Regenerate key', $m->infos, $action);
                self::assertStringNotContainsString(self::SECRET, $this->shown($m), $action);
            }
        }
    }

    public function testChangePackageKeyProfileKeepsValidStoredKey(): void
    {
        $m = $this->keyModule();
        $m->setDetail('option5', 'AK1');
        $m->setDetail('option7', self::SECRET);
        $t = $this->keySyncQueue()->queue(200, self::ok([['id' => 'AK1'], ['id' => 'AK9']]));
        $m->useTransport($t);
        self::assertTrue($m->ChangePackage());
        self::assertSame(0, $t->remaining());
        self::assertSame([], self::keyWrites($t));
        self::assertSame('AK1', $m->detailValue('option5'));
        self::assertSame(self::SECRET, $m->detailValue('option7'));
        self::assertSame([], $m->infos);
    }

    public function testChangePackageRefusesProfileChangeWithoutAnyWrite(): void
    {
        $m = $this->keyModule();
        $t = $this->okLogin()->queue(200, self::ok([self::keyTenant()]))->queue(200, self::ok(self::keyTenant()))
            ->queue(200, self::ok([['id' => 'hb-42', 'username' => 'hb-42', 'tenantId' => 't1', 'roles' => ['hb-console'], 'status' => 'active']]));
        $m->useTransport($t);
        self::assertFalse($m->ChangePackage());
        self::assertSame(['Invalid configuration: Changing between the console and credentials profiles is not supported: a profile change is a new service'],
            $m->errors);
        self::assertSame(0, $t->remaining());
        foreach ($t->requests as $r) {
            self::assertTrue($r['method'] === 'GET' || str_ends_with($r['url'], '/auth/login'), $r['method'] . ' ' . $r['url']);
        }
    }

    public function testRegenerateKeyFailureAfterDeletionClearsStoredKey(): void
    {
        $m = $this->keyModule();
        $m->setDetail('option5', 'AK1');
        $m->setDetail('option7', self::SECRET);
        $t = $this->okLogin()->queue(200, self::ok([self::keyTenant()]))->queue(200, self::keyUser())
            ->queue(200, self::ok([['id' => 'AK1']]))->queue(204, '')->queue(500, ['error' => 'boom']);
        $m->useTransport($t);
        self::assertFalse($m->adminRegenerateKey());
        self::assertSame(['DELETE /users/hb-42/access-keys/AK1', 'POST /users/hb-42/access-keys'], self::keyWrites($t));
        self::assertEmpty($m->detailValue('option5'), 'key deleted in MaxIOFS');
        self::assertEmpty($m->detailValue('option7'));
        self::assertStringNotContainsString(self::SECRET, $this->shown($m));
    }

    public function testTerminateSuccessClearsStoredSecrets(): void
    {
        $m = $this->keyModule();
        $m->setDetail('option2', 'Hb-enregistre-0123-a9!');
        $m->setDetail('option5', 'AK1');
        $m->setDetail('option7', self::SECRET);
        $m->setDetail('option8', '1201-archive');
        $t = $this->okLogin()->queue(200, self::ok(['version' => '1.12.0']))->queue(200, self::ok([$this->tenant42()]))
            ->queue(200, self::ok())->queue(200, self::ok([]))->queue(200, self::ok());          // PUT tenant, buckets, DELETE
        $m->useTransport($t);
        self::assertTrue($m->Terminate());
        self::assertSame(0, $t->remaining());
        foreach (['option2', 'option5', 'option7'] as $k) {
            self::assertSame('', $m->detailValue($k), $k);
        }
        self::assertSame('1201-archive', $m->detailValue('option8'));
    }

    public function testTerminateRefusedKeepsStoredSecrets(): void
    {
        $m = $this->keyModule();
        $m->setDetail('option5', 'AK1');
        $m->setDetail('option7', self::SECRET);
        $bucket = ['name' => 'archives', 'tenant_id' => 't1', 'objectLock' => ['objectLockEnabled' => true,
            'rule' => ['defaultRetention' => ['mode' => 'COMPLIANCE', 'days' => 7]]]];
        $t = $this->okLogin()->queue(200, self::ok(['version' => '1.12.0']))->queue(200, self::ok([$this->tenant42()]))
            ->queue(200, self::ok())->queue(200, self::ok([$bucket]))->queue(409, ['error' => 'Tenant <b>x busy']);
        $m->useTransport($t);
        self::assertFalse($m->Terminate());
        self::assertSame('AK1', $m->detailValue('option5'));
        self::assertSame(self::SECRET, $m->detailValue('option7'));
    }

    public function testServiceIdIsTheHostbillAccountId(): void
    {
        $m = $this->module();
        $m->account_details = ['id' => '42', 'client_id' => '1201'];
        self::assertSame('42', $m->serviceId());
        $m->account_details = [];
        self::assertSame('', $m->serviceId());
    }

    /** Adapter whose release run returns $result (the algorithm is covered by LegalHoldReleaseTest). */
    private function releaseModule(array $result, string $status = 'Suspended', string $s3 = 'https://s3.example'): \maxiofs
    {
        $m = new class($this->log, $result) extends \maxiofs {
            public ?array $seenState = null;
            public int $runs = 0;
            public function __construct(string $path, private array $result)
            {
                $this->options['LogFile']['value'] = $path;
            }
            public function detailValue(string $k) { return $this->details[$k]['value'] ?? null; }
            public function setDetail(string $k, $v): void { $this->details[$k]['value'] = $v; }
            protected function releaseRun(?array $state): array
            {
                $this->runs++;
                $this->seenState = $state;
                return $this->result;
            }
        };
        $m->connect(['host' => 'https://c.example', 'username' => 'svc', 'password' => 'TOP-SECRET', 'field2' => $s3]);
        $m->account_details = ['id' => '42', 'client_id' => '1201', 'status' => $status];
        return $m;
    }

    private static function released(bool $done, int $released, int $checked, bool $cut, int $compliance = 0, ?string $until = null): array
    {
        return ['state' => $done ? null : ['bucket' => 'b', 'keyMarker' => 'k', 'versionIdMarker' => 'v', 'cut' => $cut],
            'cut' => $cut, 'released' => $released, 'checked' => $checked, 'done' => $done,
            'compliance' => ['count' => $compliance, 'until' => $until]];
    }

    public function testReleaseIsAnAdminCommand(): void
    {
        $r = new \ReflectionProperty(\maxiofs::class, 'commands');
        self::assertSame('Release legal holds', $r->getValue($this->module())['adminReleaseLegalHolds']);
    }

    public function testReleaseRefusedWhenNotSuspended(): void
    {
        $m = $this->releaseModule(self::released(true, 0, 0, false), 'Active');
        self::assertFalse($m->adminReleaseLegalHolds());
        self::assertSame(['Suspend the service first'], $m->errors);
        self::assertSame(0, $m->runs);
    }

    public function testReleaseRefusedWithoutS3Url(): void
    {
        $m = $this->releaseModule(self::released(true, 0, 0, false), 'Suspended', '');
        self::assertFalse($m->adminReleaseLegalHolds());
        self::assertSame(['Set the public S3 URL of the server (Settings, Apps) first'], $m->errors);
        self::assertSame(0, $m->runs);
    }

    public function testReleaseStoresStateAndReportsProgress(): void
    {
        $m = $this->releaseModule(self::released(false, 3, 3500, true));
        $m->setDetail('option9', json_encode(['bucket' => 'a']));
        self::assertTrue($m->adminReleaseLegalHolds());
        self::assertSame(['bucket' => 'a'], $m->seenState);
        self::assertSame(['bucket' => 'b', 'keyMarker' => 'k', 'versionIdMarker' => 'v', 'cut' => true],
            json_decode((string) $m->detailValue('option9'), true));
        self::assertSame(['3 legal holds released, 3500 object versions checked so far: run Release legal holds again'], $m->infos);
    }

    public function testReleaseDoneClearsStateAndReportsTerminate(): void
    {
        $m = $this->releaseModule(self::released(true, 0, 12, false));
        $m->setDetail('option9', json_encode(['bucket' => 'a']));
        self::assertTrue($m->adminReleaseLegalHolds());
        self::assertSame('', $m->detailValue('option9'));
        self::assertSame(['No legal hold found: run Terminate'], $m->infos);

        $m2 = $this->releaseModule(self::released(true, 5, 12, true, 4, '2031-03-14T00:00:00Z'));
        self::assertTrue($m2->adminReleaseLegalHolds());
        self::assertSame(['5 legal holds released: run Terminate. 4 object versions stay under COMPLIANCE retention until '
            . '2031-03-14: Terminate is refused until then.'], $m2->infos);
    }

    public function testSecretsClearedOnlyAfterCut(): void
    {
        foreach ([true, false] as $cut) {
            $m = $this->releaseModule(self::released(true, $cut ? 1 : 0, 1, $cut));
            foreach (['option2' => 'pw', 'option5' => 'AK', 'option7' => 'SK'] as $k => $v) {
                $m->setDetail($k, $v);
            }
            self::assertTrue($m->adminReleaseLegalHolds());
            foreach (['option2' => 'pw', 'option5' => 'AK', 'option7' => 'SK'] as $k => $v) {
                self::assertSame($cut ? '' : $v, $m->detailValue($k), "$k cut=" . var_export($cut, true));
            }
        }
    }
}
