# Changelog

All notable changes to `vimatech/laravel-document-numbering` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

This release refuses configurations and calls it used to accept silently. Some of them were already issuing duplicate numbers or leaving gaps; others were quietly replaced by a default (an uncast `lock_attempts` such as `'3'` ran with 5 attempts, a `gap_free` of `'false'` was read as `true`). Several failures also throw a different exception class. Read **Upgrading from 1.1** before upgrading.

### Upgrading from 1.1

Each item below can make code that ran on 1.1 throw, or behave differently, without any change on your side.

- **A gap-free model saved on a connection other than `numbering.connection`** now throws `InvalidConfiguration` from `save()`. Keep the model and the counters on one connection, or set `gap_free` to `false` for that type.
- **`lock_attempts` that is not an integer of at least 1** (`0`, `-1`, an uncast environment value such as `'3'`) now throws `InvalidConfiguration` from `next()`. It used to fall back to 5. Cast it: `(int) env(...)`.
- **`gap_free` that is not a boolean** (`'false'`, `0`, `1`) now throws `InvalidConfiguration` from `next()`, `peek()`, `hasEverAllocated()` and the trait. That includes facade callers, whose `next()` never reads the setting: the type's whole configuration is validated on first use. `'false'` used to be read as `true`.
- **A type with no pattern, or a pattern without `{seq:n}`, or a `{seq:n}` wider than 19** now throws `InvalidPattern`. **A `reset` that is not `never`, `yearly`, `monthly` or a `ResetPolicy` case** now throws `InvalidConfiguration`; a string typo used to raise a `ValueError`, and any other value (`true`, `1`) meant `never`.
- **A scope or type name longer than 255 characters** now throws `InvalidSequenceKey` from `next()`, `peek()` and `hasEverAllocated()`. It used to depend on the engine: SQLite stored it, MySQL in strict mode and PostgreSQL failed the query, MySQL outside strict mode truncated it.
- **The same failure can now throw a different exception class:**
  - a database failure that is not a lock failure (a missing table, a lost connection): `SequenceLocked` before, `SequenceUnreadable` now;
  - a `QueryException` thrown by a `NumberAllocated` listener, synchronous or deferred with `ShouldHandleEventsAfterCommit`: `SequenceLocked` before, the listener's own exception now (inside your transaction, Laravel wraps a listener's deadlock in a `DeadlockException`);
  - a deadlock, or a MySQL or MariaDB lock wait timeout, inside your transaction: a raw `Illuminate\Database\DeadlockException` before, `SequenceLocked` now.

  Code that catches `SequenceLocked` to handle every database failure should catch `NumberingException`, and let listener exceptions through.
- **A counter row whose `last_value` is NULL** now makes `next()` and `peek()` throw `SequenceUnreadable`. Both used to read it as 0, so `next()` restarted the sequence at 1.
- **`HasDocumentNumber` has a new public method, `documentNumberDate()`.** If your model already defines a method of that name, the trait now calls it and numbers the document by the date it returns, or fails with a `TypeError` if it returns anything other than a `DateTimeInterface` or `null`. Rename yours if it means something else.

### Changed

- **A type whose pattern has no `{seq:n}` token, or that has no pattern at all, is now refused with `InvalidPattern`** by `next()`, `peek()` and `hasEverAllocated()`, and by `PatternCompiler::validate()`. Such a type gave every document the same number (`INV-{YYYY}` produced `INV-2026` for every invoice of the year; a missing pattern produced an empty string). If your configuration has one, it was already producing duplicates: add a `{seq:n}` token before upgrading.
- **`HasDocumentNumber` refuses to save a gap-free model whose connection is not the numbering connection**, with `InvalidConfiguration`. The trait wrapped the save in a transaction on the model's connection while the number was allocated on `numbering.connection`; when the two differed, a failed or rolled-back save still consumed the number, leaving a gap in a type configured as gap-free. If you hit this, store the model and the counters on one connection, or set `gap_free` to `false` for that type. Types with `gap_free: false` are not affected.
- Documentation: corrected what `gap_free: false` does. The README and `config/numbering.php` said such a number was "committed as soon as it is allocated", not returned on rollback, with lower contention. `next()` never read the setting: inside a caller's transaction it joins it, holds the row lock until that commit and releases the number on rollback, exactly as for a gap-free type. `gap_free` only decides whether the `HasDocumentNumber` trait wraps the model's first save in a transaction. No behaviour changed.
- Documentation: `NumberAllocated` is dispatched before the allocating transaction commits, for every type. The README said it was dispatched "after each allocation", and the event's docblock limited the in-transaction dispatch to gap-free types. A listener that sends an email or calls a webhook could therefore announce a number that a rollback later reissued. The README now says so and shows how to defer such a listener with `ShouldHandleEventsAfterCommit`. No behaviour changed.
- `composer.json` requires `laravel/framework` instead of separate `illuminate/*` components. The package uses the `app()` and `config()` helpers, which only the framework ships. A Laravel application already has it, so nothing changes there; a project with only `illuminate/*` components could install the package and then fail at runtime, and is now refused at install.
- **Behaviour change: `{seq:n}` is capped at 19 digits**, the most a PHP integer (the counter as the package reads it) can have, and a wider one throws `InvalidPattern`. A width such as `{seq:99999999999999999999}` used to exhaust the PHP process while padding, which matters to an application that takes patterns from a settings screen. Widths from 20 upwards produced only leading zeros; if your pattern uses one, reduce it to 19 or less.
- **Behaviour change: `lock_attempts` and `gap_free` refuse values of the wrong type** with `InvalidConfiguration`, like `require_period_in_pattern`. `lock_attempts` must be an integer of at least 1 (omitted or `null` means 5): `0`, or an uncast environment value such as `'3'`, used to fall back to 5 silently. `gap_free` must be a boolean (omitted means `true`): `'false'` used to be read as `true`. Cast environment values, for example `(int) env(...)`.
- **New installs on MySQL and MariaDB keep scopes that differ only by case or accent apart.** The published migration now gives `scope` and `type` the `utf8mb4_bin` collation on those two drivers. With the default collations, `ACME` and `acme` (or `e` and `é`) shared one counter there, while PostgreSQL and SQLite kept them apart. Tables created by an earlier version of the migration are unchanged; altering yours is a decision to take with your data in view, since rows already merged cannot be split. Trailing spaces still compare equal under `utf8mb4_bin`.
- Documentation: the README's "Database notes" now state what was measured on MySQL 8.4, MariaDB 11.8 and PostgreSQL 17. On MySQL at `REPEATABLE READ`, an allocation held in an open transaction delays the allocations of every scope; on MariaDB, the first allocation of a new sequence inside a caller's transaction can deadlock and should run in `DB::transaction($callback, 3)`. The `lock_attempts` comment in `config/numbering.php` now says which errors are retried.
- **Behaviour change: failures are classified by their cause.** A lock failure inside the caller's transaction throws `SequenceLocked`, as documented, instead of a raw `Illuminate\Database\DeadlockException`; its message keeps the database's own, so a caller's `DB::transaction($callback, $attempts)` still recognises a deadlock and retries. A database failure that is not a lock failure (a missing table, a lost connection) throws `SequenceUnreadable`, with the database error in its message and as its previous exception, instead of `SequenceLocked` ("Could not acquire a lock"). Lock failures stay `SequenceLocked`, including PostgreSQL's `lock_timeout` (SQLSTATE `55P03`), which Laravel's own detector does not recognise, a lock failure when the allocating transaction commits, and a PostgreSQL serialization failure (SQLSTATE `40001`) inside the caller's transaction, which Laravel passes on as a `DeadlockException` with code 0. Laravel's `DB::transaction($callback, $attempts)` does not retry that last one; the README shows how to retry it. An exception thrown by a `NumberAllocated` listener is no longer wrapped, including one thrown by a listener deferred with `ShouldHandleEventsAfterCommit`, whose number is committed and consumed when it fails.
- **Behaviour change: a counter row whose `last_value` holds no number** (a nullable column, a hand edit) throws `SequenceUnreadable` from `next()` and `peek()` alike, instead of restarting the sequence at 1. `peek()` used to show the first number of the period for it.
- **Behaviour change: an unknown `reset` value** (`'yealy'`) throws `InvalidConfiguration`, a `NumberingException`, naming the value. It used to escape as a raw `ValueError`. A `reset` that is neither a `ResetPolicy` case nor a string (`true`, `1`) used to fall back silently to `never`, disabling the period reset; it now throws too. A missing `reset` still means `never`.
- **Behaviour change: scopes and type names longer than 255 characters**, the migration's column length, throw `InvalidSequenceKey` from `next()`, `peek()` and `hasEverAllocated()` on every engine. SQLite never enforced the length, and MySQL outside strict mode truncated the scope, so two long scopes sharing their first 255 characters shared one counter.
- Documentation: SQL Server is stated as not supported. It was never tested, and Laravel's upsert on SQL Server does not prevent two first allocations of a sequence from colliding. The SQL Server lock timeout (error 1222) is no longer singled out as a lock failure; on MySQL that error number means something unrelated.
- Documentation: the README notes that the published migration creates the table on the default connection, and how to create it on `numbering.connection` instead.
### Added

- `next()` and `peek()` accept an optional `DateTimeInterface` (`Numbering::for($scope, $type)->next($issuedOn)`), and `HasDocumentNumber` models can override `documentNumberDate()`. The period and the `{YYYY}`, `{YY}`, `{MM}` tokens are read from that date, in its own timezone. Without it, they come from the current time in the application timezone, as before: an invoice issued on 31 December and saved on 2 January was numbered in the new year, and an application running in UTC rolled the year over at 01:00 in Paris. Calls without the argument behave exactly as before.
- `numbering.require_period_in_pattern` (default `false`). When `true`, a type whose pattern does not carry its reset period is refused with `InvalidPattern`: a yearly reset needs `{YYYY}` or `{YY}`, a monthly reset a year token and `{MM}`. Without them the counter restarts at 1 and repeats numbers already issued (`F-{seq:4}` with a yearly reset issues `F-0001` every January). It is opt-in so that existing configurations keep working; check yours before turning it on. Any value other than `true`, `false` or `null` throws `InvalidConfiguration`, so an uncast environment value such as `'1'` cannot silently leave the check off.

### Removed

- Laravel 11 support. Laravel 11 stopped receiving security fixes on 12 March 2026, and advisories published for the framework on 9 December 2026 cover every 11.x release with no fix to come: Composer 2.11 refuses to install any of them unless advisory blocking is turned off. An application on Laravel 11 resolves to the last release that declared it.

### Fixed

- **Concurrent allocations deadlocked on MySQL (InnoDB).** Allocation created the counter row with `insertOrIgnore`, which takes a shared lock on an existing key, then upgraded it with `SELECT ... FOR UPDATE`; two transactions holding the shared lock deadlocked each other. Measured with 8 processes and 200 allocations: 37 failed with `SequenceLocked` when called standalone, 145 failed inside a caller's transaction. Allocation now opens with an upsert that takes the exclusive lock directly, whether it inserts the row or finds it. The same measurement, and 800 allocations over 16 processes and 4 scopes, now completes with no failure, no duplicate and no gap on MySQL 8.4 and PostgreSQL 17. MariaDB was not part of that measurement: there, the first allocation of a new sequence inside a caller's transaction can still deadlock (see the README's "Database notes"). On MySQL and PostgreSQL each allocation consumes a value of the table's auto-increment `id`; the `id` column is not the document number and nothing reads it. The regression test for this fix is `tests/Feature/ConcurrencyTest.php`, and it only exercises the fix when run with `NUMBERING_TEST_DRIVER=mysql`: on SQLite, the default, it passes with or without it.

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

[Unreleased]: https://github.com/vimatech-io/laravel-document-numbering/compare/v1.1.1...HEAD
[1.1.1]: https://github.com/vimatech-io/laravel-document-numbering/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/vimatech-io/laravel-document-numbering/compare/v1.0.2...v1.1.0
[1.0.2]: https://github.com/vimatech-io/laravel-document-numbering/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/vimatech-io/laravel-document-numbering/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/vimatech-io/laravel-document-numbering/releases/tag/v1.0.0
