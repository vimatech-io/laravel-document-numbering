<a href="https://vimatech.io/open-source">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://vimatech.io/packages/header/laravel-document-numbering/dark.webp">
    <img alt="Laravel Document Numbering" src="https://vimatech.io/packages/header/laravel-document-numbering/light.webp">
  </picture>
</a>

# Document numbers that survive concurrency, gap-free by default

[![CI](https://github.com/vimatech-io/laravel-document-numbering/actions/workflows/ci.yml/badge.svg)](https://github.com/vimatech-io/laravel-document-numbering/actions/workflows/ci.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/vimatech/laravel-document-numbering.svg)](https://packagist.org/packages/vimatech/laravel-document-numbering)
[![Total Downloads](https://img.shields.io/packagist/dt/vimatech/laravel-document-numbering.svg)](https://packagist.org/packages/vimatech/laravel-document-numbering)
[![License](https://img.shields.io/packagist/l/vimatech/laravel-document-numbering.svg)](https://packagist.org/packages/vimatech/laravel-document-numbering)

Allocate sequential numbers for invoices, quotes and credit notes. Two
concurrent requests never get the same number. When you allocate inside the
transaction that writes the document, a rollback releases the number, so the
sequence has no holes. The `HasDocumentNumber` trait does this for you on
`gap_free: true` types, which is the default.

Whether a numbering scheme meets the rules of your jurisdiction is for you to
establish. [Database notes](#database-notes) lists what each engine guarantees.

## Why Laravel Document Numbering?

Invoices and credit notes usually need an unbroken sequence, and that is harder
to get right under load than it looks. Sooner or later you have to answer:

- How do I make sure invoice numbers never skip a value?
- How do two concurrent requests avoid taking the same number?
- Can each company or tenant keep its own sequence?
- How do I restart the counter every year or month?
- What happens to the number if the surrounding transaction rolls back?

This package is a small database layer that answers them. It relies on
transactions and row locks, not on luck.

## Feature matrix

| Feature | Supported |
|---|---|
| Configurable patterns (`INV-{YYYY}-{seq:5}`) | ✅ |
| Per-scope counters (company, tenant, branch) | ✅ |
| Period resets (`yearly`, `monthly`, `never`) | ✅ |
| Gap-free mode (transaction-bound) | ✅ |
| "Has this sequence been used?" across all periods | ✅ |
| Opt out of the gap-free save wrapping in the trait (`gap_free: false`) | ✅ |
| No duplicates under concurrency (row locks) | ✅ |
| Eloquent trait, event and facade | ✅ |
| MySQL, MariaDB, PostgreSQL, SQLite | ⚠️ |
| Octane and FrankenPHP safe | ✅ |
| UI | ❌ |

> ⚠️ The package writes no engine-specific SQL, but engines do not lock,
> compare or fail alike. On MySQL at its default isolation level, an allocation
> held in an open transaction delays every other scope. MariaDB can deadlock on
> the first allocation of a new sequence. MySQL and MariaDB merge scopes that
> differ only by case or accent. Read [Database notes](#database-notes).
> The concurrency test runs on MySQL and PostgreSQL when you point it at them.
> Continuous integration runs it on SQLite, MySQL 8.4 and PostgreSQL 17.

## Requirements

- PHP 8.3 or later
- Laravel 12 or 13
- MySQL, MariaDB, PostgreSQL or SQLite (SQL Server is not supported)

## Installation

```bash
composer require vimatech/laravel-document-numbering
```

Publish and run the migration:

```bash
php artisan vendor:publish --tag=numbering-migrations
php artisan migrate
```

The migration creates the table on your default database connection, whatever
`numbering.connection` says. If you set `numbering.connection` to another
connection, add `protected $connection = 'your-connection';` to the published
migration before you run it. Otherwise the package looks for its table in the
wrong place.

Publish the config (optional):

```bash
php artisan vendor:publish --tag=numbering-config
```

## Upgrading from 1.x

2.0 refuses configurations that 1.x accepted silently, and some failures now
throw a different exception class. Follow the checklist in
[Upgrading from 1.1](https://github.com/vimatech-io/laravel-document-numbering/blob/main/CHANGELOG.md#upgrading-from-11)
before you update. If you only skim it, remember these:

- Laravel 11 and Carbon 2 are no longer supported.
- Every pattern needs a `{seq:n}` token, at most 19 digits wide.
- `lock_attempts` must be an integer and `gap_free` a boolean. Cast environment values.
- A gap-free model must be stored on the numbering connection.
- Scopes and type names are limited to 255 characters.
- Catch `NumberingException` instead of `SequenceLocked` if you want every database failure.

## Configuration

`config/numbering.php` defines a counter strategy for each document type:

```php
use Vimatech\DocumentNumbering\Enums\ResetPolicy;

return [
    'connection' => env('DOCUMENT_NUMBERING_CONNECTION'),
    'table' => 'document_number_sequences',

    // Times the allocation transaction is retried on a deadlock or locked error.
    'lock_attempts' => 5,

    // Refuse a pattern that would repeat its numbers after a reset.
    'require_period_in_pattern' => false,

    'types' => [
        'invoice' => [
            'pattern' => 'INV-{YYYY}-{seq:5}',
            'reset' => ResetPolicy::Yearly,
            'gap_free' => true,
        ],
        'quote' => [
            'pattern' => 'QUO-{YYYY}-{seq:5}',
            'reset' => ResetPolicy::Yearly,
            'gap_free' => false,
        ],
        'credit_note' => [
            'pattern' => 'CN-{YY}{MM}-{seq:4}',
            'reset' => ResetPolicy::Monthly,
            'gap_free' => true,
        ],
    ],
];
```

The package is strict about this file. `lock_attempts` must be an integer of at
least 1 and `gap_free` a boolean, so cast values that come from `env()`. A bad
value throws `InvalidConfiguration`. See [Configuration errors](#configuration-errors).

### Pattern tokens

| Token     | Meaning                                         | Example |
| --------- | ----------------------------------------------- | ------- |
| `{YYYY}`  | 4-digit year                                    | `2026`  |
| `{YY}`    | 2-digit year                                    | `26`    |
| `{MM}`    | 2-digit month                                   | `06`    |
| `{seq:n}` | sequence value, zero-padded to `n` (at most 19) | `00042` |

Everything outside a token is literal text. The one exception is braces:
anything between `{` and `}` is read as a token, so a pattern cannot contain
literal braces around text.

A sequence longer than its padding is **not** truncated: `{seq:3}` with value
`12345` gives `12345`. The padding is capped at 19 digits, the most a PHP
integer can have. A wider `{seq:n}` throws `InvalidPattern`.

Every pattern must contain a `{seq:n}` token. Without one, every document would
get the same number, so a type with no pattern, or a pattern without `{seq:n}`,
throws `InvalidPattern`.

### Reset policies

The reset policy decides when the counter restarts at `1`. It does this with a
*period key*. Two allocations share a counter only when their
`(scope, type, period_key)` match.

| Policy                 | Period key (for 2026-06) | Restarts   |
| ---------------------- | ------------------------ | ---------- |
| `ResetPolicy::Never`   | `all`                    | never      |
| `ResetPolicy::Yearly`  | `2026`                   | each year  |
| `ResetPolicy::Monthly` | `2026-06`                | each month |

The period and the `{YYYY}`, `{YY}`, `{MM}` tokens come from the current time in
the application timezone (`app.timezone`), unless you pass a date. See
[Numbering by issue date](#numbering-by-issue-date).

A reset restarts the counter at `1`, so a pattern that does not carry its period
repeats numbers. With a yearly reset, `F-{seq:4}` issues `F-0001` again every
January. With a monthly reset, `C-{YYYY}-{seq:3}` issues `C-2026-001` again
every month. Add the matching tokens: `{YYYY}` or `{YY}` for yearly, a year
token and `{MM}` for monthly.

Set `require_period_in_pattern` to `true` and such a type throws
`InvalidPattern`. It is off by default so existing configurations keep working.
Leave it off only if the period is shown elsewhere on your documents.

### Scopes

A **scope** is a string that isolates counters, typically a company, tenant or
branch id. `acme` and `globex` each get their own `INV-2026-00001`.

The database compares scopes and types, and engines differ:

- PostgreSQL and SQLite compare them exactly.
- MySQL and MariaDB compare by the column's collation. With the default
  collations, `ACME` and `acme`, `e` and `é`, or `ss` and `ß` share one counter.
  Two tenants whose ids differ only that way would share a sequence.

The published migration gives `scope` and `type` the `utf8mb4_bin` collation on
MySQL and MariaDB, which keeps case and accents apart. It still ignores trailing
spaces (`acme` and `acme ` share a counter), so do not pass scopes with trailing
spaces. A table created by an earlier version of the migration keeps its
collation until you change it yourself.

Scopes and type names are limited to 255 characters, the migration's column
length. `next()`, `peek()` and `hasEverAllocated()` throw `InvalidSequenceKey`
for a longer one, on every engine. If you created the table with a shorter
string length (`Schema::defaultStringLength()`), keep MySQL's strict mode on
(Laravel's default). Otherwise a longer scope is truncated and shares a counter.

When you configure a scope column on a model (`$documentNumberScopeColumn`), set
that attribute **before saving**. A missing value throws a `LogicException`. The
package will not fall back to the global scope, because that would mix one
tenant's numbers into another's sequence.

## Usage

### Via the facade

```php
use Vimatech\DocumentNumbering\Facades\Numbering;

$number = Numbering::for($companyId, 'invoice')->next(); // "INV-2026-00001"

// Preview the next value without consuming it (advisory under concurrency):
$preview = Numbering::for($companyId, 'invoice')->peek();

// Has this sequence ever taken a number, in any period?
$engaged = Numbering::for($companyId, 'invoice')->hasEverAllocated();
```

### Numbering by issue date

`next()` and `peek()` accept an optional date. The period and the date tokens of
the pattern are then read from that date, in its own timezone:

```php
// An invoice issued on 31 December, numbered on 2 January
Numbering::for($companyId, 'invoice')->next($invoice->issued_on); // "INV-2026-00042"

// The year as seen in Paris, whatever the application timezone
Numbering::for($companyId, 'invoice')->next(now('Europe/Paris'));
```

A past date continues that period's counter: the number follows the last one
issued in that period, not the last one issued overall. Whether your
jurisdiction lets you issue into a closed period is for you to establish.

With the trait, override `documentNumberDate()`:

```php
public function documentNumberDate(): ?DateTimeInterface
{
    return $this->issued_on;
}
```

### Has the sequence been used yet?

`hasEverAllocated()` answers *"has this sequence ever consumed a number?"* across
**every** period. Use it before you let someone change a numbering setting: the
`pattern`, the `reset` policy or `gap_free` of a type, or the `table` and
`connection` that hold the counters.

`peek()` cannot answer that. It only looks at the current period, so under a
yearly reset a sequence used all through last year looks untouched on 1 January:

```php
// 20 November 2026, after a year of invoices
Numbering::for($companyId, 'invoice')->peek();             // "INV-2026-00042"
Numbering::for($companyId, 'invoice')->hasEverAllocated(); // true

// 1 January 2027, same sequence, nothing allocated yet this year
Numbering::for($companyId, 'invoice')->peek();             // "INV-2027-00001"
Numbering::for($companyId, 'invoice')->hasEverAllocated(); // true
```

Two things to know:

- **Deleting the documents does not reset it.** The counter does not depend on
  your models. A number stays consumed once taken.
- **It is a read, not a lock.** Like `peek()`, it is advisory under concurrency:
  it cannot see an allocation in another uncommitted transaction. If a settings
  change must not race with allocation, take that lock yourself.

An unknown document type throws instead of returning `false`, so a typo cannot
report an unused sequence.

### Configuration errors

`next()`, `peek()` and `hasEverAllocated()` all resolve the type's configuration
first. Each of them can throw the first four rows below. The last two come from
one call only.

| Exception | Raised when |
| --- | --- |
| `UnknownDocumentType` | the type is not in `numbering.types` |
| `InvalidPattern` | the type has no `pattern`, the pattern has no `{seq:n}`, `{seq:n}` is wider than 19 digits, the pattern uses an unknown token, or (with `require_period_in_pattern` on) the pattern does not carry its reset period |
| `InvalidConfiguration` | `reset` is not a `ResetPolicy` case or one of `never`, `yearly`, `monthly`; `gap_free` is neither a boolean nor absent; or `require_period_in_pattern` is neither a boolean nor null |
| `InvalidSequenceKey` | the scope or the type name is longer than 255 characters |
| `InvalidConfiguration` (`next()` only) | `lock_attempts` is set and is not an integer of at least 1 |
| `InvalidConfiguration` (`HasDocumentNumber`, on save) | a gap-free model saves on a different connection from `numbering.connection` |

Each one means a configuration or an argument the package cannot work with. You
cannot recover at the call site. Fix `config/numbering.php`, the model, or the
scope or type you pass.

Every exception the package raises extends
`Vimatech\DocumentNumbering\Exceptions\NumberingException`. Catch that type
only as a last-resort guard around the whole operation, never as flow control.
It also covers `SequenceLocked` and `SequenceUnreadable`, which `next()` can
raise long after the configuration was accepted.

### Via the Eloquent trait

Add `HasDocumentNumber` to a model and tell it which type and scope to use. The
number is assigned on `creating`.

```php
use Illuminate\Database\Eloquent\Model;
use Vimatech\DocumentNumbering\Concerns\HasDocumentNumber;

class Invoice extends Model
{
    use HasDocumentNumber;

    protected string $documentNumberType = 'invoice';
    protected string $documentNumberColumn = 'number';        // default: 'number'
    protected string $documentNumberScopeColumn = 'company_id'; // optional
}

$invoice = Invoice::create(['company_id' => 42]);
$invoice->number; // "INV-2026-00001"
```

For full control, override methods instead of setting the properties:

```php
public function documentNumberType(): string { return 'invoice'; }
public function documentNumberScope(): string { return (string) $this->team_id; }
public function documentNumberColumn(): string { return 'reference'; }
```

For **gap-free** types, the trait wraps the first `save()` in a database
transaction. The number and the row `INSERT` commit together. If the insert
fails, the number goes back into the sequence.

This only works when the model and the counters share a connection. If
`numbering.connection` is not the model's connection, a rolled-back save would
leave a gap, so the trait refuses to save a gap-free model and throws
`InvalidConfiguration`. Keep both on one connection, or set `gap_free` to
`false` for that type.

## Complete example

```php
use Illuminate\Database\Eloquent\Model;
use Vimatech\DocumentNumbering\Concerns\HasDocumentNumber;
use Vimatech\DocumentNumbering\Enums\ResetPolicy;

// 1. Configure the type (config/numbering.php)
'types' => [
    'invoice' => [
        'pattern'  => 'INV-{YYYY}-{seq:5}',
        'reset'    => ResetPolicy::Yearly,
        'gap_free' => true,
    ],
],

// 2. Add the trait to your model
class Invoice extends Model
{
    use HasDocumentNumber;

    protected string $documentNumberType = 'invoice';
    protected string $documentNumberScopeColumn = 'company_id';
}

// 3. Use it
$invoice = Invoice::create(['company_id' => 42]); // company 42
$invoice->number;                                 // "INV-2026-00001"

$next = Invoice::create(['company_id' => 42]);
$next->number;                                    // "INV-2026-00002"

$other = Invoice::create(['company_id' => 99]);   // different scope
$other->number;                                   // "INV-2026-00001"
```

## Concurrency and gap-free guarantees

Each `(scope, type, period_key)` owns one row in `document_number_sequences`.
Allocation runs in a transaction. It opens with an upsert on that row: the upsert
creates the row at `0` for a new period, or takes its exclusive lock if it
exists. Then the package reads and increments the value. Concurrent callers of
the same sequence **wait for each other** instead of racing the counter. Whether
callers of *other* sequences wait too depends on the engine. See
[Database notes](#database-notes).

`next()` always allocates **inside your open transaction** on the numbering
connection, whatever the type's `gap_free` setting. With no open transaction, it
commits at once. Only the `HasDocumentNumber` trait reads `gap_free`, to decide
whether to open a transaction around the model's first save.

### `gap_free: true` (no gaps, default)

Inside a transaction, the row lock is held until you commit. So:

- no other allocation for the same sequence can proceed until you commit, and
- if you roll back, the increment is undone and the number is reused.

The cost is contention. The lock lasts as long as the surrounding transaction,
so keep those transactions short.

With the facade, wrap your write and the allocation together:

```php
DB::transaction(function () use ($companyId, $payload) {
    $number = Numbering::for($companyId, 'invoice')->next();

    Invoice::create([...$payload, 'number' => $number]);
});
```

Open that transaction on the numbering connection: the default connection,
unless you set `numbering.connection`. A transaction on any other connection
does not contain the allocation, and its rollback leaves a gap. The package
cannot detect this when you call the facade yourself.

The `HasDocumentNumber` trait does the wrapping for you, and refuses to save when
the model's connection is not the numbering connection.

### `gap_free: false`

The trait does not wrap the save. The number is committed before the model's
`INSERT`, so a failed insert leaves a gap, and the row lock is released before
the insert instead of after it.

Through the facade, nothing changes. A number taken in a transaction that rolls
back is still released and reissued, exactly as for a gap-free type. Use this
for sequences that may skip values, such as internal quote drafts.

### FrankenPHP and Laravel Octane (worker mode)

The package is safe under long-lived workers (FrankenPHP worker mode, Octane
with Swoole or RoadRunner), where the application boots once and serves many
requests:

- **`NumberingManager` is a stateless singleton.** It reads the configuration on
  demand and resolves the database connection on every call. It never caches a
  connection or PDO handle, so a reconnect between requests is picked up
  automatically.
- **No static state builds up.** Nothing grows in memory across requests.
- **The `HasDocumentNumber` trait registers its `creating` hook once** per
  worker, through Eloquent's standard trait boot. There is no per-request
  registration and no listener leak.
- **Correctness is unchanged.** Workers run concurrently, like PHP-FPM. The
  database row lock still serialises allocation across all workers and
  processes.

You need no special configuration. If you register a `NumberAllocated` listener,
follow the usual Octane advice: do not capture request-scoped state in a
long-lived listener.

### Database notes

- **PostgreSQL**: the upsert (`INSERT ... ON CONFLICT DO UPDATE`) locks the
  sequence's row until commit, and nothing else. Allocations in other sequences
  do not wait. At `REPEATABLE READ` or `SERIALIZABLE`, concurrent allocations in
  one sequence fail with a serialization failure instead of waiting. See the
  retry note below.
- **MySQL**: the upsert (`INSERT ... ON DUPLICATE KEY UPDATE`) locks the
  sequence's row until commit. At MySQL's default isolation level,
  `REPEATABLE READ`, it also locks the end of the table's primary key. An
  allocation held in an open transaction then delays the allocations of
  **every** scope and type until that transaction ends. Measured on MySQL 8.4:
  another tenant waited 5.2 seconds behind a transaction held for 6 seconds, and
  0.01 seconds at `READ COMMITTED`. Keep allocating transactions short, or set
  `'isolation_level' => 'READ COMMITTED'` on the connection that allocates.
- **MariaDB**: allocations in other sequences do not wait (0.01 seconds in the
  same measurement). The first allocation of a new sequence (a new scope, type
  or period) inside your transaction can deadlock with concurrent ones: 119 of
  1,200 racing first allocations on MariaDB 11.8 at its default isolation level,
  158 at `READ COMMITTED`. Allocate inside `DB::transaction($callback, 3)`, which
  retries the deadlock. With it, the same race completed all 1,200, and so did
  standalone calls. Continuous integration does not run on MariaDB.
- **SQLite**: write transactions lock the database file. That serialises writers
  and gives the same guarantees at a coarser level. Fine for tests and small
  single-writer apps.
- **SQL Server**: not supported and never tested. Laravel compiles the upsert to
  a `MERGE` without `HOLDLOCK`, which does not stop two first allocations of a
  new sequence from colliding on the unique index.

When `next()` opened the transaction itself, it retries a lock wait timeout. On
MySQL and MariaDB it retries up to `lock_attempts` times, and each attempt can
wait `innodb_lock_wait_timeout` (50 seconds by default). It does not retry on
PostgreSQL (`lock_timeout`), which Laravel does not treat as a concurrency
error. Inside your transaction, the package never retries.

**What the test suite establishes, and what it does not.** Allocation goes
through Laravel's query builder and contains no engine-specific SQL, so the same
code path runs on all three engines. The concurrency test runs 8 processes and
200 allocations, standalone and inside a caller's transaction, and asserts no
duplicates and no gaps. By default it runs on SQLite, where the serialisation
comes from SQLite's database-wide write lock. Point it at MySQL or PostgreSQL
with `NUMBERING_TEST_DRIVER` (see
[CONTRIBUTING](https://github.com/vimatech-io/laravel-document-numbering/blob/main/CONTRIBUTING.md))
and it exercises the row lock itself. Continuous integration runs it on SQLite,
MySQL 8.4 and PostgreSQL 17.

If the database aborts a statement while waiting for the lock, the package
throws `Vimatech\DocumentNumbering\Exceptions\SequenceLocked` and rolls the
transaction back, so no number is consumed. That covers a deadlock and a lock
timeout (MySQL's `innodb_lock_wait_timeout`, PostgreSQL's `lock_timeout`,
SQLite's busy timeout). It also holds inside your own transaction, where a
deadlock or a serialization failure rolls back your whole transaction, not only
the allocation.

`SequenceLocked` carries the database's message, so
`DB::transaction($callback, $attempts)` recognises a MySQL, MariaDB or
PostgreSQL deadlock and retries your callback. It does not recognise a
PostgreSQL serialization failure (SQLSTATE `40001`). That is the error every
concurrent allocation in the same sequence but one gets when your transaction
runs at `REPEATABLE READ` or `SERIALIZABLE`. Laravel does not recognise it
either once it is raised in a nested transaction. At those isolation levels,
retry on `SequenceLocked` yourself, and expect to need many attempts under
contention:

```php
use Vimatech\DocumentNumbering\Exceptions\SequenceLocked;

retry(30, fn () => DB::transaction(function () {
    // allocate and write the document
}), fn (int $attempt) => random_int(1, 10) * $attempt, when: fn ($e) => $e instanceof SequenceLocked);
```

Measured on PostgreSQL 17, with 8 processes allocating 800 numbers in one
sequence: at `READ COMMITTED` (PostgreSQL's default), `DB::transaction($cb, 3)`
completed all 800. At `REPEATABLE READ` and `SERIALIZABLE`, 10 attempts
completed about 775 and 30 attempts completed all 800.

Any other database failure during allocation throws `SequenceUnreadable`, with
the database error in its message and as its previous exception. Examples are a
missing table, a column the package does not populate, or a lost connection. A
counter row whose `last_value` holds no number throws it too, instead of
restarting at 1. An exception thrown by a `NumberAllocated` listener reaches you
unchanged. See [Events](#events) for what happens to the number.

## Events

`Vimatech\DocumentNumbering\Events\NumberAllocated` is dispatched as soon as a
number is allocated, inside the allocating transaction and **before it
commits**:

```php
final class NumberAllocated
{
    public function __construct(
        public readonly string $scope,
        public readonly string $type,
        public readonly string $periodKey,
        public readonly int $sequence,
        public readonly string $number,
    ) {}
}
```

When you allocate inside your own transaction, the event fires before your
commit, whatever the type's `gap_free` setting. A rollback discards what a
listener wrote to the database in that transaction. It does not undo what the
listener did elsewhere: an email sent, a webhook called or a cache entry written
carries a number that the next document will get again.

A listener with effects outside the database should run after commit. Make it
implement `Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit`. Laravel
then waits for the outermost transaction to commit, and drops the listener on
rollback.

```php
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

final class SendInvoiceNumberToAccounting implements ShouldHandleEventsAfterCommit
{
    public function handle(NumberAllocated $event): void { /* ... */ }
}
```

An exception thrown by a listener reaches the caller unchanged. The one
exception: inside your transaction, Laravel wraps a listener's deadlock in a
`DeadlockException`. What happens to the number depends on when the listener
runs:

- A listener that runs during the dispatch fails inside the allocating
  transaction. The allocation rolls back and the number is released.
- A listener deferred with `ShouldHandleEventsAfterCommit` runs after the
  allocating transaction has committed. If it fails, the number is already
  committed and consumed, and the exception replaces the return value. Called
  outside a transaction, `next()` throws it. Called inside yours, your
  `DB::transaction()` throws it after committing. On a gap-free type, the number
  is then missing from your documents unless you recover it. Keep such
  listeners from throwing, and queue the work instead.

## Testing

```bash
composer test       # Pest
composer format     # Pint
composer analyse    # PHPStan (level max)
```

The suite includes a concurrency test. It forks several worker processes that
allocate standalone and inside their own transactions, then asserts that the
numbers contain **no duplicates and no gaps**. It runs on SQLite by default, and
on MySQL or PostgreSQL when you point it at one. See
[CONTRIBUTING](https://github.com/vimatech-io/laravel-document-numbering/blob/main/CONTRIBUTING.md).

## Design principles

- **Correctness first**: gap-free safety comes from database row locks, not from
  hoping races never happen.
- **Backend only, UI agnostic**: no controllers, no views, no opinion on your
  frontend.
- **No domain assumptions**: works for invoices, quotes, credit notes or any
  document type you define.
- **Laravel-native API**: a trait, an event, a facade and a config file.
- **No engine-specific SQL**: allocation goes through the query builder, so the
  same code runs on MySQL, PostgreSQL and SQLite. What each engine's lock
  guarantees underneath differs. See [Database notes](#database-notes).
- **Worker-safe**: stateless singleton, no static state that builds up, ready for
  Octane and FrankenPHP.

## Contributing

Contributions are welcome. Before you open a pull request, make sure that:

- tests pass (`composer test`),
- PHPStan passes (`composer analyse`),
- the code is formatted with Pint (`composer format`).

Details are in
[CONTRIBUTING](https://github.com/vimatech-io/laravel-document-numbering/blob/main/CONTRIBUTING.md).

## Security vulnerabilities

Please read the
[Security Policy](https://github.com/vimatech-io/laravel-document-numbering/blob/main/SECURITY.md)
to report a vulnerability.

## License

The MIT License (MIT). See the [License File](https://github.com/vimatech-io/laravel-document-numbering/blob/main/LICENSE.md) for more information.

## Credits

Built and maintained by [Vimatech](https://vimatech.io).
Created by [Adel Zemzemi](https://adelzemzemi.com/?utm_source=github&utm_medium=package&utm_campaign=laravel-document-numbering), Senior Laravel Consultant for SaaS.
