<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Vimatech\DocumentNumbering\Exceptions\InvalidConfiguration;
use Vimatech\DocumentNumbering\Exceptions\InvalidPattern;
use Vimatech\DocumentNumbering\Facades\Numbering;
use Vimatech\DocumentNumbering\NumberingManager;

it('refuses a misspelled reset policy with a numbering exception', function (): void {
    config()->set('numbering.types.invoice.reset', 'yealy');

    Numbering::for('acme', 'invoice')->next();
})->throws(InvalidConfiguration::class, 'yealy');

it('accepts a reset policy given as its string value', function (): void {
    config()->set('numbering.types.invoice.reset', 'monthly');

    expect(Numbering::for('acme', 'invoice')->next())->toEndWith('-00001');
});

it('refuses a reset policy that is neither a case nor a string', function (): void {
    config()->set('numbering.types.invoice.reset', true);

    Numbering::for('acme', 'invoice')->next();
})->throws(InvalidConfiguration::class, 'bool');

it('treats a missing reset policy as never', function (): void {
    config()->set('numbering.types.invoice.reset', null);
    Numbering::for('acme', 'invoice')->next();

    $this->travel(2)->years();

    expect(Numbering::for('acme', 'invoice')->next())->toEndWith('-00002');
});

it('refuses to allocate for a type whose pattern has no sequence token', function (): void {
    config()->set('numbering.types.invoice.pattern', 'INV-{YYYY}');

    Numbering::for('acme', 'invoice')->next();
})->throws(InvalidPattern::class, '{seq:n}');

it('refuses to allocate for a type with no pattern', function (): void {
    config()->set('numbering.types.invoice', ['reset' => 'yearly']);

    Numbering::for('acme', 'invoice')->next();
})->throws(InvalidPattern::class, 'invoice');

it('refuses, when asked to, a pattern that would repeat its numbers in the next period', function (string $reset, string $pattern): void {
    config()->set('numbering.require_period_in_pattern', true);
    config()->set('numbering.types.invoice', ['pattern' => $pattern, 'reset' => $reset]);

    Numbering::for('acme', 'invoice')->next();
})->with([
    'yearly without a year' => ['yearly', 'F-{seq:4}'],
    'monthly without a month' => ['monthly', 'C-{YYYY}-{seq:3}'],
    'monthly without a year' => ['monthly', 'C-{MM}-{seq:3}'],
])->throws(InvalidPattern::class, 'reset');

it('accepts, when asked to check, a pattern that carries its period', function (string $reset, string $pattern, string $expected): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-07 12:00:00'));
    config()->set('numbering.require_period_in_pattern', true);
    config()->set('numbering.types.invoice', ['pattern' => $pattern, 'reset' => $reset]);

    expect(Numbering::for('acme', 'invoice')->next())->toBe($expected);
})->with([
    'never' => ['never', 'T-{seq:4}', 'T-0001'],
    'yearly' => ['yearly', 'F{YY}-{seq:4}', 'F26-0001'],
    'monthly' => ['monthly', 'C{YYYY}{MM}-{seq:3}', 'C202606-001'],
]);

it('keeps accepting a pattern without its period unless asked to check', function (): void {
    config()->set('numbering.types.invoice', ['pattern' => 'F-{seq:4}', 'reset' => 'yearly']);

    expect(Numbering::for('acme', 'invoice')->next())->toBe('F-0001');
});

it('refuses a period check setting that is not a boolean', function (mixed $value): void {
    config()->set('numbering.require_period_in_pattern', $value);

    Numbering::for('acme', 'invoice')->next();
})->with([1, '1', 'yes', 0])->throws(InvalidConfiguration::class, 'require_period_in_pattern');

it('treats an unset period check as off', function (): void {
    config()->set('numbering.require_period_in_pattern', null);
    config()->set('numbering.types.invoice', ['pattern' => 'F-{seq:4}', 'reset' => 'yearly']);

    expect(Numbering::for('acme', 'invoice')->next())->toBe('F-0001');
});

it('refuses a lock_attempts value that is not a positive integer', function (mixed $value): void {
    config()->set('numbering.lock_attempts', $value);

    Numbering::for('acme', 'invoice')->next();
})->with([0, -1, '3', 2.5])->throws(InvalidConfiguration::class, 'lock_attempts');

it('refuses a gap_free value that is not a boolean', function (mixed $value): void {
    config()->set('numbering.types.invoice.gap_free', $value);

    Numbering::for('acme', 'invoice')->peek();
})->with(['false', 0, 1])->throws(InvalidConfiguration::class, 'gap_free');

it('treats a missing gap_free as true', function (): void {
    config()->set('numbering.types.invoice', ['pattern' => 'INV-{seq:3}']);

    expect(app(NumberingManager::class)->configFor('invoice')['gap_free'])->toBeTrue();
});

it('names the type when its pattern is absent, empty or not a string', function (mixed $pattern): void {
    config()->set('numbering.types.invoice', ['pattern' => $pattern, 'reset' => 'yearly']);

    Numbering::for('acme', 'invoice')->peek();
})->with([null, '', 42])->throws(InvalidPattern::class, 'Document type [invoice] has no pattern.');

it('names the offending value the same way for every setting', function (string $key, mixed $value, string $given): void {
    config()->set($key, $value);

    expect(fn () => Numbering::for('acme', 'invoice')->next())
        ->toThrow(InvalidConfiguration::class, $given.' given');
})->with([
    'reset as a typo' => ['numbering.types.invoice.reset', 'yealy', "string 'yealy'"],
    'reset as a boolean' => ['numbering.types.invoice.reset', true, 'bool true'],
    'gap_free as a string' => ['numbering.types.invoice.gap_free', 'false', "string 'false'"],
    'lock_attempts as a string' => ['numbering.lock_attempts', '3', "string '3'"],
    'lock_attempts as zero' => ['numbering.lock_attempts', 0, 'int 0'],
    'a long string' => ['numbering.lock_attempts', str_repeat('9', 41), 'string'],
    'an array' => ['numbering.lock_attempts', [3], 'array'],
]);
