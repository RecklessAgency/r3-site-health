<?php

namespace Reckless\SiteHealth\Console;

use Carbon\CarbonImmutable;
use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Reckless\SiteHealth\Contracts\Check;
use Throwable;

class HealthCommand extends Command
{
    public const SCHEMA = 1;

    protected $signature = 'r3:health
        {--check=* : Check name(s) to run; all checks when omitted}
        {--since=24h : Window as minutes, hours or days, for example 30m, 2h, 7d}
        {--list : List the available checks}';

    protected $description = 'Read-only health checks for the R3 server agent. Prints JSON: counts and IDs only.';

    public function handle(): int
    {
        $checks = $this->checks();

        if ($this->option('list')) {
            return $this->emit([
                'checks' => collect($checks)->map(fn (Check $c) => $c->description())->all(),
            ]);
        }

        $since = $this->parseSince((string) $this->option('since'));
        if ($since === null) {
            return $this->emit(['error' => 'invalid --since'], self::INVALID);
        }

        $wanted = $this->option('check');
        $unknown = array_diff($wanted, array_keys($checks));
        if ($unknown !== []) {
            return $this->emit(['error' => 'unknown check', 'unknown' => array_values($unknown)], self::INVALID);
        }

        $run = $wanted === [] ? $checks : array_intersect_key($checks, array_flip($wanted));
        $maxIds = (int) config('r3-health.max_ids', 200);
        $results = [];

        foreach ($run as $name => $check) {
            $results[$name] = $this->readOnly(function () use ($check, $since, $maxIds) {
                try {
                    return $check->run($since)->toArray($maxIds);
                } catch (Throwable $e) {
                    // Class name only: exception messages can echo request data.
                    return ['error' => class_basename($e)];
                }
            });
        }

        return $this->emit([
            'since' => $since->toIso8601String(),
            'checks' => $results,
        ]);
    }

    /**
     * @return array<string, Check>
     */
    private function checks(): array
    {
        $checks = [];
        foreach (config('r3-health.checks', []) as $class) {
            $check = app($class);
            if ($check instanceof Check) {
                $checks[$check->name()] = $check;
            }
        }

        return $checks;
    }

    private function parseSince(string $value): ?CarbonImmutable
    {
        if (! preg_match('/^(\d{1,4})(m|h|d)$/', $value, $m)) {
            return null;
        }

        $minutes = (int) $m[1] * ['m' => 1, 'h' => 60, 'd' => 1440][$m[2]];
        $min = (int) config('r3-health.min_window_minutes', 5);
        $max = (int) config('r3-health.max_window_days', 7) * 1440;

        if ($minutes < $min || $minutes > $max) {
            return null;
        }

        return CarbonImmutable::now()->subMinutes($minutes);
    }

    /**
     * Run inside a transaction that is always rolled back, read-only where the
     * database supports it, so a check can never change data.
     */
    private function readOnly(callable $callback): mixed
    {
        $connection = DB::connection();

        // MySQL only allows this outside a transaction; inside one (for example a
        // test wrapped in a transaction) the rolled-back savepoint still applies.
        if ($connection->transactionLevel() === 0
            && in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $connection->statement('SET TRANSACTION READ ONLY');
        }

        $connection->beginTransaction();

        try {
            return $callback();
        } finally {
            $connection->rollBack();
        }
    }

    private function emit(array $payload, int $status = self::SUCCESS): int
    {
        $this->line(json_encode([
            'schema' => self::SCHEMA,
            'package' => $this->packageVersion(),
            'generated_at' => CarbonImmutable::now()->toIso8601String(),
        ] + $payload, JSON_UNESCAPED_SLASHES));

        return $status;
    }

    private function packageVersion(): ?string
    {
        try {
            return InstalledVersions::getPrettyVersion('reckless/r3-site-health');
        } catch (Throwable) {
            return null;
        }
    }
}
