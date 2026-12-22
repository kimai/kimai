<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Model;

use App\Model\TimesheetStatistic;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TimesheetStatistic::class)]
class TimesheetStatisticTest extends TestCase
{
    public function testDefaultValues(): void
    {
        $sut = new TimesheetStatistic();
        self::assertSame(0, $sut->getRecordsTotal());
        self::assertEquals(0, $sut->getAmountTotal());
        self::assertEquals(0, $sut->getAmountThisMonth());
        self::assertSame(0, $sut->getDurationTotal());
        self::assertSame(0, $sut->getDurationThisMonth());
    }

    public function testSetter(): void
    {
        $sut = new TimesheetStatistic();
        $sut->setRecordsTotal(2);
        $sut->setAmountTotal(7654.298);
        $sut->setAmountThisMonth(826.10);
        $sut->setDurationTotal(13);
        $sut->setDurationThisMonth(200);

        self::assertSame(2, $sut->getRecordsTotal());
        self::assertSame(7654.298, $sut->getAmountTotal());
        self::assertSame(826.10, $sut->getAmountThisMonth());
        self::assertSame(13, $sut->getDurationTotal());
        self::assertSame(200, $sut->getDurationThisMonth());
    }
}
