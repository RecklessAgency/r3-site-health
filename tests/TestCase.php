<?php

namespace Reckless\SiteHealth\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Testbench;
use Reckless\SiteHealth\SiteHealthServiceProvider;

abstract class TestCase extends Testbench
{
    protected function getPackageProviders($app): array
    {
        return [SiteHealthServiceProvider::class];
    }

    /**
     * In-memory SQLite by default. Set DB_CONNECTION to mysql, mariadb or pgsql
     * (with DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME and DB_PASSWORD) to run
     * the suite against a real server: server-side read-only only exists there.
     * Laravel 10 has no mariadb driver, so use mysql for a MariaDB server on it.
     */
    protected function defineEnvironment($app): void
    {
        $connection = env('DB_CONNECTION', 'testing');

        $app['config']->set('database.default', $connection);

        // A second database, for checks that read from more than one.
        $app['config']->set('database.connections.second', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

        if ($connection !== 'testing') {
            $pgsql = $connection === 'pgsql';

            $app['config']->set("database.connections.$connection", [
                'driver' => $connection,
                'host' => env('DB_HOST', '127.0.0.1'),
                'port' => env('DB_PORT', $pgsql ? '5432' : '3306'),
                'database' => env('DB_DATABASE', 'r3_health'),
                'username' => env('DB_USERNAME', $pgsql ? 'postgres' : 'root'),
                'password' => env('DB_PASSWORD', ''),
                'prefix' => '',
            ] + ($pgsql
                ? ['charset' => 'utf8', 'search_path' => 'public', 'sslmode' => 'prefer']
                : ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']));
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

        Schema::create('role_has_permissions', function (Blueprint $t) {
            $t->unsignedBigInteger('permission_id');
            $t->unsignedBigInteger('role_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $t) {
            $t->unsignedBigInteger('permission_id');
            $t->string('model_type');
            $t->unsignedBigInteger('model_id');
        });
        // Statamic's eloquent user driver keeps role and group handles as text.
        Schema::create('role_user', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id');
            $t->string('role_id');
        });
        Schema::create('group_user', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id');
            $t->string('group_id');
        });
        Schema::connection('second')->create('audit', function (Blueprint $t) {
            $t->id();
            $t->string('note');
        });

        DB::table('roles')->insert([['id' => 1, 'name' => 'customer'], ['id' => 2, 'name' => 'cms'], ['id' => 3, 'name' => 'admin']]);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        $this->dropTables();
        DB::purge('second');

        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    protected function dropTables(): void
    {
        foreach (['subscribers', 'group_user', 'role_user', 'model_has_permissions', 'role_has_permissions', 'model_has_roles', 'roles', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    protected function onMySql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * @return array{0: int, 1: string} exit code and raw output
     */
    protected function runHealth(array $args = []): array
    {
        $exit = Artisan::call('r3:health', $args);

        return [$exit, Artisan::output()];
    }

    protected function health(array $args): array
    {
        Artisan::call('r3:health', $args);

        return json_decode(trim(Artisan::output()), true);
    }

    protected function user(int $id, string $createdAt, bool $super = false): void
    {
        DB::table('users')->insert(['id' => $id, 'email' => "u$id@example.test", 'super' => $super, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
    }
}
