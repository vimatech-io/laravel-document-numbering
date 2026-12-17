<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering;

use DateTimeInterface;

final class PendingNumber
{
    public function __construct(
        private readonly NumberingManager $manager,
        private readonly string $scope,
        private readonly string $type,
    ) {}

    public function next(?DateTimeInterface $at = null): string
    {
        return $this->manager->next($this->scope, $this->type, $at);
    }

    /**
     * Advisory: under concurrency another caller may take this number first.
     */
    public function peek(?DateTimeInterface $at = null): string
    {
        return $this->manager->peek($this->scope, $this->type, $at);
    }

    public function hasEverAllocated(): bool
    {
        return $this->manager->hasEverAllocated($this->scope, $this->type);
    }
}
