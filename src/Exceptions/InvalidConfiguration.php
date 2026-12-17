<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Exceptions;

final class InvalidConfiguration extends NumberingException
{
    public static function unknownResetPolicy(mixed $given): self
    {
        return new self(sprintf(
            'A reset policy must be one of: never, yearly, monthly, or a ResetPolicy case, %s given.',
            self::describe($given),
        ));
    }

    public static function gapFreeAcrossConnections(string $model, string $type): self
    {
        return new self(sprintf(
            'Model [%s] saves on a different connection from numbering.connection, so a rolled-back save '
            .'would leave a gap in gap-free type [%s]. Save the model on the numbering connection, or set '
            .'gap_free to false for this type.',
            $model,
            $type,
        ));
    }

    public static function notBoolean(string $key, mixed $given): self
    {
        return new self(sprintf(
            '[%s] must be true or false, %s given. An environment value needs a cast, such as '
            .'(bool) env(...) or env(...) === \'true\'.',
            $key,
            self::describe($given),
        ));
    }

    public static function notPositiveInteger(string $key, mixed $given): self
    {
        return new self(sprintf(
            '[%s] must be an integer of at least 1, %s given. An environment value needs a cast, such as (int) env(...).',
            $key,
            self::describe($given),
        ));
    }

    private static function describe(mixed $value): string
    {
        $exported = is_scalar($value) ? var_export($value, true) : '';

        return $exported !== '' && strlen($exported) <= 40
            ? get_debug_type($value).' '.$exported
            : get_debug_type($value);
    }
}
