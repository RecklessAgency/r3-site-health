# Changelog

Notable changes to this package. Versions follow [Semantic Versioning](https://semver.org/).

## 0.2.0 - 2026-12-25

Wider version support and the fixes from a security review of the command's guarantees. The output of every check changes shape, so the consumer needs updating with this release.

### Security

- Role names from the database are no longer printed as JSON keys. The roles snapshot is keyed by role ID, with a name only when it is a plain slug.
- `Result` now enforces "counts, IDs and small facts" itself: IDs must be integers, UUIDs or ULIDs, and `meta` is limited to numbers, booleans, null and short slug-like strings in arrays of bounded depth and size. Whatever else a check returns is dropped and counted in the new `ids_dropped` and `meta_dropped` fields.
- Output is encoded so that a byte that is not valid UTF-8 can no longer produce an empty line with exit code 0.
- A failure outside a check (for example the database connection) is caught: it prints `{"schema":1,"error":"<class name>"}` with exit code 1 instead of escaping with its message.
- Checks are read-only on PostgreSQL (`SET TRANSACTION READ ONLY`) and SQLite (`PRAGMA query_only`) as well as MySQL and MariaDB.
- A check that commits or rolls back the wrapper's transaction is reported as `TransactionTampered`, and a check that queries a connection it did not declare as `UndeclaredConnection`. Either stops the run.
- `--since` no longer accepts a trailing newline. `--check` names must be kebab-case, at most 20 are accepted, and unknown names are counted rather than repeated back.
- Configured table and column names must be plain identifiers.
- `accounts-created` no longer loads every row in the window into memory.

### Added

- Support for Laravel 10 (PHP 8.1 and newer) and Laravel 13, alongside Laravel 11 and 12.
- `Contracts\UsesConnections`, an optional interface for a check that reads from more than one database connection.
- `connection` setting (`R3_HEALTH_CONNECTION`) to run the command on a dedicated connection, for example a database user with `SELECT` only.
- `statement_timeout_seconds` setting (5 by default): a per-statement time limit on MySQL, MariaDB and PostgreSQL.
- `max_rows` setting (5,000 by default): the most rows any query of a built-in check reads.
- A named lock on MySQL and MariaDB so two runs cannot overlap. The second prints `{"error":"AlreadyRunning"}` and exits 3.
- `privileged-roles` reports the permission set of every role and permissions given directly to users.
- `statamic-super-users` reports role and group membership for database users.
- `accounts-created` reports `max_id`, `backdated` and `undated`.
- The test suite can run against a MySQL or MariaDB server by setting `DB_CONNECTION` and the usual `DB_*` variables.
- A GitHub Actions workflow that tests every supported Laravel and PHP pairing, and `scripts/matrix.sh` to run the same matrix locally in Docker.

### Changed

- The minimum PHP version is now 8.1 (was 8.2).
- `privileged-roles`: `meta.counts` and `meta.hashes` are keyed by role ID, not role name.
- `accounts-created`: `busiest_hour` is `2026-12-24T09:00`, not `2026-12-24 09:00`.
- Skip reasons are slugs (`spatie-tables-not-found`, `no-super-column`).
- An unknown `--check` reports `unknown_count` instead of the list of names.
- Exit code 1 now means the command failed or a check left the read-only wrapper.
- Development dependencies now allow Orchestra Testbench 8 to 11 and PHPUnit 10.5 to 13.

## 0.1.1 - 2026-12-24

### Fixed

- `SET TRANSACTION READ ONLY` is only sent when no transaction is open. MySQL refuses it inside one, which broke the command when it ran inside an existing transaction.

## 0.1.0 - 2026-12-24

### Added

- The `r3:health` command with the `accounts-created`, `privileged-roles` and `statamic-super-users` checks.
