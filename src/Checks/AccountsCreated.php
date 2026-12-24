<?php

namespace Reckless\SiteHealth\Checks;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Reckless\SiteHealth\Contracts\Check;
use Reckless\SiteHealth\Result;
use Reckless\SiteHealth\Support\Identifier;
use Reckless\SiteHealth\Support\Rows;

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
        $table = Identifier::config('r3-health.accounts.table', 'users');
        $column = Identifier::config('r3-health.accounts.created_at', 'created_at');

        $inWindow = fn (): Builder => DB::table($table)->where($column, '>=', $since);

        // The database counts; PHP only ever holds the IDs it will print, so a
        // flood of sign-ups does not make this check heavier.
        $count = $inWindow()->count();
        $ids = $inWindow()->orderBy($column)->orderBy('id')->limit(Rows::idLimit())->pluck('id')->all();

        return new Result(
            count: $count,
            ids: $ids,
            meta: $this->busiestHour($inWindow, $column, $count) + $this->outOfWindow($table, $column, $since, $inWindow),
        );
    }

    /**
     * Signs of accounts that would not show in the window: rows whose date was
     * set in the past or left empty. Only meaningful for auto-increment IDs.
     *
     * @param  callable(): Builder  $inWindow
     * @return array<string, int|null>
     */
    private function outOfWindow(string $table, string $column, CarbonImmutable $since, callable $inWindow): array
    {
        $maxId = DB::table($table)->max('id');
        $firstInWindow = $inWindow()->min('id');
        $numeric = fn ($id): bool => is_int($id) || (is_string($id) && ctype_digit($id));

        return [
            // The agent compares this with the last run: a jump larger than the counts explain means unseen rows.
            'max_id' => $numeric($maxId) ? (int) $maxId : null,
            // Rows newer by ID than the first account in the window, but dated before it.
            'backdated' => $numeric($firstInWindow)
                ? DB::table($table)->where('id', '>', $firstInWindow)->where($column, '<', $since)->count()
                : null,
            'undated' => DB::table($table)->whereNull($column)->count(),
        ];
    }

    /**
     * @param  callable(): Builder  $inWindow
     * @return array<string, int|string|bool|null>
     */
    private function busiestHour(callable $inWindow, string $column, int $count): array
    {
        $connection = DB::connection();
        $wrapped = $connection->getQueryGrammar()->wrap($column);

        $hour = match ($connection->getDriverName()) {
            'mysql', 'mariadb' => "DATE_FORMAT($wrapped, '%Y-%m-%dT%H:00')",
            'pgsql' => "to_char($wrapped, 'YYYY-MM-DD\"T\"HH24:00')",
            'sqlite' => "strftime('%Y-%m-%dT%H:00', $wrapped)",
            default => null,
        };

        if ($hour !== null) {
            $busiest = $inWindow()
                ->selectRaw("$hour as hour_bucket, count(*) as total")
                ->groupBy('hour_bucket')
                ->orderByDesc('total')
                ->orderBy('hour_bucket')
                ->limit(1)
                ->first();

            return [
                'busiest_hour' => $busiest?->hour_bucket,
                'busiest_hour_count' => (int) ($busiest?->total ?? 0),
            ];
        }

        // Other databases: group in PHP, over a bounded number of rows.
        $cap = Rows::cap();
        $perHour = [];
        foreach ($inWindow()->orderBy($column)->limit($cap)->pluck($column) as $createdAt) {
            $bucket = CarbonImmutable::parse($createdAt)->format('Y-m-d\TH:00');
            $perHour[$bucket] = ($perHour[$bucket] ?? 0) + 1;
        }

        arsort($perHour);

        return [
            'busiest_hour' => array_key_first($perHour),
            'busiest_hour_count' => $perHour === [] ? 0 : reset($perHour),
            // True when the window held more rows than were read, so the hour is from the oldest part of it.
            'busiest_hour_partial' => $count > $cap,
        ];
    }
}
