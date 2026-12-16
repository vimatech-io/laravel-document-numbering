<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Exceptions;

use Vimatech\DocumentNumbering\Support\PatternCompiler;

final class InvalidPattern extends NumberingException
{
    public static function unknownToken(string $pattern, string $token): self
    {
        return new self(sprintf(
            'Pattern [%s] contains an unknown token [%s]. Supported tokens: %s.',
            $pattern,
            $token,
            PatternCompiler::supportedTokens(),
        ));
    }

    public static function sequenceTooWide(string $pattern, int $maximum): self
    {
        return new self(sprintf(
            'Pattern [%s] pads its sequence beyond %d digits, more than a counter can ever reach.',
            $pattern,
            $maximum,
        ));
    }

    public static function withoutSequence(string $pattern): self
    {
        return new self(sprintf(
            'Pattern [%s] has no {seq:n} token, so every document would receive the same number.',
            $pattern,
        ));
    }

    public static function withoutPeriod(string $pattern, string $reset): self
    {
        return new self(sprintf(
            'Pattern [%s] does not carry its %s reset period, so it would repeat the same numbers in the next '
            .'period. Add {YYYY} or {YY} for a yearly reset, a year token and {MM} for a monthly one.',
            $pattern,
            $reset,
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
