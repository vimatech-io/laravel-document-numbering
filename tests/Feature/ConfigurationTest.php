<?php

declare(strict_types=1);

use Vimatech\DocumentNumbering\Exceptions\InvalidConfiguration;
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
