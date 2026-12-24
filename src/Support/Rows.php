<?php

namespace Reckless\SiteHealth\Support;

final class Rows
{
    /**
     * The built-in checks never read more rows than this, whatever the config says.
     */
    public const HARD_CAP = 50000;

    /**
     * Most rows one query of a built-in check may bring into PHP.
     */
    public static function cap(): int
    {
        return max(1, min(self::HARD_CAP, (int) config('r3-health.max_rows', 5000)));
    }

    /**
     * Most IDs worth reading: one more than will be printed, so the result
     * can still say the list was cut.
     */
    public static function idLimit(): int
    {
        return min(self::cap(), max(0, (int) config('r3-health.max_ids', 200)) + 1);
    }
}
