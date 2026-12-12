<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\ModuleLogger;
use Maxiofs\NullLogger;
use PHPUnit\Framework\TestCase;

final class NullLoggerTest extends TestCase
{
    public function testNullLoggerImplementsModuleLogger(): void
    {
        self::assertInstanceOf(ModuleLogger::class, new NullLogger());
    }
}
