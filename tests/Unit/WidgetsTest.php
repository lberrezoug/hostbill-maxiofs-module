<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTransport;

require_once __DIR__ . '/../Support/HostingModuleStub.php';
require_once __DIR__ . '/../../includes/modules/Hosting/maxiofs/class.maxiofs.php';
foreach (['mxs_access', 'mxs_credentials', 'mxs_dashboard'] as $w) {
    require_once __DIR__ . '/../../includes/modules/Hosting/maxiofs/widgets/' . $w . '/widget.' . $w . '.php';
}

/** Three client widgets: Console Access, S3 Credentials, Dashboard. */
final class WidgetsTest extends TestCase
{
    private const DIR = __DIR__ . '/../../includes/modules/Hosting/maxiofs/widgets';
    private const PASSWORD = 'Hb-0123456789abcdef0123456789abcdefa9!';
    private const SECRET = 'S3cr3t-K3y-Never-Shown-0123456789abcd';
    private const KEYS = ['mxs_console_access', 'mxs_console_url', 'mxs_username', 'mxs_password', 'mxs_show_password',
        'mxs_open_console', 'mxs_s3_credentials', 'mxs_s3_endpoint', 'mxs_bucket', 'mxs_access_key_id',
        'mxs_secret_access_key', 'mxs_show_secret', 'mxs_credentials_missing', 'mxs_dashboard', 'mxs_total_buckets',
        'mxs_storage_used', 'mxs_unlimited', 'mxs_suspended', 'mxs_not_available', 'mxs_unavailable', 'mxs_password_not_set'];

    private string $log;
    private FakeTransport $t;

    protected function setUp(): void
    {
        $this->log = sys_get_temp_dir() . '/maxiofs-widget-' . bin2hex(random_bytes(4)) . '.log';
        $this->t = new FakeTransport();
        $_GET = [];
    }

    protected function tearDown(): void
    {
        if (is_file($this->log)) {
            unlink($this->log);
        }
    }

    private function module(string $profile = 'console', string $status = 'Active', string $unit = '1000000000'): \maxiofs
    {
        $m = new class($this->log, $profile, $unit) extends \maxiofs {
            public function __construct(string $path, string $profile, string $unit)
            {
                $this->options['LogFile']['value'] = $path;
                $this->options['Profile']['value'] = $profile;
                $this->options['Unit']['value'] = $unit;
                $this->details['option1']['value'] = 'lotfi';
                $this->details['option2']['value'] = 'Hb-0123456789abcdef0123456789abcdefa9!';
                $this->details['option5']['value'] = 'AK1';
                $this->details['option7']['value'] = 'S3cr3t-K3y-Never-Shown-0123456789abcd';
                $this->details['option8']['value'] = '7-archive';
            }

            public function setMissing(string $detail): void
            {
                $this->details[$detail]['value'] = '';
            }
        };
        $m->connect(['host' => 'https://api.example', 'username' => 'svc', 'password' => 'TOP-SECRET',
            'field1' => 'https://s3-console.example.com', 'field2' => 'https://s3.eu-west-1.example.com']);
        $m->account_details = ['id' => '42', 'client_id' => '7', 'status' => $status];
        $m->useTransport($this->t);
        return $m;
    }

    private static function visit(string $widget, \maxiofs $m)
    {
        $class = 'widget_' . $widget;
        return (new $class())->clientFunction($m);
    }

    private function queueTenant(array $extra): void
    {
        $row = ['id' => 't1', 'name' => 'hb-7-42'] + $extra;
        $this->t->queue(200, ['access_token' => 'A', 'expires_in' => 900])
            ->queue(200, ['success' => true, 'data' => [$row]])->queue(200, ['success' => true, 'data' => $row]);
    }

    private static function tpl(string $w): string
    {
        return file_get_contents(self::DIR . '/' . $w . '/' . $w . '.tpl');
    }

    // ---- declarations ----

    public function testDeclaresNamesDescriptionsAndFiles(): void
    {
        $names = ['mxs_access' => 'Console Access', 'mxs_credentials' => 'S3 Credentials', 'mxs_dashboard' => 'Dashboard'];
        foreach ($names as $w => $name) {
            $d = (new \ReflectionClass('widget_' . $w))->getDefaultProperties();
            self::assertSame($name, $d['widgetfullname']);
            self::assertNotSame('', $d['description']);
            self::assertStringEndsWith("widgets/$w/small.png", $d['config']['smallimg']);
            self::assertStringEndsWith("widgets/$w/big.png", $d['config']['bigimg']);
            foreach (['small.png', 'big.png', "$w.tpl", "widget.$w.php"] as $f) {
                self::assertFileExists(self::DIR . "/$w/$f");
            }
        }
        self::assertDirectoryDoesNotExist(self::DIR . '/maxiofs');
        self::assertFileDoesNotExist(self::DIR . '/mxs_access/maxiofs_key.tpl');
        self::assertFileDoesNotExist(self::DIR . '/mxs_access/maxiofs.tpl');
    }

    public function testNoWidgetFileMentionsTheProductName(): void
    {
        foreach (glob(self::DIR . '/*/*.{php,tpl}', GLOB_BRACE) as $f) {
            // The module folder name in the icon paths is the only allowed occurrence.
            self::assertStringNotContainsStringIgnoringCase('maxiofs', str_replace('Hosting/maxiofs/', '', file_get_contents($f)), $f);
        }
    }

    // ---- console access ----

    public function testConsoleActiveShowsUrlUsernameAndPasswordWithoutRequest(): void
    {
        self::assertSame(['mxs_access.tpl', ['uid' => '42', 'state' => 'ok', 'consoleUrl' => 'https://s3-console.example.com',
            'username' => 'lotfi', 'passwordSet' => true, 'password' => self::PASSWORD]], self::visit('mxs_access', $this->module()));
        self::assertSame([], $this->t->requests);
    }

    public function testConsoleOnCredentialsServiceIsNotAvailable(): void
    {
        self::assertSame(['mxs_access.tpl', ['uid' => '42', 'state' => 'other']], self::visit('mxs_access', $this->module('credentials')));
        self::assertSame([], $this->t->requests);
    }

    public function testInactiveServiceGivesNoSecretInAnyWidget(): void
    {
        foreach (['Suspended', 'Terminated', 'Pending', ''] as $status) {
            foreach (['mxs_access' => 'console', 'mxs_credentials' => 'credentials', 'mxs_dashboard' => 'console'] as $w => $profile) {
                [$tpl, $v] = self::visit($w, $this->module($profile, $status));
                self::assertSame("$w.tpl", $tpl);
                self::assertSame(['uid' => '42', 'state' => 'inactive'], $v, "$w $status");
            }
        }
        self::assertSame([], $this->t->requests);
    }

    public function testConsoleTemplate(): void
    {
        $tpl = self::tpl('mxs_access');
        self::assertStringContainsString('<div class="widget widget-append">', $tpl);
        self::assertStringContainsString('class="wbox_header"', $tpl);
        self::assertStringContainsString('class="checker table table-striped"', $tpl);
        self::assertStringContainsString('<td width="260" align="right">', $tpl);
        self::assertMatchesRegularExpression('/<a [^>]*href="\{\$consoleUrl\|escape\}"[^>]*target="_blank"[^>]*rel="noopener"/', $tpl);
        self::assertMatchesRegularExpression('/<a [^>]*class="btn btn-primary btn-flat-primary"/', $tpl);
        self::assertStringContainsString('Access the console', $tpl);
        self::assertStringContainsString('click here to show password', $tpl);
        self::assertStringContainsString('class="fs11"', $tpl);
        self::assertStringContainsString('{$password|escape}', $tpl);
    }

    // ---- S3 credentials ----

    public function testCredentialsActiveShowsEndpointBucketAndKeysWithoutRequest(): void
    {
        self::assertSame(['mxs_credentials.tpl', ['uid' => '42', 'state' => 'ok', 's3Url' => 'https://s3.eu-west-1.example.com',
            'bucket' => '7-archive', 'accessKey' => 'AK1', 'secretKey' => self::SECRET]], self::visit('mxs_credentials', $this->module('credentials')));
        self::assertSame([], $this->t->requests);
    }

    public function testCredentialsOnConsoleServiceIsNotAvailable(): void
    {
        self::assertSame(['mxs_credentials.tpl', ['uid' => '42', 'state' => 'other']], self::visit('mxs_credentials', $this->module('console')));
    }

    public function testMissingKeyShowsMessageAndNoSecret(): void
    {
        foreach (['option5' => 'AK1', 'option7' => self::SECRET] as $missing => $kept) {
            $m = $this->module('credentials');
            $m->setMissing($missing);
            [, $v] = self::visit('mxs_credentials', $m);
            self::assertSame('missing', $v['state'], $missing);
            self::assertArrayNotHasKey('secretKey', $v);
            self::assertArrayNotHasKey('accessKey', $v);
            self::assertStringNotContainsString($kept, json_encode($v));
            self::assertSame('7-archive', $v['bucket']);
        }
    }

    public function testCredentialsTemplate(): void
    {
        $tpl = self::tpl('mxs_credentials');
        self::assertStringContainsString('click here to show secret', $tpl);
        self::assertStringContainsString('class="fs11"', $tpl);
        self::assertStringContainsString('Credentials not available, please contact support', $tpl);
        foreach (['s3Url', 'bucket', 'accessKey', 'secretKey'] as $var) {
            self::assertStringContainsString('{$' . $var . '|escape}', $tpl, $var);
        }
        self::assertStringContainsString('<td width="260" align="right">', $tpl);
    }

    // ---- dashboard ----

    public function testDashboardReadsTenantAndFormatsInProductUnit(): void
    {
        $this->queueTenant(['current_buckets' => 3, 'max_buckets' => 10, 'max_storage_bytes' => 4000000000, 'current_storage_bytes' => 1000000000]);
        self::assertSame(['mxs_dashboard.tpl', ['uid' => '42', 'state' => 'ok', 'figures' => true, 'buckets' => 3, 'maxBuckets' => 10,
            'used' => '1 GB', 'total' => '4 GB', 'percent' => 25, 'ring' => true]], self::visit('mxs_dashboard', $this->module()));
        $paths = array_map(static fn ($r) => parse_url($r['url'], PHP_URL_PATH), $this->t->requests);
        self::assertSame(['/api/v1/auth/login', '/api/v1/tenants', '/api/v1/tenants/t1'], $paths);
        foreach (array_slice($this->t->requests, 1) as $r) {
            self::assertSame('GET', $r['method']);
        }
    }

    public function testDashboardBinaryUnitAndTwoDecimals(): void
    {
        $this->queueTenant(['current_buckets' => 0, 'max_buckets' => 0, 'max_storage_bytes' => 53687091200, 'current_storage_bytes' => 1324997410]);
        [, $v] = self::visit('mxs_dashboard', $this->module('console', 'Active', '1073741824'));
        self::assertSame(['1.23 GB', '50 GB'], [$v['used'], $v['total']]);
    }

    public function testDashboardUnlimitedHasNoRing(): void
    {
        $this->queueTenant(['current_buckets' => 2, 'max_buckets' => 0, 'max_storage_bytes' => 0, 'current_storage_bytes' => 2000000000]);
        [, $v] = self::visit('mxs_dashboard', $this->module('credentials'));
        self::assertSame(['mxs_dashboard.tpl', ['uid' => '42', 'state' => 'ok', 'figures' => true, 'buckets' => 2, 'maxBuckets' => 0,
            'used' => '2 GB', 'total' => null, 'percent' => null, 'ring' => false]], ['mxs_dashboard.tpl', $v]);
    }

    public function testDashboardZeroUsageStillShowsTheRing(): void
    {
        $this->queueTenant(['max_storage_bytes' => 4000000000, 'current_storage_bytes' => 0]);
        [, $v] = self::visit('mxs_dashboard', $this->module());
        self::assertSame(0, $v['percent']);
        self::assertTrue($v['ring']);
    }

    public function testDashboardPercentIsCapped(): void
    {
        $this->queueTenant(['max_storage_bytes' => 100, 'current_storage_bytes' => 150]);
        [, $v] = self::visit('mxs_dashboard', $this->module());
        self::assertSame(100, $v['percent']);
    }

    public function testDashboardMaxiofsErrorHidesOnlyTheFigures(): void
    {
        $this->t->queue(200, ['access_token' => 'A', 'expires_in' => 900])->queue(403, ['error' => 'denied ' . self::SECRET]);
        $m = $this->module();
        [$tpl, $v] = self::visit('mxs_dashboard', $m);
        self::assertSame(['uid' => '42', 'state' => 'ok', 'figures' => false], $v);
        self::assertSame([], $m->errors);
        $log = file_get_contents($this->log);
        self::assertStringContainsString('widget.dashboard', $log);
        self::assertStringNotContainsString(self::SECRET, $log);
    }

    public function testDashboardTemplate(): void
    {
        $tpl = self::tpl('mxs_dashboard');
        self::assertStringContainsString('conic-gradient', $tpl);
        self::assertStringContainsString('{if $ring}', $tpl);
        self::assertStringNotContainsString('$percent !=', $tpl);
        self::assertSame(2, substr_count($tpl, '{if $lang.mxs_unavailable}{$lang.mxs_unavailable|escape}{else}unavailable{/if}'));
        self::assertStringNotContainsString("'other'", $tpl);
        self::assertStringContainsString('{$percent|escape}', $tpl);
        self::assertStringNotContainsStringIgnoringCase('object', $tpl);
    }

    public function testDashboardIsReadOnly(): void
    {
        self::assertStringNotContainsString('password', strtolower(file_get_contents(self::DIR . '/mxs_dashboard/widget.mxs_dashboard.php')));
        self::assertStringNotContainsString('secret', strtolower(self::tpl('mxs_dashboard')));
    }

    // ---- translation and escaping (all templates) ----

    /** @return list<string> */
    private static function templates(): array
    {
        return ['mxs_access', 'mxs_credentials', 'mxs_dashboard'];
    }

    public function testEveryTextComesFromLangWithEnglishFallback(): void
    {
        $used = [];
        foreach (self::templates() as $w) {
            $tpl = self::tpl($w);
            preg_match_all('/\{\$lang\.(\w+)[^}]*\}/', $tpl, $m, PREG_SET_ORDER);
            self::assertNotEmpty($m, $w);
            foreach ($m as $hit) {
                if (str_contains($hit[0], '|escape')) {
                    $used[$hit[1]] = true;
                    self::assertMatchesRegularExpression(
                        '/\{if \$lang\.' . $hit[1] . '\}\{\$lang\.' . $hit[1] . '\|escape\}\{else\}[^{}<]+\{\/if\}/', $tpl, "$w {$hit[1]}");
                }
            }
            self::assertDoesNotMatchRegularExpression('/\{\$lang\.\w+\}/', $tpl, "$w unescaped lang");
        }
        $keys = array_keys($used);
        sort($keys);
        $expected = self::KEYS;
        sort($expected);
        self::assertSame($expected, $keys);
    }

    public function testNoLiteralVisibleTextOutsideLangFallbacks(): void
    {
        foreach (self::templates() as $w) {
            $t = self::tpl($w);
            $t = preg_replace('/\{if \$lang\.\w+\}\{\$lang\.\w+\|escape\}\{else\}[^{}<]*\{\/if\}/', '', $t);
            $t = preg_replace('/\{[^}]*\}/', '', $t);
            $t = preg_replace('/<[^>]*>/', '', $t);
            self::assertDoesNotMatchRegularExpression('/[A-Za-z]/', $t, "$w has literal text: " . trim($t));
        }
    }

    public function testUidBehavesIdenticallyInTheThreeWidgets(): void
    {
        foreach (['9 <x>' => '9x', '42' => '42', 'a-b_7' => 'ab7'] as $in => $out) {
            foreach (['mxs_access', 'mxs_credentials', 'mxs_dashboard'] as $w) {
                $r = new \ReflectionMethod('widget_' . $w, 'uid');
                $r->setAccessible(true);
                $m = new class((string) $in) { public function __construct(private string $i) {} public function serviceId() { return $this->i; } };
                self::assertSame($out, $r->invoke(null, $m), "$w $in");
            }
        }
        $first = [];
        foreach (['mxs_access', 'mxs_credentials', 'mxs_dashboard'] as $w) {
            $r = new \ReflectionMethod('widget_' . $w, 'uid');
            $r->setAccessible(true);
            $first[] = preg_match('/^n\d+$/', $r->invoke(null, new class { public function serviceId() { return ''; } }));
        }
        self::assertSame([1, 1, 1], $first);
    }

    public function testEveryVariableIsEscapedAndNoRequestCode(): void
    {
        foreach (self::templates() as $w) {
            $tpl = self::tpl($w);
            preg_match_all('/\{\$[^}]*\}/', $tpl, $m);
            foreach ($m[0] as $expr) {
                self::assertStringContainsString('|escape', $expr, "$w $expr");
            }
            self::assertDoesNotMatchRegularExpression('/\$\.ajax|fetch\(|XMLHttpRequest|location\.reload/', $tpl, $w);
            preg_match_all('/\{if [^}]*\}/', $tpl, $ifs);
            foreach ($ifs[0] as $tag) {
                self::assertStringNotContainsString('===', $tag, $tag);
            }
            self::assertStringContainsString('<div class="widget widget-append">', $tpl);
            self::assertStringContainsString('class="wbox_content"', $tpl);
            // Unavailable and suspended states never carry a secret variable.
            self::assertStringContainsString('{$lang.mxs_suspended', $tpl);
            if ($w !== 'mxs_dashboard') {
                self::assertStringContainsString('{$lang.mxs_not_available', $tpl);
            }
        }
    }

    public function testWidgetsHaveNoActionNorRequestParameters(): void
    {
        foreach (self::templates() as $w) {
            $src = file_get_contents(self::DIR . "/$w/widget.$w.php");
            foreach (['$_GET', '$_POST', '$_SESSION', 'account_details'] as $gone) {
                self::assertStringNotContainsString($gone, $src, "$w $gone");
            }
        }
    }

    public function testWidgetReadsServiceIdThroughModuleAccessor(): void
    {
        $m = new class {
            public function serviceId() { return '4 2'; }
            public function hasConsole() { return true; }
            public function isCredentialsProfile() { return false; }
            public function consoleAccess() { return ['active' => false, 'consoleUrl' => '', 'username' => 'u']; }
        };
        [, $v] = (new \widget_mxs_access())->clientFunction($m);
        self::assertSame('42', $v['uid']);
    }

    public function testAccessWidgetFollowsHasConsoleNotTheProfile(): void
    {
        $mk = static fn (bool $console) => new class($console) {
            public function __construct(private bool $console) {}
            public function serviceId() { return '42'; }
            public function hasConsole() { return $this->console; }
            public function isCredentialsProfile() { return true; }
            public function consoleAccess() { return ['active' => true, 'consoleUrl' => 'https://c', 'username' => 'u', 'password' => 'pw']; }
        };
        $module = $mk(true);
        [, $v] = (new \widget_mxs_access())->clientFunction($module);
        self::assertSame(['ok', 'u', 'pw'], [$v['state'], $v['username'], $v['password']]);
        $module = $mk(false);
        [, $v] = (new \widget_mxs_access())->clientFunction($module);
        self::assertSame('other', $v['state']);
        self::assertArrayNotHasKey('password', $v);
    }

    public function testAccessWidgetGivesNoSecretForSuspendedConsoleCredentialsService(): void
    {
        $m = new class {
            public function serviceId() { return '42'; }
            public function hasConsole() { return true; }
            public function consoleAccess() { return ['active' => false, 'consoleUrl' => 'https://c', 'username' => 'u']; }
        };
        [, $v] = (new \widget_mxs_access())->clientFunction($m);
        self::assertSame('inactive', $v['state']);
        self::assertArrayNotHasKey('password', $v);
    }

    /** @return iterable<string,array{bool}> */
    public static function consoleProfiles(): iterable
    {
        yield 'console profile' => [false];
        yield 'credentials with retention' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('consoleProfiles')]
    public function testAccessWidgetFlagsAnEmptyPasswordInsteadOfRevealingIt(bool $credentials): void
    {
        $mk = static fn (string $pw) => new class($credentials, $pw) {
            public function __construct(private bool $c, private string $pw) {}
            public function serviceId() { return '42'; }
            public function hasConsole() { return true; }
            public function isCredentialsProfile() { return $this->c; }
            public function consoleAccess() { return ['active' => true, 'consoleUrl' => 'https://c', 'username' => 'u', 'password' => $this->pw]; }
        };
        $module = $mk('');
        [, $v] = (new \widget_mxs_access())->clientFunction($module);
        self::assertSame('ok', $v['state']);
        self::assertFalse($v['passwordSet']);
        self::assertArrayNotHasKey('password', $v);
        $module = $mk('pw');
        [, $v] = (new \widget_mxs_access())->clientFunction($module);
        self::assertTrue($v['passwordSet']);
        self::assertSame('pw', $v['password']);
        $tpl = self::tpl('mxs_access');
        self::assertStringContainsString('{$lang.mxs_password_not_set|escape}', $tpl);
        self::assertStringContainsString('Password not set: contact support', $tpl);
        self::assertMatchesRegularExpression('/\{if \$passwordSet\}.*mxs-password-link.*\{else\}.*mxs_password_not_set/s', $tpl);
    }
}
