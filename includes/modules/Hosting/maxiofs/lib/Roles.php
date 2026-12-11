<?php
declare(strict_types=1);

namespace Maxiofs;

/** Definition of the global roles (managed policies) and selection of the wanted role for a state. */
final class Roles
{
    public const CONSOLE = 'console';
    public const CREDENTIALS_ARCHIVE = 'credentials-archive';
    public const CREDENTIALS_APP = 'credentials-app';

    /**
     * Full name of a role: "<prefix>-<key>" for the default actions; a product whose RoleAdd / RoleRemove change them
     * gets "<prefix>-<key>-<8 hex>", from its final action list, so products adjusted alike share one role.
     */
    public static function name(Config $c, string $key): string
    {
        $base = Names::role($c, $key);
        $final = self::definitions($c)[$key];
        if ($final === self::sorted(self::DEFAULTS[$key])) {
            return $base;
        }
        return $base . '-' . substr(hash('sha256', implode(',', $final)), 0, 8);
    }

    private const DEFAULTS = [
        self::CONSOLE => Config::CONSOLE_ROLE,
        self::CREDENTIALS_ARCHIVE => Config::CREDENTIALS_ARCHIVE_ROLE,
        self::CREDENTIALS_APP => Config::CREDENTIALS_APP_ROLE,
    ];

    /** @return array<string,list<string>> key => sorted actions: the defaults plus RoleAdd, minus RoleRemove */
    public static function definitions(Config $c): array
    {
        $out = [];
        foreach (self::DEFAULTS as $key => $actions) {
            $remove = array_map('strtolower', $c->roleRemove);
            $out[$key] = self::sorted(array_filter([...$actions, ...$c->roleAdd],
                static fn (string $a): bool => !in_array(strtolower($a), $remove, true)));
        }
        return $out;
    }

    /** @param list<string> $a @return list<string> */
    private static function sorted(array $a): array
    {
        $a = array_values(array_unique($a));
        sort($a);
        return $a;
    }

    /** Whether $role is the role $key or an adjusted variant of it ("<prefix>-<key>-<8 hex>"). */
    public static function isVariantOf(Config $c, string $key, string $role): bool
    {
        $base = Names::role($c, $key);
        return $role === $base || preg_match('/^' . preg_quote($base, '/') . '-[0-9a-f]{8}\z/', $role) === 1;
    }

    /** @return list<string> exactly one full role name: each customer user holds a single role */
    public static function wanted(Config $c, DesiredState $s): array
    {
        // Console profile with Object Lock APP never gets here: DesiredState refuses it.
        $key = match (true) {
            !$s->profile->isCredentials() => self::CONSOLE,
            $s->lock->mode === LockMode::APP => self::CREDENTIALS_APP,
            default => self::CREDENTIALS_ARCHIVE,
        };
        return [self::name($c, $key)];
    }
}
