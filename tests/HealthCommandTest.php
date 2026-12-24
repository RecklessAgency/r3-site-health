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

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
    }

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-24 12:00:00');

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
        $this->app->bind(WritingCheck::class, fn () => new WritingCheck);
        config()->set('r3-health.checks', [WritingCheck::class]);

        $this->health([]);

        $this->assertSame(0, DB::table('users')->count());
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
