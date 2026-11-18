<?php
declare(strict_types=1);

namespace Maxiofs;

/** Masks anything that looks like a secret before logging or displaying an error. */
final class Redactor
{
    private const KEYS = '/(pass(word)?|secret|token|authorization|cookie)/i';

    public static function redact(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = (is_string($k) && preg_match(self::KEYS, $k) === 1) ? '***' : self::redact($v);
            }
            return $out;
        }
        if (is_string($value)) {
            $value = preg_replace('/Bearer\s+[A-Za-z0-9._~+\/=-]+/', 'Bearer ***', $value) ?? $value;
            return preg_replace(
                '/("[^"]*(?:pass(?:word)?|secret|token)[^"]*"\s*:\s*)"[^"]*"/i',
                '$1"***"',
                $value
            ) ?? $value;
        }
        return $value;
    }
}
