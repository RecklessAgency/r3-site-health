<?php

namespace Reckless\SiteHealth\Console;

use Carbon\CarbonImmutable;
use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use JsonException;
use Reckless\SiteHealth\Contracts\Check;
use Reckless\SiteHealth\Contracts\UsesConnections;
use Reckless\SiteHealth\Support\ReadOnlyGuard;
use Throwable;

class HealthCommand extends Command
{
    public const SCHEMA = 1;

    /**
     * Exit code when another run holds the lock.
     */
    public const ALREADY_RUNNING = 3;

    /**
     * Check names: short kebab-case, as passed to --check.
     */
    public const CHECK_NAME = '/\A[a-z0-9-]{1,64}\z/';

    /**
     * Most --check values one run accepts.
     */
    public const MAX_CHECK_OPTIONS = 20;

    protected $signature = 'r3:health
        {--check=* : Check name(s) to run; all checks when omitted}
        {--since=24h : Window as minutes, hours or days, for example 30m, 2h, 7d}
        {--list : List the available checks}';

    protected $description = 'Read-only health checks for the R3 server agent. Prints JSON: counts and IDs only.';

    public function handle(): int
    {
        try {
            return $this->runHealth();
        } catch (Throwable $e) {
            // Anything that fails outside a check (the connection, the config, a
            // check's constructor) is logged in full and printed as a class name.
            try {
                report($e);
            } catch (Throwable) {
                // Reporting must not turn into output.
            }

            $this->line(self::encode(['schema' => self::SCHEMA, 'error' => self::errorName($e)])[0]);

            return self::FAILURE;
        }
    }

    /**
     * The class name of an exception, and nothing else. Messages can echo
     * request data, and an anonymous class name carries a file path.
     */
    public static function errorName(Throwable $e): string
    {
        $name = class_basename($e);

        return preg_match('/\A[A-Za-z0-9_]{1,80}\z/', $name) === 1 ? $name : 'Exception';
    }

    private function runHealth(): int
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

        $wanted = array_values(array_unique((array) $this->option('check')));

        if (count($wanted) > self::MAX_CHECK_OPTIONS) {
            return $this->emit(['error' => 'too many --check values'], self::INVALID);
        }

        foreach ($wanted as $name) {
            if (! is_string($name) || preg_match(self::CHECK_NAME, $name) !== 1) {
                return $this->emit(['error' => 'invalid --check'], self::INVALID);
            }
        }

        // Unknown names are counted, never repeated back.
        $unknown = array_diff($wanted, array_keys($checks));
        if ($unknown !== []) {
            return $this->emit(['error' => 'unknown check', 'unknown_count' => count($unknown)], self::INVALID);
        }

        $run = $wanted === [] ? $checks : array_intersect_key($checks, array_flip($wanted));

        $previousDefault = DB::getDefaultConnection();
        $dedicated = config('r3-health.connection');

        if ($dedicated !== null && $dedicated !== '') {
            if (! $this->isConnectionName($dedicated)) {
                return $this->emit(['error' => 'InvalidConfig'], self::FAILURE);
            }

            // Checks use the default connection, so this points them all at the dedicated one.
            DB::setDefaultConnection($dedicated);
        }

        $main = DB::connection();
        $locked = false;

        try {
            if (! $this->lock($main)) {
                return $this->emit(['error' => 'AlreadyRunning'], self::ALREADY_RUNNING);
            }
            $locked = true;

            [$results, $complete] = $this->runChecks($run, $since);
        } finally {
            if ($locked) {
                $this->unlock($main);
            }

            DB::setDefaultConnection($previousDefault);
        }

        return $this->emit([
            'since' => $since->toIso8601String(),
            'checks' => $results,
        ], $complete ? self::SUCCESS : self::FAILURE);
    }

    /**
     * @param  array<string, Check>  $run
     * @return array{0: array<string, array>, 1: bool} results by check name and whether every check ran cleanly
     */
    private function runChecks(array $run, CarbonImmutable $since): array
    {
        $maxIds = (int) config('r3-health.max_ids', 200);
        $guard = new ReadOnlyGuard(
            $this->laravel->make('db'),
            $this->laravel->bound('events') ? $this->laravel->make('events') : null,
            (int) config('r3-health.statement_timeout_seconds', 5),
        );

        $results = [];
        $stopped = false;

        foreach ($run as $name => $check) {
            if ($stopped) {
                $results[$name] = ['error' => 'NotRun'];

                continue;
            }

            $connections = $this->connectionsFor($check);
            if ($connections === null) {
                $results[$name] = ['error' => 'InvalidConfig'];

                continue;
            }

            [$result, $violation] = $guard->run($connections, function () use ($check, $since, $maxIds) {
                try {
                    return $check->run($since)->toArray($maxIds);
                } catch (Throwable $e) {
                    return ['error' => self::errorName($e)];
                }
            });

            if ($violation !== null) {
                // The check left the read-only wrapper, so nothing it returned is
                // trusted and no further check runs on this connection state.
                $result = ['error' => $violation];
                $stopped = true;
            }

            $results[$name] = $result;
        }

        return [$results, ! $stopped];
    }

    /**
     * The connection the command runs on plus any the check declares.
     *
     * @return array<int, string>|null null when the check names a connection that is not configured
     */
    private function connectionsFor(Check $check): ?array
    {
        $names = [DB::getDefaultConnection()];

        if ($check instanceof UsesConnections) {
            try {
                $declared = $check->connections();
            } catch (Throwable) {
                return null;
            }

            foreach ($declared as $name) {
                if (! $this->isConnectionName($name)) {
                    return null;
                }

                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    private function isConnectionName(mixed $name): bool
    {
        return is_string($name) && $name !== '' && is_array(config("database.connections.$name"));
    }

    /**
     * Take a server-side named lock so two runs cannot overlap. MySQL and
     * MariaDB only: the lock needs no cache and no table, and the server frees
     * it if the process dies.
     */
    private function lock(Connection $connection): bool
    {
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return true;
        }

        return (int) $connection->selectOne('SELECT GET_LOCK(?, 0) AS l', [self::lockName($connection)])->l === 1;
    }

    private function unlock(Connection $connection): void
    {
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        try {
            $connection->selectOne('SELECT RELEASE_LOCK(?) AS l', [self::lockName($connection)]);
        } catch (Throwable) {
            // The server frees the lock when the connection closes.
        }
    }

    /**
     * Named locks are shared by every database on a server, so the name carries
     * the database: two sites on one server must not block each other.
     */
    public static function lockName(Connection $connection): string
    {
        return 'r3-health:'.substr(hash('sha256', (string) $connection->getDatabaseName()), 0, 32);
    }

    /**
     * @return array<string, Check>
     */
    private function checks(): array
    {
        $checks = [];
        foreach (config('r3-health.checks', []) as $class) {
            $check = app($class);
            if (! $check instanceof Check) {
                continue;
            }

            // The name becomes a JSON key, so a check with any other kind of name is left out.
            $name = $check->name();
            if (preg_match(self::CHECK_NAME, $name) === 1) {
                $checks[$name] = $check;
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
        if (! preg_match('/\A(\d{1,4})(m|h|d)\z/', $value, $m)) {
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
