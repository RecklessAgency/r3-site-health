<?php

return [

    /*
    | Checks the r3:health command can run. Each class implements
    | Reckless\SiteHealth\Contracts\Check. Add project-specific checks
    | (orders, refunds, vouchers) here.
    */
    'checks' => [
        Reckless\SiteHealth\Checks\AccountsCreated::class,
        Reckless\SiteHealth\Checks\RoleHolders::class,
        Reckless\SiteHealth\Checks\StatamicSuperUsers::class,
    ],

    // Most IDs any one check returns. The count is always exact.
    'max_ids' => 200,

    // Shortest and longest window the agent may ask for.
    'min_window_minutes' => 5,
    'max_window_days' => 7,

    'accounts' => [
        'table' => 'users',
        'created_at' => 'created_at',
    ],

    // Spatie laravel-permission: every role not listed here is treated as privileged.
    'roles' => [
        'unprivileged' => ['customer'],
    ],

    'statamic' => [
        'users_table' => 'users',
        'super_column' => 'super',
    ],

];
