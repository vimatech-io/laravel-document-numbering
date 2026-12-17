# Patterns, resets and scopes

How a number is formatted, when its counter restarts, and how scopes keep counters apart.

## Pattern tokens

| Token     | Meaning                                         | Example |
| --------- | ----------------------------------------------- | ------- |
| `{YYYY}`  | 4-digit year                                    | `2026`  |
| `{YY}`    | 2-digit year                                    | `26`    |
| `{MM}`    | 2-digit month                                   | `06`    |
| `{seq:n}` | sequence value, zero-padded to `n` (at most 19) | `00042` |

Everything outside a token is literal text. The one exception is braces: anything between `{` and `}` is read as a token, so a pattern cannot contain literal braces around text.

Every pattern must contain a `{seq:n}` token. Without one, every document would get the same number. A type with no pattern, or a pattern without `{seq:n}`, throws `InvalidPattern`.

A sequence longer than its padding is not truncated: `{seq:3}` with value `12345` gives `12345`. The padding is capped at 19 digits, the most a PHP integer can have. A wider `{seq:n}` throws `InvalidPattern`.

## Reset policies

The reset policy decides when the counter restarts at `1`. It uses a period key. Two allocations share a counter only when their `(scope, type, period_key)` match.

| Policy                 | Period key (for 2026-06) | Restarts   |
| ---------------------- | ------------------------ | ---------- |
| `ResetPolicy::Never`   | `all`                    | never      |
| `ResetPolicy::Yearly`  | `2026`                   | each year  |
| `ResetPolicy::Monthly` | `2026-06`                | each month |

The period and the `{YYYY}`, `{YY}`, `{MM}` tokens come from the current time in the application timezone (`app.timezone`), unless you pass a date. See [Numbering by issue date](usage.md#numbering-by-issue-date).

### Put the period in the pattern

A reset restarts the counter at `1`. A pattern that does not show its period then repeats numbers:

- With a yearly reset, `F-{seq:4}` issues `F-0001` again every January.
- With a monthly reset, `C-{YYYY}-{seq:3}` issues `C-2026-001` again every month.

Add the matching tokens: `{YYYY}` or `{YY}` for yearly, a year token and `{MM}` for monthly.

Set `require_period_in_pattern` to `true` and such a type throws `InvalidPattern`. It is off by default. Leave it off only if the period is shown elsewhere on your documents.

## Scopes

A scope is a string that keeps counters apart, usually a company, tenant or branch id. `acme` and `globex` each get their own `INV-2026-00001`.

Scopes and type names are limited to 255 characters, the migration's column length. `next()`, `peek()` and `hasEverAllocated()` throw `InvalidSequenceKey` for a longer one, on every engine.

### Case and accents

The database compares scopes and types, and engines differ:

- PostgreSQL and SQLite compare them exactly.
- MySQL and MariaDB compare by the column's collation. With the default collations, `ACME` and `acme`, `e` and `é`, or `ss` and `ß` share one counter.

The published migration gives `scope` and `type` the `utf8mb4_bin` collation on MySQL and MariaDB. That keeps case and accents apart. It still ignores trailing spaces (`acme` and `acme ` share a counter), so do not pass scopes with trailing spaces. If your table was created with the default collations, change the column collation yourself.

### Short string columns on MySQL

If you created the table with a shorter string length (`Schema::defaultStringLength()`), keep MySQL's strict mode on (Laravel's default). Otherwise a longer scope is cut short and shares a counter.
