<?php

namespace Reckless\SiteHealth\Support;

use Reckless\SiteHealth\Exceptions\InvalidConfig;

final class Identifier
{
    /**
     * A table or column name, optionally qualified once (schema.table).
     */
    private const PATTERN = '/\A[A-Za-z_][A-Za-z0-9_]{0,63}(\.[A-Za-z_][A-Za-z0-9_]{0,63})?\z/';

    /**
     * Read a table or column name from config, refusing anything that is not
     * identifier-shaped so config can never put an expression into a query.
     */
    public static function config(string $key, string $default): string
    {
        $value = config($key, $default) ?? $default;

        if (! is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
            // The key is ours; the value is not repeated.
            throw new InvalidConfig("$key is not a table or column name");
        }

        return $value;
    }
}
