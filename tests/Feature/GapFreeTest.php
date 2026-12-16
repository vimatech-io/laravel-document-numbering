<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Vimatech\DocumentNumbering\Exceptions\InvalidConfiguration;
use Vimatech\DocumentNumbering\Facades\Numbering;
use Vimatech\DocumentNumbering\Tests\Fixtures\Invoice;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-06-07 12:00:00');

    Schema::create('invoices', function (Blueprint $table): void {
        $table->id();
        $table->string('company_id');
        $table->string('number')->nullable();
    });
});

afterEach(function (): void {
    Schema::dropIfExists('invoices');
    CarbonImmutable::setTestNow();
});

it('releases a gap-free number when the surrounding transaction rolls back', function (): void {
    expect(Numbering::for('acme', 'invoice')->next())->toBe('INV-2026-00001');

    try {
        DB::transaction(function (): void {
            Numbering::for('acme', 'invoice')->next(); // would be 00002
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
        // expected
    }

    // The rolled-back number is handed back out, so there is no gap.
    expect(Numbering::for('acme', 'invoice')->next())->toBe('INV-2026-00002');
});

it('assigns a number to a model on creation via the trait', function (): void {
    $invoice = Invoice::create(['company_id' => 'acme']);

    expect($invoice->number)->toBe('INV-2026-00001');

    $second = Invoice::create(['company_id' => 'acme']);
    expect($second->number)->toBe('INV-2026-00002');
});

it('keeps per-scope counters when allocating through the trait', function (): void {
    $acme = Invoice::create(['company_id' => 'acme']);
    $globex = Invoice::create(['company_id' => 'globex']);

    expect($acme->number)->toBe('INV-2026-00001');
    expect($globex->number)->toBe('INV-2026-00001');
});

it('fails loudly when the scope attribute is missing', function (): void {
    Invoice::create([]); // no company_id
})->throws(LogicException::class, 'company_id');

it('does not consume a number when the model creation transaction rolls back', function (): void {
    try {
        DB::transaction(function (): void {
            Invoice::create(['company_id' => 'acme']); // takes 00001
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
        // expected
    }

    // Because the type is gap-free, the rolled-back number is reused.
    $invoice = Invoice::create(['company_id' => 'acme']);
    expect($invoice->number)->toBe('INV-2026-00001');
});

it('refuses a gap-free save when the numbering connection is not the model connection', function (): void {
    useSeparateNumberingConnection();

    expect(fn () => Invoice::create(['company_id' => 'acme']))
        ->toThrow(InvalidConfiguration::class, 'numbering.connection');

    expect(Invoice::query()->count())->toBe(0);
    expect(DB::connection('numbering')->table('document_number_sequences')->count())->toBe(0);
});

it('still saves a type that is not gap-free across two connections', function (): void {
    useSeparateNumberingConnection();
    config()->set('numbering.types.invoice.gap_free', false);

    expect(Invoice::create(['company_id' => 'acme'])->number)->toBe('INV-2026-00001');
});

function useSeparateNumberingConnection(): void
{
    config()->set('database.connections.numbering', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);
    config()->set('numbering.connection', 'numbering');

    Schema::connection('numbering')->create('document_number_sequences', function (Blueprint $table): void {
        $table->id();
        $table->string('scope');
        $table->string('type');
        $table->string('period_key');
        $table->unsignedBigInteger('last_value')->default(0);
        $table->timestamps();
        $table->unique(['scope', 'type', 'period_key']);
    });
}

it('accepts a numbering connection named explicitly when it is the model connection', function (): void {
    config()->set('numbering.connection', config('database.default'));

    expect(Invoice::create(['company_id' => 'acme'])->number)->toBe('INV-2026-00001');
});

it('releases a number on rollback inside a caller transaction even when the type is not gap-free', function (): void {
    expect(Numbering::for('acme', 'quote')->next())->toBe('QUO-2026-00001');

    try {
        DB::transaction(function (): void {
            Numbering::for('acme', 'quote')->next();
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
    }

    expect(Numbering::for('acme', 'quote')->next())->toBe('QUO-2026-00002');
});

it('makes gap_free decide whether the trait keeps the number of a failed insert', function (bool $gapFree, string $next): void {
    config()->set('numbering.types.invoice.gap_free', $gapFree);
    Schema::table('invoices', function (Blueprint $table): void {
        $table->string('customer');
    });

    expect(fn () => Invoice::create(['company_id' => 'acme']))->toThrow(QueryException::class);

    expect(Invoice::create(['company_id' => 'acme', 'customer' => 'x'])->number)->toBe($next);
})->with([
    'gap-free: the number is released' => [true, 'INV-2026-00001'],
    'not gap-free: the number is consumed' => [false, 'INV-2026-00002'],
]);
