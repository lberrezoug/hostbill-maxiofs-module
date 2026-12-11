<?php
declare(strict_types=1);

namespace Maxiofs;

/** Definition of the global roles (managed policies) and selection of the wanted role for a state. */
final class Roles
{
    public const CONSOLE = 'console';
    public const CREDENTIALS_ARCHIVE = 'credentials-archive';
    public const CREDENTIALS_APP = 'credentials-app';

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
            self::CONSOLE => $sorted(Config::CONSOLE_ROLE),
            self::CREDENTIALS_ARCHIVE => $sorted(Config::CREDENTIALS_ARCHIVE_ROLE),
            self::CREDENTIALS_APP => $sorted(Config::CREDENTIALS_APP_ROLE),
        ];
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
