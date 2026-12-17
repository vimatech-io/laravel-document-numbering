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
use Throwable;
use Vimatech\DocumentNumbering\Enums\ResetPolicy;
use Vimatech\DocumentNumbering\Events\NumberAllocated;
use Vimatech\DocumentNumbering\Exceptions\InvalidConfiguration;
use Vimatech\DocumentNumbering\Exceptions\InvalidPattern;
use Vimatech\DocumentNumbering\Exceptions\InvalidSequenceKey;
use Vimatech\DocumentNumbering\Exceptions\SequenceLocked;
use Vimatech\DocumentNumbering\Exceptions\SequenceUnreadable;
use Vimatech\DocumentNumbering\Exceptions\UnknownDocumentType;
use Vimatech\DocumentNumbering\Support\PatternCompiler;

/**
 * A singleton that outlives requests under Octane: keep it free of state, read config and resolve
 * the connection on every call.
 *
 * @phpstan-type TypeConfig array{pattern: string, reset: ResetPolicy, gap_free: bool}
 */
final class NumberingManager
{
    use DetectsConcurrencyErrors;

    private const DEFAULT_LOCK_ATTEMPTS = 5;

    /**
     * The published migration's string length. Checked here because SQLite never enforces it and
     * MySQL outside strict mode truncates, merging two long scopes into one counter.
     */
    private const MAX_KEY_LENGTH = 255;

    public function __construct(
        private readonly ConnectionResolverInterface $resolver,
        private readonly Dispatcher $events,
        private readonly PatternCompiler $compiler,
        private readonly Repository $config,
    ) {}

    public function for(string $scope, string $type): PendingNumber
    {
        return new PendingNumber($this, $scope, $type);
    }

    /**
     * The period and date tokens come from $at in its own timezone, or from now in the app timezone.
     */
    public function next(string $scope, string $type, ?DateTimeInterface $at = null): string
    {
        $config = $this->configFor($type);
        $this->guardKey($scope, $type);
        $at ??= CarbonImmutable::now();
        $periodKey = $config['reset']->periodKey($at);
        $connection = $this->connection();

        // Captured by reference: transaction()'s return type varies across framework versions.
        $number = '';
        /** @var Throwable|null $listenerException written by reference inside the closure */
        $listenerException = null;
        /** @var bool $committed written by reference inside the after-commit callback */
        $committed = false;

        $allocate = function () use (&$number, &$listenerException, &$committed, $connection, $scope, $type, $periodKey, $config, $at): void {
            $sequence = $this->increment($connection, $scope, $type, $periodKey);
            $number = $this->compiler->compile($config['pattern'], $sequence, $at);

            // Runs before any after-commit listener, and only once the allocation is committed.
            $this->afterCommit($connection, function () use (&$committed): void {
                $committed = true;
            });

            try {
                $this->events->dispatch(new NumberAllocated($scope, $type, $periodKey, $sequence, $number));
            } catch (Throwable $e) {
                $listenerException = $e;

                throw $e;
            }
        };

        try {
            $connection->transaction($allocate, $this->lockAttempts());
        } catch (PDOException $e) {
            if ($committed || $this->thrownBy($listenerException, $e)) {
                throw $e;
            }

            throw $this->causedByLockFailure($e)
                ? new SequenceLocked($scope, $type, $periodKey, $e)
                : new SequenceUnreadable($scope, $type, $periodKey, $e);
        }

        return $number;
    }

    public function peek(string $scope, string $type, ?DateTimeInterface $at = null): string
    {
        $config = $this->configFor($type);
        $this->guardKey($scope, $type);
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
     * Every period, unlike peek(): on 1 January a sequence used all last year is still engaged.
     */
    public function hasEverAllocated(string $scope, string $type): bool
    {
        // Refuses an unknown type: a typo must not report an unused sequence.
        $this->configFor($type);
        $this->guardKey($scope, $type);

        return $this->rows($this->connection())
            ->where('scope', $scope)
            ->where('type', $type)
            ->where('last_value', '>', 0)
            ->exists();
    }

    /**
     * @internal The HasDocumentNumber trait's connection guard; not part of the public API.
     */
    public function allocatesOn(ConnectionInterface $connection): bool
    {
        return $this->connection() === $connection;
    }

    public function knows(string $type): bool
    {
        return isset($this->types()[$type]);
    }

    /**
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

    private function guardKey(string $scope, string $type): void
    {
        foreach (['Scope' => $scope, 'Document type' => $type] as $label => $value) {
            if (mb_strlen($value) > self::MAX_KEY_LENGTH) {
                throw InvalidSequenceKey::tooLong($label, $value, self::MAX_KEY_LENGTH);
            }
        }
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
     * Laravel's concurrency error detector does not list PostgreSQL's lock_timeout (SQLSTATE 55P03).
     */
    private function causedByLockFailure(PDOException $e): bool
    {
        return $e instanceof DeadlockException
            || $this->causedByConcurrencyError($e)
            || $e->getCode() === '55P03';
    }

    /**
     * Inside a caller's transaction Laravel rethrows a listener's deadlock wrapped in a DeadlockException.
     */
    private function thrownBy(?Throwable $listenerException, PDOException $e): bool
    {
        return $listenerException !== null
            && ($e === $listenerException || $e->getPrevious() === $listenerException);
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

        return is_bool($value) ? $value : throw InvalidConfiguration::notBoolean($key, $value);
    }

    private function lockAttempts(): int
    {
        $attempts = $this->config->get('numbering.lock_attempts');

        if ($attempts === null) {
            return self::DEFAULT_LOCK_ATTEMPTS;
        }

        return is_int($attempts) && $attempts >= 1
            ? $attempts
            : throw InvalidConfiguration::notPositiveInteger('numbering.lock_attempts', $attempts);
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
