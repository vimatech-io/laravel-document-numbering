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

    public static function notBoolean(string $key, string $given): self
    {
        return new self(sprintf(
            '[%s] must be true or false, %s given. An environment value needs a cast, such as '
            .'(bool) env(...) or env(...) === \'true\'.',
            $key,
            $given,
        ));
    }

    public static function notPositiveInteger(string $key, string $given): self
    {
        return new self(sprintf(
            '[%s] must be an integer of at least 1, %s given. An environment value needs a cast, such as (int) env(...).',
            $key,
            $given,
        ));
    }
}
