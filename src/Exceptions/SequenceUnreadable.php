<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Exceptions;

use Throwable;

final class SequenceUnreadable extends NumberingException
{
    public function __construct(
        public readonly string $scope,
        public readonly string $type,
        public readonly string $periodKey,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf(
                'The sequence row for scope [%s], type [%s], period [%s] could not be written or read back. '
                .'Check that the numbering table exists, matches the published migration and has no column '
                .'the package does not populate. %s',
                $scope,
                $type,
                $periodKey,
                $previous?->getMessage() ?? '',
            ),
            0,
            $previous,
        );
    }
}
