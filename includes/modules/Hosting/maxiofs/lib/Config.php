<?php
declare(strict_types=1);

namespace Maxiofs;

final class Config
{
    public const DEFAULT_VALUES = ['storage' => 0, 'buckets' => 1, 'keys' => 1, 'bandwidth' => 0, 'objectlock' => '0'];
    /** Actions of the "<prefix>-console" role: the customer manages data and bucket configuration, not buckets' access policies. */
    public const CONSOLE_ROLE = [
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
    /** S3 data access shared by both credentials roles: no administration, read-only Object Lock. */
    private const CREDENTIALS_COMMON = [
        's3:ListAllMyBuckets', 's3:ListBucket', 's3:GetBucketLocation', 's3:GetObject', 's3:PutObject',
        's3:DeleteObject', 's3:AbortMultipartUpload', 's3:ListMultipartUploadParts', 's3:ListBucketMultipartUploads',
        's3:GetObjectTagging', 's3:PutObjectTagging', 's3:DeleteObjectTagging',
        's3:GetBucketVersioning', 's3:ListBucketVersions', 's3:GetObjectVersion', 's3:DeleteObjectVersion',
        's3:GetBucketObjectLockConfiguration', 's3:GetObjectRetention', 's3:GetObjectLegalHold', 'maxiofs:GetBucketQuota',
    ];
    /**
     * Actions of the "<prefix>-credentials-archive" role (credentials profile with a retention period): web console
     * sign-in (console:Access only, no key management nor tenant administration) on top of the S3 data access.
     */
    public const CREDENTIALS_ARCHIVE_ROLE = [...self::CREDENTIALS_COMMON, 'console:Access', 's3:PutObjectLegalHold',
        's3:GetBucketLifecycle', 's3:PutBucketLifecycle', 's3:DeleteBucketLifecycle'];
    /** Actions of the "<prefix>-credentials-app" role (credentials profile with Object Lock APP). */
    public const CREDENTIALS_APP_ROLE = [...self::CREDENTIALS_COMMON, 's3:PutObjectRetention', 's3:PutObjectLegalHold',
        's3:RestoreObject'];

    /**
     * @param array<string,int|string> $defaults
     */
    public function __construct(
        public readonly string $prefix = 'hb',
        public readonly int $unitBytes = 1_000_000_000,
        public readonly array $defaults = self::DEFAULT_VALUES,
        public readonly array $roleAdd = [],
        public readonly array $roleRemove = [],
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,19}\z/', $prefix) !== 1) {
            throw new \InvalidArgumentException('Prefix must be a-z, 0-9 or -, 20 characters max');
        }
        if (!in_array($unitBytes, [1_000_000_000, 1_073_741_824], true)) {
            throw new \InvalidArgumentException('Storage unit must be 1000000000 or 1073741824');
        }
        foreach (self::parseActions(implode(' ', [...$roleAdd, ...$roleRemove])) as $a) {
            if (strtolower($a) === 'maxiofs:tenantadmin') {
                // The console role needs it to manage its tenant; the credentials roles must never get it.
                throw new \InvalidArgumentException('maxiofs:TenantAdmin cannot be added or removed');
            }
        }
        // A role without any action would let the customer sign in and be refused everything, without any message.
        $remove = array_map('strtolower', $roleRemove);
        $roles = [Roles::CONSOLE => self::CONSOLE_ROLE, Roles::CREDENTIALS_ARCHIVE => self::CREDENTIALS_ARCHIVE_ROLE,
            Roles::CREDENTIALS_APP => self::CREDENTIALS_APP_ROLE];
        foreach ($roles as $key => $actions) {
            $left = array_filter([...$actions, ...$roleAdd], static fn (string $a): bool => !in_array(strtolower($a), $remove, true));
            if ($left === []) {
                throw new \InvalidArgumentException('RoleRemove removes every action of role ' . $key);
            }
        }
    }

    /**
     * Actions of a RoleAdd / RoleRemove product option, separated by commas, spaces or new lines.
     * Refused: wildcards, iam:, sts: and maxiofs:SuperAdmin, which would make a customer an administrator of the
     * whole installation, and anything that is not service:Action.
     * @return list<string>
     */
    public static function parseActions(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $a) {
            $low = strtolower($a);
            if (str_contains($a, '*') || str_starts_with($low, 'iam:') || str_starts_with($low, 'sts:')
                || $low === 'maxiofs:superadmin') {
                throw new \InvalidArgumentException('Action not allowed in a role: ' . mb_substr($a, 0, 64));
            }
            if (preg_match('/^[A-Za-z0-9]+:[A-Za-z0-9]+\z/', $a) !== 1) {
                throw new \InvalidArgumentException('Invalid action in RoleAdd or RoleRemove: ' . mb_substr($a, 0, 64));
            }
            $out[] = $a;
        }
        return array_values(array_unique($out));
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        $defaults = self::DEFAULT_VALUES;
        foreach ($defaults as $k => $_) {
            if (isset($a['default_' . $k]) && $a['default_' . $k] !== '') {
                $defaults[$k] = $k === 'objectlock' ? trim((string) $a['default_' . $k]) : (int) $a['default_' . $k];
            }
        }
        return new self(
            prefix: (string) ($a['prefix'] ?? 'hb'),
            unitBytes: (int) ($a['unit_bytes'] ?? 1_000_000_000),
            defaults: $defaults,
            roleAdd: self::parseActions((string) ($a['role_add'] ?? '')),
            roleRemove: self::parseActions((string) ($a['role_remove'] ?? '')),
        );
    }
}
