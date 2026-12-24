<?php

namespace Reckless\SiteHealth\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Reckless\SiteHealth\Contracts\Check;
use Reckless\SiteHealth\Result;
use Reckless\SiteHealth\SiteHealthServiceProvider;

class HealthCommandTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [SiteHealthServiceProvider::class];
    }

    /**
     * In-memory SQLite by default. Set DB_CONNECTION to mysql or mariadb (with
     * DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME and DB_PASSWORD) to run the
     * suite against a real server: the read-only transaction only exists there.
     * Laravel 10 has no mariadb driver, so use mysql for a MariaDB server on it.
     */
    protected function defineEnvironment($app): void
    {
        $connection = env('DB_CONNECTION', 'testing');

        $app['config']->set('database.default', $connection);

        if ($connection !== 'testing') {
            $app['config']->set("database.connections.$connection", [
                'driver' => $connection,
                'host' => env('DB_HOST', '127.0.0.1'),
                'port' => env('DB_PORT', '3306'),
                'database' => env('DB_DATABASE', 'r3_health'),
                'username' => env('DB_USERNAME', 'root'),
                'password' => env('DB_PASSWORD', ''),
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
            ]);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-24 12:00:00');

        // A real server keeps tables between tests, unlike in-memory SQLite.
        $this->dropTables();

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('email');
            $t->boolean('super')->default(false);
            $t->timestamps();
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('model_has_roles', function (Blueprint $t) {
            $t->unsignedBigInteger('role_id');
            $t->string('model_type');
            $t->unsignedBigInteger('model_id');
        });

        DB::table('roles')->insert([['id' => 1, 'name' => 'customer'], ['id' => 2, 'name' => 'cms'], ['id' => 3, 'name' => 'admin']]);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        $this->dropTables();

        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function dropTables(): void
    {
        foreach (['model_has_roles', 'roles', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function onMySql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function health(array $args): array
    {
        Artisan::call('r3:health', $args);

        return json_decode(trim(Artisan::output()), true);
    }

    private function user(int $id, string $createdAt, bool $super = false): void
    {
        DB::table('users')->insert(['id' => $id, 'email' => "u$id@example.test", 'super' => $super, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
    }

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
        $this->assertSame('2026-12-24 09:00', $out['checks']['accounts-created']['meta']['busiest_hour']);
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
        $this->assertSame(['cms' => 1], $check['meta']['counts']);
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
        foreach (['1m', '8d', '2w', '1h; rm -rf /', ''] as $since) {
            $this->assertSame(2, Artisan::call('r3:health', ['--since' => $since]), $since);
        }

        $this->assertSame(2, Artisan::call('r3:health', ['--check' => ['nope']]));
    }

    public function test_a_check_cannot_write(): void
    {
        config()->set('r3-health.checks', [WritingCheck::class]);

        $this->health([]);

        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, DB::table('users')->count());
    }

    public function test_a_write_inside_a_check_fails_on_mysql_and_is_rolled_back(): void
    {
        if (! $this->onMySql()) {
            $this->markTestSkipped('Needs a MySQL or MariaDB server: set DB_CONNECTION.');
        }

        config()->set('r3-health.checks', [WritingCheck::class]);

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        $out = $this->health([]);

        // The server refuses the insert, so the check reports an error rather than a result.
        $this->assertSame(['error' => 'QueryException'], $out['checks']['writing']);
        $this->assertContains('SET TRANSACTION READ ONLY', $statements);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, DB::table('users')->count());

        // Read-only covers that one transaction: the connection can write again afterwards.
        $this->user(1, '2026-12-24 11:00:00');
        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_inside_an_open_transaction_the_write_is_still_rolled_back(): void
    {
        config()->set('r3-health.checks', [WritingCheck::class]);

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        DB::beginTransaction();

        $out = $this->health([]);

        // The transaction cannot be made read-only once it is open, so the
        // write runs and the savepoint around the check undoes it.
        $this->assertSame(1, $out['checks']['writing']['count']);
        $this->assertNotContains('SET TRANSACTION READ ONLY', $statements);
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
