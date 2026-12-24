<?php

namespace App\Services;

/** Audit 24-12 (speed): one answer per web request for a question a long list asks for every line (is this person away today? whom do I cover?). Commands and tests always ask again. */
class Memo
{
    private static array $m = [];

    public static function of(string $key, callable $fn): mixed
    {
        if (app()->runningInConsole()) return $fn();
        if (! array_key_exists($key, self::$m)) self::$m[$key] = $fn();
        return self::$m[$key];
    }

    public static function forget(): void { self::$m = []; }
}
