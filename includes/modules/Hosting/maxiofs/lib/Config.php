<?php
declare(strict_types=1);

namespace Maxiofs;

final class Config
{
    public const FORBIDDEN = [
        's3:PutObjectRetention', 's3:PutBucketObjectLockConfiguration', 's3:BypassGovernanceRetention',
        's3:PutObjectLegalHold', 's3:*',
        's3:PutBucketPolicy', 's3:DeleteBucketPolicy', 's3:PutBucketAcl', 's3:PutObjectAcl',
        's3:PutBucketPublicAccessBlock', 'maxiofs:SuperAdmin', 'iam:*',
        's3:PutBucketReplication', 's3:PutReplicationConfiguration', 's3:PutBucketWebsite', 's3:DeleteBucketWebsite',
        's3:PutBucketNotification', 's3:PutBucketLogging', 's3:PutBucketOwnershipControls',
    ];
    public const DEFAULT_VALUES = ['storage' => 0, 'buckets' => 1, 'keys' => 1, 'cors' => 0, 'versioning' => 0, 'objectlock' => '0'];
    public const BASE = ['s3:ListBucket', 's3:GetBucketLocation', 's3:GetObject', 's3:PutObject', 's3:DeleteObject',
        's3:AbortMultipartUpload', 's3:ListMultipartUploadParts', 's3:ListBucketMultipartUploads',
        's3:GetObjectTagging', 's3:PutObjectTagging', 's3:DeleteObjectTagging',
        's3:GetBucketTagging', 's3:PutBucketTagging', 's3:DeleteBucketTagging',
        's3:GetEncryptionConfiguration', 's3:PutEncryptionConfiguration',
        's3:GetBucketLifecycle', 's3:PutBucketLifecycle', 's3:DeleteBucketLifecycle', 'maxiofs:GetBucketQuota'];
    public const CORS = ['s3:GetBucketCORS', 's3:PutBucketCORS', 's3:DeleteBucketCORS'];
    public const VERSIONING = ['s3:GetBucketVersioning', 's3:PutBucketVersioning', 's3:ListBucketVersions',
        's3:GetObjectVersion', 's3:DeleteObjectVersion'];
    /** Actions of the std role (fixed, outside the configurable BASE). */
    public const STD_FIXED = ['console:Access', 'console:ManageOwnKeys', 'maxiofs:TenantAdmin', 's3:ListAllMyBuckets',
        's3:CreateBucket', 's3:DeleteBucket'];
    /** Actions of the "<prefix>-credentials" role (credentials profile): S3 data access, read-only Object Lock, no console, no admin. */
    public const CREDENTIALS_ROLE = ['s3:ListAllMyBuckets', 's3:ListBucket', 's3:GetBucketLocation', 's3:GetObject', 's3:PutObject',
        's3:DeleteObject', 's3:AbortMultipartUpload', 's3:ListMultipartUploadParts', 's3:ListBucketMultipartUploads',
        's3:GetObjectTagging', 's3:PutObjectTagging', 's3:DeleteObjectTagging',
        's3:GetBucketVersioning', 's3:ListBucketVersions', 's3:GetObjectVersion', 's3:DeleteObjectVersion',
        's3:GetBucketObjectLockConfiguration', 's3:GetObjectRetention', 's3:GetObjectLegalHold', 'maxiofs:GetBucketQuota'];
    /** Actions of the "<prefix>-retention" role (credentials profile with Object Lock APP). */
    public const RETENTION_ROLE = ['s3:PutObjectRetention', 's3:PutObjectLegalHold', 's3:RestoreObject'];

    /** Action prefixes never accepted in the configurable base (administration, console). */
    private const REFUSED_PREFIXES = ['iam:', 'maxiofs:', 'console:'];
    /** Fragments (case-insensitive) of s3: actions never accepted in the configurable base. */
    private const REFUSED_S3_FRAGMENTS = ['policy', 'acl', 'objectlock', 'legalhold', 'bypass', 'replication', 'retention'];

    /**
     * @param array<string,int|string> $defaults
     * @param list<string> $baseActions
     */
    public function __construct(
        public readonly string $prefix = 'hb',
        public readonly int $unitBytes = 1_000_000_000,
        public readonly array $defaults = self::DEFAULT_VALUES,
        public readonly array $baseActions = self::BASE,
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,19}\z/', $prefix) !== 1) {
            throw new \InvalidArgumentException('Prefix must be a-z, 0-9 or -, 20 characters max');
        }
        if (!in_array($unitBytes, [1_000_000_000, 1_073_741_824], true)) {
            throw new \InvalidArgumentException('Storage unit must be 1000000000 or 1073741824');
        }
        foreach ($baseActions as $a) {
            if (str_contains($a, '*')) {
                throw new \InvalidArgumentException("Wildcard not allowed in a configuration action: $a");
            }
            if (!self::acceptableBaseAction($a)) {
                throw new \InvalidArgumentException("Action not allowed in the configuration: $a");
            }
        }
    }

    /**
     * Action allowed in the configurable base of the std role (case-insensitive comparisons): outside FORBIDDEN,
     * outside the iam:, maxiofs:, console: prefixes, and outside the s3: actions for policy, ACL, Object Lock, Legal Hold,
     * bypass, replication or retention. The Config::BASE actions remain allowed
     * (maxiofs:GetBucketQuota is one of them).
     */
    private static function acceptableBaseAction(string $a): bool
    {
        $l = strtolower(trim($a));
        if (in_array($l, array_map('strtolower', self::BASE), true)) {
            return true;
        }
        if (in_array($l, array_map('strtolower', self::FORBIDDEN), true)) {
            return false;
        }
        foreach (self::REFUSED_PREFIXES as $p) {
            if (str_starts_with($l, $p)) {
                return false;
            }
        }
        if (str_starts_with($l, 's3:')) {
            foreach (self::REFUSED_S3_FRAGMENTS as $f) {
                if (str_contains($l, $f)) {
                    return false;
                }
            }
        }
        return true;
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        $list = static fn (mixed $v, array $d): array => match (true) {
            is_array($v) => array_values(array_filter(array_map('trim', $v))),
            is_string($v) && trim($v) !== '' => array_values(array_filter(array_map('trim', explode(',', $v)))),
            default => $d,
        };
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
            baseActions: $list($a['base_actions'] ?? null, self::BASE),
        );
    }
}
