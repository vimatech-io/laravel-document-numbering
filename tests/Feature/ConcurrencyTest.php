<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Vimatech\DocumentNumbering\Facades\Numbering;

beforeEach(function (): void {
    $this->dbPath = useTestEngine('concurrency');

    Schema::connection('concurrency')->create('allocated_numbers', function (Blueprint $table): void {
        $table->string('value');
    });
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    removeSqliteFiles($this->dbPath);
});

it('allocates with no gaps and no duplicates under concurrent processes', function (bool $insideCallerTransaction): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('The pcntl extension is required for the concurrency test.');
    }

    $issuedOn = new DateTimeImmutable('2026-06-07 12:00:00');
    $workers = 8;
    $perWorker = 25;
    $total = $workers * $perWorker;

    // A clock that crosses the year boundary mid-run: the allocations must not depend on it.
    CarbonImmutable::setTestNow(function (): CarbonImmutable {
        static $calls = 0;

        return CarbonImmutable::parse(++$calls < 20 ? '2026-12-31 23:59:59' : '2027-01-01 00:00:01');
    });

    // Children must open their own connection rather than share the parent's handle.
    DB::disconnect('concurrency');

    $pids = [];

    for ($worker = 0; $worker < $workers; $worker++) {
        $pid = pcntl_fork();

        if ($pid === -1) {
            $this->fail('Unable to fork a worker process.');
        }

        if ($pid === 0) {
            try {
                DB::reconnect('concurrency');
                $db = DB::connection('concurrency');

                for ($i = 0; $i < $perWorker; $i++) {
                    $allocate = function () use ($db, $issuedOn): void {
                        $db->table('allocated_numbers')->insert([
                            'value' => Numbering::for('acme', 'invoice')->next($issuedOn),
                        ]);
                    };

                    $insideCallerTransaction ? $db->transaction($allocate) : $allocate();
                }

                DB::disconnect('concurrency');
                exit(0);
            } catch (Throwable $e) {
                fwrite(STDERR, $e::class.': '.$e->getMessage().PHP_EOL);
                exit(1);
            }
        }

        $pids[] = $pid;
    }

    $failures = 0;
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
        $failures += pcntl_wexitstatus($status);
    }

    DB::reconnect('concurrency');

    expect($failures)->toBe(0);

    $values = DB::connection('concurrency')->table('allocated_numbers')->pluck('value');

    expect($values)->toHaveCount($total);
    expect($values->unique()->values())->toHaveCount($total);

    $sequences = $values
        ->map(fn (string $value): int => (int) substr($value, -5))
        ->sort()
        ->values()
        ->all();

    expect($sequences)->toBe(range(1, $total));

    expect((int) DB::connection('concurrency')->table('document_number_sequences')->value('last_value'))
        ->toBe($total);
})->with([
    'standalone' => false,
    'inside a caller transaction' => true,
]);
