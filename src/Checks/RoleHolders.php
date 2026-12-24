<?php

namespace Reckless\SiteHealth\Checks;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Reckless\SiteHealth\Contracts\Check;
use Reckless\SiteHealth\Result;
use Reckless\SiteHealth\Support\Identifier;
use Reckless\SiteHealth\Support\Rows;

/**
 * Who holds each privileged Spatie role right now, what each role is allowed
 * to do, and who holds permissions directly. Spatie's pivot tables have no
 * timestamps, so this is a snapshot: the agent compares it with yesterday's
 * to see new assignments.
 */
class RoleHolders implements Check
{
    /**
     * Role names that are safe to print. Anything else is reported by ID only.
     */
    public const SAFE_NAME = '/\A[a-z0-9_-]{1,40}\z/';

    public function name(): string
    {
        return 'privileged-roles';
    }

    public function description(): string
    {
        return 'Current holders of every privileged Spatie role, role permissions and direct permissions (snapshot).';
    }

    public function run(CarbonImmutable $since): Result
    {
        $roles = Identifier::config('permission.table_names.roles', 'roles');
        $pivot = Identifier::config('permission.table_names.model_has_roles', 'model_has_roles');
        $modelKey = Identifier::config('permission.column_names.model_morph_key', 'model_id');
        $roleKey = Identifier::config('permission.column_names.role_pivot_key', 'role_id');

        if (! Schema::hasTable($roles) || ! Schema::hasTable($pivot)) {
            return new Result(0, [], ['skipped' => 'spatie-tables-not-found'], snapshot: true);
        }

        $unprivileged = config('r3-health.roles.unprivileged', ['customer']);

        $holders = fn (): Builder => DB::table($pivot)
            ->join($roles, "$roles.id", '=', "$pivot.$roleKey")
            ->whereNotIn("$roles.name", $unprivileged);

        $cap = Rows::cap();

        // Exact counts come from the database; the rows behind the IDs and
        // hashes are bounded, so a role held by most users cannot flood PHP.
        $count = $holders()->count();
        $counts = $this->countsBy($holders(), "$roles.id", $cap);

        $rows = $holders()
            ->orderBy("$roles.id")
            ->orderBy("$pivot.$modelKey")
            ->limit($cap)
            ->get(["$roles.id as role_id", "$roles.name as role", "$pivot.$modelKey as model_id"]);

        // Keyed by role ID: a role name is text somebody typed, so it is only
        // printed when it is a plain slug.
        $byRole = [];
        $names = [];
        foreach ($rows as $row) {
            $byRole[$row->role_id][] = $row->model_id;

            if (is_string($row->role) && preg_match(self::SAFE_NAME, $row->role) === 1) {
                $names[$row->role_id] = $row->role;
            }
        }

        return new Result(
            count: $count,
            ids: $rows->pluck('model_id')->unique()->values()->all(),
            meta: [
                'counts' => $counts,
                // A stable fingerprint per role so the agent can spot a change without the full list.
                'hashes' => $this->hashes($byRole, $counts),
                'names' => $names,
                'rows_capped' => $count > $cap,
                'role_permissions' => $this->rolePermissions($roleKey, $cap),
                'direct_permissions' => $this->directPermissions($modelKey, $cap),
            ],
            snapshot: true,
        );
    }

    /**
     * What every role is allowed to do, unprivileged roles included: giving an
     * ordinary role an admin permission is a way to promote everyone who holds it.
     *
     * @return array{counts: array, hashes: array, rows_capped: bool}|null null when the table does not exist
     */
    private function rolePermissions(string $roleKey, int $cap): ?array
    {
        $table = Identifier::config('permission.table_names.role_has_permissions', 'role_has_permissions');
        $permissionKey = Identifier::config('permission.column_names.permission_pivot_key', 'permission_id');

        if (! Schema::hasTable($table)) {
            return null;
        }

        $total = DB::table($table)->count();
        $counts = $this->countsBy(DB::table($table), "$table.$roleKey", $cap);

        $byRole = [];
        $rows = DB::table($table)->orderBy($roleKey)->orderBy($permissionKey)->limit($cap)->get(["$roleKey as role_id", "$permissionKey as permission_id"]);
        foreach ($rows as $row) {
            $byRole[$row->role_id][] = $row->permission_id;
        }

        return [
            'counts' => $counts,
            'hashes' => $this->hashes($byRole, $counts),
            'rows_capped' => $total > $cap,
        ];
    }

    /**
     * Permissions given straight to a user, which no role list shows.
     *
     * @return array{count: int, holders: int, hash: string|null}|null null when the table does not exist
     */
    private function directPermissions(string $modelKey, int $cap): ?array
    {
        $table = Identifier::config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $permissionKey = Identifier::config('permission.column_names.permission_pivot_key', 'permission_id');

        if (! Schema::hasTable($table)) {
            return null;
        }

        $count = DB::table($table)->count();
        $rows = DB::table($table)->orderBy($permissionKey)->orderBy($modelKey)->limit($cap)->get(["$permissionKey as permission_id", "$modelKey as model_id"]);

        return [
            'count' => $count,
            'holders' => DB::table($table)->distinct()->count($modelKey),
            // Left out when the list was cut: a fingerprint of part of it would mislead.
            'hash' => $count > $cap
                ? null
                : hash('sha256', $rows->map(fn ($row) => $row->permission_id.':'.$row->model_id)->implode(',')),
        ];
    }

    /**
     * @return array<int|string, int> exact row counts keyed by the grouped column
     */
    private function countsBy(Builder $query, string $column, int $cap): array
    {
        $wrapped = DB::connection()->getQueryGrammar()->wrap($column);

        return $query
            ->groupBy($column)
            ->orderBy($column)
            ->limit($cap)
            ->selectRaw("$wrapped as group_key, count(*) as total")
            ->pluck('total', 'group_key')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * Fingerprints of the lists that were read in full. A fingerprint of a
     * partly read list would change for the wrong reasons, so it is left out.
     *
     * @param  array<int|string, array<int, int|string>>  $lists
     * @param  array<int|string, int>  $counts
     * @return array<int|string, string>
     */
    private function hashes(array $lists, array $counts): array
    {
        $hashes = [];
        foreach ($lists as $key => $ids) {
            if (count($ids) === ($counts[$key] ?? null)) {
                $hashes[$key] = hash('sha256', implode(',', $ids));
            }
        }

        return $hashes;
    }
}
