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

The suite runs on SQLite. Two test files can also run against MySQL, MariaDB
or PostgreSQL: the concurrency test exercises the row lock that SQLite does not
have, and the scope collation test the way each engine compares scopes:

```bash
NUMBERING_TEST_DRIVER=mysql NUMBERING_TEST_PORT=3306 NUMBERING_TEST_DATABASE=numbering \
NUMBERING_TEST_USERNAME=root NUMBERING_TEST_PASSWORD=secret \
vendor/bin/pest tests/Feature/ConcurrencyTest.php tests/Feature/ScopeCollationTest.php
```

`NUMBERING_TEST_DRIVER` accepts `mysql`, `mariadb` or `pgsql`;
`NUMBERING_TEST_HOST` defaults to `127.0.0.1`. The tests drop and recreate their
tables, so point them at a throwaway database.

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
