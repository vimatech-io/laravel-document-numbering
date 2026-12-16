<?php

declare(strict_types=1);

use Vimatech\DocumentNumbering\Exceptions\InvalidConfiguration;
use Vimatech\DocumentNumbering\Exceptions\InvalidPattern;
use Vimatech\DocumentNumbering\Facades\Numbering;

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

it('accepts, when asked to check, a pattern that carries its period', function (string $reset, string $pattern): void {
    config()->set('numbering.require_period_in_pattern', true);
    config()->set('numbering.types.invoice', ['pattern' => $pattern, 'reset' => $reset]);

    expect(Numbering::for('acme', 'invoice')->next())->toContain('1');
})->with([
    'never' => ['never', 'T-{seq:4}'],
    'yearly' => ['yearly', 'F{YY}-{seq:4}'],
    'monthly' => ['monthly', 'C{YYYY}{MM}-{seq:3}'],
]);

it('keeps accepting a pattern without its period unless asked to check', function (): void {
    config()->set('numbering.types.invoice', ['pattern' => 'F-{seq:4}', 'reset' => 'yearly']);

    expect(Numbering::for('acme', 'invoice')->next())->toBe('F-0001');
});
