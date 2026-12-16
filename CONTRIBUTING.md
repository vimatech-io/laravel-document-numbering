# Contributing

Thank you for considering contributing to Laravel Document Numbering!

## Development Setup

```bash
git clone https://github.com/vimatech-io/laravel-document-numbering.git
cd laravel-document-numbering
composer install
```

## Running Tests

```bash
composer test
```

The suite runs on SQLite. The concurrency test can also run against MySQL or
PostgreSQL, where it exercises the row lock that SQLite does not have:

```bash
NUMBERING_TEST_DRIVER=mysql NUMBERING_TEST_PORT=3306 NUMBERING_TEST_DATABASE=numbering \
NUMBERING_TEST_USERNAME=root NUMBERING_TEST_PASSWORD=secret \
vendor/bin/pest tests/Feature/ConcurrencyTest.php
```

`NUMBERING_TEST_DRIVER` accepts `mysql` or `pgsql`; `NUMBERING_TEST_HOST`
defaults to `127.0.0.1`. The test drops and recreates its tables, so point it
at a throwaway database.

Continuous integration runs this test on MySQL 8.4 and PostgreSQL 17 as well,
in the `concurrency-mysql` and `concurrency-postgres` jobs of `ci.yml`.

## Code Style

```bash
composer format
```

## Static Analysis

```bash
composer analyse
```

## Pull Requests

- Fork the repo, create a feature branch
- Add tests for new features
- Ensure all tests pass and PHPStan is clean
- Submit a PR against `main`

## Security Vulnerabilities

Please report security issues to hello@adelzemzemi.com directly.
