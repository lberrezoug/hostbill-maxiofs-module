<?php
declare(strict_types=1);

namespace Maxiofs;

/**
 * "Release legal holds": lifts every legal hold of a suspended service, on every object version, so that Terminate
 * can delete the tenant. MaxIOFS lets a global administrator read a tenant bucket but not change it, and an inactive
 * tenant refuses its users' keys. So one click:
 *   1. lists the versions with a temporary key of the service account (read only) and notes the held ones;
 *   2. only if some are held: cuts every customer access (once), then reactivates the tenant for as long as it takes
 *      to release them with a temporary key of the customer user, and suspends it again whatever happens.
 * A click stops after its time budget or 1000 held versions; the returned state lets the next click resume.
 * COMPLIANCE retentions are only counted: nobody can shorten them.
 */
final class LegalHoldRelease
{
    public const RELEASE_ACTIONS = ['s3:PutObjectLegalHold', 's3:GetObjectVersion', 's3:ListBucketVersions'];
    private const MAX_HELD = 1000;

    public function __construct(
        private readonly ReleaseTarget $m,
        private readonly \Closure $s3,
        private readonly ModuleLogger $log,
        private readonly \Closure $now,
        private readonly float $budget = 20.0,
    ) {
    }

    /**
     * @param array<string,mixed>|null $state resume state of the previous click, null to start
     * @return array{state: ?array<string,mixed>, cut: bool, released: int, checked: int, done: bool,
     *               compliance: array{count:int, until:?string}}
     */
    public function run(string $sid, ?array $state): array
    {
        $tid = $this->m->tenantIdOf($sid);
        $user = $this->m->customerUserRow($sid);
        if ($user === null) {
            throw new \InvalidArgumentException('Customer user not found in the tenant: nothing was changed');
        }
        $st = ($state ?? []) + ['bucket' => null, 'keyMarker' => null, 'versionIdMarker' => null, 'released' => 0,
            'checked' => 0, 'cut' => false, 'complianceCount' => 0, 'complianceUntil' => null];
        $start = ($this->now)();
        $held = [];
        $done = true;

        $key = $this->m->createServiceKey();
        try {
            $admin = ($this->s3)($key['accessKey'], $key['secretKey']);
            $buckets = $this->m->bucketNames($tid);
            sort($buckets, SORT_STRING);
            foreach ($buckets as $bucket) {
                if ($st['bucket'] !== null && strcmp($bucket, (string) $st['bucket']) < 0) {
                    continue;
                }
                $resume = $bucket === $st['bucket'];
                $km = $resume ? $st['keyMarker'] : null;
                $vm = $resume ? $st['versionIdMarker'] : null;
                if (!$resume && !$admin->objectLockEnabled($bucket)) {
                    continue;
                }
                do {
                    $page = $admin->listVersions($bucket, $km, $vm);
                    foreach ($page['versions'] as $v) {
                        $st['checked']++;
                        if ($admin->legalHold($bucket, $v['key'], $v['versionId'])) {
                            $held[] = [$bucket, $v['key'], $v['versionId']];
                        }
                        $this->countCompliance($st, $admin->retention($bucket, $v['key'], $v['versionId']));
                        if (count($held) >= self::MAX_HELD || ($this->now)() - $start >= $this->budget) {
                            [$st['bucket'], $st['keyMarker'], $st['versionIdMarker']] = [$bucket, $v['key'], $v['versionId']];
                            $done = false;
                            break 3;
                        }
                    }
                    $km = $page['next']['key'] ?? null;
                    $vm = $page['next']['versionId'] ?? null;
                } while ($page['next'] !== null);
            }
        } finally {
            $this->m->deleteServiceKey($key['accessKey']);
        }

        if ($held !== []) {
            if (!$st['cut']) {
                $this->assertCanRelease($user);
                $this->m->cutCustomerAccess($sid, $tid);
                $st['cut'] = true;
            }
            $st['released'] += $this->releaseHeld($sid, $tid, $held);
        }
        $this->log->log('service.legal_holds', ['service' => $sid, 'released' => $st['released'], 'checked' => $st['checked'],
            'done' => $done, 'cut' => $st['cut']]);
        return ['state' => $done ? null : $st, 'cut' => (bool) $st['cut'], 'released' => (int) $st['released'],
            'checked' => (int) $st['checked'], 'done' => $done,
            'compliance' => ['count' => (int) $st['complianceCount'], 'until' => $st['complianceUntil']]];
    }

    /** @param array<string,mixed> $user */
    private function assertCanRelease(array $user): void
    {
        // Suspend before 2.5 disabled the customer user; the release uses its key, so it must be active.
        if (strtolower((string) ($user['status'] ?? 'active')) !== 'active') {
            throw new \InvalidArgumentException('The customer user is disabled (suspended by an earlier module version): '
                . 'run Unsuspend, then Suspend, then Release legal holds again');
        }
        $has = $this->m->customerRoleActions($user);
        foreach (self::RELEASE_ACTIONS as $a) {
            if (!in_array(strtolower($a), $has, true)) {
                throw new \InvalidArgumentException('The customer role cannot release legal holds (' . implode(', ', self::RELEASE_ACTIONS)
                    . '): check RoleRemove, run Synchronize, then run Release legal holds again');
            }
        }
    }

    /**
     * Releases the held versions inside one window where the tenant is active; the tenant is suspended again and the
     * customer key deleted even when a release fails (the first error is rethrown).
     * @param list<array{0:string,1:string,2:string}> $held
     */
    private function releaseHeld(string $sid, string $tid, array $held): int
    {
        // MaxIOFS refuses to create a key for a user of an inactive tenant: the tenant is reactivated first.
        $key = null;
        $n = 0;
        $error = null;
        try {
            $this->m->setTenantActive($tid, true);
            $key = $this->m->createCustomerKey($sid);
            $client = ($this->s3)($key['accessKey'], $key['secretKey']);
            foreach ($held as [$bucket, $object, $version]) {
                $client->setLegalHold($bucket, $object, $version, false);
                $n++;
            }
        } catch (\Throwable $e) {
            $error = $e;
        }
        $steps = [fn () => $this->m->setTenantActive($tid, false)];
        if ($key !== null) {
            $steps[] = fn () => $this->m->deleteCustomerKey($sid, $key['accessKey']);
        }
        foreach ($steps as $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                $error ??= $e;
            }
        }
        if ($error !== null) {
            $this->log->log('service.legal_holds_failed', ['service' => $sid, 'released' => $n, 'error' => $error->getMessage()]);
            throw $error;
        }
        return $n;
    }

    /** @param array<string,mixed> $st @param ?array{mode:string,until:string} $retention */
    private function countCompliance(array &$st, ?array $retention): void
    {
        if ($retention === null || $retention['mode'] !== 'COMPLIANCE') {
            return;
        }
        $until = strtotime($retention['until']);
        if ($until === false || $until <= time()) {
            return;
        }
        $st['complianceCount']++;
        if ($st['complianceUntil'] === null || $until > (int) strtotime((string) $st['complianceUntil'])) {
            $st['complianceUntil'] = $retention['until'];
        }
    }
}
