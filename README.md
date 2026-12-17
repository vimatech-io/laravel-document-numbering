<a href="https://vimatech.io/open-source">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://vimatech.io/packages/header/laravel-document-numbering/dark.webp">
    <img alt="Laravel Document Numbering" src="https://vimatech.io/packages/header/laravel-document-numbering/light.webp">
  </picture>
</a>

# Document numbers that survive concurrency, gap-free by default

[![CI](https://github.com/vimatech-io/laravel-document-numbering/actions/workflows/ci.yml/badge.svg)](https://github.com/vimatech-io/laravel-document-numbering/actions/workflows/ci.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/vimatech/laravel-document-numbering.svg)](https://packagist.org/packages/vimatech/laravel-document-numbering)
[![Total Downloads](https://img.shields.io/packagist/dt/vimatech/laravel-document-numbering.svg)](https://packagist.org/packages/vimatech/laravel-document-numbering)
[![License](https://img.shields.io/packagist/l/vimatech/laravel-document-numbering.svg)](https://packagist.org/packages/vimatech/laravel-document-numbering)

Gives your invoices, quotes and credit notes sequential numbers. Two requests never get the same number, and a rolled-back transaction gives its number back, so the sequence has no holes.

## Why Laravel Document Numbering?

Invoices and credit notes usually need an unbroken sequence, and that is harder to get right under load than it looks. Two requests at the same time must not take the same number. Each company or tenant may need its own counter. The counter may restart every year or month. A rollback must not leave a hole.

This package answers these with database transactions and row locks. It is a small database layer, not a framework. Whether a numbering scheme meets the rules of your country is for you to establish.

## Features

| Feature | Supported |
|---|---|
| Configurable patterns (`INV-{YYYY}-{seq:5}`) | Yes |
| Separate counters per scope (company, tenant, branch) | Yes |
| Period resets (`yearly`, `monthly`, `never`) | Yes |
| Gap-free mode (bound to a transaction) | Yes |
| No duplicates under concurrency (row locks) | Yes |
| Eloquent trait, event and facade | Yes |
| MySQL, MariaDB, PostgreSQL, SQLite | Yes, with differences |
| Octane and FrankenPHP | Yes |

## Requirements

- PHP 8.3, 8.4 or 8.5
- Laravel 12 or 13
- MySQL, MariaDB, PostgreSQL or SQLite (SQL Server is not supported)

## Installation

Install the package:

```bash
composer require vimatech/laravel-document-numbering
```

Publish and run the migration:

```bash
php artisan vendor:publish --tag=numbering-migrations
php artisan migrate
```

Publish the config file (optional):

```bash
php artisan vendor:publish --tag=numbering-config
```

## Quick start

Define a document type in `config/numbering.php`:

```php
use Vimatech\DocumentNumbering\Enums\ResetPolicy;

'types' => [
    'invoice' => [
        'pattern' => 'INV-{YYYY}-{seq:5}',
        'reset' => ResetPolicy::Yearly,
        'gap_free' => true,
    ],
],
```

Add the trait to your model. The number is assigned when the model is created:

```php
use Illuminate\Database\Eloquent\Model;
use Vimatech\DocumentNumbering\Concerns\HasDocumentNumber;

class Invoice extends Model
{
    use HasDocumentNumber;

    protected string $documentNumberType = 'invoice';
    protected string $documentNumberScopeColumn = 'company_id';
}

$invoice = Invoice::create(['company_id' => 42]);
$invoice->number; // "INV-2026-00001"

$other = Invoice::create(['company_id' => 99]); // another scope, its own counter
$other->number;   // "INV-2026-00001"
```

Or ask for a number yourself, without a model:

```php
use Vimatech\DocumentNumbering\Facades\Numbering;

$number = Numbering::for($companyId, 'invoice')->next(); // "INV-2026-00001"
```

Must know:

- With the facade, allocate and write the document in one transaction on the numbering connection, or a rollback leaves a gap.
- Every pattern needs a `{seq:n}` token, and a yearly or monthly reset needs the period in the pattern, or numbers repeat.
- Cast config values from `env()`: `lock_attempts` is an integer and `gap_free` a boolean.

## Documentation

- [Usage](https://github.com/vimatech-io/laravel-document-numbering/blob/main/docs/usage.md): facade, Eloquent trait, numbering by issue date, checking whether a sequence was used.
- [Patterns, resets and scopes](https://github.com/vimatech-io/laravel-document-numbering/blob/main/docs/patterns-and-scopes.md): tokens, reset policies, scopes, case and accent handling.
- [Configuration](https://github.com/vimatech-io/laravel-document-numbering/blob/main/docs/configuration.md): every option in `config/numbering.php` and its type.
- [Concurrency and gap-free](https://github.com/vimatech-io/laravel-document-numbering/blob/main/docs/concurrency.md): how duplicates are avoided, gap-free rules, Octane.
- [Database notes](https://github.com/vimatech-io/laravel-document-numbering/blob/main/docs/database-notes.md): what MySQL, MariaDB, PostgreSQL and SQLite do differently.
- [Errors and retries](https://github.com/vimatech-io/laravel-document-numbering/blob/main/docs/errors.md): exception classes and how to retry a lock failure.
- [Events](https://github.com/vimatech-io/laravel-document-numbering/blob/main/docs/events.md): the `NumberAllocated` event and after-commit listeners.

## Testing

```bash
composer test       # Pest
composer analyse    # PHPStan (level max)
composer format     # Pint
```

## Changelog

See [CHANGELOG](https://github.com/vimatech-io/laravel-document-numbering/blob/main/CHANGELOG.md). Upgrade notes for each major version are in it.

## Contributing

Contributions are welcome. Run `composer test`, `composer analyse` and `composer format` before you open a pull request. See [CONTRIBUTING](https://github.com/vimatech-io/laravel-document-numbering/blob/main/CONTRIBUTING.md).

## Security

Do not open a public issue for a vulnerability. Follow the [security policy](https://github.com/vimatech-io/laravel-document-numbering/blob/main/SECURITY.md).

## License

MIT. See the [license file](https://github.com/vimatech-io/laravel-document-numbering/blob/main/LICENSE.md).

## Credits

Built and maintained by [Vimatech](https://vimatech.io).
Created by [Adel Zemzemi](https://adelzemzemi.com/?utm_source=github&utm_medium=package&utm_campaign=laravel-document-numbering), senior software and AI engineer, Laravel specialist.
