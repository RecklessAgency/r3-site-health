# R3 site health

Read-only application checks that the R3 server agent runs on demand (DT-383). The agent never gets database access: it runs this command, which uses the app's own connection and models, and reads the JSON it prints.

## Supported versions

| Laravel | PHP | Test bench | PHPUnit |
|---|---|---|---|
| 10 | 8.1 to 8.3 | 8 | 10 |
| 11 | 8.2 to 8.4 | 9 | 10, 11 or 12 |
| 12 | 8.2 to 8.4 | 10 | 11 or 12 |
| 13 | 8.3 and newer | 11 | 11, 12 or 13 |

Every row is tested on its oldest PHP version and a newer one, with the newest and the lowest dependencies Composer allows. Laravel 10 and 13 are also tested against MySQL 8 and MariaDB 11. The PHP ranges are the ones the tests cover: Composer will install the package on any PHP version the framework itself accepts.

## Install

```bash
composer require reckless/r3-site-health
php artisan vendor:publish --tag=r3-health-config
```

Add the repository to the project's `composer.json` while the package is not on Packagist:

```json
"repositories": [{ "type": "vcs", "url": "https://github.com/RecklessAgency/r3-site-health" }]
```

## Use

```bash
php artisan r3:health                                  # every check, last 24 hours
php artisan r3:health --check=accounts-created --since=2h
php artisan r3:health --list
```

`--since` takes minutes, hours or days (`30m`, `2h`, `7d`), between 5 minutes and 7 days. Output is one line of JSON: counts, IDs and small numeric facts. Exit code 2 for a bad window or an unknown check.

## Built-in checks

| Check | What it reports |
|---|---|
| `accounts-created` | Accounts created in the window and the busiest hour |
| `privileged-roles` | Snapshot of who holds each Spatie role not listed as unprivileged |
| `statamic-super-users` | Snapshot of Statamic super users (eloquent user driver) |

Snapshot checks report the current state; the agent compares them with the previous day's.

## Project checks

Business rules (orders paid without payment, refunds, vouchers) live in the project. Implement `Reckless\SiteHealth\Contracts\Check` and add the class to `checks` in `config/r3-health.php`.

Rules for a check:
- read only: every check runs inside a transaction that is always rolled back, read-only on MySQL
- return counts, IDs and small numeric or status facts, never names, emails, addresses or other text a visitor could have typed
- errors are reported as the exception class name only

## Tests

```bash
composer install
vendor/bin/phpunit
```

The suite uses in-memory SQLite by default. The read-only transaction only exists on MySQL and MariaDB, so one test is skipped unless the suite runs against a real server:

```bash
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=r3_health DB_USERNAME=root DB_PASSWORD=secret vendor/bin/phpunit
```

Use an empty database: the tests drop and recreate `users`, `roles` and `model_has_roles`. Laravel 10 has no `mariadb` driver, so use `DB_CONNECTION=mysql` for a MariaDB server there.

To run every supported Laravel and PHP pairing in Docker, the same matrix as the GitHub Actions workflow:

```bash
scripts/matrix.sh            # every cell
scripts/matrix.sh 10         # only Laravel 10
scripts/matrix.sh 13 mysql   # only Laravel 13 against MySQL
```

Each cell runs in a throwaway copy, and the database containers are removed afterwards.
