# Usage

How to ask for a number with the facade or the Eloquent trait, number by issue date, and check whether a sequence has been used.

## With the facade

```php
use Vimatech\DocumentNumbering\Facades\Numbering;

$number = Numbering::for($companyId, 'invoice')->next(); // "INV-2026-00001"

// Preview the next value without using it (advisory under concurrency):
$preview = Numbering::for($companyId, 'invoice')->peek();

// Has this sequence ever taken a number, in any period?
$engaged = Numbering::for($companyId, 'invoice')->hasEverAllocated();
```

To keep the sequence gap-free with the facade, allocate and write inside one transaction. See [Concurrency and gap-free](concurrency.md#gap-free-types-the-default).

## With the Eloquent trait

Add `HasDocumentNumber` to a model and tell it which type and scope to use. The number is assigned on `creating`.

```php
class Invoice extends Model
{
    use HasDocumentNumber;

    protected string $documentNumberType = 'invoice';
    protected string $documentNumberColumn = 'number';          // default: 'number'
    protected string $documentNumberScopeColumn = 'company_id'; // optional
}
```

To control more, override methods instead of setting the properties:

```php
public function documentNumberType(): string { return 'invoice'; }
public function documentNumberScope(): string { return (string) $this->team_id; }
public function documentNumberColumn(): string { return 'reference'; }
```

If you set a scope column, fill that attribute before you save. A missing value throws a `LogicException`. The package does not fall back to the global scope, because that would mix one tenant's numbers into another's sequence.

For gap-free types, the trait wraps the first `save()` in a database transaction. The number and the row `INSERT` commit together. If the insert fails, the number goes back into the sequence.

This works only when the model and the counters use the same connection. If `numbering.connection` is not the model's connection, the trait refuses to save a gap-free model and throws `InvalidConfiguration`. Use one connection for both, or set `gap_free` to `false` for that type.

## Numbering by issue date

`next()` and `peek()` accept an optional date. The period and the date tokens of the pattern are read from that date, in its own timezone:

```php
// An invoice issued on 31 December, numbered on 2 January
Numbering::for($companyId, 'invoice')->next($invoice->issued_on); // "INV-2026-00042"

// The year as seen in Paris, whatever the application timezone
Numbering::for($companyId, 'invoice')->next(now('Europe/Paris'));
```

A past date continues that period's counter. The number follows the last one issued in that period, not the last one issued overall.

With the trait, override `documentNumberDate()`. It must return a `DateTimeInterface` or `null`:

```php
public function documentNumberDate(): ?DateTimeInterface
{
    return $this->issued_on;
}
```

## Has the sequence been used yet?

`hasEverAllocated()` tells you whether this sequence has ever taken a number, in any period. Call it before you let someone change a numbering setting: the `pattern`, the `reset` policy or `gap_free` of a type, or the `table` and `connection` that hold the counters.

`peek()` cannot answer it, because it only looks at the current period. With a yearly reset, a sequence used all through last year looks untouched on 1 January:

```php
// 20 November 2026, after a year of invoices
Numbering::for($companyId, 'invoice')->peek();             // "INV-2026-00042"
Numbering::for($companyId, 'invoice')->hasEverAllocated(); // true

// 1 January 2027, same sequence, nothing allocated yet this year
Numbering::for($companyId, 'invoice')->peek();             // "INV-2027-00001"
Numbering::for($companyId, 'invoice')->hasEverAllocated(); // true
```

- Deleting the documents does not reset it. The counter does not depend on your models. A number stays used once taken.
- It is a read, not a lock. Like `peek()`, it is advisory under concurrency. It cannot see an allocation in another transaction that has not committed. If a settings change must not race with allocation, take that lock yourself.
- An unknown document type throws instead of returning `false`, so a typo cannot report an unused sequence.
