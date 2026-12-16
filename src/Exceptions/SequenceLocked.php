<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Exceptions;

use Throwable;

/**
 * The message carries the database's own, so a caller's DB::transaction($callback, $attempts)
 * still recognises the deadlock and retries.
 */
final class SequenceLocked extends NumberingException
{
    public function __construct(
        public readonly string $scope,
        public readonly string $type,
        public readonly string $periodKey,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf(
                'Could not acquire a lock on the [%s/%s] sequence for period [%s]. %s',
                $type,
                $scope,
                $periodKey,
                $previous?->getMessage() ?? '',
            ),
            0,
            $previous,
        );
    }
}
