<?php

declare(strict_types=1);

use Vimatech\DocumentNumbering\Enums\ResetPolicy;

return [

    /*
    |--------------------------------------------------------------------------
    | Database connection
    |--------------------------------------------------------------------------
    |
    | The connection used to read and write the sequence table. Leave null to
    | use the application's default connection. A gap-free type only stays
    | gap-free when the document is written on this same connection: the
    | HasDocumentNumber trait refuses to save a gap-free model stored elsewhere.
    |
    */

    'connection' => env('DOCUMENT_NUMBERING_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Sequence table
    |--------------------------------------------------------------------------
    |
    | The table that stores the last allocated value per (scope, type, period).
    |
    */

    'table' => 'document_number_sequences',

    /*
    |--------------------------------------------------------------------------
    | Lock retry attempts
    |--------------------------------------------------------------------------
    |
    | How many times next() runs the allocation when the database reports an
    | error Laravel treats as a concurrency error: a deadlock, SQLite's
    | "database is locked", or a MySQL/MariaDB lock wait timeout (each attempt
    | can wait innodb_lock_wait_timeout, 50 seconds by default). A PostgreSQL
    | lock_timeout or a SQL Server lock timeout is not retried. Inside a
    | transaction you opened, the allocation runs once and your transaction
    | decides. Must be an integer of at least 1; any other value is refused
    | (cast an environment value).
    |
    */

    'lock_attempts' => 5,

    /*
    |--------------------------------------------------------------------------
    | Require the reset period in the pattern
    |--------------------------------------------------------------------------
    |
    | A sequence that resets yearly restarts at 1 each January: without {YYYY}
    | or {YY} in its pattern, F-0001 is issued again every year. When true, a
    | type whose pattern does not carry its period (a year token for a yearly
    | reset, a year token and {MM} for a monthly one) is refused. Leave it false
    | only if the period is shown elsewhere on your documents. Any value other
    | than true, false or null is refused: cast an environment value.
    |
    */

    'require_period_in_pattern' => false,

    /*
    |--------------------------------------------------------------------------
    | Document types
    |--------------------------------------------------------------------------
    |
    | Each document type defines:
    |
    |  - pattern:  the rendered number. Supported tokens:
    |                {YYYY}   4-digit year   (2026)
    |                {YY}     2-digit year   (26)
    |                {MM}     2-digit month  (06)
    |                {seq:n}  zero-padded sequence, n digits ({seq:5} -> 00042)
    |              Everything else is treated as literal text. The pattern
    |              must contain a {seq:n} token.
    |
    |  - reset:    when the sequence restarts at 1:
    |                ResetPolicy::Yearly   -> per calendar year
    |                ResetPolicy::Monthly  -> per calendar month
    |                ResetPolicy::Never    -> single continuous sequence
    |
    |  - gap_free: read by the HasDocumentNumber trait only. A boolean,
    |              true when omitted; any other value is refused.
    |              true  -> the trait wraps the model's first save in a
    |                       transaction, so a failed insert releases the
    |                       number. The row lock is held until that commit.
    |              false -> the trait does not wrap the save: the number is
    |                       committed before the insert, and a failed insert
    |                       leaves a gap.
    |              Numbering::for()->next() ignores it: it always joins the
    |              caller's open transaction on the numbering connection,
    |              or commits at once when there is none.
    |
    */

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
