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
 * Who holds each privileged Spatie role right now. Spatie's pivot table has no
 * timestamps, so this is a snapshot: the agent compares it with yesterday's to
 * see new assignments.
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
        return 'Current holders of every privileged Spatie role (snapshot).';
    }

    public function run(CarbonImmutable $since): Result
    {
        $roles = Identifier::config('permission.table_names.roles', 'roles');
        $pivot = Identifier::config('permission.table_names.model_has_roles', 'model_has_roles');
        $modelKey = Identifier::config('permission.column_names.model_morph_key', 'model_id');

        if (! Schema::hasTable($roles) || ! Schema::hasTable($pivot)) {
            return new Result(0, [], ['skipped' => 'spatie-tables-not-found'], snapshot: true);
        }

        $unprivileged = config('r3-health.roles.unprivileged', ['customer']);

        $holders = fn (): Builder => DB::table($pivot)
            ->join($roles, "$roles.id", '=', "$pivot.role_id")
            ->whereNotIn("$roles.name", $unprivileged);

        $cap = Rows::cap();

        // Exact counts come from the database; the rows behind the IDs and
        // hashes are bounded, so a role held by most users cannot flood PHP.
        $count = $holders()->count();
        $counts = $holders()
            ->groupBy("$roles.id")
            ->orderBy("$roles.id")
            ->limit($cap)
            ->selectRaw($this->column("$roles.id").' as role_id, count(*) as total')
            ->pluck('total', 'role_id')
            ->map(fn ($total) => (int) $total)
            ->all();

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

        // A fingerprint of a partly read list would change for the wrong reasons, so it is left out.
        $complete = array_filter($byRole, fn (array $ids, $role) => count($ids) === ($counts[$role] ?? null), ARRAY_FILTER_USE_BOTH);

        return new Result(
            count: $count,
            ids: $rows->pluck('model_id')->unique()->values()->all(),
            meta: [
                'counts' => $counts,
                // A stable fingerprint per role so the agent can spot a change without the full list.
                'hashes' => array_map(fn (array $ids) => hash('sha256', implode(',', $ids)), $complete),
                'names' => $names,
                'rows_capped' => $count > $cap,
            ],
            snapshot: true,
        );
    }

    private function column(string $qualified): string
    {
        return DB::connection()->getQueryGrammar()->wrap($qualified);
    }
}
