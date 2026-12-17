<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Support;

use DateTimeInterface;
use Vimatech\DocumentNumbering\Enums\ResetPolicy;
use Vimatech\DocumentNumbering\Exceptions\InvalidPattern;

final class PatternCompiler
{
    /** Date token => DateTimeInterface::format() character. */
    private const DATE_TOKENS = ['YYYY' => 'Y', 'YY' => 'y', 'MM' => 'm'];

    private const TOKEN = '/\{([^}]*)\}/';

    private const SEQUENCE = '/^seq:(\d+)$/';

    /** The counter is read back as a PHP integer, and PHP_INT_MAX has 19 digits. */
    public const MAX_SEQUENCE_WIDTH = 19;

    public static function supportedTokens(): string
    {
        return implode(', ', [...array_map(fn (string $token): string => '{'.$token.'}', array_keys(self::DATE_TOKENS)), '{seq:n}']);
    }

    public function compile(string $pattern, int $sequence, DateTimeInterface $at): string
    {
        $replacements = [];

        foreach ($this->tokens($pattern) as $body) {
            $width = $this->sequenceWidth($pattern, $body);

            $replacements['{'.$body.'}'] = $width === null
                ? $at->format($this->dateFormat($pattern, $body))
                : str_pad((string) $sequence, $width, '0', STR_PAD_LEFT);
        }

        return strtr($pattern, $replacements);
    }

    public function validate(string $pattern): void
    {
        $hasSequence = false;

        foreach ($this->tokens($pattern) as $body) {
            if ($this->sequenceWidth($pattern, $body) !== null) {
                $hasSequence = true;
            } else {
                $this->dateFormat($pattern, $body);
            }
        }

        if (! $hasSequence) {
            throw InvalidPattern::withoutSequence($pattern);
        }
    }

    public function carriesPeriod(string $pattern, ResetPolicy $reset): bool
    {
        $tokens = $this->tokens($pattern);
        $year = array_intersect(['YYYY', 'YY'], $tokens) !== [];

        return match ($reset) {
            ResetPolicy::Never => true,
            ResetPolicy::Yearly => $year,
            ResetPolicy::Monthly => $year && in_array('MM', $tokens, true),
        };
    }

    /**
     * @return list<string>
     */
    private function tokens(string $pattern): array
    {
        preg_match_all(self::TOKEN, $pattern, $matches);

        return $matches[1];
    }

    private function sequenceWidth(string $pattern, string $body): ?int
    {
        if (preg_match(self::SEQUENCE, $body, $m) !== 1) {
            return null;
        }

        $digits = ltrim($m[1], '0');

        if (strlen($digits) > 2 || (int) $digits > self::MAX_SEQUENCE_WIDTH) {
            throw InvalidPattern::sequenceTooWide($pattern, self::MAX_SEQUENCE_WIDTH);
        }

        return (int) $digits;
    }

    private function dateFormat(string $pattern, string $body): string
    {
        return self::DATE_TOKENS[$body] ?? throw InvalidPattern::unknownToken($pattern, '{'.$body.'}');
    }
}
