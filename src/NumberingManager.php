<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Query\Builder;
use PDOException;
use RuntimeException;
use Vimatech\DocumentNumbering\Enums\ResetPolicy;
use Vimatech\DocumentNumbering\Events\NumberAllocated;
use Vimatech\DocumentNumbering\Exceptions\InvalidConfiguration;
use Vimatech\DocumentNumbering\Exceptions\InvalidPattern;
use Vimatech\DocumentNumbering\Exceptions\SequenceLocked;
use Vimatech\DocumentNumbering\Exceptions\SequenceUnreadable;
use Vimatech\DocumentNumbering\Exceptions\UnknownDocumentType;
use Vimatech\DocumentNumbering\Support\PatternCompiler;

/**
 * Allocates sequential, concurrency-safe document numbers.
 *
 * Each (scope, type, period) tuple owns one counter row. Allocation runs in a
 * transaction that opens with an upsert taking that row's exclusive lock, so
 * concurrent callers serialise on the row rather than racing the counter. When
 * the caller has a transaction open on the numbering connection, allocation
 * joins it, whatever the type's gap_free setting, so a rollback releases the
 * number.
 *
 * The manager holds no mutable state: configuration is read from the config
 * repository on demand and the connection is resolved per call. That keeps it
 * safe to use as a long-lived singleton under FrankenPHP/Octane worker mode,
 * where it survives across requests.
 *
 * @phpstan-type TypeConfig array{pattern: string, reset: ResetPolicy, gap_free: bool}
 */
final class NumberingManager
{
    use DetectsConcurrencyErrors;

    /**
     * Fallback retry count when none is configured (see numbering.lock_attempts).
     */
    private const DEFAULT_LOCK_ATTEMPTS = 5;

    public function __construct(
        private readonly ConnectionResolverInterface $resolver,
        private readonly Dispatcher $events,
        private readonly PatternCompiler $compiler,
        private readonly Repository $config,
    ) {}

    /**
     * Begin a scope-bound allocation: Numbering::for($scope, $type)->next().
     */
    public function for(string $scope, string $type): PendingNumber
    {
        return new PendingNumber($this, $scope, $type);
    }

    /**
     * Allocate and consume the next number. The period and the date tokens are read from $at,
     * in its own timezone, and from the current time in the application timezone when omitted.
     */
    public function next(string $scope, string $type, ?DateTimeInterface $at = null): string
    {
        $config = $this->configFor($type);
        $at ??= CarbonImmutable::now();
        $periodKey = $config['reset']->periodKey($at);
        $connection = $this->connection();

        // Captured by reference: transaction()'s return type varies across framework versions.
        $number = '';
        /** @var bool $listenerFailed written by reference inside the closure */
        $listenerFailed = false;

        $allocate = function () use (&$number, &$listenerFailed, $connection, $scope, $type, $periodKey, $config, $at): void {
            // Reset on every attempt: a listener that failed on a retried attempt must not mark the next one.
            $listenerFailed = false;
            $sequence = $this->increment($connection, $scope, $type, $periodKey);
            $number = $this->compiler->compile($config['pattern'], $sequence, $at);

            // Runs before any after-commit listener: past this point the allocation is committed.
            $this->afterCommit($connection, function () use (&$listenerFailed): void {
                $listenerFailed = true;
            });

            $listenerFailed = true;
            $this->events->dispatch(
                new NumberAllocated($scope, $type, $periodKey, $sequence, $number),
            );
            $listenerFailed = false;
        };

        try {
            $connection->transaction($allocate, $this->lockAttempts());
        } catch (PDOException $e) {
            if ($listenerFailed) {
                throw $e;
            }

            throw $this->causedByLockFailure($e)
                ? new SequenceLocked($scope, $type, $periodKey, $e)
                : new SequenceUnreadable($scope, $type, $periodKey, $e);
        }

        return $number;
    }

    /**
     * Return the number next() would produce, without consuming it.
     */
    public function peek(string $scope, string $type, ?DateTimeInterface $at = null): string
    {
        $config = $this->configFor($type);
        $at ??= CarbonImmutable::now();
        $periodKey = $config['reset']->periodKey($at);

        $row = $this->rows($this->connection())
            ->where('scope', $scope)
            ->where('type', $type)
            ->where('period_key', $periodKey)
            ->first(['last_value']);

        $current = $row === null ? 0 : $this->counterValue($row->last_value, $scope, $type, $periodKey);

        return $this->compiler->compile($config['pattern'], $current + 1, $at);
    }

    /**
     * Whether this sequence has ever consumed a number, in any period.
     *
     * Deliberately not period-scoped, unlike peek(): under a yearly reset a
     * sequence used all through last year is still an engaged sequence on
     * 1 January, and a caller gating a settings lock on it must see that.
     */
    public function hasEverAllocated(string $scope, string $type): bool
    {
        // Refuse an unknown type instead of reporting an unused sequence: a
        // typo in the type would silently unlock what the caller is guarding.
        $this->configFor($type);

        return $this->rows($this->connection())
            ->where('scope', $scope)
            ->where('type', $type)
            ->where('last_value', '>', 0)
            ->exists();
    }

    /**
     * Whether allocation runs on this very connection, and so inside its transactions.
     */
    public function allocatesOn(ConnectionInterface $connection): bool
    {
        return $this->connection() === $connection;
    }

    /**
     * Whether a document type is configured.
     */
    public function knows(string $type): bool
    {
        return isset($this->types()[$type]);
    }

    /**
     * Normalised configuration for a document type.
     *
     * @return TypeConfig
     */
    public function configFor(string $type): array
    {
        $types = $this->types();

        if (! isset($types[$type]) || ! is_array($types[$type])) {
            throw UnknownDocumentType::make($type);
        }

        /** @var array<array-key, mixed> $raw */
        $raw = $types[$type];

        $pattern = $raw['pattern'] ?? null;

        if (! is_string($pattern) || $pattern === '') {
            throw InvalidPattern::missing($type);
        }

        $this->compiler->validate($pattern);
        $reset = ResetPolicy::fromConfig($raw['reset'] ?? null);

        if ($this->requiresPeriodInPattern() && ! $this->compiler->carriesPeriod($pattern, $reset)) {
            throw InvalidPattern::withoutPeriod($pattern, $reset->value);
        }

        return [
            'pattern' => $pattern,
            'reset' => $reset,
            'gap_free' => $this->boolean("numbering.types.{$type}.gap_free", $raw['gap_free'] ?? null, true),
        ];
    }

    /**
     * The upsert takes the row's exclusive lock in one statement, whether it inserts or conflicts.
     * Do not replace it with insertOrIgnore: its shared lock on an existing key, upgraded by the
     * locking read, deadlocks concurrent callers on InnoDB.
     */
    private function increment(ConnectionInterface $connection, string $scope, string $type, string $periodKey): int
    {
        $now = CarbonImmutable::now();
        $row = $this->rows($connection)
            ->where('scope', $scope)
            ->where('type', $type)
            ->where('period_key', $periodKey);

        $this->rows($connection)->upsert(
            [[
                'scope' => $scope,
                'type' => $type,
                'period_key' => $periodKey,
                'last_value' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['scope', 'type', 'period_key'],
            ['updated_at'],
        );

        $value = (clone $row)->lockForUpdate()->value('last_value');
        $sequence = $this->counterValue($value, $scope, $type, $periodKey) + 1;
        $row->update(['last_value' => $sequence, 'updated_at' => $now]);

        return $sequence;
    }

    /**
     * Laravel's detector misses the lock timeouts that do not abort the transaction:
     * PostgreSQL's lock_timeout (SQLSTATE 55P03) and SQL Server's error 1222.
     */
    private function causedByLockFailure(PDOException $e): bool
    {
        return $e instanceof DeadlockException
            || $this->causedByConcurrencyError($e)
            || $e->getCode() === '55P03'
            || ($e->errorInfo[1] ?? null) === 1222;
    }

    private function afterCommit(ConnectionInterface $connection, Closure $callback): void
    {
        if (! $connection instanceof Connection) {
            return;
        }

        try {
            $connection->afterCommit($callback);
        } catch (RuntimeException) {
            // No transactions manager: Laravel then runs no listener after commit either.
        }
    }

    /**
     * A NULL counter (a nullable column, a hand edit) must not restart at 1 and reissue numbers.
     */
    private function counterValue(mixed $value, string $scope, string $type, string $periodKey): int
    {
        return is_numeric($value) ? (int) $value : throw new SequenceUnreadable($scope, $type, $periodKey);
    }

    private function rows(ConnectionInterface $connection): Builder
    {
        return $connection->table($this->table());
    }

    private function connection(): ConnectionInterface
    {
        $name = $this->config->get('numbering.connection');

        return $this->resolver->connection(is_string($name) ? $name : null);
    }

    private function table(): string
    {
        $table = $this->config->get('numbering.table');

        return is_string($table) ? $table : 'document_number_sequences';
    }

    private function requiresPeriodInPattern(): bool
    {
        $key = 'numbering.require_period_in_pattern';

        return $this->boolean($key, $this->config->get($key), false);
    }

    private function boolean(string $key, mixed $value, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }

        return is_bool($value) ? $value : throw InvalidConfiguration::notBoolean($key, get_debug_type($value));
    }

    private function lockAttempts(): int
    {
        $attempts = $this->config->get('numbering.lock_attempts');

        if ($attempts === null) {
            return self::DEFAULT_LOCK_ATTEMPTS;
        }

        return is_int($attempts) && $attempts >= 1
            ? $attempts
            : throw InvalidConfiguration::notPositiveInteger('numbering.lock_attempts', var_export($attempts, true));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function types(): array
    {
        $types = $this->config->get('numbering.types');

        return is_array($types) ? $types : [];
    }
}
