<?php
declare(strict_types=1);

namespace TA;

final class Config
{
    private static array $cfg = [];

    public static function load(array $cfg): void
    {
        self::$cfg = $cfg;
    }

    /** Dot-path lookup, e.g. Config::get('oanda.token'). */
    public static function get(string $path, mixed $default = null): mixed
    {
        $v = self::$cfg;
        foreach (explode('.', $path) as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) {
                return $default;
            }
            $v = $v[$k];
        }
        return $v;
    }
}
