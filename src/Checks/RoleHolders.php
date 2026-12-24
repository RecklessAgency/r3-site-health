<?php

namespace Reckless\SiteHealth\Checks;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Reckless\SiteHealth\Contracts\Check;
use Reckless\SiteHealth\Result;

/**
 * Who holds each privileged Spatie role right now. Spatie's pivot table has no
 * timestamps, so this is a snapshot: the agent compares it with yesterday's to
 * see new assignments.
 */
class RoleHolders implements Check
{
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
        $roles = config('permission.table_names.roles', 'roles');
        $pivot = config('permission.table_names.model_has_roles', 'model_has_roles');
        $modelKey = config('permission.column_names.model_morph_key', 'model_id');

        if (! Schema::hasTable($roles) || ! Schema::hasTable($pivot)) {
            return new Result(0, [], ['skipped' => 'spatie tables not found'], snapshot: true);
        }

        $unprivileged = config('r3-health.roles.unprivileged', ['customer']);

        $rows = DB::table($pivot)
            ->join($roles, "$roles.id", '=', "$pivot.role_id")
            ->whereNotIn("$roles.name", $unprivileged)
            ->orderBy("$roles.name")
            ->orderBy("$pivot.$modelKey")
            ->get(["$roles.name as role", "$pivot.$modelKey as model_id"]);

        $byRole = [];
        foreach ($rows as $row) {
            $byRole[$row->role][] = $row->model_id;
        }

        return new Result(
            count: $rows->count(),
            ids: $rows->pluck('model_id')->unique()->values()->all(),
            meta: [
                'counts' => array_map('count', $byRole),
                // A stable fingerprint per role so the agent can spot a change without the full list.
                'hashes' => array_map(fn (array $ids) => hash('sha256', implode(',', $ids)), $byRole),
            ],
            snapshot: true,
        );
    }
}
