<?php

declare(strict_types=1);

use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Vimatech\DocumentNumbering\Events\NumberAllocated;
use Vimatech\DocumentNumbering\Exceptions\SequenceLocked;
use Vimatech\DocumentNumbering\Exceptions\SequenceUnreadable;
use Vimatech\DocumentNumbering\Facades\Numbering;
use Vimatech\DocumentNumbering\Tests\Fixtures\FailingAfterCommitListener;

beforeEach(function (): void {
    config()->set('numbering.lock_attempts', 1);
});

afterEach(function (): void {
    $pdo = DB::connection()->getPdo();

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
});

/**
 * @param  array{0: string, 1: int|null, 2: string}  $errorInfo
 */
function databaseError(array $errorInfo): QueryException
{
    $pdo = new class($errorInfo) extends PDOException
    {
        /**
         * @param  array{0: string, 1: int|null, 2: string}  $info
         */
        public function __construct(array $info)
        {
            parent::__construct(sprintf('SQLSTATE[%s]: %s', $info[0], $info[2]));
            $this->code = $info[0];
            $this->errorInfo = $info;
        }
    };

    return new QueryException('testing', 'insert into "document_number_sequences"', [], $pdo);
}

function failUpserts(QueryException $error, int $from = 1): void
{
    $seen = 0;

    DB::connection()->beforeExecuting(function (string $query) use ($error, $from, &$seen): void {
        if (str_starts_with($query, 'insert into "document_number_sequences"') && ++$seen >= $from) {
            throw $error;
        }
    });
}

it('reports a lock timeout the framework does not recognise as SequenceLocked', function (array $errorInfo): void {
    failUpserts(databaseError($errorInfo));

    expect(fn () => Numbering::for('acme', 'invoice')->next())
        ->toThrow(SequenceLocked::class, $errorInfo[2]);
})->with([
    'PostgreSQL lock_timeout' => [['55P03', 7, 'ERROR:  canceling statement due to lock timeout']],
    'SQL Server lock timeout' => [['HY000', 1222, 'Lock request time out period exceeded.']],
]);

it('names the failure without guessing its cause when it is not a lock failure', function (): void {
    failUpserts(databaseError(['HY000', 2006, 'MySQL server has gone away']));

    $thrown = null;

    try {
        Numbering::for('acme', 'invoice')->next();
    } catch (SequenceUnreadable $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull();
    expect($thrown?->getMessage())
        ->toContain('MySQL server has gone away')
        ->not->toContain('Check that');
});

it('reports a lock failure at commit as SequenceLocked, not as a listener failure', function (): void {
    Event::listen(TransactionCommitting::class, function (): void {
        throw databaseError(['HY000', 5, 'database is locked']);
    });

    expect(fn () => Numbering::for('acme', 'invoice')->next())
        ->toThrow(SequenceLocked::class, 'database is locked');
});

it('does not let a listener failure on one attempt disguise a lock failure on the retry', function (): void {
    config()->set('numbering.lock_attempts', 2);

    $listenerCalls = 0;
    Event::listen(NumberAllocated::class, function () use (&$listenerCalls): void {
        if (++$listenerCalls === 1) {
            throw databaseError(['HY000', 5, 'database is locked']);
        }
    });
    failUpserts(databaseError(['55P03', 7, 'ERROR:  canceling statement due to lock timeout']), from: 2);

    expect(fn () => Numbering::for('acme', 'invoice')->next())
        ->toThrow(SequenceLocked::class, 'lock timeout');
    expect($listenerCalls)->toBe(1);
});

it('does not let a listener failure on one attempt pass off the next attempt\'s failure as its own', function (): void {
    config()->set('numbering.lock_attempts', 2);

    Event::listen(NumberAllocated::class, function (): void {
        throw databaseError(['HY000', 5, 'database is locked']);
    });

    $begins = 0;
    DB::connection()->beforeStartingTransaction(function () use (&$begins): void {
        if (++$begins === 2) {
            throw databaseError(['HY000', 1, 'disk I/O error']);
        }
    });

    expect(fn () => Numbering::for('acme', 'invoice')->next())
        ->toThrow(SequenceUnreadable::class, 'disk I/O error');
});

it('lets a listener\'s deadlock inside a caller transaction through as the framework raised it', function (): void {
    $deadlock = databaseError(['40001', 1213, 'Deadlock found when trying to get lock']);
    Event::listen(NumberAllocated::class, function () use ($deadlock): void {
        throw $deadlock;
    });

    $thrown = null;

    try {
        DB::transaction(fn () => Numbering::for('acme', 'invoice')->next());
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(DeadlockException::class);
    expect($thrown?->getPrevious())->toBe($deadlock);
});

it('reports a serialization failure inside a caller transaction as SequenceLocked', function (): void {
    failUpserts(databaseError(['40001', 7, 'ERROR:  could not serialize access due to concurrent update']));

    expect(fn () => DB::transaction(fn () => Numbering::for('acme', 'invoice')->next()))
        ->toThrow(SequenceLocked::class, 'could not serialize access');
});

it('lets an after-commit listener failure through unchanged, with the number consumed', function (bool $insideCallerTransaction): void {
    Event::listen(NumberAllocated::class, FailingAfterCommitListener::class);

    $allocate = fn () => Numbering::for('acme', 'invoice')->next();

    expect(fn () => $insideCallerTransaction ? DB::transaction($allocate) : $allocate())
        ->toThrow(QueryException::class, 'table_that_does_not_exist');

    expect(Numbering::for('acme', 'invoice')->peek())->toEndWith('-00002');
})->with([
    'standalone' => false,
    'inside a caller transaction' => true,
]);
