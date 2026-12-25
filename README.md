# R3 site health

Read-only application checks that the R3 server agent runs on demand (DT-383). The agent never gets database access: it runs this command, which uses the app's own connection and models, and reads the JSON it prints.

## Supported versions

| Laravel | PHP | Test bench | PHPUnit |
|---|---|---|---|
| 10 | 8.1 to 8.3 | 8 | 10 |
| 11 | 8.2 to 8.4 | 9 | 10, 11 or 12 |
| 12 | 8.2 to 8.4 | 10 | 11 or 12 |
| 13 | 8.3 and newer | 11 | 11, 12 or 13 |

Every row is tested on its oldest PHP version and a newer one, with the newest and the lowest dependencies Composer allows. Laravel 10 and 13 are also tested against MySQL 8 and MariaDB 11, and Laravel 13 against PostgreSQL 17. The PHP ranges are the ones the tests cover: Composer will install the package on any PHP version the framework itself accepts.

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

`--since` takes minutes, hours or days (`30m`, `2h`, `7d`), between 5 minutes and 7 days. `--check` takes up to 20 names.

Output is always one line of JSON on standard output, and nothing else:

```json
{"schema":1,"package":"v0.2.0","generated_at":"...","since":"...","checks":{"accounts-created":{"count":3,"snapshot":false,"ids":[2,3,4],"ids_truncated":false,"ids_dropped":0,"meta":{"busiest_hour":"2026-12-24T09:00","busiest_hour_count":2,"max_id":4,"backdated":0,"undated":0},"meta_dropped":0}}}
```

| Exit code | Meaning | Output |
|---|---|---|
| 0 | Every requested check ran | `checks`, each with a result or its own `error` |
| 1 | The command failed, or a check left the read-only wrapper | `{"schema":1,"error":"<class name>"}`, or `checks` with `TransactionTampered` or `UndeclaredConnection` and `NotRun` for the rest |
| 2 | Bad `--since` or `--check` | `error` (unknown names are counted in `unknown_count`, never repeated) |
| 3 | Another run holds the lock (MySQL and MariaDB) | `{"error":"AlreadyRunning"}` |

A check that throws is reported as `{"error":"<class name>"}` and the other checks still run.

## Built-in checks

| Check | What it reports |
|---|---|
| `accounts-created` | Accounts created in the window, the busiest hour, the highest ID (`max_id`), rows newer by ID than the window but dated before it (`backdated`) and rows with no date (`undated`) |
| `privileged-roles` | Snapshot of who holds each Spatie role not listed as unprivileged, the permission set of every role, and permissions given directly to a user |
| `statamic-super-users` | Snapshot of Statamic super users and of role and group membership (eloquent user driver) |

Snapshot checks report the current state as counts and SHA-256 fingerprints; the agent compares them with the previous day's. Roles are keyed by ID, and a role's name is only included (in `names`) when it is a plain slug of lower-case letters, digits, `_` or `-`.

Not covered: Statamic users stored as files (Statamic's default), and what each Statamic role is allowed to do, which lives in a YAML file. Spatie teams are not separated. Each query of a built-in check reads at most `max_rows` rows (5,000 by default); when a list is longer the counts stay exact, `rows_capped` is true and that list's fingerprint is left out.

## Project checks

Business rules (orders paid without payment, refunds, vouchers) live in the project. Implement `Reckless\SiteHealth\Contracts\Check` and add the class to `checks` in `config/r3-health.php`. The name must be kebab-case (`^[a-z0-9-]{1,64}$`); a check with any other name is left out.

A check that reads from a second database also implements `Reckless\SiteHealth\Contracts\UsesConnections` and returns the connection names from `connections()`. Each declared connection gets the same read-only wrapper.

## Guarantees

What the command enforces, and what it does not.

### Output

Enforced, whatever a check returns:

- IDs are integers, UUIDs or ULIDs. Anything else is dropped and counted in `ids_dropped`.
- `meta` holds numbers, booleans, null, and strings of at most 64 characters from `A-Z a-z 0-9 _ . : + -` (no spaces), in arrays nested at most two deep with at most 500 entries each. Keys follow the same rule. Anything else is dropped and counted in `meta_dropped`.
- Errors are a class name only. The full exception goes to the application's own error reporting, never to the output.
- Text that is not valid UTF-8 is replaced, and a payload that still cannot be encoded prints an error object with exit code 1. The output is never empty.
- Configured table and column names must be plain identifiers.

Not enforced:

- A check can still choose to return a short slug-like string or a number that means something private. The filter limits the shape of the output, not its meaning, so project checks must still return counts, IDs and statuses only.
- `count` is whatever the check returns.
- Standard error is not controlled: PHP or the framework may write warnings there. Read standard output only.

### Read-only

Every check runs with its connections inside a transaction that is always rolled back:

| Database | Writes | Statement time limit | Overlapping runs |
|---|---|---|---|
| MySQL, MariaDB | Refused by the server (`SET TRANSACTION READ ONLY`) | Yes (`statement_timeout_seconds`, 5 by default) | Refused with a named lock |
| PostgreSQL | Refused by the server (`SET TRANSACTION READ ONLY`) | Yes | Not prevented |
| SQLite | Refused (`PRAGMA query_only`, restored afterwards) | No | Not prevented |
| Others | Rolled back only | No | Not prevented |

After each check the command confirms the transaction it opened is still open. If a check committed it or rolled it back, the check is reported as `TransactionTampered`; if a check queried a connection it did not declare, as `UndeclaredConnection`. Either way the run stops, the remaining checks are reported as `NotRun` and the exit code is 1.

Not enforced:

- Tampering is detected, not prevented. Once a check has ended the transaction, a write it makes next is committed (except on SQLite, which stays read-only until the check returns).
- On MySQL and MariaDB a transaction cannot be made read-only when one is already open around the command (for example inside a test). The check's writes are then rolled back with a savepoint, not refused.
- The MySQL time limit applies to `SELECT` statements only, and old servers without the setting run with no limit.
- Only the database is wrapped. A check can still write files, call other services, dispatch jobs or send mail.

The strongest setup does not rely on any of this: create a database user with `SELECT` only, add a connection for it in `config/database.php`, and set `R3_HEALTH_CONNECTION` (or `connection` in `config/r3-health.php`) to its name. The command then runs every check on that connection and the server refuses writes whatever the code does.

### Arguments

`--since` and `--check` values are matched in full against fixed patterns, and nothing typed on the command line is repeated in the output.

## Tests

```bash
composer install
vendor/bin/phpunit
```

The suite uses in-memory SQLite by default. The server-side read-only transaction, the statement time limit and the lock only exist on MySQL and MariaDB, so three tests are skipped unless the suite runs against a real server:

```bash
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=r3_health DB_USERNAME=root DB_PASSWORD=secret vendor/bin/phpunit
```

Use an empty database: the tests drop and recreate `users`, `roles`, the permission and membership tables and `subscribers`. Laravel 10 has no `mariadb` driver, so use `DB_CONNECTION=mysql` for a MariaDB server there.

To run every supported Laravel and PHP pairing in Docker, the same matrix as the GitHub Actions workflow:

```bash
scripts/matrix.sh            # every cell
scripts/matrix.sh 10         # only Laravel 10
scripts/matrix.sh 13 mysql   # only Laravel 13 against MySQL
```

Each cell runs in a throwaway copy, and the database containers are removed afterwards.
