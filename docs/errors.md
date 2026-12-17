# Errors and retries

Which exceptions the package throws, when, and how to retry a lock failure.

## Configuration errors

`next()`, `peek()` and `hasEverAllocated()` all read the type's configuration first. Each of them can throw the first four rows below. The last two come from one call only.

| Exception | Raised when |
| --- | --- |
| `UnknownDocumentType` | the type is not in `numbering.types` |
| `InvalidPattern` | the type has no `pattern`, the pattern has no `{seq:n}`, `{seq:n}` is wider than 19 digits, the pattern uses an unknown token, or (with `require_period_in_pattern` on) the pattern does not carry its reset period |
| `InvalidConfiguration` | `reset` is not a `ResetPolicy` case or one of `never`, `yearly`, `monthly`; `gap_free` is neither a boolean nor absent; or `require_period_in_pattern` is neither a boolean nor null |
| `InvalidSequenceKey` | the scope or the type name is longer than 255 characters |
| `InvalidConfiguration` (`next()` only) | `lock_attempts` is set and is not an integer of at least 1 |
| `InvalidConfiguration` (`HasDocumentNumber`, on save) | a gap-free model saves on a different connection from `numbering.connection` |

Each one means a configuration or an argument the package cannot work with. You cannot recover at the call site. Fix `config/numbering.php`, the model, or the scope or type you pass.

Every exception the package raises extends `Vimatech\DocumentNumbering\Exceptions\NumberingException`. Catch that type only as a last-resort guard around the whole operation, never as flow control. It also covers `SequenceLocked` and `SequenceUnreadable`, which `next()` can raise long after the configuration was accepted.

## Lock errors and retries

If the database aborts a statement while it waits for the lock, the package throws `Vimatech\DocumentNumbering\Exceptions\SequenceLocked` and rolls the transaction back, so no number is used. This covers a deadlock and a lock timeout (MySQL's `innodb_lock_wait_timeout`, PostgreSQL's `lock_timeout`, SQLite's busy timeout). Inside your own transaction, a deadlock or a serialization failure rolls back your whole transaction, not only the allocation.

When `next()` opened the transaction itself, it retries a lock wait timeout on MySQL and MariaDB, up to `lock_attempts` times. Each attempt can wait `innodb_lock_wait_timeout` (50 seconds by default). It does not retry on PostgreSQL (`lock_timeout`), which Laravel does not treat as a concurrency error. Inside your transaction, the package never retries.

### Retrying your own transaction

`SequenceLocked` carries the database's message. So `DB::transaction($callback, $attempts)` recognises a MySQL, MariaDB or PostgreSQL deadlock and retries your callback.

It does not recognise a PostgreSQL serialization failure (SQLSTATE `40001`). Every concurrent allocation in the same sequence but one gets that error when your transaction runs at `REPEATABLE READ` or `SERIALIZABLE`. Laravel does not recognise it either once it is raised in a nested transaction.

At those isolation levels, retry on `SequenceLocked` yourself, and expect to need many attempts under contention:

```php
use Vimatech\DocumentNumbering\Exceptions\SequenceLocked;

retry(
    30,
    fn () => DB::transaction(function () {
        // allocate and write the document
    }),
    fn (int $attempt) => random_int(1, 10) * $attempt,
    when: fn ($e) => $e instanceof SequenceLocked,
);
```

At `READ COMMITTED` (PostgreSQL's default), `DB::transaction($callback, 3)` is enough.

## Other failures

Any other database failure during allocation throws `SequenceUnreadable`. The database error is in its message and is its previous exception. Examples are a missing table, a column the package does not fill, or a lost connection. A counter row whose `last_value` holds no number throws it too, instead of restarting at 1.

An exception thrown by a `NumberAllocated` listener reaches you unchanged. See [Events](events.md) for what happens to the number.
