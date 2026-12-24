# Changelog

Notable changes to this package. Versions follow [Semantic Versioning](https://semver.org/).

## Unreleased

### Added

- Support for Laravel 10 (PHP 8.1 and newer) and Laravel 13, alongside Laravel 11 and 12.
- A test that a write inside a check is refused by MySQL and MariaDB and that the transaction is rolled back, and a test for a check that runs while a transaction is already open.
- The test suite can run against a MySQL or MariaDB server by setting `DB_CONNECTION` and the usual `DB_*` variables.
- A GitHub Actions workflow that tests every supported Laravel and PHP pairing, and `scripts/matrix.sh` to run the same matrix locally in Docker.

### Changed

- The minimum PHP version is now 8.1 (was 8.2).
- Development dependencies now allow Orchestra Testbench 8 to 11 and PHPUnit 10.5 to 13.

## 0.1.1 - 2026-12-24

### Fixed

- `SET TRANSACTION READ ONLY` is only sent when no transaction is open. MySQL refuses it inside one, which broke the command when it ran inside an existing transaction.

## 0.1.0 - 2026-12-24

### Added

- The `r3:health` command with the `accounts-created`, `privileged-roles` and `statamic-super-users` checks.
