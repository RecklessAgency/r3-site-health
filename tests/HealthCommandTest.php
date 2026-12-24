<?php

namespace Reckless\SiteHealth\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Reckless\SiteHealth\Console\HealthCommand;
use Reckless\SiteHealth\Contracts\Check;
use Reckless\SiteHealth\Result;
use Reckless\SiteHealth\Support\ReadOnlyGuard;

class HealthCommandTest extends TestCase
{
    public function test_counts_accounts_created_in_the_window_with_the_busiest_hour(): void
    {
        $this->user(1, '2026-12-22 10:00:00');
        $this->user(2, '2026-12-24 09:05:00');
        $this->user(3, '2026-12-24 09:30:00');
        $this->user(4, '2026-12-24 11:10:00');

        $out = $this->health(['--check' => ['accounts-created'], '--since' => '24h']);

        $this->assertSame(1, $out['schema']);
        $this->assertSame(3, $out['checks']['accounts-created']['count']);
        $this->assertSame([2, 3, 4], $out['checks']['accounts-created']['ids']);
        $this->assertSame('2026-12-24T09:00', $out['checks']['accounts-created']['meta']['busiest_hour']);
        $this->assertSame(2, $out['checks']['accounts-created']['meta']['busiest_hour_count']);
    }

    public function test_never_returns_emails(): void
    {
        $this->user(1, '2026-12-24 11:00:00', super: true);

        Artisan::call('r3:health');

        $this->assertStringNotContainsString('example.test', Artisan::output());
    }

    public function test_privileged_roles_snapshot_ignores_customers(): void
    {
        $this->user(1, '2026-12-01 00:00:00');
        $this->user(2, '2026-12-01 00:00:00');
        DB::table('model_has_roles')->insert([
            ['role_id' => 1, 'model_type' => 'App\Models\User', 'model_id' => 1],
            ['role_id' => 2, 'model_type' => 'App\Models\User', 'model_id' => 2],
        ]);

        $check = $this->health(['--check' => ['privileged-roles']])['checks']['privileged-roles'];

        $this->assertTrue($check['snapshot']);
        $this->assertSame(1, $check['count']);
        $this->assertSame([2], $check['ids']);
        $this->assertSame([2 => 1], $check['meta']['counts']);
        $this->assertSame([2 => 'cms'], $check['meta']['names']);
    }

    public function test_statamic_super_users(): void
    {
        $this->user(1, '2026-12-01 00:00:00', super: true);
        $this->user(2, '2026-12-01 00:00:00');

        $check = $this->health(['--check' => ['statamic-super-users']])['checks']['statamic-super-users'];

        $this->assertSame([1], $check['ids']);
    }

    public function test_ids_are_capped_but_the_count_is_exact(): void
    {
        config()->set('r3-health.max_ids', 2);
        foreach (range(1, 5) as $id) {
            $this->user($id, '2026-12-24 11:00:00');
        }

        $check = $this->health(['--check' => ['accounts-created']])['checks']['accounts-created'];

        $this->assertSame(5, $check['count']);
        $this->assertCount(2, $check['ids']);
        $this->assertTrue($check['ids_truncated']);
    }

    public function test_rejects_bad_windows_and_unknown_checks(): void
    {
        foreach (['1m', '8d', '2w', '1h; rm -rf /', '', "2h\n", "\n2h", ' 2h'] as $since) {
            $this->assertSame(2, Artisan::call('r3:health', ['--since' => $since]), $since);
        }

        $this->assertSame(2, Artisan::call('r3:health', ['--check' => ['nope']]));
    }

    public function test_a_check_cannot_write(): void
    {
        config()->set('r3-health.checks', [WritingCheck::class]);

        $out = $this->health([]);

        // SQLite, MySQL and MariaDB refuse the insert outright.
        $this->assertSame(['error' => 'QueryException'], $out['checks']['writing']);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, DB::table('users')->count());

        // Read-only ends with the check: the connection can write again afterwards.
        $this->user(1, '2026-12-24 11:00:00');
        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_mysql_gets_a_read_only_transaction_and_a_statement_time_limit(): void
    {
        if (! $this->onMySql()) {
            $this->markTestSkipped('Needs a MySQL or MariaDB server: set DB_CONNECTION.');
        }

        config()->set('r3-health.checks', [WritingCheck::class]);
        config()->set('r3-health.statement_timeout_seconds', 3);

        $variable = ReadOnlyGuard::isMariaDb(DB::connection()) ? 'max_statement_time' : 'max_execution_time';
        $before = DB::selectOne("SELECT @@SESSION.$variable AS v")->v;

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        $out = $this->health([]);

        $this->assertSame(['error' => 'QueryException'], $out['checks']['writing']);
        $this->assertContains('SET TRANSACTION READ ONLY', $statements);
        $this->assertContains(
            $variable === 'max_statement_time' ? 'SET SESSION max_statement_time = 3' : 'SET SESSION MAX_EXECUTION_TIME = 3000',
            $statements,
        );
        $this->assertEquals($before, DB::selectOne("SELECT @@SESSION.$variable AS v")->v);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, DB::table('users')->count());
    }

    public function test_a_slow_statement_is_cut_short_on_mysql(): void
    {
        if (! $this->onMySql()) {
            $this->markTestSkipped('Needs a MySQL or MariaDB server: set DB_CONNECTION.');
        }

        config()->set('r3-health.checks', [SlowCheck::class]);
        config()->set('r3-health.statement_timeout_seconds', 1);

        $started = microtime(true);
        $this->health([]);

        $this->assertLessThan(5, microtime(true) - $started);
    }

    public function test_a_second_run_is_refused_while_one_holds_the_lock_on_mysql(): void
    {
        if (! $this->onMySql()) {
            $this->markTestSkipped('Needs a MySQL or MariaDB server: set DB_CONNECTION.');
        }

        // Another session on the same server, standing in for a run in progress.
        config()->set('database.connections.holder', config('database.connections.'.DB::getDefaultConnection()));
        $lock = HealthCommand::lockName(DB::connection());
        $this->assertSame(1, (int) DB::connection('holder')->selectOne('SELECT GET_LOCK(?, 0) AS l', [$lock])->l);

        [$exit, $out] = $this->runHealth();

        $this->assertSame(3, $exit);
        $this->assertSame('AlreadyRunning', json_decode(trim($out), true)['error']);

        DB::connection('holder')->selectOne('SELECT RELEASE_LOCK(?) AS l', [$lock]);
        DB::purge('holder');

        [$exit] = $this->runHealth();

        $this->assertSame(0, $exit);
    }

    public function test_inside_an_open_transaction_the_write_is_still_undone(): void
    {
        config()->set('r3-health.checks', [WritingCheck::class]);

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        DB::beginTransaction();

        $out = $this->health([]);

        if ($this->onMySql()) {
            // MySQL cannot make a transaction read-only once it is open, so the
            // write runs and the savepoint around the check undoes it.
            $this->assertSame(1, $out['checks']['writing']['count']);
            $this->assertNotContains('SET TRANSACTION READ ONLY', $statements);
        } else {
            $this->assertSame(['error' => 'QueryException'], $out['checks']['writing']);
        }

        $this->assertSame(1, DB::transactionLevel());
        $this->assertSame(0, DB::table('users')->count());

        DB::rollBack();
    }

    public function test_errors_report_the_class_name_only(): void
    {
        config()->set('r3-health.checks', [FailingCheck::class]);

        $out = $this->health([]);

        $this->assertSame(['error' => 'RuntimeException'], $out['checks']['failing']);
    }

    public function test_lists_checks(): void
    {
        $out = $this->health(['--list' => true]);

        $this->assertArrayHasKey('accounts-created', $out['checks']);
        $this->assertArrayHasKey('privileged-roles', $out['checks']);
    }
}

class WritingCheck implements Check
{
    public function name(): string
    {
        return 'writing';
    }

    public function description(): string
    {
        return 'Tries to write.';
    }

    public function run(CarbonImmutable $since): Result
    {
        DB::table('users')->insert(['email' => 'x@example.test', 'created_at' => now(), 'updated_at' => now()]);

        return new Result(1);
    }
}

class FailingCheck implements Check
{
    public function name(): string
    {
        return 'failing';
    }

    public function description(): string
    {
        return 'Throws.';
    }

    public function run(CarbonImmutable $since): Result
    {
        throw new \RuntimeException('secret detail from request data');
    }
}

class SlowCheck implements Check
{
    public function name(): string
    {
        return 'slow';
    }

    public function description(): string
    {
        return 'Runs a statement that takes ten seconds.';
    }

    public function run(CarbonImmutable $since): Result
    {
        DB::select('SELECT SLEEP(10)');

        return new Result(0);
    }
}
