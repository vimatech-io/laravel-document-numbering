<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Exceptions;

final class InvalidPattern extends NumberingException
{
    public static function unknownToken(string $pattern, string $token): self
    {
        return new self(sprintf(
            'Pattern [%s] contains an unknown token [%s]. Supported tokens: {YYYY}, {YY}, {MM}, {seq:n}.',
            $pattern,
            $token,
        ));
    }

    public static function withoutSequence(string $pattern): self
    {
        return new self(sprintf(
            'Pattern [%s] has no {seq:n} token, so every document would receive the same number.',
            $pattern,
        ));
    }

    public static function missing(string $type): self
    {
        return new self(sprintf(
            'Document type [%s] has no pattern. Set a string "pattern" containing a {seq:n} token.',
            $type,
        ));
    }
}
