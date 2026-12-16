<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Vimatech\DocumentNumbering\Events\NumberAllocated;
use Vimatech\DocumentNumbering\Facades\Numbering;
use Vimatech\DocumentNumbering\Tests\Fixtures\RecordsCommittedNumbers;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-06-07 12:00:00');
    RecordsCommittedNumbers::$numbers = [];
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function allocateThenRollBack(): void
{
    try {
        DB::transaction(function (): void {
            Numbering::for('acme', 'invoice')->next();
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
    }
}

it('dispatches before the caller commits, so a plain listener sees a number that is later reissued', function (): void {
    $seen = [];
    Event::listen(NumberAllocated::class, function (NumberAllocated $event) use (&$seen): void {
        $seen[] = $event->number;
    });

    allocateThenRollBack();
    Numbering::for('acme', 'invoice')->next();

    expect($seen)->toBe(['INV-2026-00001', 'INV-2026-00001']);
});

it('lets a listener that handles events after commit see committed numbers only', function (): void {
    Event::listen(NumberAllocated::class, RecordsCommittedNumbers::class);

    allocateThenRollBack();
    Numbering::for('acme', 'invoice')->next();
    DB::transaction(fn () => Numbering::for('acme', 'invoice')->next());

    expect(RecordsCommittedNumbers::$numbers)->toBe(['INV-2026-00001', 'INV-2026-00002']);
});
