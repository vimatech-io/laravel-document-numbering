<?php

declare(strict_types=1);

use Vimatech\DocumentNumbering\Facades\Numbering;

beforeEach(function (): void {
    $this->dbPath = useTestEngine('collation');
});

afterEach(function (): void {
    removeSqliteFiles($this->dbPath);
});

it('keeps scopes that differ only by case or accent apart', function (string $first, string $second): void {
    $issuedOn = new DateTimeImmutable('2026-06-07 12:00:00');

    expect(Numbering::for($first, 'invoice')->next($issuedOn))->toBe('INV-2026-00001');
    expect(Numbering::for($second, 'invoice')->next($issuedOn))->toBe('INV-2026-00001');
})->with([
    'case' => ['ACME', 'acme'],
    'accent' => ['e', 'é'],
]);
