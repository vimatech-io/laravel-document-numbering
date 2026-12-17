<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Tests\Fixtures;

use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Vimatech\DocumentNumbering\Events\NumberAllocated;

final class RecordsCommittedNumbers implements ShouldHandleEventsAfterCommit
{
    /** @var list<string> */
    public static array $numbers = [];

    public function handle(NumberAllocated $event): void
    {
        self::$numbers[] = $event->number;
    }
}
