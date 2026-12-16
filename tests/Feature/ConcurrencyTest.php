<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Vimatech\DocumentNumbering\Facades\Numbering;

beforeEach(function (): void {
    $driver = getenv('NUMBERING_TEST_DRIVER') ?: 'sqlite';

    if ($driver === 'sqlite') {
        // Forked workers need a shared file, not :memory:.
        $this->dbPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vimatech-concurrency-'.getmypid().'.sqlite';
        removeSqliteFiles($this->dbPath);
        touch($this->dbPath);

        $connection = [
            'driver' => 'sqlite',
            'database' => $this->dbPath,
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => 10000,
            'journal_mode' => 'wal',
            'synchronous' => 'normal',
        ];
    } else {
        $connection = [
            'driver' => $driver,
            'host' => getenv('NUMBERING_TEST_HOST') ?: '127.0.0.1',
            'port' => getenv('NUMBERING_TEST_PORT') ?: null,
            'database' => getenv('NUMBERING_TEST_DATABASE') ?: 'numbering',
            'username' => getenv('NUMBERING_TEST_USERNAME') ?: 'root',
            'password' => getenv('NUMBERING_TEST_PASSWORD') ?: '',
            'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
            'prefix' => '',
        ];
    }

    config()->set('database.connections.concurrency', $connection);
    config()->set('database.default', 'concurrency');
    config()->set('numbering.connection', 'concurrency');

    DB::purge('concurrency');
    Artisan::call('migrate:fresh', [
        '--database' => 'concurrency',
        '--path' => realpath(__DIR__.'/../../database/migrations'),
        '--realpath' => true,
    ]);

    Schema::connection('concurrency')->create('allocated_numbers', function (Blueprint $table): void {
        $table->string('value');
    });
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();

    if (isset($this->dbPath)) {
        removeSqliteFiles($this->dbPath);
    }
});

function removeSqliteFiles(string $path): void
{
    foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
        if (file_exists($file)) {
            @unlink($file);
        }
    }
}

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

it('keeps scopes that differ only by case or accent apart', function (string $first, string $second): void {
    $issuedOn = new DateTimeImmutable('2026-06-07 12:00:00');

    expect(Numbering::for($first, 'invoice')->next($issuedOn))->toBe('INV-2026-00001');
    expect(Numbering::for($second, 'invoice')->next($issuedOn))->toBe('INV-2026-00001');
})->with([
    'case' => ['ACME', 'acme'],
    'accent' => ['e', 'é'],
]);
