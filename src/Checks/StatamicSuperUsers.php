<?php

namespace Reckless\SiteHealth\Checks;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Reckless\SiteHealth\Contracts\Check;
use Reckless\SiteHealth\Result;
use Reckless\SiteHealth\Support\Identifier;
use Reckless\SiteHealth\Support\Rows;

/**
 * Statamic super users when Statamic stores users in the database (snapshot).
 */
class StatamicSuperUsers implements Check
{
    public function name(): string
    {
        return 'statamic-super-users';
    }

    public function description(): string
    {
        return 'Current Statamic super users, eloquent user driver only (snapshot).';
    }

    public function run(CarbonImmutable $since): Result
    {
        $table = Identifier::config('r3-health.statamic.users_table', 'users');
        $column = Identifier::config('r3-health.statamic.super_column', 'super');

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return new Result(0, [], ['skipped' => 'no-super-column'], snapshot: true);
        }

        $cap = Rows::cap();
        $count = DB::table($table)->where($column, true)->count();
        $ids = DB::table($table)->where($column, true)->orderBy('id')->limit($cap)->pluck('id')->all();

        return new Result(
            count: $count,
            ids: $ids,
            meta: [
                // Left out when the list was cut: a fingerprint of part of it would mislead.
                'hash' => $count > $cap ? null : hash('sha256', implode(',', $ids)),
                'rows_capped' => $count > $cap,
            ],
            snapshot: true,
        );
    }
}
