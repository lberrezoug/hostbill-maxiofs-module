<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\Config;
use Maxiofs\DesiredState;
use Maxiofs\Names;
use Maxiofs\Roles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RolesTest extends TestCase
{
    private const CONSOLE_EXPECTED = [
        'maxiofs:TenantAdmin', 'console:Access', 'console:ManageOwnKeys', 'maxiofs:GetBucketQuota',
        's3:ListAllMyBuckets', 's3:CreateBucket', 's3:DeleteBucket', 's3:GetBucketLocation',
        's3:ListBucket', 's3:GetObject', 's3:PutObject', 's3:DeleteObject', 's3:RestoreObject',
        's3:AbortMultipartUpload', 's3:ListMultipartUploadParts', 's3:ListBucketMultipartUploads',
        's3:GetObjectTagging', 's3:PutObjectTagging', 's3:DeleteObjectTagging',
        's3:GetBucketTagging', 's3:PutBucketTagging', 's3:DeleteBucketTagging',
        's3:GetBucketVersioning', 's3:PutBucketVersioning', 's3:ListBucketVersions',
        's3:GetObjectVersion', 's3:DeleteObjectVersion',
        's3:GetBucketObjectLockConfiguration', 's3:PutBucketObjectLockConfiguration',
        's3:GetObjectRetention', 's3:PutObjectRetention', 's3:GetObjectLegalHold', 's3:PutObjectLegalHold',
        's3:BypassGovernanceRetention',
        's3:GetBucketCORS', 's3:PutBucketCORS', 's3:DeleteBucketCORS',
        's3:GetBucketLifecycle', 's3:PutBucketLifecycle', 's3:DeleteBucketLifecycle',
        's3:GetEncryptionConfiguration', 's3:PutEncryptionConfiguration',
        's3:GetBucketNotification', 's3:PutBucketNotification',
        's3:GetBucketLogging',
        's3:GetInventoryConfiguration', 's3:PutInventoryConfiguration',
        's3:GetBucketAcl', 's3:GetObjectAcl',
    ];

    /** Actions the console role must never hold: access policies, ACLs, public access, website, replication, wildcards. */
    private const CONSOLE_FORBIDDEN = [
        's3:PutBucketPolicy', 's3:DeleteBucketPolicy', 's3:PutBucketAcl', 's3:PutObjectAcl',
        's3:PutBucketPublicAccessBlock', 's3:PutBucketOwnershipControls',
        's3:PutBucketWebsite', 's3:DeleteBucketWebsite', 's3:PutBucketReplication',
        's3:PutAccelerateConfiguration', 's3:PutBucketRequestPayment', 's3:PutBucketLogging',
        'maxiofs:SuperAdmin', 'iam:*', 's3:*',
    ];
    /** Actions neither credentials role may hold (tested). console:Access is allowed for the archive role only. */
    private const CREDENTIALS_FORBIDDEN = [
        'console:*', 'console:ManageOwnKeys', 'maxiofs:TenantAdmin', 'maxiofs:SuperAdmin',
        's3:CreateBucket', 's3:DeleteBucket', 's3:PutBucketObjectLockConfiguration', 's3:BypassGovernanceRetention',
        's3:PutBucketPolicy', 's3:DeleteBucketPolicy', 's3:PutBucketAcl', 's3:PutObjectAcl',
        's3:PutBucketPublicAccessBlock', 's3:PutBucketOwnershipControls',
        's3:PutBucketReplication', 's3:PutBucketWebsite', 's3:DeleteBucketWebsite',
        's3:PutBucketNotification', 'iam:*', 's3:*',
    ];

    private const COMMON = [
        's3:ListAllMyBuckets', 's3:ListBucket', 's3:GetBucketLocation', 's3:GetObject', 's3:PutObject',
        's3:DeleteObject', 's3:AbortMultipartUpload', 's3:ListMultipartUploadParts', 's3:ListBucketMultipartUploads',
        's3:GetObjectTagging', 's3:PutObjectTagging', 's3:DeleteObjectTagging',
        's3:GetBucketVersioning', 's3:ListBucketVersions', 's3:GetObjectVersion', 's3:DeleteObjectVersion',
        's3:GetBucketObjectLockConfiguration', 's3:GetObjectRetention', 's3:GetObjectLegalHold', 'maxiofs:GetBucketQuota',
    ];

    /** @param list<string> $a @return list<string> */
    private static function sorted(array $a): array
    {
        $a = array_values(array_unique($a));
        sort($a);
        return $a;
    }

    public function testDefinitionsHaveExactlyTheThreeRolesWithExactSortedActions(): void
    {
        $d = Roles::definitions(new Config());
        self::assertSame(['console', 'credentials-archive', 'credentials-app'], array_keys($d));
        self::assertSame(self::sorted(self::CONSOLE_EXPECTED), $d['console']);
        self::assertSame(self::sorted([...self::COMMON, 'console:Access', 's3:PutObjectLegalHold',
            's3:GetBucketLifecycle', 's3:PutBucketLifecycle', 's3:DeleteBucketLifecycle']), $d['credentials-archive']);
        self::assertSame(self::sorted([...self::COMMON, 's3:PutObjectRetention', 's3:PutObjectLegalHold',
            's3:RestoreObject']), $d['credentials-app']);
    }

    public function testConstantListsHaveNoDuplicate(): void
    {
        foreach ([Config::CONSOLE_ROLE, Config::CREDENTIALS_ARCHIVE_ROLE, Config::CREDENTIALS_APP_ROLE] as $list) {
            self::assertSame(array_values(array_unique($list)), $list);
        }
    }

    public function testConsoleKeepsTenantAdminAndHoldsNoForbiddenAction(): void
    {
        $actions = Roles::definitions(new Config())['console'];
        self::assertContains('maxiofs:TenantAdmin', $actions);
        $lower = array_map('strtolower', $actions);
        foreach (self::CONSOLE_FORBIDDEN as $bad) {
            self::assertNotContains(strtolower($bad), $lower, $bad);
        }
        foreach ($actions as $a) {
            self::assertStringNotContainsString('*', $a);
        }
        // The forbidden list itself covers the families of the specification.
        foreach (['s3:PutBucketPolicy', 's3:DeleteBucketPolicy', 's3:PutBucketAcl', 's3:PutObjectAcl',
            's3:PutBucketPublicAccessBlock', 's3:PutBucketOwnershipControls', 's3:PutBucketWebsite',
            's3:DeleteBucketWebsite', 's3:PutBucketReplication', 's3:PutBucketLogging', 'maxiofs:SuperAdmin', 'iam:*', 's3:*'] as $must) {
            self::assertContains($must, self::CONSOLE_FORBIDDEN);
        }
    }

    /** @return iterable<string,array{string}> */
    public static function credentialsRoles(): iterable
    {
        yield 'archive' => [Roles::CREDENTIALS_ARCHIVE];
        yield 'app' => [Roles::CREDENTIALS_APP];
    }

    #[DataProvider('credentialsRoles')]
    public function testCredentialsRolesHoldNoForbiddenAction(string $key): void
    {
        $actions = Roles::definitions(new Config())[$key];
        $lower = array_map('strtolower', $actions);
        foreach (self::CREDENTIALS_FORBIDDEN as $bad) {
            self::assertNotContains(strtolower($bad), $lower, $bad);
        }
        foreach ($actions as $a) {
            self::assertStringNotContainsString('*', $a);
            if ($key === Roles::CREDENTIALS_ARCHIVE && $a === 'console:Access') {
                continue;
            }
            self::assertStringStartsNotWith('console:', $a);
            foreach (['policy', 'acl', 'replication', 'website', 'notification'] as $f) {
                self::assertStringNotContainsStringIgnoringCase($f, $a, $key);
            }
        }
        self::assertContains('s3:ListAllMyBuckets', $actions);
        self::assertContains('maxiofs:GetBucketQuota', $actions);
    }

    public function testOnlyTheArchiveRoleHoldsConsoleAccess(): void
    {
        $d = Roles::definitions(new Config());
        self::assertContains('console:Access', $d['credentials-archive']);
        self::assertNotContains('console:Access', $d['credentials-app']);
        foreach (['credentials-archive', 'credentials-app'] as $key) {
            self::assertNotContains('console:ManageOwnKeys', $d[$key]);
            self::assertNotContains('maxiofs:TenantAdmin', $d[$key]);
        }
    }

    public function testArchiveHasLifecycleAndAppHasNot(): void
    {
        $d = Roles::definitions(new Config());
        foreach (['s3:GetBucketLifecycle', 's3:PutBucketLifecycle', 's3:DeleteBucketLifecycle'] as $a) {
            self::assertContains($a, $d['credentials-archive']);
            self::assertNotContains($a, $d['credentials-app']);
        }
        self::assertNotContains('s3:PutObjectRetention', $d['credentials-archive']);
        self::assertNotContains('s3:RestoreObject', $d['credentials-archive']);
    }

    public function testRemovedConstantsAreGone(): void
    {
        foreach (['BASE', 'STD_FIXED', 'CORS', 'VERSIONING', 'CREDENTIALS_ROLE', 'RETENTION_ROLE', 'FORBIDDEN'] as $const) {
            self::assertFalse(defined(Config::class . '::' . $const), $const);
        }
        $r = new \ReflectionClass(Config::class);
        self::assertFalse($r->hasProperty('baseActions'));
        self::assertFalse($r->hasConstant('DEFAULT_OPTION_NAMES'));
        self::assertFalse($r->hasConstant('CONSOLE_FORBIDDEN'));
        self::assertFalse($r->hasConstant('CREDENTIALS_FORBIDDEN'));
        self::assertFalse($r->hasProperty('optionNames'));
        self::assertFalse($r->hasProperty('maxRetries'));
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function wantedCases(): iterable
    {
        yield 'console lock 0' => [['objectlock' => '0'], 'hb-console'];
        yield 'console governance' => [['objectlock' => 'GOVERNANCE:30'], 'hb-console'];
        yield 'console cors+versioning' => [['cors' => 1, 'versioning' => 1, 'objectlock' => '0'], 'hb-console'];
        yield 'credentials governance' => [['profile' => 'credentials', 'objectlock' => 'GOVERNANCE:30'], 'hb-credentials-archive'];
        yield 'credentials compliance' => [['profile' => 'credentials', 'objectlock' => 'COMPLIANCE:30'], 'hb-credentials-archive'];
        yield 'credentials days' => [['profile' => 'credentials', 'objectlock' => '30'], 'hb-credentials-archive'];
        yield 'credentials app' => [['profile' => 'credentials', 'objectlock' => 'APP'], 'hb-credentials-app'];
        yield 'credentials app ignores options' => [['profile' => 'credentials', 'cors' => 1, 'versioning' => 1, 'objectlock' => 'APP'], 'hb-credentials-app'];
    }

    /** @param array<string,mixed> $opts */
    #[DataProvider('wantedCases')]
    public function testWantedIsExactlyOneRole(array $opts, string $exp): void
    {
        $c = new Config();
        self::assertSame([$exp], Roles::wanted($c, DesiredState::fromOptions($opts, $c)));
    }

    public function testRoleNames(): void
    {
        $c = new Config(prefix: 'x');
        self::assertSame('x-console', Roles::name($c, Roles::CONSOLE));
        self::assertSame('x-credentials-archive', Roles::name($c, Roles::CREDENTIALS_ARCHIVE));
        self::assertSame('x-credentials-app', Names::role($c, 'credentials-app'));
    }

    public function testUnknownRoleKeyRefused(): void
    {
        foreach (['std', 'cors', 'versions', 'credentials', 'retention', 'credentials_app'] as $old) {
            try {
                Names::role(new Config(), $old);
                self::fail("key accepted: $old");
            } catch (\InvalidArgumentException $e) {
                self::assertSame('Unknown role key', $e->getMessage());
            }
        }
    }

    private const NO_OBJECT_LOCK = ['s3:PutBucketObjectLockConfiguration', 's3:PutObjectRetention', 's3:PutObjectLegalHold',
        's3:BypassGovernanceRetention'];

    public function testDefaultRoleNamesAreUnchangedWithoutAdjustment(): void
    {
        $c = new Config();
        self::assertSame('hb-console', Roles::name($c, Roles::CONSOLE));
        self::assertSame('hb-credentials-archive', Roles::name($c, Roles::CREDENTIALS_ARCHIVE));
        self::assertSame('hb-credentials-app', Roles::name($c, Roles::CREDENTIALS_APP));
    }

    public function testRemovedActionsLeaveTheConsoleRoleAndRenameIt(): void
    {
        $c = new Config(roleRemove: self::NO_OBJECT_LOCK);
        $console = Roles::definitions($c)[Roles::CONSOLE];
        foreach (self::NO_OBJECT_LOCK as $a) {
            self::assertNotContains($a, $console);
        }
        self::assertContains('s3:PutBucketVersioning', $console);
        self::assertContains('maxiofs:TenantAdmin', $console);
        $final = self::sorted(array_diff(self::CONSOLE_EXPECTED, self::NO_OBJECT_LOCK));
        self::assertSame('hb-console-' . substr(hash('sha256', implode(',', $final)), 0, 8), Roles::name($c, Roles::CONSOLE));
    }

    public function testSameFinalListGivesTheSameName(): void
    {
        $a = new Config(roleRemove: ['s3:PutObjectRetention', 's3:PutBucketObjectLockConfiguration']);
        $b = new Config(roleRemove: ['s3:PutBucketObjectLockConfiguration', 's3:PutObjectRetention', 's3:PutObjectRetention']);
        self::assertSame(Roles::name($a, Roles::CONSOLE), Roles::name($b, Roles::CONSOLE));
        // An adjustment that leaves the list as it is keeps the default name.
        $same = new Config(roleRemove: ['s3:PutBucketWebsite']);
        self::assertSame('hb-console', Roles::name($same, Roles::CONSOLE));
    }

    public function testAddedActionIsGranted(): void
    {
        $c = new Config(roleAdd: ['s3:PutBucketPolicy']);
        self::assertContains('s3:PutBucketPolicy', Roles::definitions($c)[Roles::CONSOLE]);
        self::assertMatchesRegularExpression('/^hb-console-[0-9a-f]{8}\z/', Roles::name($c, Roles::CONSOLE));
        self::assertSame(['hb-console-' . substr(Roles::name($c, Roles::CONSOLE), -8)], Roles::wanted($c, DesiredState::fromOptions([], $c)));
    }

    /** @return iterable<string,array{string}> */
    public static function refusedActions(): iterable
    {
        yield 'wildcard' => ['s3:*'];
        yield 'iam' => ['iam:CreateUser'];
        yield 'sts' => ['sts:AssumeRole'];
        yield 'super admin' => ['MAXIOFS:superadmin'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedActions')]
    public function testWildcardIamStsAndSuperAdminAreRefused(string $action): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Action not allowed in a role: $action");
        Config::parseActions("s3:GetObject, $action");
    }

    public function testMalformedActionIsRefused(): void
    {
        foreach (['PutObject', 's3:', 's3:Put-Object', 'x:y:z'] as $bad) {
            try {
                Config::parseActions($bad);
                self::fail("accepted: $bad");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('Invalid action', $e->getMessage(), $bad);
            }
        }
    }

    public function testActionListsAcceptCommasSpacesAndNewLines(): void
    {
        self::assertSame(['s3:GetObject', 's3:PutObject', 's3:DeleteObject'],
            Config::parseActions(" s3:GetObject,s3:PutObject\n s3:DeleteObject ,, "));
        self::assertSame([], Config::parseActions('  '));
        $c = Config::fromArray(['role_remove' => 's3:PutObjectRetention s3:PutObjectLegalHold', 'role_add' => '']);
        self::assertSame(['s3:PutObjectRetention', 's3:PutObjectLegalHold'], $c->roleRemove);
        self::assertSame([], $c->roleAdd);
    }

    public function testTenantAdminCannotBeAddedOrRemoved(): void
    {
        foreach (['roleAdd', 'roleRemove'] as $list) {
            try {
                new Config(...[$list => ['maxiofs:tenantadmin']]);
                self::fail("accepted in $list");
            } catch (\InvalidArgumentException $e) {
                self::assertSame('maxiofs:TenantAdmin cannot be added or removed', $e->getMessage(), $list);
            }
        }
    }

    public function testRemovalIgnoresTheCaseOfActions(): void
    {
        $c = new Config(roleRemove: ['s3:putobjectretention']);
        self::assertNotContains('s3:PutObjectRetention', Roles::definitions($c)[Roles::CONSOLE]);
    }

    public function testRoleRemoveCannotEmptyARole(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('RoleRemove removes every action of role credentials-app');
        new Config(roleRemove: Config::CREDENTIALS_APP_ROLE);
    }

    public function testRoleRemoveIsCaseInsensitiveWhenCheckingForAnEmptyRole(): void
    {
        $this->expectExceptionMessage('RoleRemove removes every action of role credentials-archive');
        new Config(roleRemove: array_map('strtoupper', [...Config::CREDENTIALS_ARCHIVE_ROLE, ...Config::CREDENTIALS_APP_ROLE]));
    }

    public function testRoleRemoveOfSomeActionsIsAccepted(): void
    {
        $c = new Config(roleRemove: ['s3:PutObjectLegalHold']);
        $this->assertNotContains('s3:PutObjectLegalHold', Roles::definitions($c)[Roles::CREDENTIALS_APP]);
    }

    public function testRoleAddKeepsARoleAlive(): void
    {
        $c = new Config(roleAdd: ['s3:GetObject'], roleRemove: array_values(array_diff(Config::CREDENTIALS_APP_ROLE, ['s3:GetObject'])));
        $this->assertSame(['s3:GetObject'], Roles::definitions($c)[Roles::CREDENTIALS_APP]);
    }
}
