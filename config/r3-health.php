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

    /*
    | Database connection the command runs on (a key of database.connections).
    | Null means the default connection. The strongest setup is a connection
    | whose database user has SELECT only: then the server itself refuses writes.
    */
    'connection' => env('R3_HEALTH_CONNECTION'),

    // Longest one statement may run, in seconds, on MySQL, MariaDB and PostgreSQL. 0 for no limit.
    'statement_timeout_seconds' => 5,

    // Most IDs any one check returns. The count is always exact.
    'max_ids' => 200,

    // Most rows any one query of a built-in check reads into PHP (never more than 50,000).
    'max_rows' => 5000,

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
