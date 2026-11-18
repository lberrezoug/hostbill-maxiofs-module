<?php
declare(strict_types=1);

namespace Maxiofs;

use Maxiofs\Http\HttpTransport;

/**
 * Removal of an existing CORS / Versioning configuration when the option is disabled.
 * The global admin may only READ the configuration of a tenant bucket (capability_guard.go:79-88);
 * the writes go through a temporary user of the tenant, "<tenant>-tmp", created only when at least one bucket needs
 * cleaning and deleted in the same call, even on error. Must run under the service lock.
 * MaxIOFS 1d7324f routes (internal/server/console_api.go):
 *  - GET /buckets (:360, handleListBuckets :1246): `tenant_id`, `objectLock.objectLockEnabled` (BucketResponse :44-55,
 *    bucket/types.go:164-165).
 *  - GET /buckets/{b}/cors?tenantId= (:563, handleGetBucketCors :5781): XML; without rules 200 with an empty
 *    `<CORSConfiguration/>` (:5811-5828), never 404 for "no CORS".
 *  - DELETE /buckets/{b}/cors (:565, handleDeleteBucketCors :5971): 204.
 *  - GET /buckets/{b}/versioning?tenantId= (:577, handleGetBucketVersioning :6414): JSON {"Status": ...};
 *    a never-versioned bucket answers "Suspended" (bucket/manager_impl.go:597-598).
 *  - PUT /buckets/{b}/versioning {"status":"Suspended"} (:578, handlePutBucketVersioning :6453): 200 empty body;
 *    409 on an Object Lock bucket (:6494-6501), which is never asked.
 *  - POST /users (:421, handleCreateUser :2627): username, email, password, roles, status, tenantId; ID = username (:2706).
 *  - GET /users/{user} (:422), DELETE /users/{user} (:424, handleDeleteUser :2968): 204.
 */
final class OptionCleaner
{
    public function __construct(
        private readonly ConsoleClient $admin,
        private readonly HttpTransport $transport,
        private readonly string $baseUrl,
        private readonly Config $c,
        private readonly ModuleLogger $log,
    ) {
    }

    /**
     * Removes CORS rules and/or suspends versioning (non Object Lock buckets) on the tenant buckets; returns alert lines.
     * @return list<string>
     */
    public function clean(string $tid, string $tenantName, bool $removeCors, bool $suspendVersioning): array
    {
        if ($tid === '') {
            throw new MaxiofsError(MaxiofsError::INVALID, 'Empty tenant id: option cleanup not done');
        }
        if (!$removeCors && !$suspendVersioning) {
            return [];
        }
        $user = Names::technicalUser($tenantName);
        $this->deleteLeftover($user, $tid);

        // Step 2: reads by the global admin only.
        $cors = [];
        $versioning = [];
        foreach ($this->tenantBuckets($tid) as $b) {
            $name = (string) $b['name'];
            $path = '/buckets/' . rawurlencode($name);
            $query = '?tenantId=' . rawurlencode($tid);
            if ($removeCors && $this->hasCorsRules($path . '/cors' . $query)) {
                $cors[] = $name;
            }
            $lock = $b['objectLock'] ?? $b['object_lock'] ?? null;
            if ($suspendVersioning && !(is_array($lock) && !empty($lock['objectLockEnabled']))
                && strcasecmp((string) ($this->admin->request('GET', $path . '/versioning' . $query)['Status'] ?? ''), 'Enabled') === 0) {
                $versioning[] = $name;
            }
        }
        // Step 3: nothing to clean, no user, no write.
        if ($cors === [] && $versioning === []) {
            return [];
        }

        // Step 4: temporary user with only the roles needed, cleaning, deletion even on error.
        $roles = [Roles::name($this->c, Roles::STD)];
        if ($cors !== []) {
            $roles[] = Roles::name($this->c, Roles::CORS);
        }
        if ($versioning !== []) {
            $roles[] = Roles::name($this->c, Roles::VERSIONS);
        }
        sort($roles);
        $password = Names::consolePassword();
        // A transport failure on this POST after MaxIOFS applied it leaves the user behind (no finally yet):
        // the leftover read of the next check (step 2) deletes it.
        $this->createUser($user, $tid, $roles, $password);
        $alerts = [];
        $failure = null;
        try {
            $tech = new ConsoleClient($this->transport, $this->baseUrl, $user, $password, $this->log, 3);
            foreach ($cors as $name) {
                $tech->requestRaw('DELETE', '/buckets/' . rawurlencode($name) . '/cors');
                $this->log->log('option.cleanup', ['tenant' => $tenantName, 'bucket' => $name, 'action' => 'cors.removed']);
                $alerts[] = "Bucket $name: CORS rules removed (CORS option disabled)";
            }
            foreach ($versioning as $name) {
                $tech->requestRaw('PUT', '/buckets/' . rawurlencode($name) . '/versioning', ['status' => 'Suspended']);
                $this->log->log('option.cleanup', ['tenant' => $tenantName, 'bucket' => $name, 'action' => 'versioning.suspended']);
                $alerts[] = "Bucket $name: versioning suspended (Versioning option disabled)";
            }
        } catch (\Throwable $e) {
            $failure = $e;
        } finally {
            unset($password, $tech);
            try {
                $this->deleteUser($user);
            } catch (\Throwable $d) {
                // Left over: found and deleted by the next check (step 2).
                $this->log->log('option.cleanup.user_left', ['user' => $user, 'error' => $d->getMessage()]);
                // The original error wins; otherwise the admin is told through the alerts.
                $alerts[] = "Technical user $user could not be deleted: it will be deleted at the next synchronization";
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
        return $alerts;
    }

    /**
     * A "<tenant>-tmp" user left by a failed deletion (or disabled by Suspend) is deleted first; one of another
     * tenant is never touched.
     */
    private function deleteLeftover(string $user, string $tid): void
    {
        try {
            $u = $this->admin->request('GET', '/users/' . rawurlencode($user));
        } catch (MaxiofsError $e) {
            if ($e->type === MaxiofsError::NOT_FOUND) {
                return;
            }
            throw $e;
        }
        if ((string) ($u['tenantId'] ?? $u['tenant_id'] ?? '') !== $tid) {
            throw new MaxiofsError(MaxiofsError::CONFLICT, "Technical user $user belongs to another tenant: option cleanup not done");
        }
        // Left disabled by Suspend: MaxIOFS counts only the active tenant administrators and does not exempt an
        // inactive target (console_api.go:3007-3016, console_idp.go:1347-1363), so deleting it next to a single active
        // administrator would be refused (409). It is re-enabled just before its deletion.
        if (strtolower((string) ($u['status'] ?? 'active')) !== 'active') {
            $this->admin->request('PUT', '/users/' . rawurlencode($user), ['status' => 'active']);
        }
        $this->deleteUser($user);
        $this->log->log('option.cleanup.leftover_deleted', ['user' => $user]);
    }

    /** @return list<array<string,mixed>> buckets of the tenant, as listed by GET /buckets */
    private function tenantBuckets(string $tid): array
    {
        $all = $this->admin->request('GET', '/buckets');
        return array_values(array_filter($all['buckets'] ?? $all, static fn ($b) => is_array($b) && is_string($b['name'] ?? null)
            && (string) ($b['tenant_id'] ?? $b['tenantId'] ?? '') === $tid));
    }

    /** True if the bucket has at least one CORS rule; an empty <CORSConfiguration/> is nothing to do. */
    private function hasCorsRules(string $path): bool
    {
        $body = $this->admin->requestRaw('GET', $path)->body;
        if (preg_match('/<CORSRule[\s>]/', $body) === 1) {
            return true;
        }
        if (str_contains($body, '<CORSConfiguration')) {
            return false;
        }
        throw new MaxiofsError(MaxiofsError::INVALID, "GET $path: unreadable CORS response");
    }

    /** @param list<string> $roles */
    private function createUser(string $user, string $tid, array $roles, #[\SensitiveParameter] string $password): void
    {
        try {
            $this->admin->request('POST', '/users', ['username' => $user, 'password' => $password,
                'email' => $user . '@ops.invalid', 'roles' => $roles, 'status' => 'active', 'tenantId' => $tid]);
        } catch (MaxiofsError $e) {
            // MaxIOFS may quote the request in its error: never let the password through. Not chained, on purpose.
            throw new MaxiofsError($e->type, str_replace($password, '<password>', $e->getMessage()), $e->httpStatus);
        }
        $this->log->log('option.cleanup.user_created', ['user' => $user, 'tenant' => $tid, 'roles' => $roles]);
    }

    /** Deletes the technical user; already gone (404) is the goal reached. */
    private function deleteUser(string $user): void
    {
        try {
            $this->admin->requestRaw('DELETE', '/users/' . rawurlencode($user));
        } catch (MaxiofsError $e) {
            if ($e->type !== MaxiofsError::NOT_FOUND) {
                throw $e;
            }
        }
        $this->log->log('option.cleanup.user_deleted', ['user' => $user]);
    }
}
