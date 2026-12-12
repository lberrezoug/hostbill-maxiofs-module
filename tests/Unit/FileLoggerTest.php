<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\FileLogger;
use Maxiofs\ModuleLogger;
use PHPUnit\Framework\TestCase;

final class FileLoggerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/maxiofs-log-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    public function testWritesMonologLineFormat(): void
    {
        $p = $this->dir . '/m.log';
        $l = new FileLogger($p);
        self::assertInstanceOf(ModuleLogger::class, $l);
        $l->log('tenant.quotas', ['service' => '42', 'url' => 'https://a/b', 'name' => 'é']);
        $line = file_get_contents($p);
        self::assertMatchesRegularExpression(
            '#^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] MaxIOFS\.INFO: tenant\.quotas \{.*\} \[\]\n$#', $line);
        self::assertStringContainsString('"url":"https://a/b"', $line);
        self::assertStringContainsString('"name":"é"', $line);
    }

    public function testContextJsonEscapesHtmlTagsAndAmpersands(): void
    {
        $p = $this->dir . '/h.log';
        (new FileLogger($p))->log('alert', ['message' => '<script>alert(1)</script> & co']);
        $line = file_get_contents($p);
        self::assertStringNotContainsString('<script>', $line);
        self::assertStringNotContainsString(' & co', $line);
        self::assertStringContainsString('\u003Cscript\u003E', $line);
        self::assertStringContainsString('\u0026 co', $line);
    }

    public function testLevels(): void
    {
        $p = $this->dir . '/m.log';
        $l = new FileLogger($p);
        $l->log('alert', ['message' => 'x']);
        $l->log('Create', ['result' => 'refused']);
        $l->log('Create', ['result' => 'error']);
        $l->log('Create', ['result' => 'ok']);
        $lines = file($p, FILE_IGNORE_NEW_LINES);
        self::assertStringContainsString('MaxIOFS.WARNING:', $lines[0]);
        self::assertStringContainsString('MaxIOFS.WARNING:', $lines[1]);
        self::assertStringContainsString('MaxIOFS.ERROR:', $lines[2]);
        self::assertStringContainsString('MaxIOFS.INFO:', $lines[3]);
    }

    public function testContextIsAlwaysRedacted(): void
    {
        $p = $this->dir . '/m.log';
        (new FileLogger($p))->log('x', ['password' => 'TOP-SECRET', 'n' => ['secretKey' => 'S3CR3T'], 'm' => 'Bearer abc.def']);
        $c = file_get_contents($p);
        self::assertStringNotContainsString('TOP-SECRET', $c);
        self::assertStringNotContainsString('S3CR3T', $c);
        self::assertStringNotContainsString('abc.def', $c);
    }

    public function testScalarContextIsWrappedAndRedacted(): void
    {
        $p = $this->dir . '/m.log';
        (new FileLogger($p))->write('INFO', 'msg', 'Bearer zzz.yyy');
        $c = file_get_contents($p);
        self::assertStringContainsString('{"value":"Bearer ***"}', $c);
    }

    public function testNewFileHasMode0660(): void
    {
        $p = $this->dir . '/m.log';
        $old = umask(022);
        try {
            (new FileLogger($p))->log('x');
        } finally {
            umask($old);
        }
        clearstatcache();
        self::assertSame(0660, fileperms($p) & 0777);
    }

    public function testUnwritablePathNeverThrowsAndIsRemembered(): void
    {
        $l = new FileLogger($this->dir . '/absent/m.log');
        self::assertFalse($l->failed());
        $l->log('x', ['a' => 1]);
        self::assertTrue($l->failed());
        self::assertSame($this->dir . '/absent/m.log', $l->path());
    }
}
