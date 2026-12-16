<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Vimatech\DocumentNumbering\Exceptions\SequenceUnreadable;
use Vimatech\DocumentNumbering\NumberingManager;

it('refuses to allocate when the sequence row cannot be written', function () {
    // A numbering table carrying a column the package does not populate: the upsert fails on it.
    Schema::create('sequences_with_extra_column', function (Blueprint $table): void {
        $table->id();
        $table->string('scope');
        $table->string('type');
        $table->string('period_key');
        $table->unsignedBigInteger('last_value')->default(0);
        $table->string('mandatory');
        $table->timestamps();
        $table->unique(['scope', 'type', 'period_key']);
    });

    config()->set('numbering.table', 'sequences_with_extra_column');

    expect(fn () => app(NumberingManager::class)->next('default', 'invoice'))
        ->toThrow(SequenceUnreadable::class);
});

it('refuses to count from zero when an existing counter holds no value', function () {
    Schema::create('sequences_with_nullable_counter', function (Blueprint $table): void {
        $table->id();
        $table->string('scope');
        $table->string('type');
        $table->string('period_key');
        $table->unsignedBigInteger('last_value')->nullable();
        $table->timestamps();
        $table->unique(['scope', 'type', 'period_key']);
    });

    config()->set('numbering.table', 'sequences_with_nullable_counter');
    DB::table('sequences_with_nullable_counter')->insert([
        'scope' => 'default', 'type' => 'invoice', 'period_key' => now()->format('Y'), 'last_value' => null,
    ]);

    expect(fn () => app(NumberingManager::class)->next('default', 'invoice'))
        ->toThrow(SequenceUnreadable::class);
    expect(fn () => app(NumberingManager::class)->peek('default', 'invoice'))
        ->toThrow(SequenceUnreadable::class);
});
