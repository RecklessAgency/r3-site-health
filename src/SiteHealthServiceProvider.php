<?php

namespace Reckless\SiteHealth;

use Illuminate\Support\ServiceProvider;
use Reckless\SiteHealth\Console\HealthCommand;

class SiteHealthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/r3-health.php', 'r3-health');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/r3-health.php' => config_path('r3-health.php'),
            ], 'r3-health-config');

            $this->commands([HealthCommand::class]);
        }
    }
}
