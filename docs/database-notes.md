# Database notes

What each database guarantees, who waits, and how failures show up.

The guarantees hold on MySQL, MariaDB, PostgreSQL and SQLite. The package writes no engine-specific SQL, but the engines do not lock, compare or fail in the same way.

## PostgreSQL

The upsert (`INSERT ... ON CONFLICT DO UPDATE`) locks the sequence's row until commit, and nothing else. Allocations in other sequences do not wait.

At `REPEATABLE READ` or `SERIALIZABLE`, concurrent allocations in one sequence fail with a serialization failure instead of waiting. See [Lock errors and retries](errors.md#lock-errors-and-retries).

## MySQL

The upsert (`INSERT ... ON DUPLICATE KEY UPDATE`) locks the sequence's row until commit. At MySQL's default isolation level, `REPEATABLE READ`, it also locks the end of the table's primary key. An allocation held in an open transaction then delays the allocations of every scope and type until that transaction ends.

To avoid the wait, keep allocating transactions short, or set `'isolation_level' => 'READ COMMITTED'` on the connection that allocates.

## MariaDB

Allocations in other sequences do not wait.

The first allocation of a new sequence (a new scope, type or period) inside your transaction can deadlock with concurrent ones. Allocate inside `DB::transaction($callback, 3)`, which retries the deadlock.

## SQLite

Write transactions lock the whole database file. That serialises writers and gives the same guarantees at a coarser level. It is fine for tests and small apps with one writer.

## SQL Server

Not supported. Laravel compiles the upsert to a `MERGE` without `HOLDLOCK`. That does not stop two first allocations of a new sequence from colliding on the unique index.

## What the tests cover

Allocation goes through Laravel's query builder, so the same code path runs on all four engines. The concurrency test runs 8 processes and 200 allocations, standalone and inside a caller's transaction. It asserts no duplicates and no gaps.

- By default it runs on SQLite. There, the serialisation comes from SQLite's database-wide write lock, not from the row lock.
- On MySQL or PostgreSQL it exercises the row lock itself. Point it at one with `NUMBERING_TEST_DRIVER` (see [CONTRIBUTING](https://github.com/vimatech-io/laravel-document-numbering/blob/main/CONTRIBUTING.md)).
- In continuous integration it runs on SQLite, MySQL 8.4 and PostgreSQL 17. It does not run on MariaDB.
