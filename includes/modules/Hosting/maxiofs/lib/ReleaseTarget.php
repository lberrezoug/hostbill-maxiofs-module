<?php
declare(strict_types=1);

namespace Maxiofs;

/** Console operations the "Release legal holds" command needs, on the tenant of one service. */
interface ReleaseTarget
{
    public function tenantIdOf(string $sid): string;

    /** @return array<string,mixed>|null the customer user of the service, null when it is not in the tenant */
    public function customerUserRow(string $sid): ?array;

    /** @return list<string> lower-case actions of the module role the user holds, [] if none */
    public function customerRoleActions(array $userRow): array;

    /** @return list<string> names of the tenant buckets */
    public function bucketNames(string $tid): array;

    /** Deletes every key of every tenant user, sets a random password on the customer, disables the other users. */
    public function cutCustomerAccess(string $sid, string $tid): void;

    public function setTenantActive(string $tid, bool $active): void;

    /** @return array{accessKey:string,secretKey:string} new key of the module's service account */
    public function createServiceKey(): array;

    public function deleteServiceKey(string $accessKey): void;

    /** @return array{accessKey:string,secretKey:string} new key of the customer user */
    public function createCustomerKey(string $sid): array;

    public function deleteCustomerKey(string $sid, string $accessKey): void;
}
