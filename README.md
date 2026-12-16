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

Allocate sequential numbers for invoices, quotes and credit notes, using database
transactions and row locks. Under concurrent requests two callers never take the
same number, and a number allocated inside the transaction that writes its
document is released if that transaction rolls back, so the sequence has no
holes (the `HasDocumentNumber` trait does this for `gap_free: true` types, the
default). Whether a numbering scheme meets the rules of your jurisdiction is for
you to establish; see [Database notes](#database-notes) for what each engine
guarantees.

## Why Laravel Document Numbering?

Invoices and credit notes are commonly numbered in an unbroken sequence.
Getting that right under load is harder than it looks. Most Laravel apps
eventually need to answer:

- How do I guarantee invoice numbers never skip a value?
- How do two concurrent requests avoid taking the same number?
- Can each company/tenant keep its own independent sequence?
- How do I reset the counter every year or month?
- What happens to the number if the surrounding transaction rolls back?

Laravel Document Numbering provides a small, database-backed layer for exactly
that: it leans on database transactions and row locks rather than hoping races
never happen.

## Feature Matrix

| Feature | Supported |
|---|---|
| Configurable patterns (`INV-{YYYY}-{seq:5}`) | ✅ |
| Per-scope counters (company / tenant / branch) | ✅ |
| Period resets (`yearly`, `monthly`, `never`) | ✅ |
| Gap-free mode (transaction-bound) | ✅ |
| "Has this sequence been used?" across all periods | ✅ |
| Opt-out of the gap-free save wrapping in the trait (`gap_free: false`) | ✅ |
| No duplicate under concurrency (row locks) | ✅ |
| Eloquent trait, event & facade | ✅ |
| MySQL, MariaDB, PostgreSQL, SQLite | ⚠️ |
| Octane / FrankenPHP safe | ✅ |
| UI | ❌ |

> ⚠️ The package writes no engine-specific SQL, but the engines do not lock,
> compare or fail alike: on MySQL at its default isolation level an allocation
> held in an open transaction delays every other scope, MariaDB can deadlock on
> the first allocation of a new sequence, and MySQL and MariaDB merge scopes
> that differ only by case or accent. Read [Database notes](#database-notes).
> The concurrency test runs on
> MySQL and PostgreSQL when pointed at them, and continuous integration runs it
> on SQLite, MySQL 8.4 and PostgreSQL 17.

## Requirements

- PHP 8.3+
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
`numbering.connection` says. If you point `numbering.connection` at another
connection, add `protected $connection = 'your-connection';` to the published
migration before running it, or the package looks for its table where it does
not exist.

Publish the config (optional):

```bash
php artisan vendor:publish --tag=numbering-config
```

## Configuration

`config/numbering.php` defines a counter strategy per document type:

```php
use Vimatech\DocumentNumbering\Enums\ResetPolicy;

return [
    'connection' => env('DOCUMENT_NUMBERING_CONNECTION'),
    'table' => 'document_number_sequences',

    // Times the allocation transaction is retried on a deadlock / locked error.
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

### Pattern tokens

| Token     | Meaning                              | Example   |
| --------- | ------------------------------------ | --------- |
| `{YYYY}`  | 4-digit year                         | `2026`    |
| `{YY}`    | 2-digit year                         | `26`      |
| `{MM}`    | 2-digit month                        | `06`      |
| `{seq:n}` | sequence value, zero-padded to `n` (at most 19) | `00042`   |

Everything outside a token is literal text, except a pair of braces: anything
written between `{` and `}` is read as a token, so a pattern cannot contain
literal braces around text. A sequence longer than its padding is **not**
truncated (`{seq:3}` with value `12345` → `12345`). The padding is capped at 19
digits, the most a PHP integer can have; a wider `{seq:n}` is refused with
`InvalidPattern`.

Every pattern must contain a `{seq:n}` token. A type without a pattern, or with
a pattern that has no `{seq:n}`, would give every document the same number, so
it is refused with `InvalidPattern`.

### Reset policies

The reset policy decides when the counter restarts at `1`, by computing a
*period key*. Two allocations share a counter only when their
`(scope, type, period_key)` match.

| Policy                   | Period key (for 2026-06) | Restarts        |
| ------------------------ | ------------------------ | --------------- |
| `ResetPolicy::Never`     | `all`                    | never           |
| `ResetPolicy::Yearly`    | `2026`                   | each year       |
| `ResetPolicy::Monthly`   | `2026-06`                | each month      |

The period and the `{YYYY}`, `{YY}`, `{MM}` tokens are read from the current
time in the application timezone (`app.timezone`), unless you pass a date; see
[Numbering by issue date](#numbering-by-issue-date).

A reset restarts the counter at `1`, so a pattern that does not carry its
period repeats its numbers: with a yearly reset, `F-{seq:4}` issues `F-0001`
again every January, and with a monthly reset `C-{YYYY}-{seq:3}` issues
`C-2026-001` again every month. Include the matching tokens (`{YYYY}` or `{YY}`
for yearly, a year token and `{MM}` for monthly).

Set `require_period_in_pattern` to `true` to have such a type refused with
`InvalidPattern`. It is off by default so that existing configurations keep
working; leave it off only if the period is shown elsewhere on your documents.

### Scopes

A **scope** is an arbitrary string that isolates counters: typically a
company, tenant or branch id. `acme` and `globex` each get their own
`INV-2026-00001`.

Scopes and types are compared by the database. PostgreSQL and SQLite compare
them exactly. MySQL and MariaDB compare by the column's collation, and with
their default collations `ACME` and `acme`, `e` and `é`, or `ss` and `ß`
share one counter, so two tenants whose ids differ only that way would share
one sequence. The published migration therefore gives `scope` and `type` the
`utf8mb4_bin` collation on MySQL and MariaDB, which keeps case and accents
apart on every version of both. It still treats trailing spaces as
insignificant (`acme` and `acme ` share a counter), so do not pass scopes with
trailing spaces. A table created by an earlier version of the migration keeps
its collation until you change it yourself. Scopes and type names are
limited to 255 characters, the migration's column length: `next()`, `peek()`
and `hasEverAllocated()` throw `InvalidSequenceKey` for a longer one, on every
engine. If you created the table with a shorter string length
(`Schema::defaultStringLength()`), keep MySQL's strict mode on (Laravel's
default), or a longer scope is truncated and shares a counter.

When you configure a scope column on a model (`$documentNumberScopeColumn`),
that attribute **must be set before saving**. A missing value throws a
`LogicException` rather than silently falling back to the global scope, which
would otherwise mix one tenant's numbers into another's sequence.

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

`next()` and `peek()` accept an optional date. The period, and the date tokens
of the pattern, are then read from that date, in that date's own timezone:

```php
// An invoice issued on 31 December, numbered on 2 January
Numbering::for($companyId, 'invoice')->next($invoice->issued_on); // "INV-2026-00042"

// The year as seen in Paris, whatever the application timezone
Numbering::for($companyId, 'invoice')->next(now('Europe/Paris'));
```

A past date continues that period's counter: the number follows the last one
issued in that period, not the last one issued overall. Whether your
jurisdiction lets you issue into a period that has closed is for you to
establish.

With the trait, override `documentNumberDate()`:

```php
public function documentNumberDate(): ?DateTimeInterface
{
    return $this->issued_on;
}
```

### Has the sequence been used yet?

`hasEverAllocated()` answers *"has this sequence ever consumed a number?"* across
**every** period, which is what you need before letting someone change a
numbering setting: the `pattern`, the `reset` policy or `gap_free` of a type,
or the `table` and `connection` the counters live in.

`peek()` cannot answer it. It only looks at the current period, so under a
yearly reset a sequence used all through last year reads as untouched on
1 January:

```php
// 20 November 2026, after a year of invoices
Numbering::for($companyId, 'invoice')->peek();             // "INV-2026-00042"
Numbering::for($companyId, 'invoice')->hasEverAllocated(); // true

// 1 January 2027, same sequence, nothing allocated yet this year
Numbering::for($companyId, 'invoice')->peek();             // "INV-2027-00001"
Numbering::for($companyId, 'invoice')->hasEverAllocated(); // true
```

Two details worth knowing:

- **Deleting the documents does not reset it.** The counter is monotonic and
  independent of your models: a number stays consumed once taken, whatever
  later happens to the document that carries it.
- **It is a read, not a lock.** Like `peek()`, it is advisory under
  concurrency: an allocation running in another uncommitted transaction is not
  visible to it. If a settings change must be serialised against allocation,
  take that lock yourself.

An unknown document type throws rather than returning `false`, so a typo cannot
silently report an unused sequence. See below.

### Configuration errors

`next()`, `peek()` and `hasEverAllocated()` all resolve the type's
configuration before doing anything else, so each of the three can throw the
first four rows below. The last two come from one call only.

| Exception | Raised when |
| --- | --- |
| `UnknownDocumentType` | the type is absent from `numbering.types` |
| `InvalidPattern` | the type has no `pattern`, its `pattern` has no `{seq:n}` token, pads `{seq:n}` beyond 19 digits, uses a token the compiler does not know, or, with `require_period_in_pattern` on, does not carry its reset period |
| `InvalidConfiguration` | the type's `reset` is not a `ResetPolicy` case nor one of `never`, `yearly`, `monthly`; its `gap_free` is neither a boolean nor absent; or `require_period_in_pattern` is neither a boolean nor null |
| `InvalidSequenceKey` | the scope or the type name is longer than 255 characters |
| `InvalidConfiguration` (`next()` only) | `lock_attempts` is set and is not an integer of at least 1 |
| `InvalidConfiguration` (`HasDocumentNumber`, on save) | a model of a gap-free type saves on a different connection from `numbering.connection` |

Each reports a configuration or an argument the package cannot work with, and
none is recoverable where it is raised: the fix is in `config/numbering.php`,
in the model, or in the scope or type the caller passed, not in the calling
code path.

Every exception the package raises extends
`Vimatech\DocumentNumbering\Exceptions\NumberingException`, and that is the type
to catch if you want one, as a last-resort guard around the whole operation,
not as flow control. Note that it also covers the allocation-time failures
`SequenceLocked` and `SequenceUnreadable`, which `next()` can raise long after
the configuration has been accepted.

### Via the Eloquent trait

Add `HasDocumentNumber` to a model and tell it which type and scope to use. The
number is assigned automatically on `creating`.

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

You can replace the property hooks with method overrides for full control:

```php
public function documentNumberType(): string { return 'invoice'; }
public function documentNumberScope(): string { return (string) $this->team_id; }
public function documentNumberColumn(): string { return 'reference'; }
```

For **gap-free** types the trait wraps the first `save()` in a database
transaction, so the number allocation and the row `INSERT` commit together: if
the insert fails, the number is released back into the sequence.

That only works when the model and the counters live on the same connection.
If `numbering.connection` names a connection other than the model's, a
rolled-back save would leave a gap, so the trait refuses the save of a gap-free
model with `InvalidConfiguration`. Either keep both on one connection, or set
`gap_free` to `false` for that type.

## Complete Example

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

## Concurrency & gap-free guarantees

Each `(scope, type, period_key)` owns one row in `document_number_sequences`.
Allocation runs inside a transaction and opens with an upsert on that row, which
creates it at `0` for a new period or takes its exclusive lock when it already
exists, then reads and increments it. Concurrent callers of the same sequence
**wait for each other** rather than racing the counter. Whether callers of
*other* sequences wait too depends on the engine; see
[Database notes](#database-notes).

`next()` always allocates **inside the caller's open transaction** on the
numbering connection, whatever the type's `gap_free` setting, and commits at
once when there is none. `gap_free` is read by the `HasDocumentNumber` trait
only, to decide whether it opens that transaction around the model's first
save.

### `gap_free: true` (no gaps, default)

Inside a transaction, the row lock is held until that transaction commits, so:

- no other allocation for the same sequence can proceed until you commit, and
- if you roll back, the increment is undone and the number is reused.

The cost is contention: the lock is held for the
lifetime of the surrounding transaction, so keep those transactions short.

When using the facade directly, wrap your write and the allocation together:

```php
DB::transaction(function () use ($companyId, $payload) {
    $number = Numbering::for($companyId, 'invoice')->next();

    Invoice::create([...$payload, 'number' => $number]);
});
```

The transaction must be opened on the numbering connection (the default
connection unless `numbering.connection` is set). A transaction on any other
connection does not contain the allocation, and its rollback leaves a gap; the
package cannot detect this when you call the facade yourself.

The `HasDocumentNumber` trait does this wrapping for you, and refuses to save
when the model's connection is not the numbering connection.

### `gap_free: false`

The trait does not wrap the save: the number is committed before the model's
`INSERT`, so a failed insert leaves a gap, and the row lock is released before
the insert rather than after it. Through the facade it changes nothing: a
number taken inside a transaction that rolls back is still released and
reissued, exactly as for a gap-free type. Choose it for sequences that may skip
values (internal quote drafts, for example).

### FrankenPHP / Laravel Octane (worker mode)

The package is safe under long-lived worker runtimes (FrankenPHP worker mode,
Octane with Swoole/RoadRunner), where the application is booted once and reused
across many requests. Specifically:

- **The `NumberingManager` is a stateless singleton.** It holds no per-request
  data: the document-type configuration is read from the config repository on
  demand, and the database connection is resolved *per call* through the
  connection resolver. It never caches a `Connection`/PDO handle, so a
  reconnect between requests (which Octane performs) is picked up automatically.
- **No accumulating static state.** Nothing grows in memory across requests.
- **The `HasDocumentNumber` trait registers its `creating` hook once** per
  worker, via Eloquent's standard trait-boot mechanism: there is no
  per-request re-registration or listener leak.
- **Correctness is unchanged.** Worker mode runs several workers concurrently,
  exactly like PHP-FPM. Gap-free safety still comes from the database row lock,
  which serialises allocation across all workers and processes.

No special configuration is required. If you register an event listener for
`NumberAllocated`, follow the usual Octane guidance and avoid capturing
request-scoped state in long-lived listeners.

### Database notes

- **PostgreSQL**: the upsert (`INSERT ... ON CONFLICT DO UPDATE`) locks the
  sequence's row until commit, and nothing else: allocations in other
  sequences do not wait. At `REPEATABLE READ` or `SERIALIZABLE`, concurrent
  allocations in one sequence fail with a serialization failure instead of
  waiting; see the retry note below.
- **MySQL**: the upsert (`INSERT ... ON DUPLICATE KEY UPDATE`) locks the
  sequence's row until commit. At MySQL's default isolation level,
  `REPEATABLE READ`, it also locks the end of the table's primary key, so an
  allocation held in an open transaction delays the allocations of **every**
  scope and type until that transaction ends. Measured on MySQL 8.4: another
  tenant waited 5.2 seconds behind a transaction held for 6 seconds, and 0.01
  seconds at `READ COMMITTED`. Keep allocating transactions short, or set
  `'isolation_level' => 'READ COMMITTED'` on the connection that allocates.
- **MariaDB**: allocations in other sequences do not wait (0.01 seconds in the
  same measurement), but the first allocation of a new sequence (a new scope,
  type or period) inside your transaction can deadlock with concurrent ones:
  119 of 1,200 racing first allocations on MariaDB 11.8 at its default
  isolation level, 158 at `READ COMMITTED`. Allocate inside
  `DB::transaction($callback, 3)`, which retries the deadlock: the same race
  then completed all 1,200, as did standalone calls. Continuous integration
  does not run on MariaDB.
- **SQLite**: write transactions lock the database file, which serialises
  writers and provides the same guarantees with coarser granularity. Great for
  tests and small single-writer apps.
- **SQL Server**: not supported and never tested. Laravel compiles the upsert
  to a `MERGE` without `HOLDLOCK`, which does not stop two first allocations
  of a new sequence from colliding on the unique index.

A lock wait timeout is retried by `next()` when it opened the transaction
itself: up to `lock_attempts` times on MySQL and MariaDB (each attempt can wait
`innodb_lock_wait_timeout`, 50 seconds by default), but not on PostgreSQL
(`lock_timeout`), which Laravel does not treat as a concurrency error. Inside
your transaction it is never retried by the package.

**What the test suite establishes, and what it does not.** Allocation goes
through Laravel's query builder and contains no engine-specific SQL, so the same
code path runs on all three. The concurrency test (8 processes, 200
allocations, standalone and inside a caller's transaction, asserting no
duplicates and no gaps) runs on SQLite by default, where the serialisation
comes from SQLite's database-wide write lock. Pointed at MySQL or PostgreSQL
through `NUMBERING_TEST_DRIVER` (see [CONTRIBUTING](https://github.com/vimatech-io/laravel-document-numbering/blob/main/CONTRIBUTING.md)), it
exercises the row lock itself. Continuous integration runs it on SQLite,
MySQL 8.4 and PostgreSQL 17.

If the database aborts a statement while waiting for the lock (a deadlock, or a
lock timeout: MySQL's `innodb_lock_wait_timeout`, PostgreSQL's `lock_timeout`,
SQLite's busy timeout), a
`Vimatech\DocumentNumbering\Exceptions\SequenceLocked` exception is thrown and
the transaction is rolled back: no number is consumed.
This holds inside your own transaction too, where a deadlock or a
serialization failure rolls back your whole transaction, not only the
allocation. `SequenceLocked` carries the database's message, so
`DB::transaction($callback, $attempts)` recognises a MySQL, MariaDB or
PostgreSQL deadlock and retries your callback. It does not recognise a
PostgreSQL serialization failure (SQLSTATE `40001`), which every concurrent
allocation in the same sequence but one raises when your transaction runs at
`REPEATABLE READ` or `SERIALIZABLE`; Laravel does not recognise it either once
it is raised in a nested transaction. At those isolation levels, retry on
`SequenceLocked` yourself, and expect to need many attempts under contention:

```php
use Vimatech\DocumentNumbering\Exceptions\SequenceLocked;

retry(30, fn () => DB::transaction(function () {
    // allocate and write the document
}), fn (int $attempt) => random_int(1, 10) * $attempt, when: fn ($e) => $e instanceof SequenceLocked);
```

Measured on PostgreSQL 17 with 8 processes allocating 800 numbers in one
sequence: at `READ COMMITTED` (PostgreSQL's default), `DB::transaction($cb, 3)`
completed all 800; at `REPEATABLE READ` and `SERIALIZABLE`, 10 attempts
completed about 775 and 30 attempts completed all 800.

Any other database failure during allocation (a missing table, a column the
package does not populate, a lost connection) throws `SequenceUnreadable`, with
the database error in its message and as its previous exception. So does a
counter row whose `last_value` holds no number, rather than restarting it at 1.
An exception thrown by a `NumberAllocated` listener reaches you unchanged; see
[Events](#events) for what happens to the number.

## Events

`Vimatech\DocumentNumbering\Events\NumberAllocated` is dispatched as soon as a
number is allocated, inside the allocating transaction and **before it
commits**:

```php
final class NumberAllocated
{
    public string $scope;
    public string $type;
    public string $periodKey;
    public int $sequence;
    public string $number;
}
```

When you allocate inside your own transaction, whatever the type's `gap_free`
setting, the event fires before your commit. A rollback then discards what a
listener wrote in that transaction, but not what it did elsewhere: an email
sent, a webhook called or a cache entry written by a listener carries a number
that will be issued again to the next document.

A listener with effects outside the database should run after commit. Have it
implement `Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit`: Laravel
then defers it until the outermost transaction commits and drops it on
rollback.

```php
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

final class SendInvoiceNumberToAccounting implements ShouldHandleEventsAfterCommit
{
    public function handle(NumberAllocated $event): void { /* ... */ }
}
```

An exception thrown by a listener reaches the caller unchanged, except that
inside your transaction Laravel itself wraps a listener's deadlock in a
`DeadlockException`. What happens to the number depends on when the listener
runs:

- A listener run during the dispatch fails inside the allocating transaction,
  so the allocation is rolled back and the number is released.
- A listener deferred with `ShouldHandleEventsAfterCommit` runs after the
  allocating transaction has committed. When it fails, the number is committed
  and consumed, but its exception replaces the return value: called outside a
  transaction, `next()` throws it; called inside yours, your
  `DB::transaction()` throws it after committing. On a gap-free type the
  number is then missing from your documents unless you recover it, so keep
  such listeners from throwing (queue the work instead).

## Testing

```bash
composer test       # Pest
composer format     # Pint
composer analyse    # PHPStan (level max)
```

The suite includes a concurrency test that forks multiple worker processes,
allocating standalone and inside their own transactions, and asserts that the
allocated numbers contain **no duplicates and no gaps**. It runs on SQLite by
default and on MySQL or PostgreSQL when pointed at one; see
[CONTRIBUTING](https://github.com/vimatech-io/laravel-document-numbering/blob/main/CONTRIBUTING.md).

## Design Principles

- **Correctness first**: gap-free safety comes from database row locks, not
  optimistic hoping.
- **Backend-only, UI agnostic**: no controllers, no views, no opinions on your
  frontend.
- **No domain assumptions**: works for invoices, quotes, credit notes or any
  document type you define.
- **Laravel-native API**: a trait, an event, a facade and a config file.
- **No engine-specific SQL**: allocation goes through the query builder, so the
  same code path runs on MySQL, PostgreSQL and SQLite. What each engine's lock
  guarantees underneath it differs; see [Database notes](#database-notes).
- **Worker-safe**: stateless singleton, no accumulating static state, ready for
  Octane and FrankenPHP.

## Contributing

Contributions are welcome.

Please ensure:
- Tests pass (`composer test`)
- PHPStan passes (`composer analyse`)
- Code style is formatted with Pint (`composer format`)

Please see [CONTRIBUTING](https://github.com/vimatech-io/laravel-document-numbering/blob/main/CONTRIBUTING.md) for details.

## Security Vulnerabilities

Please review our [Security Policy](https://github.com/vimatech-io/laravel-document-numbering/blob/main/SECURITY.md) for reporting vulnerabilities.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.

## Credits

Built and maintained by [Vimatech](https://vimatech.io).
Created by [Adel Zemzemi](https://adelzemzemi.com/?utm_source=github&utm_medium=package&utm_campaign=laravel-document-numbering), Laravel SaaS architect.
