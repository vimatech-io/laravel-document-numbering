<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Vimatech\DocumentNumbering\Exceptions\InvalidPattern;
use Vimatech\DocumentNumbering\Support\PatternCompiler;

beforeEach(function (): void {
    $this->compiler = new PatternCompiler;
    $this->at = CarbonImmutable::create(2026, 6, 7, 12, 0, 0);
});

it('renders year, month and zero-padded sequence tokens', function (): void {
    expect($this->compiler->compile('INV-{YYYY}-{seq:5}', 42, $this->at))
        ->toBe('INV-2026-00042');
});

it('supports the 2-digit year and month tokens', function (): void {
    expect($this->compiler->compile('CN-{YY}{MM}-{seq:4}', 7, $this->at))
        ->toBe('CN-2606-0007');
});

it('keeps literal text around the tokens verbatim', function (): void {
    expect($this->compiler->compile('No. {seq:2} / A', 1, $this->at))->toBe('No. 01 / A');
});

it('refuses a pattern without a sequence token, which would number every document the same', function (string $pattern): void {
    expect(fn () => $this->compiler->validate($pattern))
        ->toThrow(InvalidPattern::class, '{seq:n}');
})->with(['FIXED', 'INV-{YYYY}', '']);

it('does not truncate a sequence longer than its padding', function (): void {
    expect($this->compiler->compile('{seq:3}', 12345, $this->at))->toBe('12345');
});

it('throws on an unknown token', function (): void {
    $this->compiler->compile('INV-{NOPE}', 1, $this->at);
})->throws(InvalidPattern::class);

it('validates patterns without rendering them', function (): void {
    $this->compiler->validate('INV-{YYYY}-{seq:5}');

    expect(fn () => $this->compiler->validate('INV-{WAT}'))
        ->toThrow(InvalidPattern::class);
});

it('refuses a sequence width beyond the digits of the largest PHP integer', function (string $pattern): void {
    expect(fn () => $this->compiler->validate($pattern))
        ->toThrow(InvalidPattern::class, '19');
})->with(['{seq:20}', '{seq:99999999999999999999}']);

it('accepts a sequence width as wide as the largest PHP integer', function (): void {
    $this->compiler->validate('{seq:19}');

    expect($this->compiler->compile('{seq:19}', PHP_INT_MAX, $this->at))->toBe((string) PHP_INT_MAX);
});

it('names every supported token when it refuses an unknown one', function (): void {
    expect(fn () => $this->compiler->validate('{Q}-{seq:2}'))
        ->toThrow(InvalidPattern::class, 'Supported tokens: {YYYY}, {YY}, {MM}, {seq:n}.');
});
