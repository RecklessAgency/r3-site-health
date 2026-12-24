<?php

namespace Reckless\SiteHealth\Contracts;

use Carbon\CarbonImmutable;
use Reckless\SiteHealth\Result;

interface Check
{
    /**
     * Short kebab-case name the agent passes as --check.
     */
    public function name(): string;

    /**
     * One line saying what the check counts, shown by --list.
     */
    public function description(): string;

    /**
     * Count what happened since the given time. Must only read: the command
     * runs every check inside a transaction that is always rolled back.
     *
     * Return counts, IDs and small numeric or status facts only. Never names,
     * emails, addresses or any other free text a visitor could have typed.
     */
    public function run(CarbonImmutable $since): Result;
}
