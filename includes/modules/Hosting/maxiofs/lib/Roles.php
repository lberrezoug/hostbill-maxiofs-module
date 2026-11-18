<?php
declare(strict_types=1);

namespace Maxiofs;

/** Definition of the global roles (managed policies) and selection of the wanted roles for a state. */
final class Roles
{
    public const STD = 'std';
    public const CORS = 'cors';
    public const VERSIONS = 'versions';
    public const CREDENTIALS = 'credentials';
    public const RETENTION = 'retention';

    public static function name(Config $c, string $key): string
    {
        return Names::role($c, $key);
    }

    /** @return array<string,list<string>> key => sorted actions */
    public static function definitions(Config $c): array
    {
        $sorted = static function (array $a): array {
            $a = array_values(array_unique($a));
            sort($a);
            return $a;
        };
        return [
            self::STD => $sorted([...Config::STD_FIXED, ...$c->baseActions]),
            self::CORS => $sorted(Config::CORS),
            self::VERSIONS => $sorted(Config::VERSIONING),
            self::CREDENTIALS => $sorted(Config::CREDENTIALS_ROLE),
            self::RETENTION => $sorted(Config::RETENTION_ROLE),
        ];
    }

    /** @return list<string> full names wanted for this state, sorted */
    public static function wanted(Config $c, DesiredState $s): array
    {
        if ($s->profile->isCredentials()) {
            // Credentials profile: no console, no CORS/versioning roles; retention extras only with Object Lock APP.
            $keys = [self::CREDENTIALS];
            if ($s->lock->mode === LockMode::APP) {
                $keys[] = self::RETENTION;
            }
            $names = array_map(static fn (string $k): string => self::name($c, $k), $keys);
            sort($names);
            return $names;
        }
        $keys = [self::STD];
        if ($s->cors) {
            $keys[] = self::CORS;
        }
        if ($s->versioning) {
            $keys[] = self::VERSIONS;
        }
        // Console profile with Object Lock APP never gets here: DesiredState refuses it.
        $names = array_map(static fn (string $k): string => self::name($c, $k), $keys);
        sort($names);
        return $names;
    }
}
