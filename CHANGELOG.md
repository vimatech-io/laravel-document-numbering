# Changelog

All notable changes to `vimatech/laravel-document-numbering` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.0.0] - 2026-12-17

This is a major release. The package now refuses configurations and calls it used to accept silently. Some of them were already issuing duplicate numbers or leaving gaps. Others were quietly replaced by a default: an uncast `lock_attempts` such as `'3'` ran with 5 attempts, and a `gap_free` of `'false'` was read as `true`. Several failures also throw a different exception class. Read **Upgrading from 1.1** first.

### Upgrading from 1.1

Work through this list before you upgrade. Each item can make code that ran on 1.1 throw, or behave differently, without any change on your side.

1. **Check your Laravel and Carbon versions.** Laravel 11 and Carbon 2 are no longer supported. You need Laravel 12 or 13 and Carbon 3.8.4 or later (Laravel 12 still allows Carbon 2, so check yours). PHP 8.3 or later is still required.
2. **Check every pattern in `config/numbering.php`.**
   - Each pattern needs a `{seq:n}` token. A type with no pattern, a pattern without `{seq:n}`, or a `{seq:n}` wider than 19 digits now throws `InvalidPattern`. Reduce a wider one to 19 or less.
   - A pattern without `{seq:n}` was already giving every document the same number. Add the token before you upgrade.
   - Optional: set `require_period_in_pattern` to `true` to refuse patterns that would repeat numbers after a reset.
3. **Check the type of each config value.**
   - `lock_attempts` must be an integer of at least 1, or omitted. `0`, `-1` or an uncast environment value such as `'3'` now throws `InvalidConfiguration` from `next()`. It used to fall back to 5. Cast it: `(int) env(...)`.
   - `gap_free` must be a boolean, or omitted. `'false'`, `0` and `1` now throw `InvalidConfiguration` from `next()`, `peek()`, `hasEverAllocated()` and the trait. This includes facade callers, even though `next()` never reads the setting: the whole configuration of a type is validated on first use. `'false'` used to be read as `true`.
   - `reset` must be `never`, `yearly`, `monthly` or a `ResetPolicy` case, or omitted. Anything else now throws `InvalidConfiguration`. A string typo used to raise a `ValueError`, and any other value (`true`, `1`) meant `never`.
4. **Keep gap-free models and counters on one connection.** Saving a gap-free model on a connection other than `numbering.connection` now throws `InvalidConfiguration` from `save()`. Use one connection, or set `gap_free` to `false` for that type.
5. **Check scope and type names.** A name longer than 255 characters now throws `InvalidSequenceKey` from `next()`, `peek()` and `hasEverAllocated()`. It used to depend on the engine: SQLite stored it, MySQL in strict mode and PostgreSQL failed the query, and MySQL outside strict mode truncated it.
6. **Update your `catch` blocks.** The same failure can now throw a different exception class:
   - A database failure that is not a lock failure (a missing table, a lost connection) used to throw `SequenceLocked`. It now throws `SequenceUnreadable`.
   - A `QueryException` thrown by a `NumberAllocated` listener, synchronous or deferred with `ShouldHandleEventsAfterCommit`, used to become `SequenceLocked`. It now reaches you as the listener's own exception. Inside your transaction, Laravel wraps a listener's deadlock in a `DeadlockException`.
   - A deadlock, or a MySQL or MariaDB lock wait timeout, inside your transaction used to throw a raw `Illuminate\Database\DeadlockException`. It now throws `SequenceLocked`.

   If you catch `SequenceLocked` to handle every database failure, catch `NumberingException` instead, and let listener exceptions through.
7. **Check for NULL counters.** A counter row whose `last_value` is NULL now makes `next()` and `peek()` throw `SequenceUnreadable`. Both used to read it as 0, so `next()` restarted the sequence at 1.
8. **Check your models for a `documentNumberDate()` method.** `HasDocumentNumber` has a new public method of that name. If your model already defines one, the trait now calls it and numbers the document by the date it returns. It must return a `DateTimeInterface` or `null`, or the call fails with a `TypeError`. Rename yours if it means something else.

### Changed

- **Breaking: a type without `{seq:n}` is refused.** A type whose pattern has no `{seq:n}` token, or that has no pattern at all, now throws `InvalidPattern` from `next()`, `peek()`, `hasEverAllocated()` and `PatternCompiler::validate()`. Such a type gave every document the same number: `INV-{YYYY}` produced `INV-2026` for every invoice of the year, and a missing pattern produced an empty string. If your configuration has one, it was already producing duplicates. Add a `{seq:n}` token before you upgrade.
- **Breaking: `{seq:n}` is capped at 19 digits.** 19 is the most a PHP integer can have. A wider token throws `InvalidPattern`. A width such as `{seq:99999999999999999999}` used to exhaust the PHP process while padding, which matters if patterns come from a settings screen. Widths from 20 up only produced leading zeros. Reduce yours to 19 or less.
- **Breaking: a gap-free model on another connection is refused.** `HasDocumentNumber` throws `InvalidConfiguration` when it saves a gap-free model whose connection is not the numbering connection. The trait opened its transaction on the model's connection while the number came from `numbering.connection`. When the two differed, a failed or rolled-back save still consumed the number and left a gap. Store the model and the counters on one connection, or set `gap_free` to `false` for that type. Types with `gap_free: false` are not affected.
- **Breaking: `lock_attempts` and `gap_free` refuse values of the wrong type** with `InvalidConfiguration`, like `require_period_in_pattern`. `lock_attempts` must be an integer of at least 1 (omitted or `null` means 5). `gap_free` must be a boolean (omitted means `true`). Cast environment values, for example `(int) env(...)`.
- **Breaking: an invalid `reset` throws `InvalidConfiguration`**, naming the value. A string typo such as `'yealy'` used to escape as a raw `ValueError`. A value that is neither a `ResetPolicy` case nor a string (`true`, `1`) used to fall back to `never`, which switched the period reset off without a word. A missing `reset` still means `never`.
- **Breaking: names longer than 255 characters throw `InvalidSequenceKey`.** This applies to scopes and type names, and 255 is the migration's column length. It throws from `next()`, `peek()` and `hasEverAllocated()` on every engine. SQLite never enforced the length, and MySQL outside strict mode truncated the scope, so two long scopes sharing their first 255 characters shared one counter.
- **Breaking: failures are classified by their cause.**
  - A lock failure inside your transaction throws `SequenceLocked`, as documented, instead of a raw `DeadlockException`. Its message keeps the database's own, so `DB::transaction($callback, $attempts)` still recognises a deadlock and retries.
  - A database failure that is not a lock failure (a missing table, a lost connection) throws `SequenceUnreadable`, with the database error in its message and as its previous exception. It used to throw `SequenceLocked` ("Could not acquire a lock").
  - These stay `SequenceLocked`: PostgreSQL's `lock_timeout` (SQLSTATE `55P03`, which Laravel's own detector does not recognise), a lock failure when the allocating transaction commits, and a PostgreSQL serialization failure (SQLSTATE `40001`) inside your transaction. Laravel passes that last one on as a `DeadlockException` with code 0, and `DB::transaction($callback, $attempts)` does not retry it. The README shows how to retry it.
  - An exception thrown by a `NumberAllocated` listener is no longer wrapped. That includes a listener deferred with `ShouldHandleEventsAfterCommit`: its number is already committed and consumed when it fails.
- **Breaking: a counter row whose `last_value` holds no number** (a nullable column, a hand edit) throws `SequenceUnreadable` from `next()` and `peek()`, instead of restarting the sequence at 1. `peek()` used to show the first number of the period for it.
- **New installs on MySQL and MariaDB keep scopes that differ only by case or accent apart.** The published migration now gives `scope` and `type` the `utf8mb4_bin` collation on those two drivers. With the default collations, `ACME` and `acme` (or `e` and `é`) shared one counter there, while PostgreSQL and SQLite kept them apart. Tables created by an earlier migration are unchanged. Altering yours is a decision to take with your data in view, because rows already merged cannot be split. Trailing spaces still compare equal under `utf8mb4_bin`.
- `composer.json` requires `laravel/framework` instead of separate `illuminate/*` components. The package uses the `app()` and `config()` helpers, which only the framework ships. A Laravel application already has it, so nothing changes there. A project with only `illuminate/*` components could install the package and then fail at runtime. Composer now refuses it at install.
- Documentation: `gap_free: false` is described correctly. The README and `config/numbering.php` said such a number was "committed as soon as it is allocated", not returned on rollback, with lower contention. That was wrong. `next()` never read the setting: inside your transaction it joins it, holds the row lock until commit and releases the number on rollback, exactly as for a gap-free type. `gap_free` only decides whether the `HasDocumentNumber` trait wraps the model's first save in a transaction. No behaviour changed.
- Documentation: `NumberAllocated` is dispatched before the allocating transaction commits, for every type. The README said it was dispatched "after each allocation", and the event's docblock limited this to gap-free types. A listener that sends an email or calls a webhook could announce a number that a rollback later reissued. The README now says so and shows how to defer such a listener with `ShouldHandleEventsAfterCommit`. No behaviour changed.
- Documentation: "Database notes" now give what was measured on MySQL 8.4, MariaDB 11.8 and PostgreSQL 17.
  - On MySQL at `REPEATABLE READ`, an allocation held in an open transaction delays the allocations of every scope.
  - On MariaDB, the first allocation of a new sequence inside your transaction can deadlock. Run it in `DB::transaction($callback, 3)`.
  - The `lock_attempts` comment in `config/numbering.php` now says which errors are retried.
- Documentation: SQL Server is stated as not supported. It was never tested, and Laravel's upsert on SQL Server does not stop two first allocations of a sequence from colliding. The SQL Server lock timeout (error 1222) is no longer treated as a lock failure, because on MySQL that error number means something unrelated.
- Documentation: the README notes that the published migration creates the table on the default connection, and how to create it on `numbering.connection` instead.

### Added

- `next()` and `peek()` accept an optional `DateTimeInterface`: `Numbering::for($scope, $type)->next($issuedOn)`. `HasDocumentNumber` models can override `documentNumberDate()`. The period and the `{YYYY}`, `{YY}`, `{MM}` tokens are read from that date, in its own timezone. Without it they come from the current time in the application timezone, as before. That is why an invoice issued on 31 December and saved on 2 January was numbered in the new year, and why an application running in UTC rolled the year over at 01:00 in Paris. Calls without the argument behave exactly as before.
- `numbering.require_period_in_pattern` (default `false`). When `true`, a type whose pattern does not carry its reset period throws `InvalidPattern`. A yearly reset needs `{YYYY}` or `{YY}`, and a monthly reset needs a year token and `{MM}`. Without them the counter restarts at 1 and repeats numbers already issued: `F-{seq:4}` with a yearly reset issues `F-0001` every January. It is off by default so that existing configurations keep working. Check yours before you turn it on. Any value other than `true`, `false` or `null` throws `InvalidConfiguration`, so an uncast environment value such as `'1'` cannot leave the check off by accident.

### Removed

- **Breaking: Laravel 11 support.** Laravel 11 stopped receiving security fixes on 12 March 2026. Advisories published for the framework on 9 December 2026 cover every 11.x release, with no fix to come, and Composer 2.11 refuses to install any of them unless advisory blocking is turned off. An application on Laravel 11 resolves to the last release that declared it. Upgrade Laravel first.

- **Breaking: Carbon 2 support.** The package now requires `nesbot/carbon` `^3.8.4`. It accepted `^2.72 || ^3.0` before. If your application is on Carbon 2, upgrade it to Carbon 3 first.

### Fixed

- **Concurrent allocations deadlocked on MySQL (InnoDB).** Allocation created the counter row with `insertOrIgnore`, which takes a shared lock on an existing key, then upgraded it with `SELECT ... FOR UPDATE`. Two transactions holding the shared lock deadlocked each other. With 8 processes and 200 allocations, 37 failed with `SequenceLocked` when called standalone, and 145 failed inside a caller's transaction.
  - Allocation now opens with an upsert that takes the exclusive lock directly, whether it inserts the row or finds it.
  - The same measurement, and 800 allocations over 16 processes and 4 scopes, now completes with no failure, no duplicate and no gap on MySQL 8.4 and PostgreSQL 17.
  - MariaDB was not part of that measurement. There, the first allocation of a new sequence inside your transaction can still deadlock (see "Database notes" in the README).
  - On MySQL and PostgreSQL each allocation consumes a value of the table's auto-increment `id`. That column is not the document number and nothing reads it.
  - The regression test is `tests/Feature/ConcurrencyTest.php`. It only exercises the fix with `NUMBERING_TEST_DRIVER=mysql`. On SQLite, the default, it passes with or without the fix.

## [1.1.1] - 2026-12-06

Metadata and documentation only. No runtime behaviour changed.

### Changed

- `composer.json`: the author contact email is now `hello@adelzemzemi.com`. Earlier releases carry the previous address in their Packagist metadata.
- `composer.json`: reworded `description`, dropped the `vimatech` keyword, and added `support` links (issues, source, security policy).
- `composer.json`: the package `homepage` now points to `https://vimatech.io/open-source/`, and the author entry carries a `homepage` (`https://adelzemzemi.com/`). Packagist metadata only, no code change.
- README, `SECURITY.md` and `CONTRIBUTING.md`: banner and heading, credits linked to adelzemzemi.com, roadmap section removed.
- The `gap_free` comment in `config/numbering.php` describes what the option does instead of making a legal claim.

### Fixed

- `HasDocumentNumber::save()` declares its `$options` parameter with the array shape Laravel now uses, so static analysis passes against current framework versions. Docblock only.

## [1.1.0] - 2026-09-04

### Added

- `hasEverAllocated()` on the sequence (`Numbering::for($scope, $type)->hasEverAllocated()`, or `NumberingManager::hasEverAllocated($scope, $type)`): whether the sequence has ever consumed a number, across **all** periods. Use it to gate a change to a numbering setting on whether the sequence is already engaged. It is a read and consumes nothing.
- **The two read methods are bounded differently, and deliberately so: `peek()` reports the current period only, `hasEverAllocated()` reports every period.** `peek()` therefore cannot answer "is this sequence engaged?": under a yearly reset a sequence used all through last year reports the fresh `…-00001` of the new year on 1 January, so code that gated a settings lock on `peek()` reopened that decision at every period boundary, silently.

### Changed

- Documented that `next()`, `peek()` and `hasEverAllocated()` each resolve the type's configuration first, so all three can throw `InvalidPattern` as well as `UnknownDocumentType`. The README previously named only `UnknownDocumentType`. Both extend `NumberingException`, which is the only type worth catching and only as a last-resort guard.
- Corrected the README's account of what a settings lock guards: it listed "a starting value" among the numbering settings, and this package has no starting-value setting. The configurable values are `pattern`, `reset` and `gap_free` per type, plus `table`, `connection` and `lock_attempts`.
- Qualified the "database-portable" claim in the README. The package writes no engine-specific SQL, but the automated suite runs on SQLite only, where `lockForUpdate()` compiles to an empty string, so the serialisation the concurrency test observes comes from SQLite's database-wide write lock, not from a row lock. The `SELECT ... FOR UPDATE` path MySQL and PostgreSQL take is not covered by any test in the repository. No behaviour changed; the README now says which guarantee is verified and which is designed-for.

## [1.0.2] - 2026-09-01

### Fixed

- Allocation refuses to continue when the sequence row cannot be read back after being created, instead of treating the missing value as zero. The row is created with `insertOrIgnore`, which swallows every failure and not only a duplicate key, so a numbering table carrying a column the package does not populate silently produced no row; the read then returned null, null was coerced to zero, and the next document number re-issued one that was already in use. It now throws `SequenceUnreadable` and the surrounding transaction rolls back, so no number is consumed. `peek()` is unchanged: an absent row there legitimately means nothing has been allocated yet.

## [1.0.1] - 2026-06-26

### Changed

- Add `.gitattributes` (`export-ignore`) to slim the distribution archive.
- Add Packagist version and downloads badges to the README.

## [1.0.0] - 2026-06-26

### Added

- Initial release.
- `NumberingManager` with `for($scope, $type)->next()` and `->peek()` for
  atomic, concurrency-safe sequential allocation using a DB transaction and
  `lockForUpdate()` row lock. The manager is stateless (config read on demand,
  connection resolved per call), so it is safe as a long-lived singleton under
  FrankenPHP/Octane worker mode.
- Configurable per-type patterns with the `{YYYY}`, `{YY}`, `{MM}` and
  `{seq:n}` tokens, compiled by `Support\PatternCompiler`.
- Period resets: `yearly`, `monthly` and `never` via the `ResetPolicy` enum.
- Per-type `gap_free` policy: allocate inside the caller's transaction so a
  rollback releases the number, or fast-sequential mode that favours throughput.
- `Concerns\HasDocumentNumber` trait that assigns the number on `creating`,
  wrapping the first save of gap-free types in a transaction. A configured scope
  column must be set before saving, otherwise a `LogicException` is thrown rather
  than silently using the global scope.
- `numbering.lock_attempts` config option to tune how many times the allocation
  transaction is retried on a deadlock / locked error.
- `Events\NumberAllocated` event and `Exceptions\SequenceLocked`,
  `InvalidPattern` and `UnknownDocumentType` exceptions.
- `Numbering` facade.
- Database migration for the `document_number_sequences` table with a unique
  index on `(scope, type, period_key)`.

[Unreleased]: https://github.com/vimatech-io/laravel-document-numbering/compare/v2.0.0...HEAD
[2.0.0]: https://github.com/vimatech-io/laravel-document-numbering/compare/v1.1.1...v2.0.0
[1.1.1]: https://github.com/vimatech-io/laravel-document-numbering/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/vimatech-io/laravel-document-numbering/compare/v1.0.2...v1.1.0
[1.0.2]: https://github.com/vimatech-io/laravel-document-numbering/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/vimatech-io/laravel-document-numbering/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/vimatech-io/laravel-document-numbering/releases/tag/v1.0.0
