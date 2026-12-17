# Contributing

Thanks for contributing to Laravel Document Numbering!

## Development setup

```bash
git clone https://github.com/vimatech-io/laravel-document-numbering.git
cd laravel-document-numbering
composer install
```

## Running tests

```bash
composer test
```

The suite runs on SQLite. Two test files can also run against MySQL, MariaDB or
PostgreSQL. The concurrency test exercises the row lock that SQLite does not
have. The scope collation test checks how each engine compares scopes:

```bash
NUMBERING_TEST_DRIVER=mysql NUMBERING_TEST_PORT=3306 NUMBERING_TEST_DATABASE=numbering \
NUMBERING_TEST_USERNAME=root NUMBERING_TEST_PASSWORD=secret \
vendor/bin/pest tests/Feature/ConcurrencyTest.php tests/Feature/ScopeCollationTest.php
```

`NUMBERING_TEST_DRIVER` accepts `mysql`, `mariadb` or `pgsql`.
`NUMBERING_TEST_HOST` defaults to `127.0.0.1`. The tests drop and recreate their
tables, so use a throwaway database.

Continuous integration also runs the concurrency test on MySQL 8.4 and
PostgreSQL 17, in the `concurrency-mysql` and `concurrency-postgres` jobs of
`ci.yml`.

## Code style

```bash
composer format
```

## Static analysis

```bash
composer analyse
```

## Pull requests

- Fork the repo and create a feature branch.
- Add tests for new features.
- Make sure the tests pass and PHPStan is clean.
- Open a PR against `main`.

## Security vulnerabilities

Report security issues by email to hello@adelzemzemi.com, not in a public issue.
