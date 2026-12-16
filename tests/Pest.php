<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Vimatech\DocumentNumbering\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * Migrates a fresh sequence table on the engine named by NUMBERING_TEST_DRIVER (SQLite by default)
 * and makes it the numbering connection. Returns the SQLite file to remove afterwards.
 */
function useTestEngine(string $name): ?string
{
    $driver = getenv('NUMBERING_TEST_DRIVER') ?: 'sqlite';
    $path = null;

    if ($driver === 'sqlite') {
        // Forked workers need a shared file, not :memory:.
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR."vimatech-{$name}-".getmypid().'.sqlite';
        removeSqliteFiles($path);
        touch($path);

        $connection = [
            'driver' => 'sqlite',
            'database' => $path,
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
            'charset' => in_array($driver, ['mysql', 'mariadb'], true) ? 'utf8mb4' : 'utf8',
            'prefix' => '',
        ];
    }

    config()->set("database.connections.{$name}", $connection);
    config()->set('database.default', $name);
    config()->set('numbering.connection', $name);

    DB::purge($name);
    Artisan::call('migrate:fresh', [
        '--database' => $name,
        '--path' => realpath(__DIR__.'/../database/migrations'),
        '--realpath' => true,
    ]);

    return $path;
}

function removeSqliteFiles(?string $path): void
{
    if ($path === null) {
        return;
    }

    foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
        if (file_exists($file)) {
            @unlink($file);
        }
    }
}
