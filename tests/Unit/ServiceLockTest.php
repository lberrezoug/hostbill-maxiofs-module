<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\MaxiofsError;
use Maxiofs\ServiceLock;
use PHPUnit\Framework\TestCase;

final class ServiceLockTest extends TestCase
{
    public function testPathIsInTempDirWithSanitizedName(): void
    {
        self::assertSame(sys_get_temp_dir() . '/maxiofs-hb-42-ops.lock', ServiceLock::path('hb-42-ops'));
        self::assertSame(sys_get_temp_dir() . '/maxiofs-___x_y.lock', ServiceLock::path('../x/y'));
        self::assertStringNotContainsString('/', basename(ServiceLock::path('../x/y')));
    }

    public function testIsReentrantInSameProcess(): void
    {
        $r = ServiceLock::run('hbtest-reentrant-ops', static fn () => ServiceLock::run('hbtest-reentrant-ops', static fn () => 'ok', 0), 0);
        self::assertSame('ok', $r);
    }

    public function testReleasedAfterException(): void
    {
        try {
            ServiceLock::run('hbtest-release-ops', static function (): void { throw new \LogicException('x'); }, 0);
            self::fail('exception expected');
        } catch (\LogicException) {
        }
        // Another descriptor can now take the lock.
        $h = fopen(ServiceLock::path('hbtest-release-ops'), 'c');
        self::assertTrue(flock($h, LOCK_EX | LOCK_NB));
        flock($h, LOCK_UN);
        fclose($h);
    }

    public function testBusyLockGivesUpWithUnavailable(): void
    {
        $h = fopen(ServiceLock::path('hbtest-busy-ops'), 'c');
        self::assertTrue(flock($h, LOCK_EX));
        $called = false;
        try {
            ServiceLock::run('hbtest-busy-ops', static function () use (&$called): void { $called = true; }, 0);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::UNAVAILABLE, $e->type);
            self::assertStringContainsString('hbtest-busy-ops', $e->getMessage());
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        self::assertFalse($called);
    }

    private function tmpDir(): string
    {
        $d = sys_get_temp_dir() . '/maxiofs-locktest-' . bin2hex(random_bytes(4));
        mkdir($d, 0700);
        return $d;
    }

    public function testPathIsInGivenWritableDirectory(): void
    {
        $d = $this->tmpDir();
        self::assertSame($d . '/maxiofs-hb-42-ops.lock', ServiceLock::path('hb-42-ops', $d));
        self::assertSame('ok', ServiceLock::run('hb-42-ops', static fn () => 'ok', 0, $d));
        self::assertFileExists($d . '/maxiofs-hb-42-ops.lock');
    }

    public function testFallsBackToTempDirWhenDirectoryIsMissingOrNotWritable(): void
    {
        self::assertSame(sys_get_temp_dir() . '/maxiofs-hb-42-ops.lock', ServiceLock::path('hb-42-ops', '/inexistant/maxiofs'));
        $d = $this->tmpDir();
        chmod($d, 0500);
        try {
            if (is_writable($d)) {
                self::markTestSkipped('running as root: the folder stays writable');
            }
            self::assertSame(sys_get_temp_dir() . '/maxiofs-hb-42-ops.lock', ServiceLock::path('hb-42-ops', $d));
        } finally {
            chmod($d, 0700);
        }
    }

    public function testReadOnlyLockFileIsStillLocked(): void
    {
        $d = $this->tmpDir();
        $file = ServiceLock::path('hb-43-ops', $d);
        touch($file);
        chmod($file, 0444);   // file created by another user (web / cron): no opening for writing
        if (is_writable($file)) {
            self::markTestSkipped('running as root: the file stays writable');
        }
        self::assertSame('ok', ServiceLock::run('hb-43-ops', static fn () => 'ok', 0, $d));
        // The lock taken read-only does exclude another descriptor.
        $h = fopen($file, 'r');
        self::assertTrue(flock($h, LOCK_EX | LOCK_NB));
        $inner = null;
        try {
            ServiceLock::run('hb-43-ops', static function () use (&$inner): void { $inner = 'called'; }, 0, $d);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::UNAVAILABLE, $e->type);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        self::assertNull($inner);
    }
}
