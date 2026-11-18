<?php
declare(strict_types=1);

namespace Maxiofs;

/**
 * Exclusive per-service lock (flock on <folder>/maxiofs-<key>.lock, key = tenant name of the service), taken by
 * all ServiceManager actions that write (provision, sync, suspend, unsuspend, terminate, changePassword,
 * deleteAllKeys, ensureKey, regenerateKey): two simultaneous HostBill actions on the same service do not step on each other.
 * Folder: the module log folder (same folder for web requests and the cron task, whereas a
 * PrivateTmp may separate their /tmp); falls back to sys_get_temp_dir() if not writable.
 * Reentrant within a process: provision() calling sync() does not block itself.
 */
final class ServiceLock
{
    /** @var array<string,array{0:resource,1:int}> path => [descriptor, depth] */
    private static array $held = [];

    public static function path(string $key, ?string $dir = null): string
    {
        $dir = $dir === null ? '' : rtrim($dir, '/');
        if ($dir === '' || !is_dir($dir) || !is_writable($dir)) {
            $dir = sys_get_temp_dir();
        }
        return $dir . '/maxiofs-' . preg_replace('/[^A-Za-z0-9-]/', '_', $key) . '.lock';
    }

    /**
     * Runs $fn under the service lock ($dir: lock folder, null = sys_get_temp_dir()); wait bounded to $timeoutSeconds, then MaxiofsError UNAVAILABLE.
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function run(string $key, callable $fn, int $timeoutSeconds = 60, ?string $dir = null): mixed
    {
        $path = self::path($key, $dir);
        if (isset(self::$held[$path])) {
            self::$held[$path][1]++;
            try {
                return $fn();
            } finally {
                self::$held[$path][1]--;
            }
        }
        // File created by another system user (web / cron): flock(LOCK_EX) also works on read-only.
        $h = @fopen($path, 'c');
        if ($h === false) {
            $h = @fopen($path, 'r');
        }
        if ($h === false) {
            throw new MaxiofsError(MaxiofsError::UNAVAILABLE, "Cannot open the lock of service $key");
        }
        $deadline = microtime(true) + max(0, $timeoutSeconds);
        while (!flock($h, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($h);
                throw new MaxiofsError(MaxiofsError::UNAVAILABLE,
                    "Another operation is in progress on service ($key): try again in a moment");
            }
            usleep(200_000);
        }
        self::$held[$path] = [$h, 1];
        try {
            return $fn();
        } finally {
            unset(self::$held[$path]);
            flock($h, LOCK_UN);
            fclose($h);
        }
    }
}
