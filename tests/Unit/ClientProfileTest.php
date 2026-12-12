<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\ClientProfile;
use PHPUnit\Framework\TestCase;

final class ClientProfileTest extends TestCase
{
    public function testDisplayNameIsCompanyNameTrimmed(): void
    {
        $p = ClientProfile::fromHostbill(['companyname' => '  Example Corp ', 'firstname' => 'Alice', 'lastname' => 'B'], []);
        self::assertSame('Example Corp', $p->displayName);
    }

    public function testDisplayNameFallsBackToFirstAndLastName(): void
    {
        $p = ClientProfile::fromHostbill(['companyname' => ' ', 'firstname' => ' Alice ', 'lastname' => 'Martin '], []);
        self::assertSame('Alice Martin', $p->displayName);
        self::assertSame('Alice', ClientProfile::fromHostbill(['firstname' => 'Alice', 'lastname' => ''], [])->displayName);
    }

    public function testDisplayNameReadsAccountDetailsWhenClientDataIsEmpty(): void
    {
        // getSynchInfo: empty client_data, account_details carries companyname / firstname / lastname (probe).
        $p = ClientProfile::fromHostbill([], ['companyname' => '', 'firstname' => 'Alice', 'lastname' => 'Martin']);
        self::assertSame('Alice Martin', $p->displayName);
    }

    public function testDisplayNameGetsProductSuffix(): void
    {
        self::assertSame('Example Corp - S3 Archive',
            ClientProfile::fromHostbill(['companyname' => 'Example Corp'], [], '', ' S3 Archive ')->displayName);
        self::assertSame('Alice Martin - S3 Backup Veeam',
            ClientProfile::fromHostbill([], ['firstname' => 'Alice', 'lastname' => 'Martin'], '', 'S3 Backup Veeam')->displayName);
    }

    public function testEmptySuffixKeepsV2DisplayName(): void
    {
        self::assertSame('Example Corp', ClientProfile::fromHostbill(['companyname' => 'Example Corp'], [], '', '  ')->displayName);
    }

    public function testSuffixAloneDoesNotMakeADisplayName(): void
    {
        // No customer name: '' so that the tenant name stays the fallback (v2 rule).
        self::assertSame('', ClientProfile::fromHostbill([], [], '', 'S3 Archive')->displayName);
    }

    public function testDisplayNameIsEmptyWhenNothingIsKnown(): void
    {
        self::assertSame('', ClientProfile::fromHostbill([], [])->displayName);
        self::assertSame('', (new ClientProfile())->displayName);
    }

    public function testUsernamesComeFromAccountDetailsAndStoredDetail(): void
    {
        $p = ClientProfile::fromHostbill([], ['username' => ' jdoe '], 'hb-42');
        self::assertSame('jdoe', $p->hostbillUser);
        self::assertSame('hb-42', $p->storedUser);
        $none = ClientProfile::fromHostbill([], ['username' => ['x']], false);
        self::assertSame('', $none->hostbillUser);
        self::assertSame('', $none->storedUser);
    }

    public function testDisplayNameDropsControlCharactersAndIsLimitedTo255Characters(): void
    {
        self::assertSame('Example Corp - S3 Archive',
            ClientProfile::fromHostbill(['companyname' => "Example\x00 \x1bCorp\x7f"], [], '', "S3\n Archive")->displayName);
        $long = ClientProfile::fromHostbill(['companyname' => str_repeat('é', 300)], [], '', 'S3 Archive')->displayName;
        self::assertSame(255, mb_strlen($long));
        self::assertSame(str_repeat('é', 255), $long);
        self::assertSame('', ClientProfile::fromHostbill(['companyname' => "\x01\x02"], [])->displayName);
    }

    public function testDisplayNameDropsFormatAndSeparatorCharacters(): void
    {
        // Bidi override (U+202E), zero-width space (U+200B), line and paragraph separators (U+2028, U+2029).
        self::assertSame('Example Corp - S3 Archive', ClientProfile::fromHostbill(
            ['companyname' => "Exa\u{202E}mple\u{200B} Corp\u{2028}\u{2029}"], [], '', 'S3 Archive')->displayName);
        $p = ClientProfile::fromHostbill([], ['id' => '1'], '', '', "Desc\u{202E}ription\u{FEFF}");
        self::assertSame('Description', $p->description);
    }

    public function testClientIdComesFromAccountDetailsThenClientData(): void
    {
        self::assertSame('1201', ClientProfile::fromHostbill(['id' => '9'], ['client_id' => '1201'])->clientId);
        self::assertSame('9', ClientProfile::fromHostbill(['id' => '9'], ['client_id' => ''])->clientId);
        self::assertSame('9', ClientProfile::fromHostbill(['id' => ' 9 '], [])->clientId);
        self::assertSame('', ClientProfile::fromHostbill([], [])->clientId);
        self::assertSame('', (new ClientProfile())->clientId);
    }

    public function testDescriptionTemplateReplacesVariables(): void
    {
        $p = ClientProfile::fromHostbill(['companyname' => 'Example Corp'], ['id' => '4339', 'client_id' => '1201'], '', '',
            'Client {client_id} - {service_id} - {company}');
        self::assertSame('Client 1201 - 4339 - Example Corp', $p->description);
    }

    public function testDescriptionCompanyFallsBackToPersonName(): void
    {
        $p = ClientProfile::fromHostbill([], ['id' => '4339', 'firstname' => 'Alice', 'lastname' => 'Martin'], '', 'S3', '{company}');
        self::assertSame('Alice Martin', $p->description);
    }

    public function testEmptyDescriptionTemplateGivesDefaultText(): void
    {
        self::assertSame('HostBill service 4339', ClientProfile::fromHostbill([], ['id' => '4339'])->description);
        self::assertSame('HostBill service 4339', ClientProfile::fromHostbill([], ['id' => '4339'], '', '', '  ')->description);
    }

    public function testDescriptionDropsControlCharactersAndIsLimitedTo255Characters(): void
    {
        $p = ClientProfile::fromHostbill(['companyname' => "A\x00B\x1b\n"], ['id' => '1'], '', '', "x{company}\x7fy\t");
        self::assertSame('xABy', $p->description);
        $long = ClientProfile::fromHostbill([], ['id' => '1'], '', '', str_repeat('é', 300))->description;
        self::assertSame(255, mb_strlen($long));
        self::assertSame(str_repeat('é', 255), $long);
    }

    public function testDescriptionOfOnlyControlCharactersFallsBackToDefault(): void
    {
        self::assertSame('HostBill service 5', ClientProfile::fromHostbill([], ['id' => '5'], '', '', "\x01\x02")->description);
    }

    public function testEmailIsTrimmedAndMustBeValid(): void
    {
        self::assertSame('ali@example.com', ClientProfile::fromHostbill(['email' => ' ali@example.com '], [])->email);
        self::assertSame('', ClientProfile::fromHostbill(['email' => 'not-an-address'], [])->email);
        self::assertSame('', ClientProfile::fromHostbill([], ['email' => 'ali@example.com'])->email, 'e-mail read from client_data only');
    }
}
