# R3 site health

Read-only application checks that the R3 server agent runs on demand (DT-383). The agent never gets database access: it runs this command, which uses the app's own connection and models, and reads the JSON it prints.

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
