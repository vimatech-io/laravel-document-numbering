# Concurrency and gap-free guarantees

How the package avoids duplicates, and what gap-free means for the facade and for the trait.

Two callers never get the same number. For a gap-free type, a rollback gives the number back. The price is waiting: callers of the same sequence queue behind each other.

Each `(scope, type, period_key)` owns one row in `document_number_sequences`. Allocation runs in a transaction. It starts with an upsert on that row. The upsert creates the row at `0` for a new period, or takes its exclusive lock if it exists. Then the package reads and increments the value.

Callers of the same sequence wait for each other instead of racing the counter. Whether callers of other sequences wait too depends on the database. See [Database notes](database-notes.md).

`next()` always allocates inside your open transaction on the numbering connection, whatever the type's `gap_free` setting. With no open transaction, it commits at once. Only the `HasDocumentNumber` trait reads `gap_free`, to decide whether to open a transaction around the model's first save.

## Gap-free types (the default)

Inside a transaction, the row lock is held until you commit. So:

- no other allocation for the same sequence can proceed until you commit, and
- if you roll back, the increment is undone and the number is reused.

The cost is contention. The lock lasts as long as the surrounding transaction, so keep those transactions short.

With the facade, wrap your write and the allocation together:

```php
DB::transaction(function () use ($companyId, $payload) {
    $number = Numbering::for($companyId, 'invoice')->next();

    Invoice::create([...$payload, 'number' => $number]);
});
```

Open that transaction on the numbering connection. That is the default connection, unless you set `numbering.connection`. A transaction on any other connection does not contain the allocation, and its rollback leaves a gap. The package cannot detect this when you call the facade yourself.

The `HasDocumentNumber` trait does the wrapping for you. It refuses to save when the model's connection is not the numbering connection.

## Types with `gap_free: false`

The trait does not wrap the save. The number is committed before the model's `INSERT`, so a failed insert leaves a gap. The row lock is released before the insert instead of after it.

Through the facade, nothing changes. A number taken in a transaction that rolls back is still released and reissued, as for a gap-free type. Use `false` for sequences that may skip values, such as internal quote drafts.

## Octane and FrankenPHP

The package is safe under long-lived workers (FrankenPHP worker mode, Octane with Swoole or RoadRunner). You need no special configuration.

- `NumberingManager` is a stateless singleton. It reads the configuration on demand and resolves the database connection on every call. It never caches a connection or PDO handle.
- No static state builds up across requests.
- The `HasDocumentNumber` trait registers its `creating` hook once per worker, through Eloquent's standard trait boot.
- Workers run concurrently, like PHP-FPM. The database row lock still serialises allocation across all workers and processes.

If you register a `NumberAllocated` listener, do not capture request-scoped state in it.
