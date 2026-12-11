<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\Config;
use Maxiofs\DesiredState;
use Maxiofs\LockMode;
use Maxiofs\Names;
use PHPUnit\Framework\TestCase;

final class DesiredStateTest extends TestCase
{
    public function testAllOptionsPresent(): void
    {
        $c = new Config();
        $s = DesiredState::fromOptions(['storage' => '100', 'buckets' => '3', 'keys' => '2',
            'objectlock' => '30'], $c);
        self::assertSame(100_000_000_000, $s->storageBytes);
        self::assertSame(['maxStorageBytes' => 100_000_000_000, 'maxBuckets' => 3, 'maxAccessKeys' => 2, 'maxBandwidthBytesPerSec' => 0], $s->quotaPayload());
        self::assertSame('GOVERNANCE', $s->lock->mode);
        self::assertSame(30, $s->lock->days);
    }

    public function testBandwidthIsConvertedFromMbitPerSecondToBytesPerSecond(): void
    {
        $s = DesiredState::fromOptions(['bandwidth' => '100'], new Config());
        self::assertSame(12_500_000, $s->bandwidthBytesPerSec);
        self::assertSame(12_500_000, $s->quotaPayload()['maxBandwidthBytesPerSec']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('emptyBandwidth')]
    public function testEmptyOrZeroBandwidthMeansUnlimited(mixed $raw): void
    {
        $values = $raw === 'absent' ? [] : ['bandwidth' => $raw];
        self::assertSame(0, DesiredState::fromOptions($values, new Config())->bandwidthBytesPerSec);
    }

    public static function emptyBandwidth(): array
    {
        return [['absent'], [null], [''], ['0'], [0]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidBandwidth')]
    public function testInvalidBandwidthIsRefused(string $raw): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DesiredState::fromOptions(['bandwidth' => $raw], new Config());
    }

    public static function invalidBandwidth(): array
    {
        return [['-1'], ['abc'], ['1.5'], ['10 Mbit']];
    }

    public function testBandwidthAppliesToTheCredentialsProfileToo(): void
    {
        $s = DesiredState::fromOptions(['profile' => 'credentials', 'objectlock' => 'GOVERNANCE:1', 'bandwidth' => '8'], new Config());
        self::assertSame(1_000_000, $s->bandwidthBytesPerSec);
    }

    public function testRemovedOptionsAreIgnoredAndAbsentFromTheState(): void
    {
        $s = DesiredState::fromOptions(['storage' => '1', 'cors' => '1', 'versioning' => '1'], new Config());
        self::assertFalse(property_exists($s, 'cors'));
        self::assertFalse(property_exists($s, 'versioning'));
        self::assertArrayNotHasKey('cors', (new Config())->defaults);
        self::assertArrayNotHasKey('versioning', (new Config())->defaults);
    }

    public function testLockOptionParsed(): void
    {
        $s = DesiredState::fromOptions(['profile' => 'credentials', 'objectlock' => 'APP'], new Config());
        self::assertSame(LockMode::APP, $s->lock->mode);
        self::assertSame(LockMode::COMPLIANCE, DesiredState::fromOptions(['objectlock' => 'COMPLIANCE:30'], new Config())->lock->mode);
        $this->expectException(\InvalidArgumentException::class);
        DesiredState::fromOptions(['objectlock' => 'FOO'], new Config());
    }

    public function testBinaryUnit(): void
    {
        $s = DesiredState::fromOptions(['storage' => '1'], new Config(unitBytes: 1_073_741_824));
        self::assertSame(1_073_741_824, $s->storageBytes);
    }

    public function testMissingOptionsTakeDefaults(): void
    {
        $s = DesiredState::fromOptions([], new Config());
        self::assertSame(['maxStorageBytes' => 0, 'maxBuckets' => 1, 'maxAccessKeys' => 1, 'maxBandwidthBytesPerSec' => 0], $s->quotaPayload());
        self::assertFalse($s->lock->enabled());
    }

    public function testKeysAndBucketsNeverZero(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DesiredState::fromOptions(['keys' => '0'], new Config());
    }

    public function testNegativeOrNonNumericRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DesiredState::fromOptions(['storage' => '-5'], new Config());
    }

    public function testNames(): void
    {
        $c = new Config(prefix: 'hb');
        self::assertSame('hb-1201-123', Names::tenant($c, '1201', '123'));
        self::assertSame('hb-123', Names::clientUser($c, '123'));
        self::assertTrue(Names::validBucketName('mon-bucket.01'));
        self::assertFalse(Names::validBucketName('Mon_Bucket'));
        self::assertFalse(Names::validBucketName('ab'));
    }

    public function testSidWithTrailingNewlineRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Names::tenant(new Config(), '1201', "123\n");
    }

    public function testBucketNameWithTrailingNewlineRefused(): void
    {
        self::assertFalse(Names::validBucketName("abc\n"));
    }

    public function testBucketNameDotDashAdjacencyRefused(): void
    {
        self::assertFalse(Names::validBucketName('a.-b'));
        self::assertFalse(Names::validBucketName('a-.b'));
        self::assertTrue(Names::validBucketName('a-b.c'));
    }

    public function testPrefixWithTrailingNewlineRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Config(prefix: "hb\n");
    }

    public function testEmptyObjectLockFallsBackToDefault(): void
    {
        $c = new Config(defaults: [...Config::DEFAULT_VALUES, 'objectlock' => '30']);
        foreach (['', '  ', null] as $v) {
            $s = DesiredState::fromOptions(['objectlock' => $v], $c);
            self::assertSame(LockMode::GOVERNANCE, $s->lock->mode);
            self::assertSame(30, $s->lock->days);
        }
    }

    public function testKeyProfileRequiresObjectLock(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The credentials profile requires Object Lock to be enabled (N, GOVERNANCE:N, COMPLIANCE:N or APP)');
        DesiredState::fromOptions(['profile' => 'credentials', 'objectlock' => '0'], new Config());
    }

    public function testConsoleProfileWithObjectLockAppIsRefused(): void
    {
        foreach ([[], ['profile' => 'console'], ['profile' => ' Console ']] as $extra) {
            try {
                DesiredState::fromOptions([...$extra, 'objectlock' => 'APP'], new Config());
                self::fail('console + APP accepted');
            } catch (\InvalidArgumentException $e) {
                self::assertSame('APP requires the credentials profile', $e->getMessage());
            }
        }
    }

    public function testKeyProfileWithoutLockOptionUsesDefaultAndIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DesiredState::fromOptions(['profile' => 'credentials'], new Config());
    }

    public function testKeyProfileForcesOneBucketOneKey(): void
    {
        $s = DesiredState::fromOptions(['profile' => 'credentials', 'storage' => '50', 'buckets' => '5', 'keys' => '3',
            'objectlock' => 'GOVERNANCE:30'], new Config());
        self::assertTrue($s->profile->isCredentials());
        self::assertSame(1, $s->maxBuckets);
        self::assertSame(1, $s->maxAccessKeys);
        self::assertSame(50_000_000_000, $s->storageBytes);
        self::assertSame(['maxStorageBytes' => 50_000_000_000, 'maxBuckets' => 1, 'maxAccessKeys' => 1, 'maxBandwidthBytesPerSec' => 0], $s->quotaPayload());
    }

    public function testKeyProfileIgnoresInvalidBucketsAndKeysOptions(): void
    {
        $s = DesiredState::fromOptions(['profile' => 'credentials', 'buckets' => '0', 'keys' => 'x', 'objectlock' => 'APP'], new Config());
        self::assertSame(1, $s->maxBuckets);
        self::assertSame(1, $s->maxAccessKeys);
    }

    public function testConsoleProfileIsDefaultAndUnchanged(): void
    {
        $s = DesiredState::fromOptions(['buckets' => '5', 'keys' => '3'], new Config());
        self::assertFalse($s->profile->isCredentials());
        self::assertSame(5, $s->maxBuckets);
        self::assertSame(3, $s->maxAccessKeys);
        $s = DesiredState::fromOptions(['profile' => 'console', 'buckets' => '5', 'keys' => '3'], new Config());
        self::assertSame(5, $s->maxBuckets);
    }

    public function testUnknownProfileRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DesiredState::fromOptions(['profile' => 'veeam'], new Config());
    }

    /** @return iterable<string,array{array<string,string>,bool}> */
    public static function consoleCases(): iterable
    {
        yield 'console profile' => [['objectlock' => '0'], true];
        yield 'console profile governance' => [['objectlock' => 'GOVERNANCE:30'], true];
        yield 'credentials GOVERNANCE:30' => [['profile' => 'credentials', 'objectlock' => 'GOVERNANCE:30'], true];
        yield 'credentials COMPLIANCE:30' => [['profile' => 'credentials', 'objectlock' => 'COMPLIANCE:30'], true];
        yield 'credentials bare 30' => [['profile' => 'credentials', 'objectlock' => '30'], true];
        yield 'credentials APP' => [['profile' => 'credentials', 'objectlock' => 'APP'], false];
    }

    /** @param array<string,string> $opts */
    #[\PHPUnit\Framework\Attributes\DataProvider('consoleCases')]
    public function testHasConsole(array $opts, bool $expected): void
    {
        self::assertSame($expected, DesiredState::fromOptions($opts, new Config())->hasConsole());
    }
}
