<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Events;

/**
 * Dispatched inside the allocating transaction, before it commits: a rollback can reissue the number.
 * A listener with effects outside the database should implement ShouldHandleEventsAfterCommit.
 */
final class NumberAllocated
{
    public function __construct(
        public readonly string $scope,
        public readonly string $type,
        public readonly string $periodKey,
        public readonly int $sequence,
        public readonly string $number,
    ) {}
}
