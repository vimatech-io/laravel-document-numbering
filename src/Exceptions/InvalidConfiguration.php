<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Exceptions;

final class InvalidConfiguration extends NumberingException
{
    public static function unknownResetPolicy(string $value): self
    {
        return new self(sprintf(
            'Reset policy [%s] is not supported. Use one of: never, yearly, monthly, or a ResetPolicy case.',
            $value,
        ));
    }
}
