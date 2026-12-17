# Events

The `NumberAllocated` event, and how to keep a listener from announcing a number that a rollback reissues.

`Vimatech\DocumentNumbering\Events\NumberAllocated` is dispatched as soon as a number is allocated, inside the allocating transaction and before it commits, for every type:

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

## Effects outside the database

A rollback discards what a listener wrote to the database in that transaction. It does not undo what the listener did elsewhere. An email sent, a webhook called or a cache entry written carries a number that the next document will get again.

A listener with effects outside the database should run after commit. Make it implement `Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit`. Laravel then waits for the outermost transaction to commit, and drops the listener on rollback.

```php
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

final class SendInvoiceNumberToAccounting implements ShouldHandleEventsAfterCommit
{
    public function handle(NumberAllocated $event): void { /* ... */ }
}
```

## When a listener throws

An exception thrown by a listener reaches the caller unchanged. The one exception: inside your transaction, Laravel wraps a listener's deadlock in a `DeadlockException`. What happens to the number depends on when the listener runs:

- A listener that runs during the dispatch fails inside the allocating transaction. The allocation rolls back and the number is released.
- A listener deferred with `ShouldHandleEventsAfterCommit` runs after the allocating transaction has committed. If it fails, the number is already committed and used, and the exception replaces the return value. Called outside a transaction, `next()` throws it. Called inside yours, your `DB::transaction()` throws it after committing.

On a gap-free type, the number is then missing from your documents unless you recover it. Keep such listeners from throwing, and queue the work instead.
