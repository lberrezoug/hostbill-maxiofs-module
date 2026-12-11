<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class SmokeTest extends TestCase
{
    public function testPhpVersionAndCurl(): void
    {
        self::assertTrue(version_compare(PHP_VERSION, '8.3.0', '>='));
        self::assertTrue(extension_loaded('curl'));
    }
}
