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
 * Statamic super users, and who is in which role and group, when Statamic
 * stores users in the database (snapshot).
 *
 * Not covered: users stored as files (Statamic's default), and what each role
 * is allowed to do, which Statamic keeps in a YAML file unless the project
 * moved roles into the database.
 */
class StatamicSuperUsers implements Check
{
    public function name(): string
    {
        return 'statamic-super-users';
    }

    public function description(): string
    {
        return 'Current Statamic super users with role and group membership, eloquent user driver only (snapshot).';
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
                'roles' => $this->membership(Identifier::config('statamic.users.tables.role_user', 'role_user'), 'role_id', $cap),
                'groups' => $this->membership(Identifier::config('statamic.users.tables.group_user', 'group_user'), 'group_id', $cap),
            ],
            snapshot: true,
        );
    }

    /**
     * Who belongs to which role or group. Handles are text, so they are only
     * ever hashed: a new or changed membership changes the fingerprint.
     *
     * @return array{memberships: int, members: int, hash: string|null}|null null when the table does not exist
     */
    private function membership(string $table, string $handle, int $cap): ?array
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'user_id') || ! Schema::hasColumn($table, $handle)) {
            return null;
        }

        $count = DB::table($table)->count();
        $rows = DB::table($table)->orderBy('user_id')->orderBy($handle)->limit($cap)->get(['user_id', "$handle as handle"]);

        return [
            'memberships' => $count,
            'members' => DB::table($table)->distinct()->count('user_id'),
            'hash' => $count > $cap
                ? null
                : hash('sha256', $rows->map(fn ($row) => $row->user_id.':'.$row->handle)->implode(',')),
        ];
    }
}
