<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Event;

use App\Event\TimesheetQueryEvent;
use App\Repository\Query\TimesheetQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TimesheetQueryEvent::class)]
class TimesheetQueryEventTest extends TestCase
{
    public function testGetter(): void
    {
        $query = new TimesheetQuery();
        $sut = new TimesheetQueryEvent($query);

        self::assertSame($query, $sut->getQuery());
    }
}
