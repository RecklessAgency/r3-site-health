<?php

namespace Reckless\SiteHealth\Console;

use Carbon\CarbonImmutable;
use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use JsonException;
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
                'checks' => collect($checks)->map(fn (Check $c) => $this->describe($c))->all(),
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

    /**
     * Descriptions are written by developers, but they are still held to one
     * short line of printable ASCII.
     */
    private function describe(Check $check): string
    {
        try {
            $description = $check->description();
        } catch (Throwable) {
            return '';
        }

        return preg_match('/\A[\x20-\x7E]{0,200}\z/', $description) === 1 ? $description : '';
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
        [$json, $encoded] = self::encode([
            'schema' => self::SCHEMA,
            'package' => $this->packageVersion(),
            'generated_at' => CarbonImmutable::now()->toIso8601String(),
        ] + $payload);

        $this->line($json);

        return $encoded ? $status : self::FAILURE;
    }

    /**
     * One line of JSON, whatever the payload holds. Bytes that are not valid
     * UTF-8 are replaced; anything else that cannot be encoded gives an error
     * object, never an empty line.
     *
     * @return array{0: string, 1: bool} the line and whether the payload was encoded
     */
    public static function encode(array $payload): array
    {
        try {
            return [json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), true];
        } catch (JsonException) {
            return ['{"schema":'.self::SCHEMA.',"error":"JsonException"}', false];
        }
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
