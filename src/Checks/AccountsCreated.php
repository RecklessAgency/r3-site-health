<?php

namespace Reckless\SiteHealth\Checks;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Reckless\SiteHealth\Contracts\Check;
use Reckless\SiteHealth\Result;

class AccountsCreated implements Check
{
    public function name(): string
    {
        return 'accounts-created';
    }

    public function description(): string
    {
        return 'User accounts created in the window, with the busiest hour.';
    }

    public function run(CarbonImmutable $since): Result
    {
        $table = config('r3-health.accounts.table', 'users');
        $column = config('r3-health.accounts.created_at', 'created_at');

        $rows = DB::table($table)
            ->where($column, '>=', $since)
            ->orderBy($column)
            ->get(['id', $column]);

        $perHour = [];
        foreach ($rows as $row) {
            $hour = CarbonImmutable::parse($row->{$column})->format('Y-m-d H:00');
            $perHour[$hour] = ($perHour[$hour] ?? 0) + 1;
        }

        arsort($perHour);

        return new Result(
            count: $rows->count(),
            ids: $rows->pluck('id')->all(),
            meta: [
                'busiest_hour' => array_key_first($perHour),
                'busiest_hour_count' => $perHour === [] ? 0 : reset($perHour),
            ],
        );
    }
}
