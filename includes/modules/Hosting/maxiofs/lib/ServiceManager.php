<?php
declare(strict_types=1);

namespace Maxiofs;

final class ServiceManager implements ReleaseTarget
{
    /**
     * Oldest MaxIOFS version supported: it enforces the tenant status for every user of the tenant, addresses users by
     * ID and carries the security fixes the module relies on.
     */
    public const MIN_MAXIOFS = '1.12.0';

    /** @var array<string,string> customer user name by service, resolved once per instance */
    private array $clientUsers = [];
    /** @var array<string,true> services whose customer user is verified in the service tenant */
    private array $verifiedUsers = [];
    /** @var array<string,string> MaxIOFS user ID of the customer user, by service */
    private array $userIds = [];
    /** @var array<string,array<string,array<string,mixed>>> users just created, by tenant then username, until their next read */
    private array $createdUsers = [];

    private bool $rolesEnsured = false;
    private bool $serverChecked = false;
    private ?string $serviceAccountId = null;

    public function __construct(
        private readonly ConsoleClient $admin,
        private readonly Config $c,
        private readonly ModuleLogger $log,
        private readonly ?string $lockDir = null,
        private readonly int $lockTimeout = 60,
        private readonly ClientProfile $profile = new ClientProfile(),
    ) {
    }

    /**
     * Creates or updates the 3 global roles (console, credentials-archive, credentials-app), shared by every service
     * whatever its profile. Only once per instance.
     * POST on an existing name is an upsert: it replaces the actions without 409.
     */
    public function ensureRoles(): void
    {
        if ($this->rolesEnsured) {
            return;
        }
        foreach (Roles::definitions($this->c) as $key => $actions) {
            $doc = ['Version' => '2012-10-17',
                'Statement' => [['Effect' => 'Allow', 'Action' => $actions, 'Resource' => '*']]];
            $name = Roles::name($this->c, $key);
            $this->admin->request('POST', '/iam/roles', [
                'name' => $name,
                'description' => "Role managed by the HostBill module ($key)",
                'permissions' => json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ]);
            $this->log->log('role.synced', ['role' => $name, 'actions' => count($actions)]);
        }
        $this->rolesEnsured = true;
    }

    /**
     * Runs $fn under the service lock (key = tenant name), reentrant within the process.
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function locked(string $sid, callable $fn): mixed
    {
        return ServiceLock::run($this->tenantName($sid), $fn, $this->lockTimeout, $this->lockDir);
    }

    /** Tenant name "<prefix>-<client id>-<service id>"; InvalidArgumentException when an id is not numeric (before any request). */
    private function tenantName(string $sid): string
    {
        return Names::tenant($this->c, $this->profile->clientId, $sid);
    }

    public static function checkQuotaDowngrade(array $tenant, DesiredState $s, int $unitBytes): void
    {
        $errs = [];
        $used = (int) ($tenant['current_storage_bytes'] ?? 0);
        if ($s->storageBytes > 0 && $used > $s->storageBytes) {
            $errs[] = sprintf('storage used %s GB > new quota %s GB',
                self::fmt($used / $unitBytes), self::fmt($s->storageBytes / $unitBytes));
        }
        if ((int) ($tenant['current_buckets'] ?? 0) > $s->maxBuckets) {
            $errs[] = sprintf('buckets used %d > new quota %d', $tenant['current_buckets'], $s->maxBuckets);
        }
        if ((int) ($tenant['current_access_keys'] ?? 0) > $s->maxAccessKeys) {
            $errs[] = sprintf('keys used %d > new quota %d', $tenant['current_access_keys'], $s->maxAccessKeys);
        }
        if ($errs !== []) {
            throw new MaxiofsError(MaxiofsError::QUOTA, 'Reduction refused, nothing was changed: ' . implode(' ; ', $errs));
        }
    }

    public function findTenant(string $sid): ?array
    {
        $name = $this->tenantName($sid);
        return self::tenantNamed($this->admin->request('GET', '/tenants'), $name);
    }

    /** @param array<mixed> $tenants rows of GET /tenants @return array<string,mixed>|null */
    private static function tenantNamed(array $tenants, string $name): ?array
    {
        foreach ($tenants as $t) {
            if (is_array($t) && ($t['name'] ?? null) === $name) {
                return $t;
            }
        }
        return null;
    }

    /**
     * Checks a bucket name before any write: S3 rules, then availability (names are global
     * in MaxIOFS). A bucket with the same name in OUR tenant ($tenantId) is a replay, hence accepted.
     */
    public function assertBucketNameAvailable(string $name, ?string $tenantId = null): void
    {
        if (!Names::validBucketName($name)) {
            throw new MaxiofsError(MaxiofsError::INVALID,
                'Invalid bucket name: 3 to 63 characters, lowercase letters, digits, dots and hyphens');
        }
        foreach ($this->allBuckets() as $b) {
            if (($b['name'] ?? null) === $name && ($tenantId === null || self::bucketTenant($b) !== $tenantId)) {
                throw new MaxiofsError(MaxiofsError::CONFLICT, sprintf('Bucket name %s is already taken: choose another one', self::safeName($name)));
            }
        }
    }

    /** Name entered by the customer, made harmless before entering a message (HTML escaped, 63 characters at most). */
    private static function safeName(string $name): string
    {
        return htmlspecialchars(mb_substr($name, 0, 63), ENT_QUOTES);
    }

    /**
     * Creates (or replays) the service: tenant, global roles, customer user (console password $password, sent
     * only at creation), bucket $firstBucket (null = none: nothing is created, whatever the profile), then synchronization.
     * Console profile: no access key, the customer creates their own in the MaxIOFS console.
     * Credentials profile: with a console (DesiredState::hasConsole()) $password is given to the user like the console
     * profile; without console (Object Lock APP) $password is ignored and the user gets a random password, never
     * returned, stored nor logged. The single bucket is created only when $firstBucket is given
     * and the tenant has none yet; the key is handled by ensureKey().
     * @return array{tenantId:string,user:string,bucket:?string,created:bool} created = user created by this call
     */
    public function provision(string $sid, DesiredState $s, ?string $firstBucket, #[\SensitiveParameter] string $password): array
    {
        return $this->locked($sid, fn () => $this->provisionUnlocked($sid, $s, $firstBucket, $password));
    }

    /** @return array{tenantId:string,user:string,bucket:?string,created:bool} */
    private function provisionUnlocked(string $sid, DesiredState $s, ?string $bucket, #[\SensitiveParameter] string $password): array
    {
        $credentialsProfile = $s->profile->isCredentials();
        $kept = null;   // credentials profile: bucket the tenant already holds, kept as the single bucket
        $tenant = $this->findTenant($sid);
        if ($tenant !== null) {
            // Safeguards before any write: a decrease below usage and a taken bucket name change nothing.
            self::checkQuotaDowngrade($this->admin->request('GET', '/tenants/' . rawurlencode((string) $tenant['id'])),
                $s, $this->c->unitBytes);
            if ($credentialsProfile) {
                // Single-bucket tenant that already has its bucket (replay, or option renamed since): keep it, so the
                // requested name is neither checked nor created (it may now be taken elsewhere).
                $names = array_column($this->tenantBuckets((string) $tenant['id']), 'name');
                if ($names !== []) {
                    $kept = in_array($bucket, $names, true) ? $bucket : (string) $names[0];
                }
            }
            if ($bucket !== null && $kept === null) {
                $this->assertBucketNameAvailable($bucket, (string) $tenant['id']);
            }
        } else {
            if ($bucket !== null) {
                $this->assertBucketNameAvailable($bucket);
            }
            // A customer username held elsewhere is refused before the tenant is created.
            $this->assertUsernameFree($this->clientUser($sid), '');
            $tenant = $this->createTenant($sid, $s);
        }
        $tid = (string) $tenant['id'];
        $this->ensureRoles();
        $user = $this->clientUser($sid, $tid);
        // Without console (credentials profile with Object Lock APP): null password = random one generated by
        // ensureClientUser, known to nobody.
        $created = $this->ensureClientUser($user, $sid, $tid, Roles::wanted($this->c, $s),
            $s->hasConsole() ? $password : null, true, $credentialsProfile) === 'created';

        if ($kept !== null) {
            $bucket = $kept;
        } elseif ($bucket !== null && !in_array($bucket, array_column($this->tenantBuckets($tid), 'name'), true)) {
            $this->createManagedBucket($tid, $bucket, $s->lock);
        }
        $this->sync($sid, $s);
        return ['tenantId' => $tid, 'user' => $user, 'bucket' => $bucket, 'created' => $created];
    }

    /**
     * Applies the desired state under the service lock (key = tenant name). Never creates a bucket.
     * $password: stored console password (option2 detail), given to the customer user if it must be recreated;
     * null = random password, to be reset. A user recreated in an inactive tenant is created inactive.
     * Credentials profile without console (Object Lock APP): $password is ignored (random password); a tenant without
     * bucket only raises an alert.
     * The tenant description is repaired for every profile.
     * @return list<string> alerts for the admin
     */
    public function sync(string $sid, DesiredState $s, #[\SensitiveParameter] ?string $password = null): array
    {
        return $this->locked($sid, fn () => $this->syncUnlocked($sid, $s, $password));
    }

    /** @return list<string> */
    private function syncUnlocked(string $sid, DesiredState $s, #[\SensitiveParameter] ?string $password): array
    {
        $alerts = [];
        $tenant = $this->findTenant($sid) ?? throw new MaxiofsError(MaxiofsError::NOT_FOUND, "Tenant of service $sid not found");
        $tid = (string) $tenant['id'];
        $full = $this->admin->request('GET', '/tenants/' . rawurlencode($tid));
        self::checkQuotaDowngrade($full, $s, $this->c->unitBytes);
        $credentialsProfile = $s->profile->isCredentials();
        // Customer user read before any write: a console/credentials profile change is refused without touching anything.
        $user = $this->clientUser($sid, $tid);
        $known = $this->readClientUser($user, $tid, $credentialsProfile);
        $want = $s->quotaPayload();
        $have = ['maxStorageBytes' => (int) ($full['max_storage_bytes'] ?? -1), 'maxBuckets' => (int) ($full['max_buckets'] ?? -1),
            'maxAccessKeys' => (int) ($full['max_access_keys'] ?? -1),
            // GET /tenants/{id} returns max_bandwidth_bytes_per_sec; an explicit 0 on PUT resets it to unlimited.
            'maxBandwidthBytesPerSec' => (int) ($full['max_bandwidth_bytes_per_sec'] ?? -1)];
        // A single write on the tenant (quotas and displayed name): less risk of SQLITE_BUSY.
        $update = $want !== $have ? $want : [];
        if ($this->profile->displayName !== '' && ($full['display_name'] ?? null) !== $this->profile->displayName) {
            $update['displayName'] = $this->profile->displayName;
        }
        // GET /tenants/{id} returns the auth.Tenant struct: `description` (internal/auth/manager.go:206, console_api.go:4462).
        $description = $this->description($sid);
        if (($full['description'] ?? null) !== $description) {
            $update['description'] = $description;
        }
        if ($update !== []) {
            $this->admin->request('PUT', '/tenants/' . rawurlencode($tid), $update);
            if ($want !== $have) {
                $this->log->log('tenant.quotas', ['service' => $sid, 'from' => $have, 'to' => $want]);
            }
            if (isset($update['displayName'])) {
                $this->log->log('tenant.display_name', ['service' => $sid]);
            }
            if (isset($update['description'])) {
                $this->log->log('tenant.description', ['service' => $sid]);
            }
        }
        $this->ensureRoles();
        $active = strtolower((string) ($full['status'] ?? $tenant['status'] ?? 'active')) !== 'inactive';
        $status = $this->ensureClientUser($user, $sid, $tid, Roles::wanted($this->c, $s),
            $s->hasConsole() ? $password : null, $active, $credentialsProfile, $known);
        if ($status === 'created' && $credentialsProfile) {
            $alerts[] = match (true) {
                !$s->hasConsole() => "Customer user $user missing: recreated, S3 key to regenerate",
                $password !== null && $password !== '' => "Customer user $user missing: recreated with the stored console password, S3 key to regenerate",
                default => "Customer user $user missing: recreated with an unknown console password, to be reset, S3 key to regenerate",
            };
        } elseif ($status === 'created') {
            $alerts[] = $password !== null && $password !== ''
                ? "Customer user $user missing: recreated with the stored console password"
                : "Customer user $user missing: recreated with an unknown console password, to be reset";
        } elseif ($status === 'repaired') {
            $alerts[] = "Roles of customer user $user fixed";
        }

        $all = $this->allBuckets();
        // Console profile: the customer may create Object Lock buckets and change their rule, so no class alert.
        foreach ($credentialsProfile ? self::inTenant($all, $tid) : [] as $b) {
            $lock = $this->bucketLock($b, $tid);
            if (empty($lock['objectLockEnabled'])) {
                continue;
            }
            $alert = self::lockClassAlert((string) $b['name'], $lock, $s->lock);
            if ($alert !== null) {
                $alerts[] = $alert;
            }
        }
        // The module creates a bucket only at Create, when a name was entered: never from a synchronization.
        if ($credentialsProfile && self::inTenant($all, $tid) === []) {
            $alerts[] = 'No bucket';
        }
        foreach ($alerts as $a) {
            $this->log->log('alert', ['service' => $sid, 'message' => $a]);
        }
        return $alerts;
    }

    /**
     * Difference between the Object Lock class of an existing bucket and that of the plan: alert, never a write
     * (the class only applies to new managed buckets).
     * @param array<string,mixed> $lock
     */
    private static function lockClassAlert(string $bucket, array $lock, LockMode $want): ?string
    {
        $ret = $lock['rule']['defaultRetention'] ?? null;
        $mode = is_array($ret) ? strtoupper((string) ($ret['mode'] ?? '')) : '';
        $days = is_array($ret) ? (int) ($ret['days'] ?? 0) : 0;
        $have = $mode === '' && $days === 0 ? 'no default retention' : trim($mode . ' ' . $days . ' d');
        $same = $want->mode === LockMode::APP
            ? $have === 'no default retention'
            : $mode === $want->mode && $days === $want->days;
        return $same ? null : sprintf('Bucket %s: different Object Lock class (existing: %s; configured: %s), '
            . 'applied to new buckets only', $bucket, $have, $want->label());
    }

    /**
     * Refuses (INVALID) a MaxIOFS older than MIN_MAXIOFS, before any write: an older server ignores the tenant status,
     * so a suspension would leave the customer's access open. Read once per instance; a pre-release suffix is ignored.
     */
    public function assertSupportedServer(): void
    {
        if ($this->serverChecked) {
            return;
        }
        self::assertSupportedVersion($this->admin->serverVersion());
        $this->serverChecked = true;
    }

    /** Refuses (INVALID) a MaxIOFS version older than MIN_MAXIOFS ("1.12.1-nightly-abc" counts as 1.12.1). */
    public static function assertSupportedVersion(string $found): void
    {
        $plain = preg_match('/^\d+\.\d+\.\d+/', ltrim($found, 'vV'), $m) === 1 ? $m[0] : '';
        if ($plain === '' || version_compare($plain, self::MIN_MAXIOFS, '<')) {
            throw new MaxiofsError(MaxiofsError::INVALID, sprintf('MaxIOFS %s or later is required (found %s)',
                self::MIN_MAXIOFS, $found !== '' ? $found : 'unknown version'));
        }
    }

    /**
     * Suspends the service: the tenant becomes inactive, which stops every user of the tenant (console, access keys,
     * presigned URLs, share links). No user is changed: MaxIOFS keeps a tenant's last administrator active.
     */
    public function suspend(string $sid): void
    {
        $this->locked($sid, function () use ($sid): void {
            $this->assertSupportedServer();
            $this->suspendTenant($sid, $this->tenantId($sid));
        });
    }

    private function suspendTenant(string $sid, string $tid): void
    {
        $this->admin->request('PUT', '/tenants/' . rawurlencode($tid), ['status' => 'inactive']);
        $this->log->log('service.suspended', ['service' => $sid]);
    }

    /**
     * Reactivates the service: the tenant first, then the users in $users, disabled by an earlier module version
     * ([] = the customer user alone, verified in the tenant, only if it is inactive). A name no longer in the tenant
     * is ignored and logged.
     * @param list<string> $users
     */
    public function unsuspend(string $sid, array $users): void
    {
        $this->locked($sid, fn () => $this->unsuspendUnlocked($sid, $users));
    }

    /** @param list<string> $users */
    private function unsuspendUnlocked(string $sid, array $users): void
    {
        $tid = $this->tenantId($sid);
        if ($users === []) {
            // Read now, before any write: the customer user only, if it is inactive. A customer user the customer
            // deleted does not keep the tenant inactive.
            $user = $this->clientUser($sid, $tid);
            $row = $this->findTenantUser($tid, $user);
            if ($row === null) {
                $this->log->log('user.unsuspend_skipped', ['user' => $user]);
            }
            $ids = $row === null || strtolower((string) ($row['status'] ?? '')) === 'active' ? [] : [$user => self::userId($row)];
        } else {
            $present = [];
            foreach ($this->tenantUsers($tid) as $u) {
                $present[$u['username']] = self::userId($u);
            }
            $ids = [];
            foreach (array_values(array_unique($users)) as $name) {
                if (isset($present[$name])) {
                    $ids[$name] = $present[$name];
                } else {
                    $this->log->log('user.unsuspend_skipped', ['user' => $name]);
                }
            }
        }
        $names = array_keys($ids);
        $this->admin->request('PUT', '/tenants/' . rawurlencode($tid), ['status' => 'active']);
        foreach ($ids as $id) {
            $this->admin->request('PUT', '/users/' . rawurlencode((string) $id), ['status' => 'active']);
        }
        $this->log->log('service.unsuspended', ['service' => $sid, 'users' => $names]);
    }

    /**
     * Tenant users (GET /tenants/{t}/users); those of another tenant are ignored.
     * @return list<array<string,mixed>> each with a text `username`
     */
    private function tenantUsers(string $tid): array
    {
        $rows = $this->admin->request('GET', '/tenants/' . rawurlencode($tid) . '/users');
        return array_values(array_filter($rows, static fn ($u) => is_array($u) && is_string($u['username'] ?? null)
            && $u['username'] !== '' && (string) ($u['tenantId'] ?? $u['tenant_id'] ?? '') === $tid));
    }

    /**
     * Termination: suspend, then `DELETE /tenants/{id}?force=true`, the module's only forced call. Everything the
     * tenant owns is deleted; MaxIOFS refuses while a legal hold or an unexpired COMPLIANCE retention remains, and
     * the tenant then stays suspended.
     * @return array{deleted:bool,report:string}
     */
    public function terminate(string $sid): array
    {
        return $this->locked($sid, function () use ($sid): array {
            $this->assertSupportedServer();
            return $this->terminateUnlocked($sid);
        });
    }

    /** @return array{deleted:bool,report:string} */
    private function terminateUnlocked(string $sid): array
    {
        $name = $this->tenantName($sid);
        $tenants = $this->admin->request('GET', '/tenants');
        $tenant = self::tenantNamed($tenants, $name);
        if ($tenant === null) {
            // Fail-closed: a tenant of a pre-release service ("<prefix>-<service id>") is never reported as deleted
            // nor deleted by the module (no fallback on the old name).
            $legacy = Names::legacyTenant($this->c, $sid);
            if (self::tenantNamed($tenants, $legacy) !== null) {
                return $this->terminateRefused($sid, "Legacy tenant $legacy found: delete it manually in the MaxIOFS console");
            }
            return ['deleted' => true, 'report' => 'Tenant already absent'];
        }
        $tid = (string) $tenant['id'];
        $this->suspendTenant($sid, $tid);
        // Only used for the log counts: a failure here must not block the deletion.
        try {
            $buckets = $this->tenantBuckets($tid);
        } catch (MaxiofsError) {
            $buckets = null;
        }
        try {
            $this->admin->requestRaw('DELETE', '/tenants/' . rawurlencode($tid) . '?force=true');
        } catch (MaxiofsError $e) {
            if ($e->type === MaxiofsError::NETWORK) {
                return $this->terminateRefused($sid, 'Deletion state unknown (network error), tenant may be deleted: check manually');
            }
            $reason = (string) Redactor::redact($e->getMessage());
            if ($e->httpStatus === 409 && str_contains(strtolower($reason), 'legal hold')) {
                // MaxIOFS keeps a tenant while a legal hold or an unexpired COMPLIANCE retention protects an object.
                return $this->terminateRefused($sid, 'Nothing was deleted and the tenant is suspended: lift the legal holds '
                    . 'or wait for the end of the COMPLIANCE retention, then run Terminate again. ' . $reason);
            }
            return $this->terminateRefused($sid, 'Deletion refused by MaxIOFS, tenant left suspended: ' . $reason);
        }
        $locked = $buckets === null ? null : 0;
        foreach ($buckets ?? [] as $b) {
            $lock = $b['objectLock'] ?? $b['object_lock'] ?? null;
            if (is_array($lock) && ($lock['objectLockEnabled'] ?? null) === true) {
                $locked++;
            }
        }
        $this->log->log('service.terminated', ['service' => $sid, 'tenant' => $tid, 'force' => true,
            'buckets' => $buckets === null ? null : count($buckets), 'lockedBuckets' => $locked]);
        return ['deleted' => true, 'report' => 'Tenant deleted'];
    }

    /** @return array{deleted:bool,report:string} */
    private function terminateRefused(string $sid, string $report): array
    {
        $this->log->log('service.terminate_refused', ['service' => $sid, 'report' => $report]);
        return ['deleted' => false, 'report' => $report];
    }

    /**
     * Changes the console password of the customer user (PUT /users/{u}/password {newPassword}, console_api.go:3907-3933:
     * an admin does not need the current password). Never logged.
     */
    public function changePassword(string $sid, #[\SensitiveParameter] string $password): void
    {
        if (mb_strlen($password) < 8) {
            throw new \InvalidArgumentException('The password must be at least 8 characters long');
        }
        if (strlen($password) > 72) {
            // MaxIOFS stores passwords with bcrypt, which takes 72 bytes at most.
            throw new \InvalidArgumentException('The password must be at most 72 bytes long');
        }
        $this->locked($sid, function () use ($sid, $password): void {
            $user = $this->tenantClientUser($sid);
            $this->admin->request('PUT', '/users/' . rawurlencode($this->userIds[$sid]) . '/password', ['newPassword' => $password]);
            $this->log->log('user.password_changed', ['service' => $sid, 'user' => $user]);
        });
    }

    /**
     * "Release legal holds" on a suspended service, under the service lock (see LegalHoldRelease).
     * @param array<string,mixed>|null $state resume state of the previous click
     * @param \Closure(string,string):S3Client $s3 S3 client for an access key and its secret
     * @return array{state: ?array<string,mixed>, cut: bool, released: int, checked: int, done: bool,
     *               compliance: array{count:int, until:?string}}
     */
    public function releaseLegalHolds(string $sid, ?array $state, \Closure $s3, float $budget = 20.0, ?\Closure $now = null): array
    {
        return $this->locked($sid, function () use ($sid, $state, $s3, $budget, $now): array {
            $this->assertSupportedServer();
            return (new LegalHoldRelease($this, $s3, $this->log, $now ?? static fn (): float => microtime(true), $budget))
                ->run($sid, $state);
        });
    }

    public function tenantIdOf(string $sid): string
    {
        return $this->tenantId($sid);
    }

    public function customerUserRow(string $sid): ?array
    {
        $tid = $this->tenantId($sid);
        return $this->findTenantUser($tid, $this->clientUser($sid, $tid));
    }

    public function customerRoleActions(array $userRow): array
    {
        $roles = array_map('strval', (array) ($userRow['roles'] ?? []));
        foreach (Roles::definitions($this->c) as $key => $actions) {
            if (in_array(Roles::name($this->c, $key), $roles, true)) {
                return array_map('strtolower', $actions);
            }
        }
        return [];
    }

    public function bucketNames(string $tid): array
    {
        $names = [];
        foreach ($this->tenantBuckets($tid) as $b) {
            if (is_string($b['name'] ?? null) && $b['name'] !== '') {
                $names[] = $b['name'];
            }
        }
        return $names;
    }

    /**
     * Before the legal holds are released: every key of every tenant user is deleted, the customer gets a random
     * console password that nobody knows, and the other users of the tenant are disabled. The service is then no
     * longer usable as it was: it is meant to be terminated.
     */
    public function cutCustomerAccess(string $sid, string $tid): void
    {
        $customer = $this->clientUser($sid, $tid);
        $rows = $this->tenantUsers($tid);
        $keys = 0;
        foreach ($rows as $u) {
            $id = rawurlencode(self::userId($u));
            foreach (self::keyIds($this->admin->request('GET', '/users/' . $id . '/access-keys')) as $k) {
                $this->admin->requestRaw('DELETE', '/users/' . $id . '/access-keys/' . rawurlencode($k));
                $keys++;
            }
        }
        $disabled = 0;
        foreach ($rows as $u) {
            $id = rawurlencode(self::userId($u));
            if ($u['username'] === $customer) {
                $this->admin->request('PUT', '/users/' . $id . '/password', ['newPassword' => Names::consolePassword()]);
            } elseif (strtolower((string) ($u['status'] ?? '')) === 'active') {
                $this->admin->request('PUT', '/users/' . $id, ['status' => 'inactive']);
                $disabled++;
            }
        }
        $this->log->log('service.access_cut', ['service' => $sid, 'keysDeleted' => $keys, 'usersDisabled' => $disabled]);
    }

    public function setTenantActive(string $tid, bool $active): void
    {
        $this->admin->request('PUT', '/tenants/' . rawurlencode($tid), ['status' => $active ? 'active' : 'inactive']);
        $this->log->log('tenant.status', ['tenant' => $tid, 'status' => $active ? 'active' : 'inactive']);
    }

    public function createServiceKey(): array
    {
        $k = $this->admin->request('POST', '/users/' . rawurlencode($this->serviceAccountId()) . '/access-keys');
        $access = is_scalar($k['accessKey'] ?? null) ? (string) $k['accessKey'] : '';
        $secret = is_scalar($k['secretKey'] ?? null) ? (string) $k['secretKey'] : '';
        if ($access === '' || $secret === '') {
            throw new MaxiofsError(MaxiofsError::INVALID, 'MaxIOFS did not return the temporary key of the service account');
        }
        $this->log->log('key.service_created', ['accessKey' => $access]);
        return ['accessKey' => $access, 'secretKey' => $secret];
    }

    public function deleteServiceKey(string $accessKey): void
    {
        $this->admin->requestRaw('DELETE', '/users/' . rawurlencode($this->serviceAccountId()) . '/access-keys/' . rawurlencode($accessKey));
        $this->log->log('key.service_deleted', ['accessKey' => $accessKey]);
    }

    public function createCustomerKey(string $sid): array
    {
        return $this->createKeyUnlocked($sid);
    }

    public function deleteCustomerKey(string $sid, string $accessKey): void
    {
        $this->deleteKeysUnlocked($sid, [['id' => $accessKey]]);
    }

    /** MaxIOFS ID of the module's service account (GET /auth/me), read once. */
    private function serviceAccountId(): string
    {
        if ($this->serviceAccountId === null) {
            $me = $this->admin->request('GET', '/auth/me');
            $id = is_scalar($me['id'] ?? null) ? (string) $me['id'] : '';
            if ($id === '') {
                throw new MaxiofsError(MaxiofsError::INVALID, 'MaxIOFS did not return the id of the service account');
            }
            $this->serviceAccountId = $id;
        }
        return $this->serviceAccountId;
    }

    /** Row of the service tenant (GET /tenants/{id}), shared by usage() and space(). @return array<string,mixed> */
    private function tenantRow(string $sid): array
    {
        return $this->admin->request('GET', '/tenants/' . rawurlencode($this->tenantId($sid)));
    }

    /** @return array{storageBytes:int,buckets:int,keys:int} */
    public function usage(string $sid): array
    {
        $t = $this->tenantRow($sid);
        return ['storageBytes' => (int) ($t['current_storage_bytes'] ?? 0), 'buckets' => (int) ($t['current_buckets'] ?? 0),
            'keys' => (int) ($t['current_access_keys'] ?? 0)];
    }

    /**
     * Storage space of the service tenant: purchased (max_storage_bytes), used (current_storage_bytes)
     * and free (never negative), read from GET /tenants/{id}.
     * total 0 = unlimited: free is then 0, the caller shows "unlimited".
     * @return array{total:int,used:int,free:int}
     */
    public function space(string $sid): array
    {
        $t = $this->tenantRow($sid);
        $total = max(0, (int) ($t['max_storage_bytes'] ?? 0));
        $used = max(0, (int) ($t['current_storage_bytes'] ?? 0));
        return ['total' => $total, 'used' => $used, 'free' => $total === 0 ? 0 : max(0, $total - $used)];
    }

    /**
     * Figures of the Dashboard widget, read-only: buckets used and maximum (current_buckets, max_buckets), storage used and
     * purchased (current_storage_bytes, max_storage_bytes) of GET /tenants/{id}. A maximum of 0 means unlimited.
     * @return array{buckets:int,maxBuckets:int,used:int,total:int}
     */
    public function dashboard(string $sid): array
    {
        $t = $this->tenantRow($sid);
        return ['buckets' => max(0, (int) ($t['current_buckets'] ?? 0)), 'maxBuckets' => max(0, (int) ($t['max_buckets'] ?? 0)),
            'used' => max(0, (int) ($t['current_storage_bytes'] ?? 0)), 'total' => max(0, (int) ($t['max_storage_bytes'] ?? 0))];
    }

    /** @return list<array<string,mixed>> items {id, userId, status, createdAt}: `id` is the key identifier */
    public function listKeys(string $sid, ?string $tid = null): array
    {
        return array_values($this->admin->request('GET', '/users/' . rawurlencode($this->tenantClientUserId($sid, $tid)) . '/access-keys'));
    }

    /** Read-only: whether the given access key still exists for the service customer. Writes nothing. */
    public function hasKey(string $sid, string $accessKey): bool
    {
        return in_array($accessKey, self::keyIds($this->listKeys($sid)), true);
    }

    /** Deletes all access keys of the service customer; returns the number of keys deleted. */
    public function deleteAllKeys(string $sid): int
    {
        return $this->locked($sid, fn () => $this->deleteKeysUnlocked($sid, $this->listKeys($sid)));
    }

    /**
     * Ensures the single access key of a credentials-profile service, under the service lock, on the customer
     * user verified in the service tenant. The stored key is kept (null) if it is among the user's keys and its secret
     * is stored in HostBill: only the other keys are deleted. Otherwise every key is deleted (an existing secret cannot
     * be read again, and the tenant allows one key) and a new one is created. The profile is not checked here: the caller refuses
     * services that are not credentials-profile. The returned secret is never logged.
     * @return array{accessKey:string,secretKey:string}|null
     */
    public function ensureKey(string $sid, ?string $storedAccessKey, bool $secretStored): ?array
    {
        return $this->locked($sid, function () use ($sid, $storedAccessKey, $secretStored): ?array {
            $keys = $this->listKeys($sid);
            if ($secretStored && $storedAccessKey !== null && in_array($storedAccessKey, self::keyIds($keys), true)) {
                $this->deleteKeysUnlocked($sid, array_values(array_filter($keys,
                    static fn ($k) => self::keyIds([$k]) !== [$storedAccessKey])));
                return null;
            }
            $this->deleteKeysUnlocked($sid, $keys);
            return $this->createKeyUnlocked($sid);
        });
    }

    /**
     * Deletes every key of the customer user and creates one, under the service lock (admin command "Regenerate key").
     * The returned secret is never logged.
     * @return array{accessKey:string,secretKey:string}
     */
    public function regenerateKey(string $sid): array
    {
        return $this->locked($sid, function () use ($sid): array {
            $this->deleteKeysUnlocked($sid, $this->listKeys($sid));
            return $this->createKeyUnlocked($sid);
        });
    }

    /**
     * Creates one key for the customer user. A response without accessKey or secretKey is an error (INVALID): the key
     * may exist in MaxIOFS without a known secret (orphan), the caller must store nothing; the next Create replay
     * or "Regenerate key" deletes it and creates a new one.
     * @return array{accessKey:string,secretKey:string}
     */
    private function createKeyUnlocked(string $sid): array
    {
        $k = $this->admin->request('POST', '/users/' . rawurlencode($this->tenantClientUserId($sid)) . '/access-keys');
        $access = is_scalar($k['accessKey'] ?? null) ? (string) $k['accessKey'] : '';
        $secret = is_scalar($k['secretKey'] ?? null) ? (string) $k['secretKey'] : '';
        if ($access === '' || $secret === '') {
            $this->log->log('key.incomplete', ['service' => $sid, 'accessKey' => $access]);
            throw new MaxiofsError(MaxiofsError::INVALID,
                "MaxIOFS did not return the id or the secret of the created key: regenerate the key");
        }
        $this->log->log('key.created', ['service' => $sid, 'accessKey' => $access]);
        return ['accessKey' => $access, 'secretKey' => $secret];
    }

    /**
     * Key identifiers of a GET /users/{u}/access-keys list (`id`, otherwise `accessKey`); empty ones are skipped.
     * @param list<mixed> $keys
     * @return list<string>
     */
    private static function keyIds(array $keys): array
    {
        $ids = [];
        foreach ($keys as $k) {
            $id = is_array($k) ? (string) ($k['id'] ?? $k['accessKey'] ?? '') : '';
            if ($id !== '') {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /** @param list<mixed> $keys keys already listed for the service customer */
    private function deleteKeysUnlocked(string $sid, array $keys): int
    {
        $user = rawurlencode($this->tenantClientUserId($sid));
        $n = 0;
        foreach (self::keyIds($keys) as $id) {
            $this->admin->requestRaw('DELETE', '/users/' . $user . '/access-keys/' . rawurlencode($id));
            $this->log->log('key.deleted', ['service' => $sid, 'accessKey' => $id]);
            $n++;
        }
        return $n;
    }

    /**
     * Name of the service customer user. A user "<prefix>-<sid>" that exists in the service tenant
     * (service created before this fix) is kept: never renamed. Otherwise: the retained name (option1 detail), then
     * the HostBill identifier, if they satisfy Names::validClientUser; failing that "<prefix>-<sid>".
     * $tid: service tenant if already known (avoids a read).
     */
    public function clientUser(string $sid, ?string $tid = null): string
    {
        if (isset($this->clientUsers[$sid])) {
            return $this->clientUsers[$sid];
        }
        $legacy = Names::clientUser($this->c, $sid);
        $wanted = null;
        foreach ([$this->profile->storedUser, $this->profile->hostbillUser] as $name) {
            if ($name === $legacy) {
                return $this->clientUsers[$sid] = $legacy;
            }
            if (Names::validClientUser($this->c, $name)) {
                $wanted = $name;
                break;
            }
        }
        if ($wanted === null) {
            return $this->clientUsers[$sid] = $legacy;
        }
        if ($tid === null) {
            $t = $this->findTenant($sid);
            $tid = $t === null ? null : (string) $t['id'];
        }
        if ($tid !== null) {
            $u = $this->findTenantUser($tid, $legacy);
            if ($u !== null) {
                $this->verified($sid, $u);
                return $this->clientUsers[$sid] = $legacy;
            }
        }
        return $this->clientUsers[$sid] = $wanted;
    }

    /**
     * Service customer user, verified in the service tenant: refuses (CONFLICT) a user of another
     * tenant before any write (HostBill name or "<prefix>-<sid>" taken from another tenant). Verified once per service.
     */
    private function tenantClientUser(string $sid, ?string $tid = null): string
    {
        if (isset($this->verifiedUsers[$sid])) {
            return $this->clientUsers[$sid];
        }
        $tid ??= $this->tenantId($sid);
        $user = $this->clientUser($sid, $tid);
        if (!isset($this->verifiedUsers[$sid])) {
            $u = $this->findTenantUser($tid, $user);
            if ($u === null) {
                $this->assertUsernameFree($user, $tid);
                throw new MaxiofsError(MaxiofsError::NOT_FOUND, "Customer user $user not found in the service tenant");
            }
            $this->verified($sid, $u);
        }
        return $user;
    }

    /** MaxIOFS ID of the service customer user, verified in the service tenant. */
    private function tenantClientUserId(string $sid, ?string $tid = null): string
    {
        $this->tenantClientUser($sid, $tid);
        return $this->userIds[$sid];
    }

    /** @param array<string,mixed> $u row of the customer user, read in the service tenant */
    private function verified(string $sid, array $u): void
    {
        $this->verifiedUsers[$sid] = true;
        $this->userIds[$sid] = self::userId($u);
    }

    /**
     * User of the tenant named $username (GET /tenants/{t}/users), or the user just created there; null if absent.
     * Users are addressed by ID: MaxIOFS gives new users an ID that differs from their name.
     * @return array<string,mixed>|null
     */
    private function findTenantUser(string $tid, string $username): ?array
    {
        if (isset($this->createdUsers[$tid][$username])) {
            // Only the read that follows the creation uses it: a cluster node may not list the user yet.
            $u = $this->createdUsers[$tid][$username];
            unset($this->createdUsers[$tid][$username]);
            return $u;
        }
        foreach ($this->tenantUsers($tid) as $u) {
            if ($u['username'] === $username) {
                return $u;
            }
        }
        return null;
    }

    /** ID of a user row; MaxIOFS versions whose rows lack it used the username as ID. @param array<string,mixed> $u */
    private static function userId(array $u): string
    {
        $id = is_scalar($u['id'] ?? null) ? (string) $u['id'] : '';
        return $id !== '' ? $id : (string) $u['username'];
    }

    /** Refuses (CONFLICT) a username held by a user of another tenant: usernames are unique across MaxIOFS. */
    private function assertUsernameFree(string $username, string $tid): void
    {
        foreach ($this->admin->request('GET', '/users') as $u) {
            if (is_array($u) && ($u['username'] ?? null) === $username
                && (string) ($u['tenantId'] ?? $u['tenant_id'] ?? '') !== $tid) {
                throw new MaxiofsError(MaxiofsError::CONFLICT, "Customer user $username belongs to another tenant");
            }
        }
    }

    private function tenantId(string $sid): string
    {
        return (string) (($this->findTenant($sid) ?? throw new MaxiofsError(MaxiofsError::NOT_FOUND,
            "Tenant of service $sid not found"))['id']);
    }

    /** @return list<array<string,mixed>> */
    public function tenantBuckets(string $tid): array
    {
        return self::inTenant($this->allBuckets(), $tid);
    }

    /** @return list<array<string,mixed>> */
    private function allBuckets(): array
    {
        $all = $this->admin->request('GET', '/buckets');
        return array_values(array_filter($all['buckets'] ?? $all, 'is_array'));
    }

    private static function bucketTenant(array $b): ?string
    {
        $t = $b['tenant_id'] ?? $b['tenantId'] ?? null;
        return $t === null ? null : (string) $t;
    }

    /** @return list<array<string,mixed>> */
    private static function inTenant(array $buckets, string $tid): array
    {
        return array_values(array_filter($buckets, static fn (array $b) => self::bucketTenant($b) === $tid));
    }

    /** Tenant description: expanded TenantDescription template, default text when the profile has none. */
    private function description(string $sid): string
    {
        return $this->profile->description !== '' ? $this->profile->description : 'HostBill service ' . $sid;
    }

    private function createTenant(string $sid, DesiredState $s): array
    {
        try {
            $tenant = $this->admin->request('POST', '/tenants', ['name' => $this->tenantName($sid),
                'displayName' => $this->profile->displayName !== '' ? $this->profile->displayName : $this->tenantName($sid),
                // Accepted at creation (console_api.go:4360) and update (console_api.go:4484).
                'description' => $this->description($sid)]
                + $s->quotaPayload()
                + ['metadata' => ['hostbill_service_id' => $sid]]);
            $this->log->log('tenant.created', ['service' => $sid, 'tenant' => $tenant['id']]);
            return $tenant;
        } catch (MaxiofsError $e) {
            if ($e->type !== MaxiofsError::CONFLICT) {
                throw $e;
            }
            // Created in the meantime (retry): re-read and verify.
            return $this->findTenant($sid) ?? throw $e;
        }
    }

    /**
     * Creates a managed bucket in tenant $tid by the global admin (ownerType=tenant, MaxIOFS 1d7324f),
     * with the Object Lock configuration of $lock. A 409 is a replay only if the bucket of that name is in this tenant
     * (bucket names are global).
     */
    public function createManagedBucket(string $tid, string $name, LockMode $lock): void
    {
        try {
            $this->admin->request('POST', '/buckets', ['name' => $name, 'ownerType' => 'tenant', 'ownerId' => $tid]
                + $lock->bucketPayload());
        } catch (MaxiofsError $e) {
            if ($e->type !== MaxiofsError::CONFLICT) {
                throw $e;
            }
            foreach ($this->allBuckets() as $b) {
                if (($b['name'] ?? null) === $name && self::bucketTenant($b) === $tid) {
                    $this->log->log('bucket.exists', ['bucket' => $name]);
                    return;
                }
            }
            throw new MaxiofsError(MaxiofsError::CONFLICT, sprintf('Bucket name %s is already taken', self::safeName($name)));
        }
        $this->log->log('bucket.created', ['bucket' => $name, 'lock' => $lock->label()]);
    }

    /** Object Lock configuration of a bucket: from the list if present, otherwise by GET. */
    private function bucketLock(array $b, string $tid): ?array
    {
        $lock = $b['objectLock'] ?? $b['object_lock'] ?? null;
        if (is_array($lock)) {
            return $lock;
        }
        $full = $this->admin->request('GET', '/buckets/' . rawurlencode((string) $b['name']) . '?tenantId=' . rawurlencode($tid));
        return $full['objectLock'] ?? $full['object_lock'] ?? null;
    }

    /**
     * Service customer user with exactly the roles $roles (compared without order).
     * $password: console password sent only at creation; null (synchronization) = random password,
     * known to nobody, to be reset by the admin. $active: user state if created (false = inactive).
     * $credentialsProfile: e-mail "<local>+<sid>@<domain>" from the first attempt (see createClientUser).
     * $known: user already read by readClientUser (false = absent), null = read here.
     * @param list<string> $roles
     * @param array<string,mixed>|false|null $known
     * @return 'created'|'repaired'|null
     */
    private function ensureClientUser(string $user, string $sid, string $tid, array $roles,
        #[\SensitiveParameter] ?string $password, bool $active = true, bool $credentialsProfile = false,
        array|false|null $known = null): ?string
    {
        sort($roles);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $u = $attempt === 0 && $known !== null ? $known : $this->readClientUser($user, $tid, $credentialsProfile);
            if ($u !== false) {
                $this->verified($sid, $u);
                $have = array_values(array_filter((array) ($u['roles'] ?? []), 'is_string'));
                sort($have);
                if ($have !== $roles) {
                    $this->admin->request('PUT', '/users/' . rawurlencode(self::userId($u)), ['roles' => $roles]);
                    $this->log->log('user.repaired', ['user' => $user, 'roles' => $roles]);
                    return 'repaired';
                }
                return null;
            }
            if ($attempt > 0) {
                throw new MaxiofsError(MaxiofsError::NOT_FOUND, "Customer user $user not found after its creation");
            }
            $pw = $password !== null && $password !== '' ? $password : Names::consolePassword();
            $created = $this->createClientUser($user, $sid, $tid, $roles, $pw, $active, $credentialsProfile);
            if ($created !== null) {
                $this->verified($sid, $created);
                return 'created';
            }
            // Created in the meantime: re-read and repair if needed (2nd round).
        }
        return null;
    }

    /**
     * Customer user read in the service tenant; false if absent. Refuses, before any write, a username held in another tenant
     * (CONFLICT) and a console/credentials profile change (InvalidArgumentException): a credentials role
     * on a console service, or the console role on a key service. A profile change is a new service.
     * @return array<string,mixed>|false
     */
    private function readClientUser(string $user, string $tid, bool $credentialsProfile): array|false
    {
        $u = $this->findTenantUser($tid, $user);
        if ($u === null) {
            $this->assertUsernameFree($user, $tid);
            return false;
        }
        $have = array_values(array_filter((array) ($u['roles'] ?? []), 'is_string'));
        // A console role on a credentials service, or a credentials role on a console service, is a profile change,
        // including the role names of previous module versions. Same-profile superseded roles (e.g. "<prefix>-std" on a
        // console service) are simply replaced by the wanted role.
        $p = $this->c->prefix . '-';
        [$otherKeys, $otherLegacy] = $credentialsProfile
            ? [[Roles::CONSOLE], [$p . 'std', $p . 'cors', $p . 'versions']]
            : [[Roles::CREDENTIALS_ARCHIVE, Roles::CREDENTIALS_APP], [$p . 'credentials', $p . 'retention']];
        $other = array_filter($have, fn (string $r): bool => in_array($r, $otherLegacy, true)
            || array_filter($otherKeys, fn (string $k): bool => Roles::isVariantOf($this->c, $k, $r)) !== []);
        if ($other !== []) {
            throw new \InvalidArgumentException('Changing between the console and credentials profiles is not supported: a profile change is a new service');
        }
        return $u;
    }

    /**
     * Creates the customer user and returns its row; null if the name already exists (409). E-mail: that of the HostBill customer, then
     * "<local>+<sid>@<domain>" if it already belongs to another user (only if that address is usable, see
     * Names::plusAddress); "<user>@client.invalid" without a valid address. Credentials profile: always
     * "<local>+<sid>@<domain>" (one service = one tenant = one user), "<user>@client.invalid" without a usable address,
     * no other fallback. The address never enters a message or the log: MaxIOFS quotes it in its errors, so every
     * error rethrown here has the addresses replaced by "<e-mail>".
     */
    private function createClientUser(string $user, string $sid, string $tid, array $roles,
        #[\SensitiveParameter] string $password, bool $active = true, bool $credentialsProfile = false): ?array
    {
        // Attempts as [address, log label]; the label never carries the address.
        $plus = Names::plusAddress($this->profile->email, $sid);
        $technical = $this->profile->email === '' || ($credentialsProfile && $plus === null);
        if ($technical) {
            $emails = [[$user . '@client.invalid', $credentialsProfile ? 'invalid' : 'client']];
        } elseif ($credentialsProfile) {
            $emails = [[$plus, 'client+service']];
        } else {
            $emails = [[$this->profile->email, 'client']];
            if ($plus !== null) {
                $emails[] = [$plus, 'client+service'];
            }
        }
        foreach ($emails as $i => [$email, $label]) {
            try {
                $row = $this->admin->request('POST', '/users', ['username' => $user,
                    'password' => $password, 'email' => $email,
                    'roles' => $roles, 'status' => $active ? 'active' : 'inactive', 'tenantId' => $tid]);
                $this->log->log('user.created', ['user' => $user, 'tenant' => $tid, 'email' => $label]);
                return $this->createdUsers[$tid][$user] = self::createdRow($row, $user, $tid, $roles, $active);
            } catch (MaxiofsError $e) {
                if ($e->type !== MaxiofsError::CONFLICT) {
                    throw $this->withoutAddresses($e, $plus);
                }
                if (!self::isEmailInUse($e)) {
                    return null;
                }
                $this->log->log('user.email_in_use', ['user' => $user, 'attempt' => $i + 1, 'email' => $label]);
            }
        }
        if ($technical) {
            throw new MaxiofsError(MaxiofsError::CONFLICT, "Without a usable HostBill e-mail, the technical address of the customer user"
                . " is already used by another MaxIOFS user: customer user $user not created");
        }
        if ($credentialsProfile) {
            throw new MaxiofsError(MaxiofsError::CONFLICT, "The customer e-mail address with +$sid is already used by another"
                . " MaxIOFS user: customer user $user not created");
        }
        throw new MaxiofsError(MaxiofsError::CONFLICT, "The customer e-mail address is already used by another MaxIOFS user"
            . ($plus !== null ? " (also with +$sid)" : '') . ": customer user $user not created");
    }

    /**
     * Row of a user just created: the POST answer when it carries the user's ID. Otherwise the username is the ID, as
     * in MaxIOFS versions that gave users their name as ID.
     * @param array<string,mixed> $row
     * @param list<string> $roles
     * @return array<string,mixed>
     */
    private static function createdRow(array $row, string $user, string $tid, array $roles, bool $active): array
    {
        if (($row['username'] ?? null) === $user && is_scalar($row['id'] ?? null) && (string) $row['id'] !== '') {
            return $row;
        }
        return ['id' => $user, 'username' => $user, 'tenantId' => $tid, 'roles' => $roles, 'status' => $active ? 'active' : 'inactive'];
    }

    /**
     * Same error with the customer addresses (HostBill e-mail and its "+<sid>" form) replaced by "<e-mail>". The original
     * exception is not chained: its message quotes them.
     */
    private function withoutAddresses(MaxiofsError $e, ?string $plus): MaxiofsError
    {
        $addresses = array_values(array_filter([$plus, $this->profile->email], static fn ($a) => $a !== null && $a !== ''));
        if ($addresses === []) {
            return $e;
        }
        return new MaxiofsError($e->type, str_ireplace($addresses, '<e-mail>', $e->getMessage()), $e->httpStatus);
    }

    /** MaxIOFS 409 for an e-mail already taken: "the email belongs to another user" (auth/types.go:13). */
    private static function isEmailInUse(MaxiofsError $e): bool
    {
        return str_contains(strtolower($e->getMessage()), 'the email belongs to another user');
    }

    private static function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
    }
}
