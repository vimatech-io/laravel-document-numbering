<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Tests\Fixtures;

use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\DB;
use Vimatech\DocumentNumbering\Events\NumberAllocated;

final class FailingAfterCommitListener implements ShouldHandleEventsAfterCommit
{
    public function handle(NumberAllocated $event): void
    {
        DB::table('table_that_does_not_exist')->insert(['number' => $event->number]);
    }
}
