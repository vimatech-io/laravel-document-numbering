<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Vimatech\DocumentNumbering\Exceptions\InvalidSequenceKey;
use Vimatech\DocumentNumbering\Facades\Numbering;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-06-07 12:00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('refuses a scope longer than the column on every call', function (string $call): void {
    $pending = Numbering::for(str_repeat('x', 256), 'invoice');

    expect(fn () => $pending->{$call}())
        ->toThrow(InvalidSequenceKey::class, 'Scope [xxxx');
    expect(DB::table('document_number_sequences')->count())->toBe(0);
})->with(['next', 'peek', 'hasEverAllocated']);

it('refuses a configured type name longer than the column', function (): void {
    $type = str_repeat('t', 256);
    config()->set("numbering.types.{$type}", ['pattern' => 'T{seq:3}']);

    expect(fn () => Numbering::for('acme', $type)->next())
        ->toThrow(InvalidSequenceKey::class, 'Document type [tttt');
});

it('counts characters, not bytes, as the column does', function (): void {
    expect(Numbering::for(str_repeat('é', 255), 'invoice')->next())->toBe('INV-2026-00001');
});
