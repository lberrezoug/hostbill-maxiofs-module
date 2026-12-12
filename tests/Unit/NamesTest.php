<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\MaxiofsError;
use Maxiofs\Names;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NamesTest extends TestCase
{
    public function testClientBucketJoinsWithHyphen(): void
    {
        self::assertSame('12-mes-donnees.v2', Names::clientBucket('12', 'mes-donnees.v2'));
    }

    #[DataProvider('invalid')]
    public function testInvalidTypedPartIsRejectedWithoutEchoingIt(string $typed): void
    {
        try {
            Names::clientBucket('12', $typed);
            self::fail('exception expected');
        } catch (MaxiofsError $e) {
            self::assertSame(MaxiofsError::INVALID, $e->type);
            self::assertSame('Invalid bucket name: lowercase letters, digits, dots and hyphens, 60 characters at most', $e->getMessage());
        }
    }

    public static function invalid(): array
    {
        return [[''], ['Docs'], ['a_b'], ['-a'], ['a-'], ['.a'], ['a.'], ['a..b'], ['a.-b'], ['a-.b'], ['a b'], ['<x>'],
            [str_repeat('a', 61)]];
    }

    public function testMaximumLengthIsAccepted(): void
    {
        $n = Names::clientBucket('12', str_repeat('a', 60));
        self::assertSame(63, strlen($n));
    }

    public function testNonNumericClientIdIsRejected(): void
    {
        $this->expectException(MaxiofsError::class);
        $this->expectExceptionMessage('Invalid HostBill client id');
        Names::clientBucket('x1', 'docs');
    }

    public function testTenantNameCarriesClientIdAndServiceId(): void
    {
        self::assertSame('hb-1201-4339', Names::tenant(new \Maxiofs\Config(prefix: 'hb'), '1201', '4339'));
        self::assertSame('acme-7-1', Names::tenant(new \Maxiofs\Config(prefix: 'acme'), '7', '1'));
    }

    #[DataProvider('badTenantIds')]
    public function testTenantNameRefusesNonNumericIds(string $clientId, string $sid): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Names::tenant(new \Maxiofs\Config(prefix: 'hb'), $clientId, $sid);
    }

    /** @return array<string,array{string,string}> */
    public static function badTenantIds(): array
    {
        return ['empty client' => ['', '4339'], 'letters' => ['x1', '4339'], 'newline' => ["12\n", '4339'],
            'bad service' => ['1201', 'a']];
    }

    public function testFirstBucketHelperIsGone(): void
    {
        self::assertFalse(method_exists(Names::class, 'firstBucket'));
    }

    public function testValidClientUser(): void
    {
        $c = new \Maxiofs\Config(prefix: 'hb');
        foreach (['jdoe', 'jdoe123', 'client.4339', 'a_b-c', '123', str_repeat('a', 64)] as $ok) {
            self::assertTrue(Names::validClientUser($c, $ok), $ok);
        }
        foreach (['', 'ab', 'Jdoe', 'j doe', 'jdoe@example.com', 'a/b', '-jdoe', 'jdoe.', 'hb-12', 'hb-12-ops',
            str_repeat('a', 65), "jdoe\n"] as $bad) {
            self::assertFalse(Names::validClientUser($c, $bad), $bad);
        }
    }

    public function testPlusAddress(): void
    {
        self::assertSame('admin+hb-1-ops@example.com', Names::plusAddress('admin@example.com', 'hb-1-ops'));
        self::assertSame('ali+42@example.com', Names::plusAddress(' ali@example.com ', '42'));
        self::assertNull(Names::plusAddress('', '42'));
        self::assertNull(Names::plusAddress('not-an-address', '42'));
    }

    public function testPlusAddressIsNullWhenLocalPartOrAddressBecomesTooLong(): void
    {
        // RFC 5321: local part 64 octets at most, address 254.
        $local61 = str_repeat('a', 61);
        self::assertSame($local61 . '+42@example.com', Names::plusAddress($local61 . '@example.com', '42'));
        self::assertNull(Names::plusAddress(str_repeat('a', 62) . '@example.com', '42'), 'local part of 65 characters');
        $domain = str_repeat('d', 63) . '.' . str_repeat('e', 63) . '.' . str_repeat('f', 63) . '.' . str_repeat('g', 52) . '.io';
        self::assertNotFalse(filter_var('ali@' . $domain, FILTER_VALIDATE_EMAIL));
        self::assertSame(254, strlen('ali+42@' . $domain));
        self::assertNotFalse(filter_var('alice@' . $domain, FILTER_VALIDATE_EMAIL));
        self::assertSame('ali+42@' . $domain, Names::plusAddress('ali@' . $domain, '42'));
        self::assertNull(Names::plusAddress('alice@' . $domain, '4242'), 'address over 254 characters');
    }

    public function testRole(): void
    {
        $c = new \Maxiofs\Config(prefix: 'hb');
        self::assertSame('hb-console', Names::role($c, 'console'));
        self::assertSame('hb-credentials-archive', Names::role($c, 'credentials-archive'));
        self::assertSame('hb-credentials-app', Names::role($c, 'credentials-app'));
        $this->expectException(\InvalidArgumentException::class);
        Names::role($c, 'admin');
    }

    public function testConsolePasswordFormatIsRandomWithEveryCharacterClass(): void
    {
        $a = Names::consolePassword();
        self::assertMatchesRegularExpression('/^Hb-[0-9a-f]{32}a9!\z/', $a);
        self::assertNotSame($a, Names::consolePassword());
    }
}
