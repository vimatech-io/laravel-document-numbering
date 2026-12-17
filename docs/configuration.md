# Configuration

The options in `config/numbering.php` and how strictly the package reads them.

Publish the file with `php artisan vendor:publish --tag=numbering-config`.

```php
use Vimatech\DocumentNumbering\Enums\ResetPolicy;

return [
    'connection' => env('DOCUMENT_NUMBERING_CONNECTION'),
    'table' => 'document_number_sequences',

    // Times the allocation transaction is retried on a deadlock or locked error.
    'lock_attempts' => 5,

    // Refuse a pattern that would repeat its numbers after a reset.
    'require_period_in_pattern' => false,

    'types' => [
        'invoice' => [
            'pattern' => 'INV-{YYYY}-{seq:5}',
            'reset' => ResetPolicy::Yearly,
            'gap_free' => true,
        ],
        'quote' => [
            'pattern' => 'QUO-{YYYY}-{seq:5}',
            'reset' => ResetPolicy::Yearly,
            'gap_free' => false,
        ],
        'credit_note' => [
            'pattern' => 'CN-{YY}{MM}-{seq:4}',
            'reset' => ResetPolicy::Monthly,
            'gap_free' => true,
        ],
    ],
];
```

| Key | Meaning |
|---|---|
| `connection` | Connection that holds the counters. `null` uses the default connection. |
| `table` | Table that stores the last value per scope, type and period. |
| `lock_attempts` | Integer of at least 1. Omit it for 5. See [Lock errors and retries](errors.md#lock-errors-and-retries). |
| `require_period_in_pattern` | Boolean. See [Put the period in the pattern](patterns-and-scopes.md#put-the-period-in-the-pattern). |
| `types.*.pattern` | Required. See [Pattern tokens](patterns-and-scopes.md#pattern-tokens). |
| `types.*.reset` | A `ResetPolicy` case or `never`, `yearly`, `monthly`. Omit it for `never`. |
| `types.*.gap_free` | Boolean. Omit it for `true`. Only the `HasDocumentNumber` trait reads it. See [Concurrency and gap-free](concurrency.md). |

The package is strict about this file. `lock_attempts` must be an integer and `gap_free` a boolean, so cast values that come from `env()`. A bad value throws `InvalidConfiguration`. See [Errors](errors.md).

## Separate connection

The migration creates the table on your default database connection, whatever `numbering.connection` says. If you set `numbering.connection` to another connection, add `protected $connection = 'your-connection';` to the published migration before you run it. Otherwise the package looks for its table in the wrong place.
