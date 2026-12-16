<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Vimatech\DocumentNumbering\Events\NumberAllocated;
use Vimatech\DocumentNumbering\Exceptions\SequenceLocked;
use Vimatech\DocumentNumbering\Exceptions\SequenceUnreadable;
use Vimatech\DocumentNumbering\Facades\Numbering;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-06-07 12:00:00');
    $this->dbPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vimatech-failure-'.getmypid().'.sqlite';
    @unlink($this->dbPath);
    touch($this->dbPath);

    foreach (['locking', 'blocker'] as $name) {
        config()->set("database.connections.{$name}", [
            'driver' => 'sqlite',
            'database' => $this->dbPath,
            'prefix' => '',
            'busy_timeout' => 50,
        ]);
    }

    config()->set('database.default', 'locking');
    config()->set('numbering.connection', 'locking');
    config()->set('numbering.lock_attempts', 1);

    Artisan::call('migrate:fresh', [
        '--database' => 'locking',
        '--path' => realpath(__DIR__.'/../../database/migrations'),
        '--realpath' => true,
    ]);

    $this->blocker = DB::connection('blocker');
    $this->blocker->beginTransaction();
    $this->blocker->table('document_number_sequences')->insert([
        'scope' => 'other', 'type' => 'invoice', 'period_key' => 'all', 'last_value' => 0,
    ]);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    if ($this->blocker->transactionLevel() > 0) {
        $this->blocker->rollBack();
    }

    config()->set('database.default', 'testing');
    DB::purge('locking');
    DB::purge('blocker');
    @unlink($this->dbPath);
});

it('reports a lock failure inside a caller transaction as SequenceLocked', function (): void {
    expect(fn () => DB::connection('locking')->transaction(
        fn () => Numbering::for('acme', 'invoice')->next(),
    ))->toThrow(SequenceLocked::class, 'database is locked');
});

it('keeps the database cause in SequenceLocked so a caller transaction retries it', function (): void {
    $attempt = 0;

    $number = DB::connection('locking')->transaction(function () use (&$attempt): string {
        try {
            return Numbering::for('acme', 'invoice')->next();
        } finally {
            if ($attempt++ === 0) {
                $this->blocker->rollBack();
            }
        }
    }, 2);

    expect($attempt)->toBe(2);
    expect($number)->toEndWith('-00001');
});

it('does not report a missing table as a lock failure', function (): void {
    $this->blocker->rollBack();
    config()->set('numbering.table', 'no_such_table');

    expect(fn () => Numbering::for('acme', 'invoice')->next())
        ->toThrow(SequenceUnreadable::class, 'no_such_table');
});

it('lets an exception raised by a NumberAllocated listener through unchanged', function (): void {
    $this->blocker->rollBack();

    Event::listen(NumberAllocated::class, function (): void {
        DB::connection('locking')->table('no_such_table')->insert(['x' => 1]);
    });

    expect(fn () => Numbering::for('acme', 'invoice')->next())
        ->toThrow(QueryException::class, 'no_such_table');

    expect(Numbering::for('acme', 'invoice')->peek())->toEndWith('-00001');
});
