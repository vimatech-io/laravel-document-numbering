<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Enums;

use DateTimeInterface;
use Vimatech\DocumentNumbering\Exceptions\InvalidConfiguration;

enum ResetPolicy: string
{
    case Never = 'never';
    case Yearly = 'yearly';
    case Monthly = 'monthly';

    /**
     * Stored in every counter row: changing a format starts new counters and reissues numbers.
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
