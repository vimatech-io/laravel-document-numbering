<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Exceptions;

final class InvalidSequenceKey extends NumberingException
{
    public static function tooLong(string $label, string $value, int $max): self
    {
        return new self(sprintf(
            '%s [%s...] is %d characters long; the sequence table stores at most %d.',
            $label,
            mb_substr($value, 0, 40),
            mb_strlen($value),
            $max,
        ));
    }
}
