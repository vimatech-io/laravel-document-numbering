<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Vimatech\DocumentNumbering\Facades\Numbering;
use Vimatech\DocumentNumbering\Tests\Fixtures\DatedInvoice;
use Vimatech\DocumentNumbering\Tests\Fixtures\Invoice;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2027-01-03 09:00:00');
});

afterEach(function (): void {
    Schema::dropIfExists('invoices');
    CarbonImmutable::setTestNow();
});

it('numbers a document in the period of the issue date it is given', function (): void {
    $issuedOn = new DateTimeImmutable('2026-12-31 15:00:00');

    expect(Numbering::for('acme', 'invoice')->peek($issuedOn))->toBe('INV-2026-00001');
    expect(Numbering::for('acme', 'invoice')->next($issuedOn))->toBe('INV-2026-00001');
    expect(Numbering::for('acme', 'invoice')->next())->toBe('INV-2027-00001');
    expect(Numbering::for('acme', 'invoice')->next($issuedOn))->toBe('INV-2026-00002');
});

it('reads the period in the timezone of the date it is given', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-31 23:30:00', 'UTC'));

    expect(Numbering::for('acme', 'invoice')->next())->toBe('INV-2026-00001');
    expect(Numbering::for('acme', 'invoice')->next(CarbonImmutable::now('Europe/Paris')))->toBe('INV-2027-00001');
});

it('lets a model number itself by its own issue date', function (): void {
    Schema::create('invoices', function (Blueprint $table): void {
        $table->id();
        $table->string('company_id');
        $table->string('number')->nullable();
        $table->date('issued_on')->nullable();
    });

    $backdated = DatedInvoice::create(['company_id' => 'acme', 'issued_on' => '2026-12-30']);

    expect($backdated->number)->toBe('INV-2026-00001');
    expect(Invoice::create(['company_id' => 'acme'])->number)->toBe('INV-2027-00001');
});
