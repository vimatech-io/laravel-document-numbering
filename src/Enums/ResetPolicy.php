<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Enums;

use DateTimeInterface;
use Vimatech\DocumentNumbering\Exceptions\InvalidConfiguration;

/**
 * Determines when a sequence restarts at 1 and how the period key is derived.
 */
enum ResetPolicy: string
{
    case Never = 'never';
    case Yearly = 'yearly';
    case Monthly = 'monthly';

    /**
     * Build a stable period key for the given moment. Two allocations share a
     * counter if and only if they produce the same (scope, type, period key).
     */
    public function periodKey(DateTimeInterface $at): string
    {
        return match ($this) {
            self::Never => 'all',
            self::Yearly => $at->format('Y'),
            self::Monthly => $at->format('Y-m'),
        };
    }

    public static function fromConfig(mixed $value): self
    {
        if ($value === null) {
            return self::Never;
        }

        if ($value instanceof self) {
            return $value;
        }

        if (! is_string($value)) {
            throw InvalidConfiguration::unknownResetPolicy(get_debug_type($value));
        }

        return self::tryFrom($value) ?? throw InvalidConfiguration::unknownResetPolicy($value);
    }
}
